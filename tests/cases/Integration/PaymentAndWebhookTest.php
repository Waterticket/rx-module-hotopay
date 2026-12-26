<?php

namespace Rhymix\Modules\Hotopay\Tests\Cases\Integration;

use Rhymix\Modules\Hotopay\Services\PaymentService;
use Rhymix\Modules\Hotopay\Services\PurchaseStateService;
use Rhymix\Modules\Hotopay\Tests\Lib\Fixture;
use Rhymix\Modules\Hotopay\Tests\Lib\MockPgServer;
use Rhymix\Modules\Hotopay\Tests\Lib\Pg;
use Rhymix\Modules\Hotopay\Tests\Lib\TestCase;

/**
 * 결제창에서 돌아온 요청과 PG 웹훅이 주문에 반영되는 전체 과정
 *
 * Copyright (c) Waterticket
 */
class PaymentAndWebhookTest extends TestCase
{
    private int $_member;
    private int $_group;
    private int $_product;
    private int $_option;

    public function setUp(): void
    {
        parent::setUp();
        $this->_member = Fixture::member(5000);
        $this->_group = Fixture::group();
        $this->_product = Fixture::product(['product_buyer_group' => $this->_group]);
        $this->_option = Fixture::option($this->_product, ['stock' => 9]);
    }

    /** 재고 1개를 차감한 1000원짜리 주문 */
    private function _purchase(string $payMethod, array $values = []): object
    {
        return Fixture::purchase($this->_member, $values + ['pay_method' => $payMethod], [[$this->_product, $this->_option, 1, 1000]]);
    }

    /** 결제창에서 돌아온 요청을 처리한다. $memberSrl이 0이면 로그인하지 않은 상태이다. */
    private function _return(object $vars, ?int $memberSrl = null): \BaseObject
    {
        return (new PaymentService())->processPayStatus($vars, Fixture::actAs($memberSrl ?? $this->_member), Fixture::config());
    }

    private function _webhook(string $event, array $vars): \BaseObject
    {
        Fixture::actAs(null);
        return (new PaymentService())->handleWebhook($event, (object)$vars, Fixture::config());
    }

    private function _assertDelivered(object $purchase, string $message): void
    {
        self::assertSame(['DONE', true, 9], [Fixture::status($purchase), Fixture::isInGroup($this->_member, $this->_group), Fixture::stock($this->_option)], $message);
    }

    private function _assertNotDelivered(object $purchase, string $status, int $stock, string $message): void
    {
        self::assertSame([$status, false, $stock], [Fixture::status($purchase), Fixture::isInGroup($this->_member, $this->_group), Fixture::stock($this->_option)], $message);
    }

    // ---- 승인 ----

    public function testTossApproval(): void
    {
        $purchase = $this->_purchase('card');
        MockPgServer::on('POST', Pg::TOSS . 'pay_' . $purchase->purchase_srl, 200, Pg::tossPayment($purchase));
        $events = [];
        Fixture::onTrigger('hotopay.updatePurchaseStatus', 'after', function ($obj) use (&$events) { $events[] = [$obj->pay_status, $obj->pay_pg, $obj->amount]; });

        // 컨트롤러의 액션으로 처리하여 이동할 주소까지 확인한다.
        Fixture::actAs($this->_member);
        Fixture::request((array)Pg::tossVars($purchase), 'GET');
        $controller = \HotopayController::getInstance();
        self::assertSame(null, $controller->procHotopayPayStatus());
        self::assertContains(Pg::orderId($purchase), $controller->getRedirectUrl());

        $this->_assertDelivered($purchase, '토스 결제 완료');
        $row = Fixture::purchaseRow((int)$purchase->purchase_srl);
        self::assertSame(['https://receipt.test/' . $purchase->purchase_srl, 'pay_' . $purchase->purchase_srl], [$row->receipt_url, json_decode($row->pay_data)->paymentKey]);
        self::assertSame([['DONE', 'toss', 1000]], $events);
        self::assertSame('success', $_SESSION['hotopay_' . Pg::orderId($purchase)]->p_status);
        self::assertSame(1, count(Fixture::messagesTo($this->_member)), '구매자에게 알림을 보낸다');

        self::assertError($this->_return(Pg::tossVars($purchase)), '이미 결제가 완료', '새로고침해도 다시 승인하지 않는다');
        self::assertSame(1, count(MockPgServer::requests()));
    }

