<?php

namespace Rhymix\Modules\Hotopay\Tests\Cases\Unit;

use Rhymix\Modules\Hotopay\Drivers\PaymentGatewayRegistry;
use Rhymix\Modules\Hotopay\Tests\Lib\Fixture;
use Rhymix\Modules\Hotopay\Tests\Lib\License;
use Rhymix\Modules\Hotopay\Tests\Lib\MockPgServer;
use Rhymix\Modules\Hotopay\Tests\Lib\Pg;
use Rhymix\Modules\Hotopay\Tests\Lib\TestCase;

/**
 * PG 드라이버 8종의 승인, 환불, 웹훅 검증
 *
 * Copyright (c) Waterticket
 *
 * 드라이버만 직접 호출하고 주문 상태가 바뀌지 않는 것까지 확인한다. 상태 변경은 Integration 테스트에서 확인한다.
 */
class PgDriversUnitTest extends TestCase
{
    private static function _approve(string $code, object $purchase, object $vars): \BaseObject
    {
        $output = PaymentGatewayRegistry::getByCode($code)->approvePayment($purchase, $vars, new \stdClass(), Fixture::config());
        self::assertSame($purchase->pay_status, Fixture::status($purchase), '드라이버는 주문 상태를 직접 바꾸지 않는다');
        return $output;
    }

    /** 결제가 승인되지 않았고, 결제되었을 가능성이 없다고 판단했는지 확인한다. */
    private static function _assertDeclined(\BaseObject $output, string $message = ''): void
    {
        self::assertSame(['FAILED', false], [$output->data['outcome'] ?? null, !empty($output->data['needs_review'])], $message . ' 거절');
    }

    /** 승인된 결제가 주문과 달라 실패로 처리하되 관리자 확인을 요청하는지 확인한다. */
    private static function _assertMismatch(\BaseObject $output, string $message = ''): void
    {
        self::assertSame(['FAILED', true, true], [$output->data['outcome'] ?? null, $output->data['needs_review'] ?? null, !empty($output->data['pay_data'])], $message . ' 불일치');
    }

    /** 결제 결과를 알 수 없어 주문을 그대로 두고 관리자 확인을 요청하는지 확인한다. */
    private static function _assertUnknown(\BaseObject $output, bool $canRetry, string $message = ''): void
    {
        self::assertSame([false, true, $canRetry, false], [$output->toBool(), $output->data['needs_review'] ?? null, $output->data['can_retry'] ?? null, isset($output->data['outcome'])], $message . ' 결과를 알 수 없음');
    }

    private static function _webhook(string $code, string $event, array $vars): \BaseObject
    {
        return PaymentGatewayRegistry::getByCode($code)->handleWebhook($event, (object)$vars, Fixture::config());
    }

    // ---- 공통 ----

    public function testEveryDriverRejectsUnapprovablePurchase(): void
    {
        $member = Fixture::member();
        foreach (['toss' => 'card', 'tossbill' => 'card', 'paypal' => 'paypal', 'kakaopay' => 'kakaopay', 'inicis' => 'inic_card', 'payple' => 'paypl_card', 'n_account' => 'n_account', 'point' => 'point'] as $code => $method)
        {
            $purchase = Fixture::purchase($member, ['pay_method' => $method, 'is_billing' => $code === 'tossbill' ? 'Y' : 'N']);
            foreach (['HT9999', 'HT' . $purchase->purchase_srl . ' ', null, ['HT' . $purchase->purchase_srl], (int)$purchase->purchase_srl] as $orderId)
            {
                self::assertError(self::_approve($code, $purchase, (object)['order_id' => $orderId]), '잘못된 주문번호', $code . '의 주문번호 확인');
            }
            foreach (['DONE', 'WAITING_FOR_DEPOSIT', 'FAILED', 'CANCELED', 'EXPIRED', 'REFUNDING', 'REFUNDED'] as $status)
            {
                Fixture::update('hotopay_purchase', 'purchase_srl', $purchase->purchase_srl, ['pay_status' => $status]);
                $purchase->pay_status = $status;
                self::assertError(self::_approve($code, $purchase, Pg::vars($purchase, $code)), '', "{$code}는 {$status} 주문을 승인하지 않는다");
            }
        }
        self::assertSame([], MockPgServer::requests(), 'PG에 요청하기 전에 거부해야 한다');
    }

    // ---- 토스페이먼츠 일반결제 ----

    public function testTossApproval(): void
    {
        $purchase = Fixture::purchase(Fixture::member(), ['product_purchase_price' => 15000]);
        MockPgServer::on('POST', Pg::TOSS . 'pay_' . $purchase->purchase_srl, 200, Pg::tossPayment($purchase));
        $output = self::_approve('toss', $purchase, Pg::tossVars($purchase));
        self::assertOk($output);
        self::assertSame(['DONE', 'toss', 'https://receipt.test/' . $purchase->purchase_srl], [$output->data['outcome'], $output->data['trigger_pay_pg'], $output->data['receipt_url']]);
        self::assertTrue(!isset($output->data['session_payload']->secret), '세션과 화면에 웹훅 비밀 값을 넘기지 않는다');
        self::assertSame('ps_' . $purchase->purchase_srl, json_decode($output->data['pay_data'])->secret, '입금 웹훅을 검증하기 위해 DB에는 저장한다');

        $request = MockPgServer::requests()[0];
        self::assertSame([Pg::orderId($purchase), 15000], [$request->json->orderId, (int)$request->json->amount], '금액은 요청이 아닌 주문에서 가져온다');
    }

    public function testTossVirtualAccountWaitsForDeposit(): void
    {
        $purchase = Fixture::purchase(Fixture::member(), ['pay_method' => 'v_account']);
        MockPgServer::on('POST', Pg::TOSS . 'pay_' . $purchase->purchase_srl, 200, Pg::tossPayment($purchase, ['status' => 'WAITING_FOR_DEPOSIT']));
        $output = self::_approve('toss', $purchase, Pg::tossVars($purchase));
        self::assertSame(['WAITING_FOR_DEPOSIT', null], [$output->data['outcome'], $output->data['receipt_url']]);
    }

    public function testTossRejectsTamperedRequest(): void
    {
        $purchase = Fixture::purchase(Fixture::member(), ['product_purchase_price' => 15000]);
        foreach ([['orderId' => 'HT9999'], ['amount' => '100'], ['amount' => null], ['amount' => ['15000']], ['paymentKey' => null], ['paymentKey' => ['a']]] as $vars)
        {
            self::assertError(self::_approve('toss', $purchase, Pg::tossVars($purchase, $vars)), '결제 실패', json_encode($vars));
        }
        $purchase->is_billing = 'Y';
        self::assertError(self::_approve('toss', $purchase, Pg::tossVars($purchase)), '1003', '정기결제 주문은 일반결제로 승인하지 않는다');
        self::assertSame([], MockPgServer::requests());
    }

    public function testTossMismatchNeedsReview(): void
    {
        $member = Fixture::member();
        foreach ([['orderId' => 'HT9999'], ['totalAmount' => 1], ['currency' => 'USD'], ['status' => 'PARTIAL_CANCELED']] as $overrides)
        {
            $purchase = Fixture::purchase($member);
            MockPgServer::on('POST', Pg::TOSS . 'pay_' . $purchase->purchase_srl, 200, Pg::tossPayment($purchase, $overrides));
            self::_assertMismatch(self::_approve('toss', $purchase, Pg::tossVars($purchase)), json_encode($overrides));
        }
        $purchase = Fixture::purchase($member);
        MockPgServer::on('POST', Pg::TOSS . 'pay_' . $purchase->purchase_srl, 200, Pg::tossPayment($purchase, ['status' => 'ABORTED']));
        self::_assertDeclined(self::_approve('toss', $purchase, Pg::tossVars($purchase)), '승인되지 않은 결제');
    }

