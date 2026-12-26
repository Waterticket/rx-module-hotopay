<?php

namespace Rhymix\Modules\Hotopay\Tests\Cases\Integration;

use Rhymix\Modules\Hotopay\Services\OrderService;
use Rhymix\Modules\Hotopay\Services\PaymentService;
use Rhymix\Modules\Hotopay\Services\PurchaseStateService;
use Rhymix\Modules\Hotopay\Tests\Lib\Fixture;
use Rhymix\Modules\Hotopay\Tests\Lib\MockPgServer;
use Rhymix\Modules\Hotopay\Tests\Lib\Pg;
use Rhymix\Modules\Hotopay\Tests\Lib\TestCase;

/**
 * PG 주문번호(UUID)와 이전 주문(HT)의 호환성
 *
 * Copyright (c) Waterticket
 */
class PgOrderIdTest extends TestCase
{
    private const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D';

    private int $_member;

    public function setUp(): void
    {
        parent::setUp();
        $this->_member = Fixture::member();
    }

    /** 주문서에서 새로 만든 주문 */
    private function _newOrder(string $payMethod): object
    {
        $product = Fixture::product();
        self::assertOk((new OrderService())->createOrder((object)['pay_method' => $payMethod, 'purchase_info' => [['product_srl' => $product, 'option_srl' => Fixture::option($product), 'quantity' => 1]]],
            Fixture::actAs($this->_member), Fixture::config()));
        $purchases = Fixture::purchasesOf($this->_member);
        return array_column($purchases, null, 'purchase_srl')[max(array_column($purchases, 'purchase_srl'))];
    }

    /** UUID를 도입하기 전에 만든 주문 */
    private function _oldOrder(string $payMethod, array $values = []): object
    {
        return Fixture::purchase($this->_member, $values + ['pay_method' => $payMethod, 'extra_vars' => serialize((object)['use_point' => 0])]);
    }

    private static function _displayId(object $purchase): string
    {
        return PurchaseStateService::formatOrderId((int)$purchase->purchase_srl);
    }

    private function _return(object $vars): \BaseObject
    {
        return (new PaymentService())->processPayStatus($vars, Fixture::actAs($this->_member), Fixture::config());
    }

    public function testNewOrderHasUuid(): void
    {
        $first = $this->_newOrder('card');
        $second = $this->_newOrder('card');
        foreach ([$first, $second] as $purchase)
        {
            self::assertSame(1, preg_match(self::UUID, $purchase->pg_order_id));
            self::assertSame([$purchase->pg_order_id, 0], [PurchaseStateService::getPgOrderId($purchase), unserialize($purchase->extra_vars)->use_point]);
            self::assertSame([(int)$purchase->purchase_srl, (int)$purchase->purchase_srl], [PurchaseStateService::findPurchaseSrl($purchase->pg_order_id), PurchaseStateService::findPurchaseSrl(self::_displayId($purchase))]);
        }
        self::assertTrue($first->pg_order_id !== $second->pg_order_id);
        $old = $this->_oldOrder('card');
        self::assertSame([null, self::_displayId($old)], [$old->pg_order_id, PurchaseStateService::getPgOrderId($old)]);
    }

    /** 결제하고, 결과 화면에는 HT 번호를 표시하고, 관리자가 환불하는 전체 과정 */
    public function testTossPaymentAndRefund(): void
    {
        foreach (['이전 주문' => $this->_oldOrder('card'), '새 주문' => $this->_newOrder('card')] as $name => $purchase)
        {
            MockPgServer::reset();
            $orderId = $name === '새 주문' ? $purchase->pg_order_id : self::_displayId($purchase);
            $payment = Pg::tossPayment($purchase, ['orderId' => $orderId]);
            MockPgServer::on('POST', Pg::TOSS . $payment['paymentKey'], 200, $payment);
            $output = $this->_return(Pg::tossVars($purchase, ['orderId' => $orderId, 'order_id' => $orderId]));
            self::assertOk($output, $name);
            self::assertSame([$orderId, 'DONE', $orderId], [$output->get('order_id'), Fixture::status($purchase), MockPgServer::requests(Pg::TOSS . $payment['paymentKey'])[0]->json->orderId], $name);
            self::assertSame([self::_displayId($purchase), 'success'], [$_SESSION['hotopay_' . $orderId]->orderId, $_SESSION['hotopay_' . $orderId]->p_status], $name . '의 결과 화면');
            self::assertSame($orderId, json_decode(Fixture::purchaseRow((int)$purchase->purchase_srl)->pay_data)->orderId, 'PG 응답은 그대로 저장한다');

            MockPgServer::on('POST', Pg::TOSS . $payment['paymentKey'] . '/cancel', 200, ['status' => 'CANCELED'] + $payment);
            self::assertOk((new PurchaseStateService())->cancelPurchase((int)$purchase->purchase_srl, '환불'), $name);
            self::assertSame('REFUNDED', Fixture::status($purchase), $name);
        }
    }