    public function testTossBillingApproval(): void
    {
        Fixture::update('hotopay_product', 'product_srl', $this->_product, ['is_billing' => 'Y']);
        $purchase = $this->_purchase('card', ['is_billing' => 'Y']);
        $_SESSION['hotopay_billing_key'] = (object)['key_idx' => $keyIdx = Fixture::billingKey($this->_member)];
        Pg::onTossBilling('BILLINGKEY' . $keyIdx, 1000, 'bp1');
        self::assertOk($this->_return(Pg::vars($purchase, 'tossbill')));
        $this->_assertDelivered($purchase, '토스 정기결제 완료');
        self::assertSame(['ACTIVE'], array_column(Fixture::subscriptionsOf($this->_member), 'status'));
    }

    public function testTossBillingFailureAlertsWhenCompensationFails(): void
    {
        $second = Fixture::option($this->_product, ['price' => 2000, 'stock' => 9]);
        $purchase = Fixture::purchase($this->_member, ['is_billing' => 'Y', 'product_purchase_price' => 3000], [[$this->_product, $this->_option, 1, 1000], [$this->_product, $second, 1, 2000]]);
        $_SESSION['hotopay_billing_key'] = (object)['key_idx' => $keyIdx = Fixture::billingKey($this->_member)];
        Pg::onTossBilling('BILLINGKEY' . $keyIdx, 1000, 'bp1');
        MockPgServer::on('POST', Pg::TOSS_BILLING . 'BILLINGKEY' . $keyIdx, 400, ['message' => '한도 초과']);
        MockPgServer::on('POST', Pg::TOSS . 'bp1/cancel', 500);
        self::assertOk($this->_return(Pg::vars($purchase, 'tossbill')), '결제 실패도 결과 화면으로 이동한다');
        $this->_assertNotDelivered($purchase, 'FAILED', 10, '일부 상품의 청구 실패');
        self::assertSame(1, count(Fixture::adminAlerts((int)$purchase->purchase_srl)), '취소하지 못한 결제를 관리자에게 알린다');
    }

    public function testPaypalApproval(): void
    {
        $purchase = $this->_purchase('paypal', ['pay_data' => json_encode(['id' => 'ORDER1'])]);
        Pg::onPaypalToken();
        MockPgServer::on('GET', Pg::PAYPAL . 'ORDER1', 200, Pg::paypalOrder($purchase));
        MockPgServer::on('POST', Pg::PAYPAL . 'ORDER1/capture', 201, Pg::paypalCapture($purchase));
        self::assertOk($this->_return(Pg::vars($purchase, 'paypal', ['token' => 'ORDER1', 'PayerID' => 'P1'])));
        $this->_assertDelivered($purchase, '페이팔 결제 완료');
    }

    public function testKakaoPayApproval(): void
    {
        $purchase = $this->_purchase('kakaopay', ['pay_data' => Pg::kakaoPayData()]);
        MockPgServer::on('POST', Pg::KAKAO . 'approve', 200, Pg::kakaoPayment($purchase));
        self::assertOk($this->_return(Pg::vars($purchase, 'kakaopay', ['pg_token' => 'T'])));
        $this->_assertDelivered($purchase, '카카오페이 결제 완료');
    }

    public function testIamportApproval(): void
    {
        $purchase = $this->_purchase('inic_card');
        Pg::onIamport($purchase);
        self::assertOk($this->_return(Pg::iamportVars($purchase)));
        $this->_assertDelivered($purchase, '이니시스 결제 완료');
        self::assertSame('imp_' . $purchase->purchase_srl, Fixture::purchaseRow((int)$purchase->purchase_srl)->iamport_uid);

        // C2: 결제 한 건으로 두 번째 주문까지 완료할 수 없어야 한다.
        $second = $this->_purchase('inic_card');
        self::assertError($this->_return(Pg::iamportVars($second, ['imp_uid' => 'imp_' . $purchase->purchase_srl])), '1007');
        self::assertSame('PENDING', Fixture::status($second));
    }