    public function testTossDecline(): void
    {
        $purchase = Fixture::purchase(Fixture::member());
        $decline = ['code' => 'REJECT_CARD_COMPANY', 'message' => '한도 초과'];
        MockPgServer::on('POST', Pg::TOSS . 'pay_' . $purchase->purchase_srl, 403, $decline);
        MockPgServer::on('GET', Pg::TOSS . 'pay_' . $purchase->purchase_srl, 200, Pg::tossPayment($purchase, ['status' => 'ABORTED']));
        $output = self::_approve('toss', $purchase, Pg::tossVars($purchase));
        self::_assertDeclined($output);
        self::assertSame(['REJECT_CARD_COMPANY', '한도 초과'], [$output->data['session_payload']['code'], $output->data['session_payload']['message']]);
    }

    public function testTossFallsBackToLookup(): void
    {
        $member = Fixture::member();
        // 승인 응답을 받지 못했거나 이미 승인된 결제이면 실제 상태를 조회하여 판단한다. [승인 응답, 옵션, 조회 응답 코드, 조회한 상태, 기대]
        foreach ([
            '500 후 승인 확인' => [500, [], 200, 'DONE', 'DONE'],
            '연결 끊김 후 승인 확인' => [200, ['drop' => true], 200, 'DONE', 'DONE'],
            '깨진 응답 후 승인 확인' => [200, ['truncate' => true], 200, 'DONE', 'DONE'],
            '중복 승인 후 승인 확인' => [400, ['code' => 'ALREADY_PROCESSED_PAYMENT'], 200, 'DONE', 'DONE'],
            '500 후 가상계좌 확인' => [500, [], 200, 'WAITING_FOR_DEPOSIT', 'WAITING_FOR_DEPOSIT'],
            '500 후 처리 중' => [500, [], 200, 'IN_PROGRESS', null],
            '500 후 조회 실패' => [500, [], 500, '', null],
            '연결 끊김 후 조회 실패' => [200, ['drop' => true], 500, '', null],
            '중복 승인 후 조회 실패' => [400, ['code' => 'ALREADY_PROCESSED_PAYMENT'], 500, '', null],
        ] as $name => [$status, $options, $lookupStatus, $lookupResult, $expected])
        {
            $purchase = Fixture::purchase($member);
            $url = Pg::TOSS . 'pay_' . $purchase->purchase_srl;
            MockPgServer::on('POST', $url, $status, isset($options['code']) ? $options : ['message' => 'error'], $options);
            MockPgServer::on('GET', $url, $lookupStatus, Pg::tossPayment($purchase, ['status' => $lookupResult]));
            $output = self::_approve('toss', $purchase, Pg::tossVars($purchase));
            $expected === null ? self::_assertUnknown($output, true, $name) : self::assertSame($expected, $output->data['outcome'] ?? null, $name);
        }

        $purchase = Fixture::purchase($member);
        MockPgServer::on('POST', Pg::TOSS . 'pay_' . $purchase->purchase_srl, 500);
        MockPgServer::on('GET', Pg::TOSS . 'pay_' . $purchase->purchase_srl, 200, Pg::tossPayment($purchase, ['totalAmount' => 1]));
        self::_assertMismatch(self::_approve('toss', $purchase, Pg::tossVars($purchase)), '조회한 결제도 금액을 확인한다');
    }

    public function testTossDepositWebhook(): void
    {
        $member = Fixture::member();
        $purchase = Fixture::purchase($member, ['pay_method' => 'v_account', 'pay_status' => 'WAITING_FOR_DEPOSIT', 'pay_data' => json_encode(['secret' => 'ps_1', 'paymentKey' => 'pk1'])]);
        $vars = ['orderId' => Pg::orderId($purchase), 'secret' => 'ps_1', 'status' => 'DONE'];
        MockPgServer::on('GET', Pg::TOSS . 'pk1', 200, Pg::tossPayment($purchase), ['times' => 1]);
        $output = self::_webhook('toss', 'toss_deposit', $vars);
        self::assertSame(['DONE', (int)$purchase->purchase_srl], [$output->data['action'], $output->data['purchase_srl']]);

        // 웹훅은 DONE이라고 주장하지만 PG에서는 아직 입금되지 않았다.
        MockPgServer::on('GET', Pg::TOSS . 'pk1', 200, Pg::tossPayment($purchase, ['status' => 'WAITING_FOR_DEPOSIT']), ['times' => 1]);
        self::assertSame('NONE', self::_webhook('toss', 'toss_deposit', $vars)->data['action'], '웹훅의 status를 믿지 않는다');
        MockPgServer::on('GET', Pg::TOSS . 'pk1', 200, Pg::tossPayment($purchase, ['totalAmount' => 1]), ['times' => 1]);
        self::assertError(self::_webhook('toss', 'toss_deposit', $vars), "payment doesn't match");
        MockPgServer::on('GET', Pg::TOSS . 'pk1', 500);
        self::assertSame(503, self::_webhook('toss', 'toss_deposit', $vars)->getHttpStatusCode(), 'PG가 다시 보내도록 503으로 응답한다');
    }

    public function testTossDepositWebhookRejectsForgedSecret(): void
    {
        $member = Fixture::member();
        $purchase = Fixture::purchase($member, ['pay_method' => 'v_account', 'pay_status' => 'WAITING_FOR_DEPOSIT', 'pay_data' => json_encode(['secret' => 'ps_1', 'paymentKey' => 'pk1'])]);
        $orderId = Pg::orderId($purchase);
        foreach (['wrong', '', 'ps_1 ', 'PS_1'] as $secret)
        {
            self::assertError(self::_webhook('toss', 'toss_deposit', ['orderId' => $orderId, 'secret' => $secret, 'status' => 'DONE']), "Key doesn't match", 'secret ' . json_encode($secret));
        }
        foreach ([null, true, 0, ['ps_1']] as $secret)
        {
            self::assertError(self::_webhook('toss', 'toss_deposit', ['orderId' => $orderId, 'secret' => $secret, 'status' => 'DONE']), 'parameter empty', 'secret ' . json_encode($secret));
        }
        self::assertError(self::_webhook('toss', 'toss_deposit', ['orderId' => 'HT99999999', 'secret' => 'ps_1', 'status' => 'DONE']), 'unable to find');

        // 비밀 값이 저장되지 않은 주문은 빈 값으로도 통과할 수 없어야 한다.
        foreach (['', '{}', '{"secret":""}', '{"secret":null}', '[]', 'broken'] as $payData)
        {
            $purchase = Fixture::purchase($member, ['pay_method' => 'v_account', 'pay_status' => 'WAITING_FOR_DEPOSIT', 'pay_data' => $payData]);
            self::assertError(self::_webhook('toss', 'toss_deposit', ['orderId' => Pg::orderId($purchase), 'secret' => '', 'status' => 'DONE']), "Key doesn't match", 'pay_data ' . $payData);
        }
        self::assertSame([], MockPgServer::requests());
    }