    /** 페이플은 주문번호로 환불하므로 결제할 때 보낸 번호를 그대로 보내야 한다. */
    public function testPaypleRefund(): void
    {
        Pg::onPaypleAuth();
        MockPgServer::on('POST', Pg::PAYPLE . 'PayAct.php', 200, ['PCD_PAY_RST' => 'success', 'PCD_PAY_CODE' => 'PAYC0000', 'PCD_PAY_MSG' => '환불']);
        $new = $this->_newOrder('paypl_card');
        Fixture::update('hotopay_purchase', 'purchase_srl', (int)$new->purchase_srl, ['pay_status' => 'DONE']);
        $old = $this->_oldOrder('paypl_card', ['pay_status' => 'DONE']);
        $renewal = Fixture::purchase($this->_member, ['pay_method' => 'paypl_card', 'is_billing' => 'Y', 'pay_status' => 'DONE', 'extra_vars' => serialize((object)['pg_order_id' => 'HTR9D20260101'])]);
        foreach ([[$old, self::_displayId($old)], [$renewal, 'HTR9D20260101'], [$new, $new->pg_order_id]] as [$purchase, $orderId])
        {
            self::assertOk((new PurchaseStateService())->cancelPurchase((int)$purchase->purchase_srl, '환불'), $orderId);
            $requests = MockPgServer::requests(Pg::PAYPLE . 'PayAct.php');
            self::assertSame([$orderId, 'REFUNDED'], [end($requests)->json->PCD_PAY_OID, Fixture::status($purchase)]);
        }
    }

    /** 주문 목록에서는 새 주문도 HT 번호로 취소한다. */
    public function testMemberCancelsByDisplayId(): void
    {
        foreach ([$this->_oldOrder('n_account'), $this->_newOrder('n_account')] as $purchase)
        {
            $vars = (object)['order_id' => self::_displayId($purchase), 'pay_pg' => 'pg', 'pay_status' => 'fail', 'code' => 'PAY_PROCESS_CANCELED'];
            self::assertError((new PaymentService())->processPayStatus($vars, Fixture::actAs(Fixture::member()), Fixture::config()), '주문한 회원으로 로그인');
            self::assertSame('PENDING', Fixture::status($purchase), '다른 회원은 취소할 수 없다');
            self::assertOk($this->_return($vars));
            self::assertSame('CANCELED', Fixture::status($purchase));
        }
    }

    public function testDisplayIdCannotApproveNewOrder(): void
    {
        $purchase = $this->_newOrder('card');
        $displayId = self::_displayId($purchase);
        self::assertError($this->_return(Pg::tossVars($purchase, ['order_id' => $displayId, 'orderId' => $displayId])), '잘못된 주문번호');
        self::assertSame(['PENDING', []], [Fixture::status($purchase), MockPgServer::requests()]);
    }

    /** 배포하기 전에 발급한 가상계좌에 입금해도 주문을 완료해야 한다. */
    public function testDepositWebhook(): void
    {
        foreach ([$this->_oldOrder('v_account'), $this->_newOrder('v_account')] as $purchase)
        {
            Fixture::update('hotopay_purchase', 'purchase_srl', (int)$purchase->purchase_srl, ['pay_status' => 'WAITING_FOR_DEPOSIT', 'pay_data' => json_encode(['secret' => 'S1'])]);
            $webhook = fn(string $orderId) => (new PaymentService())->handleWebhook('toss_deposit', (object)['orderId' => $orderId, 'secret' => 'S1', 'status' => 'DONE'], Fixture::config());
            if ($purchase->pg_order_id)
            {
                self::assertError($webhook(self::_displayId($purchase)), 'unable to find purchase data', 'PG에 보낸 적 없는 번호');
            }
            self::assertError($webhook('11111111-2222-4333-8444-555555555555'), 'unable to find purchase data');
            self::assertSame('WAITING_FOR_DEPOSIT', Fixture::status($purchase));
            self::assertOk($webhook(PurchaseStateService::getPgOrderId($purchase)));
            self::assertSame('DONE', Fixture::status($purchase));
        }
    }

    /** 두 스킨의 결제창이 PG에 같은 주문번호를 보내는지 확인한다. */
    public function testPayProcessSkins(): void
    {
        foreach (glob(dirname(__DIR__, 3) . '/skins/*/pay_process.html') as $file)
        {
            foreach (['card', 'inic_card', 'paypl_card', 'n_account'] as $method)
            {
                foreach ([$this->_oldOrder($method, ['pay_data' => Pg::payplePayData()]), Fixture::purchase($this->_member, ['pay_method' => $method, 'pay_data' => Pg::payplePayData(),
                    'pg_order_id' => $uuid = \Rhymix\Framework\Security::getRandomUUID(), 'extra_vars' => serialize((object)['pg_order_id' => $uuid])])] as $purchase)
                {
                    Fixture::actAs($this->_member);
                    Fixture::request(['order_id' => (int)$purchase->purchase_srl], 'GET');
                    $controller = \HotopayController::getInstance();
                    self::assertOk($controller->procHotopayPayProcess() ?? new \BaseObject());
                    $html = (new \Rhymix\Framework\Template(dirname($file) . '/', 'pay_process'))->compile();
                    self::assertContains(PurchaseStateService::getPgOrderId($purchase), $html, $file . ' ' . $method);
                    if ($purchase->pg_order_id)
                    {
                        self::assertNotContains(self::_displayId($purchase), $html, $file . ' ' . $method);
                    }
                }
            }
        }
    }
}