    public function testPaypleApproval(): void
    {
        $purchase = $this->_purchase('paypl_card', ['pay_data' => Pg::payplePayData()]);
        MockPgServer::on('POST', Pg::PAYPLE . 'PayCardConfirmAct.php', 200, Pg::payplePayment($purchase));
        self::assertOk($this->_return(Pg::paypleVars($purchase)));
        $this->_assertDelivered($purchase, '페이플 결제 완료');
        self::assertNotContains('PAYERSECRET', Fixture::purchaseRow((int)$purchase->purchase_srl)->pay_data);
        self::assertNotContains('PAYERSECRET', serialize($_SESSION));
    }

    public function testNAccountAndPointApproval(): void
    {
        $purchase = $this->_purchase('n_account', ['pay_data' => '{"depositor_name":"김"}']);
        self::assertOk($this->_return(Pg::vars($purchase, 'n_account')));
        $this->_assertNotDelivered($purchase, 'WAITING_FOR_DEPOSIT', 9, '입금하기 전에는 지급하지 않는다');
        self::assertSame(1, count(Fixture::messagesTo($this->_member)), '계좌 안내');
        self::assertOk((new PurchaseStateService())->activatePurchase((int)$purchase->purchase_srl), '관리자의 입금 확인');
        $this->_assertDelivered($purchase, '무통장 입금 완료');

        $point = $this->_purchase('point', ['product_purchase_price' => 0, 'used_point' => 1000]);
        self::assertOk($this->_return(Pg::vars($point, 'point')));
        self::assertSame(['DONE', 5000], [Fixture::status($point), Fixture::point($this->_member)], '포인트는 주문할 때 이미 차감했다');
    }

    public function testDeclineReturnsStockAndPoint(): void
    {
        $purchase = $this->_purchase('card', ['used_point' => 700]);
        MockPgServer::on('POST', Pg::TOSS . 'pay_' . $purchase->purchase_srl, 403, ['code' => 'REJECT', 'message' => '거절']);
        MockPgServer::on('GET', Pg::TOSS . 'pay_' . $purchase->purchase_srl, 404, ['code' => 'NOT_FOUND']);
        self::assertOk($this->_return(Pg::tossVars($purchase)));
        $this->_assertNotDelivered($purchase, 'FAILED', 10, '거절된 결제');
        self::assertSame(5700, Fixture::point($this->_member));
        self::assertSame(['failed', 'REJECT', '거절'], [$_SESSION['hotopay_' . Pg::orderId($purchase)]->p_status, $_SESSION['hotopay_' . Pg::orderId($purchase)]->code, $_SESSION['hotopay_' . Pg::orderId($purchase)]->message]);
        self::assertSame([], Fixture::adminAlerts((int)$purchase->purchase_srl), '확실히 거절된 결제는 알리지 않는다');
        self::assertError($this->_return(Pg::tossVars($purchase)), '결제를 진행할 수 없는 주문');
    }

    public function testMismatchedPaymentIsFailedAndReported(): void
    {
        $purchase = $this->_purchase('card');
        MockPgServer::on('POST', Pg::TOSS . 'pay_' . $purchase->purchase_srl, 200, Pg::tossPayment($purchase, ['totalAmount' => 1]));
        self::assertOk($this->_return(Pg::tossVars($purchase)));
        $this->_assertNotDelivered($purchase, 'FAILED', 10, '금액이 다른 결제');
        self::assertSame(1, count(Fixture::adminAlerts((int)$purchase->purchase_srl)));
        self::assertContains('pay_' . $purchase->purchase_srl, Fixture::purchaseRow((int)$purchase->purchase_srl)->pay_data, '환불할 수 있도록 PG 응답을 남긴다');
    }

    // ---- 접근 제어 ----

    /** 무통장 입금이나 무료 승인 절차로 다른 PG의 주문을 완료하는 공격 */
    public function testCrossPgAttackIsBlocked(): void
    {
        $codes = ['toss', 'tossbill', 'paypal', 'kakaopay', 'inicis', 'payple', 'n_account', 'point'];
        foreach (['card' => 'toss', 'kakaopay' => 'kakaopay', 'inic_card' => 'inicis', 'paypl_card' => 'payple', 'n_account' => 'n_account'] as $method => $code)
        {
            $purchase = $this->_purchase($method);
            foreach ([...array_diff($codes, [$code]), 'unknown', '', null, [$code]] as $payPg)
            {
                self::assertError($this->_return((object)((array)Pg::paypleVars($purchase, ['pay_pg' => $payPg]) + (array)Pg::tossVars($purchase))), '3002', $method . ' 주문을 ' . json_encode($payPg) . '로 승인');
            }
            self::assertSame('PENDING', Fixture::status($purchase));
        }
        self::assertSame([], MockPgServer::requests());
    }