    public function testTossStatusWebhook(): void
    {
        $purchase = Fixture::purchase(Fixture::member(), ['pay_status' => 'DONE', 'pay_data' => json_encode(['paymentKey' => 'pk1'])]);
        $data = ['status' => 'CANCELED', 'orderId' => Pg::orderId($purchase), 'totalAmount' => 1000, 'paymentKey' => 'pk1'];
        $send = fn($data) => self::_webhook('toss', 'toss_status', ['eventType' => 'PAYMENT_STATUS_CHANGED', 'data' => $data]);

        MockPgServer::on('GET', Pg::TOSS . 'pk1', 200, Pg::tossPayment($purchase, ['status' => 'CANCELED']), ['times' => 2]);
        self::assertSame('REFUND', $send((object)$data)->data['action'], '객체로 전달된 본문');
        self::assertSame('REFUND', $send($data)->data['action'], '배열로 전달된 본문');

        MockPgServer::on('GET', Pg::TOSS . 'pk1', 200, Pg::tossPayment($purchase), ['times' => 1]);
        self::assertSame('NONE', $send($data)->data['action'], '웹훅이 취소라고 주장해도 PG에서 결제 완료 상태이면 환불하지 않는다');
        MockPgServer::on('GET', Pg::TOSS . 'pk1', 500, [], ['times' => 1]);
        self::assertSame(503, $send($data)->getHttpStatusCode());
        MockPgServer::on('GET', Pg::TOSS . 'pk1', 200, Pg::tossPayment($purchase, ['status' => 'CANCELED', 'orderId' => 'HT9999']), ['times' => 1]);
        self::assertError($send($data), "payment doesn't match");
        $count = count(MockPgServer::requests());

        foreach (['', 'pk2', null, true, 0, ['pk1'], 'pk1 '] as $key)
        {
            self::assertError($send(['paymentKey' => $key] + $data), "payment key doesn't match", 'paymentKey ' . json_encode($key));
        }
        self::assertError($send(['totalAmount' => 999] + $data), "price doesn't match");
        self::assertError($send(['orderId' => 'HT99999999'] + $data), 'unable to find');
        self::assertError($send('string'), 'parameter empty');
        self::assertSame('NONE', $send(['status' => 'DONE'] + $data)->data['action']);
        self::assertSame('NONE', self::_webhook('toss', 'toss_status', ['eventType' => 'OTHER', 'data' => $data])->data['action']);
        self::assertSame($count, count(MockPgServer::requests()), '검증에 실패한 웹훅은 PG에 요청하지 않는다');
    }

    public function testTossUnsupportedRefundMethods(): void
    {
        foreach (['ts_account', 'toss_paypal'] as $method)
        {
            $purchase = Fixture::purchase(Fixture::member(), ['pay_method' => $method, 'pay_status' => 'DONE']);
            self::assertError(PaymentGatewayRegistry::getByCode('toss')->cancelPayment($purchase, '사유', -1, [], Fixture::config()), '환불할 수 없는 결제수단');
        }
    }

    // ---- 토스페이먼츠 정기결제 ----

    /** @return array [주문, 상품 번호, 옵션 번호 목록] 금액이 1000, 2000, ...인 옵션을 하나씩 주문한다. */
    private static function _billingPurchase(int $memberSrl, int $count = 2, int $period = 30): array
    {
        $product = Fixture::product(['is_billing' => 'Y']);
        $options = array_map(fn($i) => Fixture::option($product, ['title' => '옵션' . $i, 'price' => $i * 1000, 'billing_period_date' => $period + $i - 1]), range(1, $count));
        $purchase = Fixture::purchase($memberSrl, ['is_billing' => 'Y', 'product_purchase_price' => $count * ($count + 1) * 500],
            array_map(fn($option, $i) => [$product, $option, 1, $i * 1000], $options, range(1, $count)));
        return [$purchase, $product, $options];
    }

    public function testTossBillingChargesEveryItem(): void
    {
        $member = Fixture::member();
        [$purchase, , $options] = self::_billingPurchase($member);
        Fixture::purchaseExtraInfo((int)$purchase->purchase_srl, 'address', '서울');
        $_SESSION['hotopay_billing_key'] = (object)['key_idx' => $keyIdx = Fixture::billingKey($member)];
        Pg::onTossBilling('BILLINGKEY' . $keyIdx, 1000, 'bp1');
        Pg::onTossBilling('BILLINGKEY' . $keyIdx, 2000, 'bp2');

        $output = self::_approve('tossbill', $purchase, Pg::vars($purchase, 'tossbill'));
        self::assertSame(['DONE', $keyIdx], [$output->data['outcome'] ?? $output->getMessage(), $output->data['billing_key_idx'] ?? null]);
        self::assertSame(['bp1', 'bp2'], array_column(json_decode($output->data['pay_data']), 'paymentKey'));
        self::assertTrue(!isset($_SESSION['hotopay_billing_key']), '사용한 빌링키는 세션에서 지운다');

        // 같은 상품의 다른 옵션도 옵션마다 자기 금액과 주기로 구독한다.
        $subscriptions = Fixture::subscriptionsOf($member);
        self::assertSame($options, array_map('intval', array_column($subscriptions, 'option_srl')));
        self::assertSame([1000, 2000], array_map('intval', array_column($subscriptions, 'price')));
        self::assertSame([30, 31], array_map('intval', array_column($subscriptions, 'period')));
        self::assertSame(['ACTIVE', 'ACTIVE'], array_column($subscriptions, 'status'));
        self::assertSame(array_column($subscriptions, 'subscription_srl'), array_column(Fixture::items((int)$purchase->purchase_srl), 'subscription_srl'), '환불할 때 해지할 수 있도록 구독과 연결한다');
        self::assertSame(['서울'], array_column(\HotopayModel::getPurchaseExtraInfo((int)$subscriptions[0]->subscription_srl), 'value'));

        $requests = MockPgServer::requests(Pg::TOSS_BILLING . 'BILLINGKEY' . $keyIdx);
        self::assertSame(['HTMEMBER' . $member, 'HTMEMBER' . $member], array_map(fn($request) => $request->json->customerKey, $requests));
        self::assertSame('Basic ' . base64_encode('test_sk_BILLINGSECRET:'), $requests[0]->headers['authorization'], '정기결제용 키를 사용한다');
        self::assertSame([36, 36, 2], [...array_map(fn($request) => strlen($request->json->orderId), $requests), count(array_unique(array_map(fn($request) => $request->json->orderId, $requests)))], '상품마다 다른 UUID로 결제한다');
    }

    public function testTossBillingIssuesKeyForOwner(): void
    {
        $member = Fixture::member();
        [$purchase] = self::_billingPurchase($member, 1);
        $vars = Pg::vars($purchase, 'tossbill', ['customerKey' => 'HTMEMBER' . $member, 'authKey' => 'AUTHKEY']);
        MockPgServer::on('POST', Pg::TOSS_BILLING . 'authorizations/issue', 200, ['billingKey' => 'ISSUED', 'card' => ['number' => '4330****1234', 'ownerType' => '개인', 'cardType' => '신용']]);
        Pg::onTossBilling('ISSUED', 1000, 'bp1');
        self::assertOk(self::_approve('tossbill', $purchase, $vars));
        $keys = Fixture::billingKeysOf($member);
        self::assertSame([1, 'toss', '4330****1234', '개인신용'], [count($keys), $keys[0]->pg, $keys[0]->number, $keys[0]->alias]);
        self::assertSame('ISSUED', \HotopayModel::getInstance()->decryptKey($keys[0]->key));
        self::assertTrue(strpos($keys[0]->key, 'sodium:') === 0);

        // 같은 카드로 다시 결제하면 키를 추가하지 않고 갱신한다.
        [$purchase] = self::_billingPurchase($member, 1);
        Pg::onTossBilling('ISSUED', 1000, 'bp2');
        self::assertOk(self::_approve('tossbill', $purchase, Pg::vars($purchase, 'tossbill', ['customerKey' => 'HTMEMBER' . $member, 'authKey' => 'AUTHKEY'])));
        self::assertSame(1, count(Fixture::billingKeysOf($member)));
    }