    public function testSessionBoundDriversRequireOwner(): void
    {
        $stranger = Fixture::member();
        foreach ([['point', 'point', ['product_purchase_price' => 0, 'used_point' => 1000]], ['n_account', 'n_account', []], ['tossbill', 'card', ['is_billing' => 'Y']]] as [$code, $method, $values])
        {
            $purchase = $this->_purchase($method, $values);
            foreach ([$stranger, 0, Fixture::ADMIN_SRL] as $memberSrl)
            {
                self::assertError($this->_return(Pg::vars($purchase, $code), $memberSrl), '주문한 회원으로 로그인', "{$code}, 회원 {$memberSrl}");
            }
            self::assertSame('PENDING', Fixture::status($purchase));
        }
    }

    public function testOnlyOwnerCanCancel(): void
    {
        $stranger = Fixture::member();
        $purchase = $this->_purchase('card', ['used_point' => 100]);
        foreach (['cancel', 'fail', '', 'SUCCESS'] as $status)
        {
            foreach ([$stranger, 0, Fixture::ADMIN_SRL] as $memberSrl)
            {
                self::assertError($this->_return(Pg::vars($purchase, 'toss', ['pay_status' => $status]), $memberSrl), '주문한 회원으로 로그인');
            }
        }
        $this->_assertNotDelivered($purchase, 'PENDING', 9, '다른 회원의 취소 요청');

        self::assertOk($this->_return(Pg::vars($purchase, 'toss', ['pay_status' => 'cancel', 'message' => '<script>alert(1)</script>', 'code' => '"><b>'])));
        $this->_assertNotDelivered($purchase, 'CANCELED', 10, '구매자의 취소');
        self::assertSame(5100, Fixture::point($this->_member));
        self::assertSame('&lt;script&gt;alert(1)&lt;/script&gt;', $_SESSION['hotopay_' . Pg::orderId($purchase)]->message);
        self::assertError($this->_return(Pg::vars($purchase, 'toss', ['pay_status' => 'cancel'])), '잘못된 접근');
        self::assertSame([10, 5100], [Fixture::stock($this->_option), Fixture::point($this->_member)], '취소를 반복해도 한 번만 반환한다');
    }

    public function testAbortStatusMapping(): void
    {
        foreach ([['fail', 'PAY_PROCESS_CANCELED', 'CANCELED'], ['fail', 'PAY_PROCESS_ABORTED', 'FAILED'], ['cancel', '', 'CANCELED'], ['fail', '<b>X</b>', 'FAILED']] as [$status, $code, $expected])
        {
            $purchase = $this->_purchase('card');
            self::assertOk($this->_return(Pg::vars($purchase, 'toss', ['pay_status' => $status, 'code' => $code])));
            self::assertSame($expected, Fixture::status($purchase));
            self::assertNotContains('<', $_SESSION['hotopay_' . Pg::orderId($purchase)]->code);
        }
    }

    public function testInvalidOrderIds(): void
    {
        $purchase = $this->_purchase('card');
        // 번호가 4자리보다 짧으면 0을 하나만 붙인 값이 올바른 주문번호가 되므로, 4자리로 채운 뒤에 붙인다.
        foreach ([null, '', 'HT', 'HT1', (string)$purchase->purchase_srl, 'HT0' . str_pad((string)$purchase->purchase_srl, 4, '0', STR_PAD_LEFT), Pg::orderId($purchase) . "\n", [Pg::orderId($purchase)]] as $orderId)
        {
            self::assertError($this->_return((object)['order_id' => $orderId, 'pay_pg' => 'toss', 'pay_status' => 'cancel']), '잘못된 주문번호', json_encode($orderId));
        }
        self::assertError($this->_return((object)['order_id' => 'HT999999999', 'pay_pg' => 'toss', 'pay_status' => 'cancel']), '결제 데이터가 존재하지 않습니다');
    }

    /** H1: 결제창이 다른 브라우저 세션으로 돌아와도 상품은 주문한 회원에게 지급해야 한다. */
    public function testDeliveryAlwaysGoesToBuyer(): void
    {
        $stranger = Fixture::member();
        foreach ([$stranger, Fixture::ADMIN_SRL, 0] as $memberSrl)
        {
            $purchase = $this->_purchase('card', ['reward_point' => 50]);
            MockPgServer::on('POST', Pg::TOSS . 'pay_' . $purchase->purchase_srl, 200, Pg::tossPayment($purchase));
            $before = Fixture::point($this->_member);
            self::assertOk($this->_return(Pg::tossVars($purchase), $memberSrl));
            self::assertSame(['DONE', $before + 50, true], [Fixture::status($purchase), Fixture::point($this->_member), Fixture::isInGroup($this->_member, $this->_group)], '세션 회원 ' . $memberSrl);
        }
        self::assertSame([0, false, []], [Fixture::point($stranger), Fixture::isInGroup($stranger, $this->_group), Fixture::messagesTo($stranger)]);
        self::assertFalse(Fixture::isInGroup(Fixture::ADMIN_SRL, $this->_group));

        // 하위 호환용 인자로 다른 회원을 넘겨도 마찬가지다.
        $purchase = $this->_purchase('card');
        self::assertOk(\HotopayController::getInstance()->_ActivePurchase($purchase->purchase_srl, $stranger));
        self::assertFalse(Fixture::isInGroup($stranger, $this->_group));
    }

    // ---- 결과를 알 수 없는 결제 ----

    public function testUnknownApprovalIsHeld(): void
    {
        foreach (['kakaopay' => [Pg::kakaoPayData(), Pg::KAKAO . 'approve', 'kakaopay', ['pg_token' => 'T']], 'paypl_card' => [Pg::payplePayData(), Pg::PAYPLE . 'PayCardConfirmAct.php', 'payple', null]] as $method => [$payData, $url, $code, $vars])
        {
            MockPgServer::reset();
            $purchase = $this->_purchase($method, ['pay_data' => $payData, 'used_point' => 100]);
            $vars = $vars ? Pg::vars($purchase, $code, $vars) : Pg::paypleVars($purchase);
            MockPgServer::on('POST', $url, 200, '', ['drop' => true]);
            self::assertError($this->_return($vars), '관리자에게 문의', $method);
            $this->_assertNotDelivered($purchase, 'PENDING', 9, $method . ' 주문을 그대로 유지한다');
            $row = Fixture::purchaseRow((int)$purchase->purchase_srl);
            self::assertTrue(json_decode($row->pay_data)->approval_unknown ?? null);
            self::assertSame(1, count(Fixture::adminAlerts((int)$purchase->purchase_srl)), '관리자(4번 회원)에게 알린다');

            // 이미 결제되었을 수 있으므로 구매자가 다시 승인하거나 취소할 수 없다.
            self::assertError($this->_return($vars), '확인하고 있는 주문', '재시도');
            self::assertError($this->_return(Pg::vars($purchase, $code, ['pay_status' => 'cancel'])), '확인하고 있는 주문', '구매자 취소');
            self::assertSame(1, count(MockPgServer::requests()));

            // 만료 처리에서도 제외한다.
            Fixture::update('hotopay_purchase', 'purchase_srl', $purchase->purchase_srl, ['regdate' => time() - 86400 * 365]);
            \HotopayModel::updateExpiredPurchaseStatus();
            self::assertOk((new PurchaseStateService())->expirePurchase((int)$purchase->purchase_srl, 'PENDING'));
            self::assertSame('PENDING', Fixture::status($purchase));
        }
        self::assertSame(5000, Fixture::point($this->_member));
    }

    public function testRetryableUnknownApprovalCanBeCompleted(): void
    {
        $purchase = $this->_purchase('card');
        $url = Pg::TOSS . 'pay_' . $purchase->purchase_srl;
        MockPgServer::on('POST', $url, 500, [], ['times' => 1]);
        MockPgServer::on('GET', $url, 500, [], ['times' => 1]);
        self::assertError($this->_return(Pg::tossVars($purchase)), '새로고침');
        self::assertSame(['PENDING', 1], [Fixture::status($purchase), count(Fixture::adminAlerts((int)$purchase->purchase_srl))]);

        MockPgServer::on('POST', $url, 400, ['code' => 'ALREADY_PROCESSED_PAYMENT']);
        MockPgServer::on('GET', $url, 200, Pg::tossPayment($purchase));
        self::assertOk($this->_return(Pg::tossVars($purchase)), '토스는 새로고침하면 실제 결제 상태를 조회한다');
        $this->_assertDelivered($purchase, '재시도 후 결제 완료');
    }