    public function testTossBillingRejectsBeforeCharging(): void
    {
        $member = Fixture::member();
        $stranger = Fixture::member();
        [$purchase] = self::_billingPurchase($member, 1);
        $approve = fn(array $vars = []) => self::_approve('tossbill', $purchase, Pg::vars($purchase, 'tossbill', $vars));
        self::assertError($approve(), '1013', '빌링키와 인증 정보가 모두 없는 경우');
        self::assertError($approve(['customerKey' => 'HTMEMBER' . $stranger, 'authKey' => 'A']), '1013', '다른 회원의 customerKey');
        self::assertError($approve(['customerKey' => 'HTMEMBER' . $member, 'authKey' => ['A']]), '1013');

        $_SESSION['hotopay_billing_key'] = (object)['key_idx' => Fixture::billingKey($stranger)];
        self::assertError($approve(), '1018', '다른 회원의 빌링키');
        $_SESSION['hotopay_billing_key'] = (object)['key_idx' => Fixture::billingKey($member, ['pg' => 'payple'])];
        self::assertError($approve(), '1017', '다른 PG의 빌링키');
        $_SESSION['hotopay_billing_key'] = (object)['key_idx' => 999999999];
        self::assertError($approve(), '1017', '없는 빌링키');

        Fixture::setConfig(['hotopay_license_key' => License::issue(null, '-1 day')]);
        self::assertError($approve(), '관리자에게 문의', '만료된 라이선스');
        Fixture::setConfig();

        [$zeroPeriod] = self::_billingPurchase($member, 2, 0);
        $_SESSION['hotopay_billing_key'] = (object)['key_idx' => Fixture::billingKey($member)];
        self::assertError(self::_approve('tossbill', $zeroPeriod, Pg::vars($zeroPeriod, 'tossbill')), 'INVALID_PERIOD', '주기가 0일이면 크론이 실행될 때마다 결제된다');
        Fixture::update('hotopay_purchase', 'purchase_srl', $purchase->purchase_srl, ['product_purchase_price' => 1]);
        self::assertError(self::_approve('tossbill', Fixture::purchaseRow((int)$purchase->purchase_srl), Pg::vars($purchase, 'tossbill')), 'INVALID_PERIOD', '상품 금액의 합이 주문 금액과 다른 경우');
        $oneTime = Fixture::purchase($member);
        self::assertError(self::_approve('tossbill', $oneTime, Pg::vars($oneTime, 'tossbill')), '1012', '일반결제 주문');
        self::assertSame([[], []], [MockPgServer::requests(), Fixture::subscriptionsOf($member)], '한 건도 청구하지 않는다');
    }

    public function testTossBillingCompensatesPartialFailure(): void
    {
        $member = Fixture::member();
        [$purchase] = self::_billingPurchase($member, 3);
        $_SESSION['hotopay_billing_key'] = (object)['key_idx' => $keyIdx = Fixture::billingKey($member)];
        Pg::onTossBilling('BILLINGKEY' . $keyIdx, 1000, 'bp1');
        Pg::onTossBilling('BILLINGKEY' . $keyIdx, 2000, 'bp2');
        MockPgServer::on('POST', Pg::TOSS_BILLING . 'BILLINGKEY' . $keyIdx, 400, ['code' => 'REJECT', 'message' => '한도 초과']);
        MockPgServer::on('POST', Pg::TOSS . 'bp1/cancel', 200, ['status' => 'CANCELED']);
        MockPgServer::on('POST', Pg::TOSS . 'bp2/cancel', 200, ['status' => 'CANCELED']);

        $output = self::_approve('tossbill', $purchase, Pg::vars($purchase, 'tossbill'));
        self::assertSame(['FAILED', false], [$output->data['outcome'] ?? null, $output->data['compensation_failed'] ?? null]);
        self::assertSame([1, 1], [count(MockPgServer::requests(Pg::TOSS . 'bp1/cancel')), count(MockPgServer::requests(Pg::TOSS . 'bp2/cancel'))], '이미 결제한 상품을 모두 취소한다');
        self::assertSame(['CANCELED_REFUND', 'CANCELED_REFUND', 'FAILED_INITIAL'], array_column(Fixture::subscriptionsOf($member), 'status'));
    }

    public function testTossBillingReportsFailedCompensation(): void
    {
        foreach (['취소 거절' => [400, 400, []], '응답 없는 청구' => [200, 200, ['drop' => true]], '청구 서버 오류' => [200, 500, []]] as $name => [$cancelStatus, $chargeStatus, $options])
        {
            MockPgServer::reset();
            $member = Fixture::member();
            [$purchase] = self::_billingPurchase($member);
            $_SESSION['hotopay_billing_key'] = (object)['key_idx' => $keyIdx = Fixture::billingKey($member)];
            Pg::onTossBilling('BILLINGKEY' . $keyIdx, 1000, 'bp1');
            MockPgServer::on('POST', Pg::TOSS_BILLING . 'BILLINGKEY' . $keyIdx, $chargeStatus, ['message' => '오류'], $options);
            MockPgServer::on('POST', Pg::TOSS . 'bp1/cancel', $cancelStatus, ['status' => 'CANCELED']);
            // 응답을 받지 못하면 주문번호로 조회하며, 조회도 실패한 경우이다.
            MockPgServer::on('GET', '#^' . preg_quote(Pg::TOSS) . 'orders/[0-9a-f-]{36}$#', 500);
            $output = self::_approve('tossbill', $purchase, Pg::vars($purchase, 'tossbill'));
            self::assertSame(['FAILED', true], [$output->data['outcome'] ?? null, $output->data['compensation_failed'] ?? null], $name);
            self::assertTrue(json_decode($output->data['pay_data'])->compensation_failed, '관리자가 확인할 수 있도록 저장한다');
            self::assertFalse(in_array('ACTIVE', array_column(Fixture::subscriptionsOf($member), 'status'), true), '다음 달에 청구될 구독이 남으면 안 된다');
        }
    }

    // ---- PayPal ----

    public function testPaypalPrepareRejectsInvalidRate(): void
    {
        $purchase = Fixture::purchase(Fixture::member(), ['pay_method' => 'paypal']);
        $prepare = fn(object $purchase) => PaymentGatewayRegistry::getByCode('paypal')->prepareOrder($purchase, new \stdClass(), new \stdClass(), Fixture::config());
        foreach ([[0, 1], [-1, 1], [1, 0]] as [$target, $base])
        {
            Fixture::currency('KRW', 'USD', $target, $base);
            self::assertError($prepare($purchase), '환율', "환율 {$base}:{$target}");
        }
        Fixture::currency('KRW', 'USD', 0.001);
        $purchase->product_purchase_price = 1;
        self::assertError($prepare($purchase), '환율', '환산하면 0달러가 되는 금액');
        self::assertSame([], MockPgServer::requests());

        $purchase->product_purchase_price = 10000;
        Pg::onPaypalToken();
        MockPgServer::on('POST', 'api-m.paypal.com/v2/checkout/orders', 201, ['id' => 'ORDER1', 'status' => 'CREATED', 'links' => [['rel' => 'approve', 'href' => 'https://paypal.test/approve']]], ['times' => 1]);
        $output = $prepare($purchase);
        self::assertOk($output);
        self::assertSame('ORDER1', json_decode($output->data['pay_data'])->id);
        MockPgServer::on('POST', 'api-m.paypal.com/v2/checkout/orders', 422, ['name' => 'UNPROCESSABLE_ENTITY']);
        self::assertError($prepare($purchase), 'PayPal 주문을 생성하지 못했습니다');
    }