    public function testApprovalSurvivesFulfilmentFailure(): void
    {
        $purchase = $this->_purchase('card');
        MockPgServer::on('POST', Pg::TOSS . 'pay_' . $purchase->purchase_srl, 200, Pg::tossPayment($purchase));
        Fixture::onTrigger('hotopay.activePurchase', 'before', function () { return new \BaseObject(-1, '재고 모듈 오류'); });
        self::assertError($this->_return(Pg::tossVars($purchase)), '재고 모듈 오류');
        $this->_assertNotDelivered($purchase, 'PENDING', 9, '지급하지 못한 주문');
        self::assertSame(1, count(Fixture::adminAlerts((int)$purchase->purchase_srl)), '결제되었지만 지급하지 못했음을 알린다');
        self::assertSame('ORDER_UPDATE_FAILED', $_SESSION['hotopay_' . Pg::orderId($purchase)]->code);
        self::assertContains('pay_' . $purchase->purchase_srl, Fixture::purchaseRow((int)$purchase->purchase_srl)->pay_data, 'PG 응답은 남아 있어야 한다');
    }

    // ---- 웹훅 ----

    public function testTossDepositWebhook(): void
    {
        $purchase = $this->_purchase('v_account', ['pay_status' => 'WAITING_FOR_DEPOSIT', 'pay_data' => json_encode(['secret' => 'ps_1', 'paymentKey' => 'pk1'])]);
        $vars = ['orderId' => Pg::orderId($purchase), 'secret' => 'ps_1', 'status' => 'DONE'];
        MockPgServer::on('GET', Pg::TOSS . 'pk1', 200, Pg::tossPayment($purchase));
        self::assertError($this->_webhook('toss_deposit', ['secret' => 'forged'] + $vars), "Key doesn't match");
        $this->_assertNotDelivered($purchase, 'WAITING_FOR_DEPOSIT', 9, '위조한 입금 알림');
        self::assertOk($this->_webhook('toss_deposit', $vars));
        $this->_assertDelivered($purchase, '입금 완료');
        self::assertOk($this->_webhook('toss_deposit', $vars), '중복된 알림에는 성공으로 응답한다');
        self::assertSame(1, count(Fixture::messagesTo($this->_member)));
    }

    /** H2: 만료되어 재고를 돌려준 주문에 뒤늦게 입금된 경우 */
    public function testLateDepositIsRejectedAndReported(): void
    {
        foreach (['EXPIRED', 'CANCELED', 'FAILED'] as $status)
        {
            $purchase = $this->_purchase('v_account', ['pay_status' => $status, 'pay_data' => json_encode(['secret' => 'ps_1', 'paymentKey' => 'pk_' . $status])]);
            MockPgServer::on('GET', Pg::TOSS . 'pk_' . $status, 200, Pg::tossPayment($purchase));
            $output = $this->_webhook('toss_deposit', ['orderId' => Pg::orderId($purchase), 'secret' => 'ps_1', 'status' => 'DONE']);
            self::assertSame([false, 409], [$output->toBool(), $output->getHttpStatusCode()], $status);
            $this->_assertNotDelivered($purchase, $status, 9, '종료된 주문');
            self::assertSame(1, count(Fixture::adminAlerts((int)$purchase->purchase_srl)));
        }
    }