    private static function _paypalPurchase(int $memberSrl): object
    {
        return Fixture::purchase($memberSrl, ['pay_method' => 'paypal', 'pay_data' => json_encode(['id' => 'ORDER1'])]);
    }

    public function testPaypalApproval(): void
    {
        $purchase = self::_paypalPurchase(Fixture::member());
        $vars = Pg::vars($purchase, 'paypal', ['token' => 'ORDER1', 'PayerID' => 'P1']);
        foreach ([200, 201] as $status)
        {
            MockPgServer::reset();
            (new \Paypal())->clearAccessToken();
            Pg::onPaypalToken();
            MockPgServer::on('GET', Pg::PAYPAL . 'ORDER1', 200, Pg::paypalOrder($purchase));
            MockPgServer::on('POST', Pg::PAYPAL . 'ORDER1/capture', $status, Pg::paypalCapture($purchase));
            $output = self::_approve('paypal', $purchase, $vars);
            self::assertSame('DONE', $output->data['outcome'] ?? $output->getMessage(), 'HTTP ' . $status);
            self::assertNotContains('_http_code', $output->data['pay_data']);
        }
        self::assertError(self::_approve('paypal', $purchase, Pg::vars($purchase, 'paypal')), '1004', '페이팔에서 승인하지 않고 돌아온 경우');
    }

    public function testPaypalRejectsInvalidCapture(): void
    {
        $purchase = self::_paypalPurchase(Fixture::member());
        $vars = Pg::vars($purchase, 'paypal', ['token' => 'ORDER1', 'PayerID' => 'P1']);
        // [매입 응답 코드, 매입 내역, 주문 상태, 관리자 확인 필요 여부]
        foreach ([
            '금액 불일치' => [201, ['amount' => ['currency_code' => 'USD', 'value' => '0.01']], 'COMPLETED', true],
            '통화 불일치' => [201, ['amount' => ['currency_code' => 'KRW', 'value' => '10.00']], 'COMPLETED', true],
            '다른 주문의 custom_id' => [201, ['custom_id' => 'HT9999'], 'COMPLETED', true],
            '매입 보류' => [201, ['status' => 'PENDING'], 'COMPLETED', true],
            '매입 거절' => [201, ['status' => 'DECLINED'], 'COMPLETED', false],
            'HTTP 202' => [202, [], 'COMPLETED', true],
            'HTTP 422' => [422, ['status' => 'DECLINED'], 'DECLINED', false],
        ] as $name => [$status, $payment, $orderStatus, $needsReview])
        {
            MockPgServer::reset();
            (new \Paypal())->clearAccessToken();
            Pg::onPaypalToken();
            MockPgServer::on('GET', Pg::PAYPAL . 'ORDER1', 200, Pg::paypalOrder($purchase));
            MockPgServer::on('POST', Pg::PAYPAL . 'ORDER1/capture', $status, Pg::paypalCapture($purchase, $payment, $orderStatus));
            $output = self::_approve('paypal', $purchase, $vars);
            self::assertSame(['FAILED', $needsReview], [$output->data['outcome'] ?? null, $output->data['needs_review'] ?? null], $name);
        }
    }

    public function testPaypalOrderDetailIsVerifiedBeforeCapture(): void
    {
        $purchase = self::_paypalPurchase(Fixture::member());
        $vars = Pg::vars($purchase, 'paypal', ['token' => 'ORDER1', 'PayerID' => 'P1']);
        Pg::onPaypalToken();
        foreach ([
            '승인 전 주문' => ['status' => 'CREATED'],
            '다른 주문' => ['purchase_units' => [['custom_id' => 'HT9999', 'amount' => ['currency_code' => 'USD', 'value' => '10.00']]]],
            '다른 통화' => ['purchase_units' => [['amount' => ['currency_code' => 'JPY', 'value' => '10']]]],
        ] as $name => $overrides)
        {
            MockPgServer::on('GET', Pg::PAYPAL . 'ORDER1', 200, Pg::paypalOrder($purchase, $overrides), ['times' => 1]);
            self::_assertDeclined(self::_approve('paypal', $purchase, $vars), $name);
        }
        self::assertSame([], MockPgServer::requests(Pg::PAYPAL . 'ORDER1/capture'), '검증에 실패한 주문은 매입하지 않는다');
        MockPgServer::on('GET', Pg::PAYPAL . 'ORDER1', 500, 'error');
        self::assertError(self::_approve('paypal', $purchase, $vars), '확인할 수 없습니다', '매입 전 조회 실패는 다시 시도할 수 있다');
    }

    public function testPaypalLostCaptureResponse(): void
    {
        $purchase = self::_paypalPurchase(Fixture::member());
        $vars = Pg::vars($purchase, 'paypal', ['token' => 'ORDER1', 'PayerID' => 'P1']);
        Pg::onPaypalToken();
        MockPgServer::on('GET', Pg::PAYPAL . 'ORDER1', 200, Pg::paypalOrder($purchase), ['times' => 2]);
        MockPgServer::on('POST', Pg::PAYPAL . 'ORDER1/capture', 200, [], ['drop' => true]);
        self::_assertUnknown(self::_approve('paypal', $purchase, $vars), true, '매입 응답 유실');

        // 다시 시도했을 때 이미 매입된 주문이면 매입하지 않고 완료한다.
        $captured = Pg::paypalOrder($purchase, ['status' => 'COMPLETED']);
        $captured['purchase_units'][0] += Pg::paypalCapture($purchase)['purchase_units'][0];
        MockPgServer::on('GET', Pg::PAYPAL . 'ORDER1', 200, $captured);
        self::assertSame('DONE', self::_approve('paypal', $purchase, $vars)->data['outcome'] ?? null);
        self::assertSame(1, count(MockPgServer::requests(Pg::PAYPAL . 'ORDER1/capture')));
    }

    // ---- 카카오페이 ----

    public function testKakaoPay(): void
    {
        $member = Fixture::member();
        $purchase = Fixture::purchase($member, ['pay_method' => 'kakaopay', 'pay_data' => Pg::kakaoPayData()]);
        $vars = Pg::vars($purchase, 'kakaopay', ['pg_token' => 'TOKEN']);
        $approve = function (int $status, $body, array $options = []) use ($purchase, $vars) {
            MockPgServer::reset();
            MockPgServer::on('POST', Pg::KAKAO . 'approve', $status, $body, $options);
            return self::_approve('kakaopay', $purchase, $vars);
        };

        self::assertSame('DONE', $approve(200, Pg::kakaoPayment($purchase))->data['outcome'] ?? null);
        $form = MockPgServer::requests()[0]->form;
        self::assertSame(['T123', Pg::orderId($purchase), 'hptest_' . $member, 'TOKEN', 1000], [$form['tid'], $form['partner_order_id'], $form['partner_user_id'], $form['pg_token'], (int)$form['total_amount']]);

        self::_assertMismatch($approve(200, Pg::kakaoPayment($purchase, ['partner_order_id' => 'HT9999'])), '주문번호');
        self::_assertMismatch($approve(200, Pg::kakaoPayment($purchase, ['amount' => ['total' => 1]])), '금액');
        self::_assertMismatch($approve(200, Pg::kakaoPayment($purchase, ['tid' => 'T999'])), '거래번호');
        self::_assertDeclined($approve(400, ['code' => -702, 'msg' => '이미 승인된 결제']), '4xx 응답');

        self::_assertUnknown($approve(500, ['msg' => 'error']), false, '5xx');
        self::_assertUnknown($approve(200, '', ['drop' => true]), false, '연결 끊김');
        self::_assertUnknown($approve(200, '<html>'), false, 'JSON이 아닌 응답');
        self::_assertUnknown($approve(200, ['tid' => 'T123']), false, '승인 시각이 없는 응답');

        MockPgServer::reset();
        foreach ([[], ['pg_token' => ''], ['pg_token' => ['TOKEN']]] as $invalid)
        {
            self::assertError(self::_approve('kakaopay', $purchase, Pg::vars($purchase, 'kakaopay', $invalid)), '1005');
        }
        self::assertSame([], MockPgServer::requests());
    }

    // ---- 아임포트 ----

    private static function _iamport(object $purchase, array $payment = [], array $vars = [], int $status = 200): \BaseObject
    {
        MockPgServer::reset();
        (new \Iamport())->clearAccessToken();
        Pg::onIamport($purchase, $payment, $status);
        return self::_approve('inicis', $purchase, Pg::iamportVars($purchase, $vars));
    }

    public function testIamportApproval(): void
    {
        $member = Fixture::member();
        $purchase = Fixture::purchase($member, ['pay_method' => 'inic_card']);
        $output = self::_iamport($purchase);
        self::assertSame(['DONE', 'imp_' . $purchase->purchase_srl, 'https://receipt.test/iamport'], [$output->data['outcome'] ?? null, $output->data['iamport_uid'], $output->data['receipt_url']]);
        $vbank = Fixture::purchase($member, ['pay_method' => 'inic_vbank']);
        self::assertSame('WAITING_FOR_DEPOSIT', self::_iamport($vbank, ['status' => 'ready'])->data['outcome'] ?? null);
        self::_assertDeclined(self::_iamport($purchase, ['status' => 'ready']), '가상계좌가 아닌 ready');
        self::_assertDeclined(self::_iamport($purchase, ['status' => 'failed']), 'failed');
        self::assertSame('CANCELED', self::_iamport($purchase, ['status' => 'cancelled'])->data['outcome'] ?? null);
        self::assertError(self::_iamport($purchase, [], [], 404), '확인할 수 없습니다');
    }

    /** C2: 다른 결제의 imp_uid로 주문을 완료할 수 없어야 한다. */
    public function testIamportRejectsForeignPayment(): void
    {
        $member = Fixture::member();
        $purchase = Fixture::purchase($member, ['pay_method' => 'inic_card', 'product_purchase_price' => 50000]);
        self::assertError(self::_iamport($purchase, [], ['merchant_uid' => 'HT9999']), '1006');
        foreach ([null, '', ['imp_1']] as $impUid)
        {
            self::assertError(self::_iamport($purchase, [], ['imp_uid' => $impUid]), '1007', 'imp_uid ' . json_encode($impUid));
        }
        self::_assertUnknown(self::_iamport($purchase, ['merchant_uid' => 'HT9999']), true, '다른 주문의 결제');
        self::_assertUnknown(self::_iamport($purchase, ['merchant_uid' => null]), true, '주문번호가 없는 결제');
        self::_assertUnknown(self::_iamport($purchase, ['imp_uid' => 'imp_other']), true, 'imp_uid 불일치');
        self::_assertUnknown(self::_iamport($purchase, ['currency' => 'USD']), true, '통화 불일치');
        self::assertFalse(!empty(self::_iamport($purchase, ['merchant_uid' => 'HT9999', 'status' => 'failed'])->data['needs_review']), '결제되지 않은 건은 확인할 필요가 없다');
        self::_assertMismatch(self::_iamport($purchase, ['amount' => 100]), '금액');

        Fixture::purchase($member, ['pay_method' => 'inic_card', 'pay_status' => 'DONE', 'iamport_uid' => 'imp_' . $purchase->purchase_srl]);
        self::assertError(self::_iamport($purchase), '1007', '다른 주문에 이미 사용된 imp_uid');
        self::assertSame([], MockPgServer::requests());
    }

    /** L1: 웹훅의 status는 누구나 위조할 수 있다. */
    public function testIamportWebhookTrustsOnlyServer(): void
    {
        $member = Fixture::member();
        $send = function (object $purchase, array $payment, array $vars = [], int $status = 200) {
            MockPgServer::reset();
            (new \Iamport())->clearAccessToken();
            Pg::onIamport($purchase, $payment, $status);
            return self::_webhook('inicis', 'iamport', $vars + ['imp_uid' => 'imp_' . $purchase->purchase_srl, 'merchant_uid' => Pg::orderId($purchase), 'status' => 'paid']);
        };

        $purchase = Fixture::purchase($member, ['pay_method' => 'inic_vbank', 'pay_status' => 'WAITING_FOR_DEPOSIT']);
        self::assertSame('NONE', $send($purchase, ['status' => 'ready'])->data['action'], '위조한 status=paid');
        self::assertSame('DONE', $send($purchase, ['status' => 'paid'], ['status' => 'failed'])->data['action']);
        self::assertSame('FAILED', $send($purchase, ['status' => 'failed'])->data['action']);
        self::assertSame('REFUND', $send($purchase, ['status' => 'cancelled'])->data['action']);
        self::assertError($send($purchase, ['amount' => 1]), "payment doesn't match");
        self::assertError($send($purchase, ['merchant_uid' => 'HT9999']), "payment doesn't match");
        self::assertSame(503, $send($purchase, [], [], 500)->getHttpStatusCode());
        self::assertError($send($purchase, [], ['imp_uid' => '']), 'parameter empty');
        self::assertError($send($purchase, [], ['merchant_uid' => 'HT99999999']), 'unable to find');
        self::assertError($send(Fixture::purchase($member), []), 'unable to find', '토스 주문은 아임포트 웹훅으로 처리하지 않는다');

        // 같은 주문을 다른 imp_uid로 다시 결제했다면 이전 시도의 결과를 무시한다.
        $retried = Fixture::purchase($member, ['pay_method' => 'inic_card', 'pay_status' => 'DONE', 'iamport_uid' => 'imp_second']);
        self::assertSame('NONE', $send($retried, ['status' => 'cancelled'])->data['action']);
        self::assertSame('NONE', $send($retried, ['status' => 'failed'])->data['action']);
    }

    public function testIamportRefundIsUnsupported(): void
    {
        $purchase = Fixture::purchase(Fixture::member(), ['pay_method' => 'inic_card', 'pay_status' => 'DONE']);
        self::assertError(PaymentGatewayRegistry::getByCode('inicis')->cancelPayment($purchase, '', -1, [], Fixture::config()), '환불할 수 없는 결제수단');
    }

    // ---- 페이플 ----

    /** @param mixed $body */
    private static function _payple(object $purchase, int $status, $body, array $options = [], array $vars = []): \BaseObject
    {
        MockPgServer::reset();
        MockPgServer::on('POST', Pg::PAYPLE . ($purchase->pay_method === 'paypl_transfer' ? 'PayConfirmAct.php' : 'PayCardConfirmAct.php'), $status, $body, $options);
        return self::_approve('payple', $purchase, Pg::paypleVars($purchase, $vars));
    }