    public function testTossStatusWebhookRefundsOnce(): void
    {
        $purchase = $this->_purchase('card', ['pay_data' => json_encode(['paymentKey' => 'pk1'])]);
        (new PurchaseStateService())->activatePurchase((int)$purchase->purchase_srl);
        $this->_assertDelivered($purchase, '환불 전');
        MockPgServer::on('GET', Pg::TOSS . 'pk1', 200, Pg::tossPayment($purchase, ['status' => 'CANCELED', 'paymentKey' => 'pk1']));
        $vars = ['eventType' => 'PAYMENT_STATUS_CHANGED', 'data' => ['status' => 'CANCELED', 'orderId' => Pg::orderId($purchase), 'totalAmount' => 1000, 'paymentKey' => 'pk1']];
        self::assertOk($this->_webhook('toss_status', $vars));
        $this->_assertNotDelivered($purchase, 'REFUNDED', 10, 'PG 관리자 화면에서 환불');
        self::assertOk($this->_webhook('toss_status', $vars));
        self::assertSame(10, Fixture::stock($this->_option), '중복된 알림으로 재고를 두 번 돌려주지 않는다');
    }

    public function testTossStatusWebhookBeforeCompletion(): void
    {
        foreach (['EXPIRED' => 'EXPIRED', 'CANCELED' => 'CANCELED'] as $pgStatus => $expected)
        {
            $stock = Fixture::stock($this->_option);
            $purchase = $this->_purchase('v_account', ['pay_status' => 'WAITING_FOR_DEPOSIT', 'pay_data' => json_encode(['paymentKey' => 'pk_' . $pgStatus])]);
            MockPgServer::on('GET', Pg::TOSS . 'pk_' . $pgStatus, 200, Pg::tossPayment($purchase, ['status' => $pgStatus]));
            self::assertOk($this->_webhook('toss_status', ['eventType' => 'PAYMENT_STATUS_CHANGED', 'data' => ['status' => $pgStatus, 'orderId' => Pg::orderId($purchase), 'totalAmount' => 1000, 'paymentKey' => 'pk_' . $pgStatus]]));
            $this->_assertNotDelivered($purchase, $expected, $stock + 1, '입금 전 ' . $pgStatus);
        }
    }

    public function testIamportWebhook(): void
    {
        $purchase = $this->_purchase('inic_vbank', ['pay_status' => 'WAITING_FOR_DEPOSIT', 'pay_data' => json_encode(['vbank_name' => '신한', 'vbank_num' => '123', 'vbank_holder' => '홍길동'])]);
        $vars = ['imp_uid' => 'imp_' . $purchase->purchase_srl, 'merchant_uid' => Pg::orderId($purchase), 'status' => 'paid'];
        Pg::onIamport($purchase, ['status' => 'ready']);
        self::assertOk($this->_webhook('iamport', $vars));
        $this->_assertNotDelivered($purchase, 'WAITING_FOR_DEPOSIT', 9, '위조한 결제 완료 알림');

        MockPgServer::reset();
        Pg::onIamport($purchase);
        self::assertOk($this->_webhook('iamport', $vars));
        $this->_assertDelivered($purchase, '가상계좌 입금 완료');
        self::assertSame('imp_' . $purchase->purchase_srl, Fixture::purchaseRow((int)$purchase->purchase_srl)->iamport_uid);

        MockPgServer::reset();
        Pg::onIamport($purchase, ['status' => 'cancelled']);
        self::assertOk($this->_webhook('iamport', $vars));
        $this->_assertNotDelivered($purchase, 'REFUNDED', 10, '아임포트에서 환불');
    }

    public function testPaypleWebhookRefunds(): void
    {
        $purchase = $this->_purchase('paypl_card', ['pay_data' => json_encode(['PCD_PAY_TIME' => '20260102030405'])]);
        (new PurchaseStateService())->activatePurchase((int)$purchase->purchase_srl);
        Pg::onPaypleRefundList([Pg::paypleRefund($purchase)]);
        self::assertOk($this->_webhook('payple', Pg::paypleRefundVars($purchase)));
        $this->_assertNotDelivered($purchase, 'REFUNDED', 10, '페이플에서 환불');
        self::assertNotContains('PAYERSECRET', Fixture::purchaseRow((int)$purchase->purchase_srl)->pay_data);
    }

    /** 다른 모듈이 컨트롤러를 상속하여 페이플 클라이언트를 바꿀 수 있어야 한다. */
    private static function _callPaypleCallback(object $purchase, \Payple $client): \BaseObject
    {
        Fixture::actAs(null);
        Fixture::request(Pg::paypleRefundVars($purchase));
        $controller = new class extends \HotopayController {
            public \Payple $client;
            protected function getPaypleCallbackClient(): \Payple
            {
                return $this->client;
            }
        };
        $controller->client = $client;
        return $controller->procHotopayPaypleCallback();
    }