    public function testPaypleApprovalMasksSecrets(): void
    {
        foreach (['paypl_card', 'paypl_transfer'] as $method)
        {
            $purchase = Fixture::purchase(Fixture::member(), ['pay_method' => $method, 'pay_data' => Pg::payplePayData()]);
            $output = self::_payple($purchase, 200, Pg::payplePayment($purchase, ['PCD_AUTH_KEY' => 'AUTH1', 'PCD_PAY_REQKEY' => 'REQKEYSECRET']));
            self::assertSame(['DONE', null], [$output->data['outcome'] ?? $output->getMessage(), $output->data['billing_key_idx'] ?? null], $method);
            foreach ([$output->data['pay_data'], json_encode($output->data['session_payload']), json_encode($output->data['trigger_pay_data'])] as $exposed)
            {
                self::assertContains('*** secret ***', $exposed);
                self::assertNotContains('PAYERSECRET', $exposed, '빌링키를 저장하거나 노출하면 안 된다');
                self::assertNotContains('REQKEYSECRET', $exposed);
                self::assertNotContains('AUTH1', $exposed);
            }
            self::assertSame([], Fixture::billingKeysOf((int)$purchase->member_srl), '일반결제는 결제수단을 저장하지 않는다');
        }
    }

    public function testPaypleDeclineAndUnknown(): void
    {
        $purchase = Fixture::purchase(Fixture::member(), ['pay_method' => 'paypl_card', 'pay_data' => Pg::payplePayData()]);
        self::_assertDeclined(self::_payple($purchase, 200, ['PCD_PAY_RST' => 'error', 'PCD_PAY_CODE' => 'E1', 'PCD_PAY_MSG' => '한도 초과']), '거절');
        self::_assertDeclined(self::_payple($purchase, 400, ['PCD_PAY_RST' => 'error']), 'HTTP 400');
        self::_assertDeclined(self::_payple($purchase, 200, [], [], ['PCD_PAY_RST' => 'close', 'PCD_PAY_CODE' => 'E2', 'PCD_PAYER_ID' => 'PAYERSECRET']), '사용자가 닫은 결제창');
        self::_assertUnknown(self::_payple($purchase, 200, '', ['drop' => true]), false, '연결 끊김');
        self::_assertUnknown(self::_payple($purchase, 502, 'Bad Gateway'), false, '5xx');
        self::_assertUnknown(self::_payple($purchase, 200, '<html>'), false, 'JSON이 아닌 응답');

        foreach ([['PCD_PAY_OID' => 'HT9999'], ['PCD_PAYER_NO' => '1'], ['PCD_PAY_TYPE' => 'transfer'], ['PCD_PAYER_ID' => 'OTHER'], ['PCD_PAY_TOTAL' => '1']] as $overrides)
        {
            $output = self::_payple($purchase, 200, Pg::payplePayment($purchase, $overrides));
            self::_assertMismatch($output, json_encode($overrides));
            self::assertNotContains('PAYERSECRET', $output->data['pay_data']);
        }
    }

    public function testPaypleRejectsForgedCallback(): void
    {
        $purchase = Fixture::purchase(Fixture::member(), ['pay_method' => 'paypl_card', 'pay_data' => Pg::payplePayData()]);
        self::assertError(self::_payple($purchase, 200, [], [], ['PCD_PAY_OID' => 'HT9999']), '1010');
        foreach ([['PCD_AUTH_KEY' => 'FORGED'], ['PCD_AUTH_KEY' => ['AUTH1']], ['PCD_AUTH_KEY' => ''], ['PCD_PAY_REQKEY' => ''], ['PCD_PAY_TOTAL' => '1'], ['PCD_PAYER_ID' => ['A']]] as $vars)
        {
            self::_assertDeclined(self::_payple($purchase, 200, Pg::payplePayment($purchase), [], $vars), json_encode($vars));
            self::assertSame([], MockPgServer::requests(), '승인을 요청하기 전에 거부한다');
        }
    }

    public function testPaypleBillingKeyReuse(): void
    {
        $member = Fixture::member();
        $product = Fixture::product(['is_billing' => 'Y']);
        $option = Fixture::option($product);
        $order = fn() => Fixture::purchase($member, ['pay_method' => 'paypl_card', 'is_billing' => 'Y', 'pay_data' => Pg::payplePayData()], [[$product, $option, 1, 1000]]);

        $purchase = $order();
        $output = self::_payple($purchase, 200, Pg::payplePayment($purchase));
        self::assertSame('DONE', $output->data['outcome'] ?? $output->getMessage());
        $keys = Fixture::billingKeysOf($member);
        self::assertSame([1, 'payple', 'billing', (int)$keys[0]->key_idx], [count($keys), $keys[0]->pg, $keys[0]->type, $output->data['billing_key_idx']]);
        self::assertSame('PAYERSECRET', \HotopayModel::getInstance()->decryptKey($keys[0]->key));
        $subscription = Fixture::subscriptionsOf($member)[0];
        self::assertSame(['ACTIVE', $keys[0]->key_idx], [$subscription->status, $subscription->billing_key_idx]);
        self::assertSame($subscription->subscription_srl, Fixture::items((int)$purchase->purchase_srl)[0]->subscription_srl);

        // 같은 결제수단이면 저장된 키를 다시 사용한다.
        $purchase = $order();
        self::assertSame((int)$keys[0]->key_idx, self::_payple($purchase, 200, Pg::payplePayment($purchase))->data['billing_key_idx'] ?? null);
        self::assertSame(1, count(Fixture::billingKeysOf($member)));

        // 세션에 다른 회원의 키가 들어 있어도 그 키를 덮어쓰지 않는다.
        $stranger = Fixture::member();
        $_SESSION['hotopay_billing_key'] = (object)['key_idx' => $strangerKey = Fixture::billingKey($stranger, ['pg' => 'payple'])];
        $purchase = $order();
        self::assertOk(self::_payple($purchase, 200, Pg::payplePayment($purchase, ['PCD_PAYER_ID' => 'NEWPAYER']), [], ['PCD_PAYER_ID' => 'NEWPAYER']));
        self::assertSame('BILLINGKEY' . $strangerKey, \HotopayModel::getInstance()->decryptKey(Fixture::billingKeysOf($stranger)[0]->key));
        self::assertSame(2, count(Fixture::billingKeysOf($member)));
    }

    public function testPaypleRefundWebhook(): void
    {
        $member = Fixture::member();
        $purchase = Fixture::purchase($member, ['pay_method' => 'paypl_card', 'pay_status' => 'DONE', 'pay_data' => json_encode(['PCD_PAY_TIME' => '20260102030405'])]);
        // pay_pg를 저장하기 전에 만들어진 주문도 처리할 수 있어야 한다.
        Fixture::update('hotopay_purchase', 'purchase_srl', $purchase->purchase_srl, ['pay_pg' => '']);
        $send = fn(array $vars = []) => self::_webhook('payple', 'payple', Pg::paypleRefundVars($purchase, $vars));

        Pg::onPaypleRefundList([Pg::paypleRefund($purchase, ['PCD_PAY_OID' => 'HT9999']), Pg::paypleRefund($purchase)]);
        $output = $send();
        self::assertSame(['REFUND', '승인취소완료'], [$output->data['action'] ?? $output->getMessage(), $output->data['pay_data']->PCD_PAY_STATE ?? null]);
        self::assertNotContains('PAYERSECRET', json_encode($output->data['pay_data']));
        $count = count(MockPgServer::requests());

        foreach ([['PCD_PAY_OID' => 'HT99999999'], ['PCD_PAY_OID' => 'x'], ['PCD_PAY_OID' => ['a']], ['PCD_REFUND_TOTAL' => '1'], ['PCD_PAY_RST' => 'error'], ['PCD_PAY_CODE' => '0000']] as $vars)
        {
            self::assertError($send($vars), 'msg_invalid_request', json_encode($vars));
        }
        self::assertSame('NONE', self::_webhook('payple', 'payple', ['PCD_PAY_OID' => Pg::orderId($purchase), 'PCD_PAY_RST' => 'success'])->data['action'], '웹훅으로 결제를 승인하지 않는다');
        $toss = Fixture::purchase($member, ['pay_status' => 'DONE']);
        self::assertError(self::_webhook('payple', 'payple', Pg::paypleRefundVars($toss)), 'msg_invalid_request', '다른 PG의 주문');
        foreach (['REFUNDED' => 200, 'PENDING' => 409, 'CANCELED' => 409] as $status => $httpStatus)
        {
            Fixture::update('hotopay_purchase', 'purchase_srl', $purchase->purchase_srl, ['pay_status' => $status]);
            self::assertSame($httpStatus, $send()->getHttpStatusCode(), $status . ' 주문');
        }
        self::assertSame($count, count(MockPgServer::requests()));
    }