    public function testPaypleCallbackClientOverride(): void
    {
        $purchase = $this->_purchase('paypl_card', ['pay_status' => 'DONE', 'pay_data' => '{}']);
        $client = new class extends \Payple {
            public array $verified = [];
            public function getVerifiedRefund(object $purchase): object
            {
                $this->verified[] = (int)$purchase->purchase_srl;
                return (object)['PCD_PAY_STATE' => '승인취소완료', 'PCD_PAYER_ID' => 'PAYERSECRET'];
            }
        };
        $output = self::_callPaypleCallback($purchase, $client);
        self::assertOk($output);
        self::assertSame([[(int)$purchase->purchase_srl], 'REFUNDED', 200], [$client->verified, Fixture::status($purchase), http_response_code()]);
        self::assertSame([], MockPgServer::requests(), '지정한 클라이언트만 사용한다');
    }

    /** 페이플에서 환불을 확인하는 동안 주문이 바뀌면, 잠근 뒤 다시 비교하여 처리하지 않아야 한다. */
    public function testPaypleWebhookDetectsMutation(): void
    {
        foreach ([['pay_data', '{"changed":1}'], ['product_purchase_price', 1], ['member_srl', Fixture::member()], ['pay_status', 'CANCELED']] as [$column, $value])
        {
            $purchase = $this->_purchase('paypl_card', ['pay_status' => 'DONE', 'pay_data' => '{}']);
            $client = new class extends \Payple {
                public array $change = [];
                public function getVerifiedRefund(object $purchase): object
                {
                    Fixture::update('hotopay_purchase', 'purchase_srl', (int)$purchase->purchase_srl, $this->change);
                    return (object)['PCD_PAY_STATE' => '승인취소완료'];
                }
            };
            $client->change = [$column => $value];
            $output = self::_callPaypleCallback($purchase, $client);
            self::assertSame([false, 409, 409], [$output->toBool(), $output->getHttpStatusCode(), http_response_code()], $column . ' 변경');
            self::assertSame([$column === 'pay_status' ? 'CANCELED' : 'DONE', 9], [Fixture::status($purchase), Fixture::stock($this->_option)]);
        }
    }

    public function testWebhookErrors(): void
    {
        self::assertSame(400, $this->_webhook('unknown', [])->getHttpStatusCode());
        $client = new class extends \Payple {
            public function getVerifiedRefund(object $purchase): object
            {
                throw new \RuntimeException('SECRET internal error');
            }
        };
        $purchase = $this->_purchase('paypl_card', ['pay_status' => 'DONE', 'pay_data' => '{}']);
        $output = self::_callPaypleCallback($purchase, $client);
        self::assertSame(503, $output->getHttpStatusCode(), 'PG가 다시 보내도록 한다');
        self::assertNotContains('SECRET', $output->getMessage(), '내부 오류를 응답에 노출하지 않는다');
        self::assertSame('DONE', Fixture::status($purchase));
    }

    /** 토스와 아임포트 웹훅은 PG가 요구하는 JSON만 출력하고 끝난다. */
    public function testWebhookActionsRespondWithJson(): void
    {
        $purchase = $this->_purchase('v_account', ['pay_status' => 'WAITING_FOR_DEPOSIT', 'pay_data' => json_encode(['secret' => 'ps_1'])]);
        $vars = ['orderId' => Pg::orderId($purchase), 'secret' => 'ps_1', 'status' => 'DONE'];
        foreach ([
            ['procHotopayTossPaymentsCallback', ['secret' => 'x'] + $vars, 400, 'fail'],
            ['procHotopayTossPaymentsCallback', $vars, 200, 'success'],
            ['procHotopayTossPaymentsCallbackStatusChanged', ['eventType' => 'OTHER'], 200, 'success'],
            ['procHotopayIamportCallback', [], 400, 'fail'],
        ] as [$method, $request, $http, $status])
        {
            $result = Fixture::runWorker(['action' => 'controller', 'method' => $method, 'vars' => $request]);
            self::assertSame(['', $http, $status], [$result->error, $result->http, json_decode($result->output)->status ?? $result->output], $method);
        }
        $this->_assertDelivered($purchase, '웹훅 액션으로 입금 완료');
    }
}