    public function testPaypleRefundWebhookRequiresVerifiedFullRefund(): void
    {
        $purchase = Fixture::purchase(Fixture::member(), ['pay_method' => 'paypl_card', 'pay_status' => 'DONE', 'pay_data' => json_encode(['PCD_PAY_TIME' => '20260102030405'])]);
        foreach ([
            '환불되지 않은 결제' => [Pg::paypleRefund($purchase, ['PCD_PAY_STATE' => '승인완료', 'PCD_PAY_TOTAL' => '1000'])],
            '일부만 환불' => [Pg::paypleRefund($purchase, ['PCD_PAY_TOTAL' => '500'])],
            '다른 회원' => [Pg::paypleRefund($purchase, ['PCD_PAYER_NO' => '1'])],
            '다른 가맹점' => [Pg::paypleRefund($purchase, ['PCD_CST_ID' => 'other'])],
            '다른 금액' => [Pg::paypleRefund($purchase, ['PCD_PAY_AMOUNT' => '1'])],
            '다른 결제수단' => [Pg::paypleRefund($purchase, ['PCD_PAY_TYPE' => 'transfer'])],
            '내역 없음' => [],
        ] as $name => $payments)
        {
            MockPgServer::reset();
            Pg::onPaypleRefundList($payments);
            self::assertSame(503, self::_webhook('payple', 'payple', Pg::paypleRefundVars($purchase))->getHttpStatusCode(), $name);
        }
    }

    // ---- 무통장 입금 ----

    public function testNAccount(): void
    {
        $driver = PaymentGatewayRegistry::getByCode('n_account');
        $prepare = fn($name) => json_decode($driver->prepareOrder(new \stdClass(), (object)['depositor_name' => $name], (object)['user_name' => '홍길동전우치입니다'], Fixture::config())->data['pay_data'])->depositor_name;
        self::assertSame('김철수', $prepare('  김철수 '));
        self::assertSame('scriptalert(1)/script', $prepare('<script>alert(1)</script>'), '태그 구분자를 제거한다');
        self::assertSame('ab', $prepare("a\r\n\0\u{202E}b"), '제어 문자와 방향 전환 문자를 제거한다');
        self::assertSame(30, mb_strlen($prepare(str_repeat('가', 100))));
        foreach (['', '   ', null, ['a'], 123, "\xff\xfe", '<>'] as $name)
        {
            self::assertSame('홍길동전우치', $prepare($name), '회원 이름을 사용한다: ' . json_encode($name, JSON_PARTIAL_OUTPUT_ON_ERROR));
        }

        $purchase = Fixture::purchase(Fixture::member(), ['pay_method' => 'n_account', 'pay_data' => '{"depositor_name":"김철수"}']);
        $output = self::_approve('n_account', $purchase, Pg::vars($purchase, 'n_account'));
        self::assertSame(['WAITING_FOR_DEPOSIT', '김철수'], [$output->data['outcome'], $output->data['session_payload']->depositor_name]);
        self::assertOk($driver->cancelPayment($purchase, '', -1, [], Fixture::config()), '환불 이체는 관리자가 직접 한다');
    }

    // ---- 포인트 ----

    public function testPointPurchaseIsRevalidated(): void
    {
        $member = Fixture::member(5000);
        $product = Fixture::product();
        $option = Fixture::option($product);
        $approve = function (array $values, array $items) use ($member) {
            $purchase = Fixture::purchase($member, $values + ['pay_method' => 'point', 'product_purchase_price' => 0, 'used_point' => 3000], $items);
            return self::_approve('point', $purchase, Pg::vars($purchase, 'point'));
        };
        self::assertSame('DONE', $approve([], [[$product, $option, 1, 1000], [$product, $option, 2, 2000]])->data['outcome'] ?? null);
        self::assertSame('DONE', $approve(['used_point' => 0], [[$product, $option, 1, 0]])->data['outcome'] ?? null, '무료 상품');
        foreach ([
            '결제 금액이 0원이 아님' => [['product_purchase_price' => 1000], [[$product, $option, 1, 3000]]],
            '사용한 포인트보다 비싼 상품' => [[], [[$product, $option, 1, 9000]]],
            '수량 0' => [[], [[$product, $option, 0, 3000]]],
            '음수 수량으로 합계 맞추기' => [[], [[$product, $option, 1, 9000], [$product, $option, -1, -6000]]],
            '음수 포인트' => [['used_point' => -1000], [[$product, $option, 1, -1000]]],
            '다른 결제수단의 주문' => [['pay_method' => 'card'], [[$product, $option, 1, 3000]]],
        ] as $name => [$values, $items])
        {
            self::assertError($approve($values, $items), '포인트 결제 정보가 올바르지 않습니다', $name);
        }

        $purchase = Fixture::purchase($member, ['pay_method' => 'point', 'product_purchase_price' => 0, 'used_point' => 3000, 'pay_status' => 'DONE']);
        foreach ([-1, 0] as $amount)
        {
            self::assertOk(PaymentGatewayRegistry::getByCode('point')->cancelPayment($purchase, '', $amount, [], Fixture::config()));
        }
        self::assertSame(5000, Fixture::point($member), '드라이버가 포인트를 직접 지급하면 환불 처리와 중복된다');
        self::assertError(PaymentGatewayRegistry::getByCode('point')->prepareOrder((object)['product_purchase_price' => 100], new \stdClass(), new \stdClass(), Fixture::config()), '올바르지 않습니다');
    }

    public function testProcessMetadata(): void
    {
        // 결제창 스킨은 pay_pg로 사용할 PG를 정한다.
        foreach ([['toss', 'card', '카드', 'toss'], ['toss', 'v_account', '가상계좌', 'toss'], ['tossbill', 'card', '카드', 'toss'], ['tossbill', 'toss', '토스결제', 'toss'], ['paypal', 'paypal', 'PayPal', 'paypal'],
            ['kakaopay', 'kakaopay', '카카오페이', 'kakaopay'], ['inicis', 'inic_card', '이니시스', 'inicis'], ['payple', 'paypl_card', '페이플', 'payple'], ['n_account', 'n_account', '무통장 입금', 'n_account'], ['point', 'point', '포인트 결제', 'point']] as [$code, $method, $name, $pg])
        {
            self::assertSame(['pay_method_korean' => $name, 'pay_pg' => $pg], PaymentGatewayRegistry::getByCode($code)->getProcessMetadata((object)['pay_method' => $method]), $code);
        }
    }
}
