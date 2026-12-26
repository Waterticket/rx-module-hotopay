<?php

namespace Rhymix\Modules\Hotopay\Tests\Cases\Integration;

use Rhymix\Modules\Hotopay\Services\OrderService;
use Rhymix\Modules\Hotopay\Services\PurchaseStateService;
use Rhymix\Modules\Hotopay\Tests\Lib\Fixture;
use Rhymix\Modules\Hotopay\Tests\Lib\License;
use Rhymix\Modules\Hotopay\Tests\Lib\MockPgServer;
use Rhymix\Modules\Hotopay\Tests\Lib\Pg;
use Rhymix\Modules\Hotopay\Tests\Lib\TestCase;

/**
 * 주문 생성: 금액 계산, 재고와 포인트 차감, 결제수단 확인
 *
 * Copyright (c) Waterticket
 */
class OrderFlowTest extends TestCase
{
    private int $_member;
    private int $_product;
    private int $_option;

    public function setUp(): void
    {
        parent::setUp();
        $this->_member = Fixture::member(5000);
        $this->_product = Fixture::product();
        $this->_option = Fixture::option($this->_product, ['price' => 1000, 'stock' => 10]);
    }

    private function _order(array $items, array $vars = [], ?int $memberSrl = null): \BaseObject
    {
        return (new OrderService())->createOrder((object)($vars + ['pay_method' => 'n_account', 'purchase_info' => $items]), Fixture::actAs($memberSrl ?? $this->_member), Fixture::config());
    }

    /** @param mixed ...$quantity */
    private function _item(...$quantity): array
    {
        return ['product_srl' => (string)$this->_product, 'option_srl' => (string)$this->_option] + ($quantity ? ['quantity' => $quantity[0]] : []);
    }

    /** 실패한 주문이 재고와 포인트를 잡아 두지 않았는지 확인한다. */
    private function _assertNothingLeaked(string $message, int $stock = 10, int $point = 5000): void
    {
        self::assertSame([$stock, $point], [Fixture::stock($this->_option), Fixture::point($this->_member)], $message . ' — 재고와 포인트');
    }

    public function testQuantityValidation(): void
    {
        self::assertOk($this->_order([$this->_item()]), '수량을 보내지 않으면 1개로 본다');
        self::assertSame(1, (int)Fixture::items((int)Fixture::purchasesOf($this->_member)[0]->purchase_srl)[0]->quantity);
        self::assertSame(9, Fixture::stock($this->_option));

        foreach ([0, '0', -1, '-1', '', null, 'abc', '1.5', 1.5, true, [1], '1e2', '0x1', '99999999999999999999'] as $quantity)
        {
            self::assertError($this->_order([$this->_item($quantity)]), '상품 수량은 1 이상의 정수', '수량 ' . json_encode($quantity));
        }
        self::assertOk($this->_order([$this->_item('3')]));
        self::assertSame([6, 2], [Fixture::stock($this->_option), count(Fixture::purchasesOf($this->_member))]);
    }

    public function testInvalidItems(): void
    {
        $other = Fixture::product();
        $otherOption = Fixture::option($other);
        $soldOut = Fixture::product(['product_status' => 'soldout']);
        foreach ([
            '빈 목록' => [[], '구매할 상품 정보가 없습니다'],
            '배열이 아닌 항목' => [['x'], '유효한 옵션'],
            '상품 번호 없음' => [[['option_srl' => $this->_option]], '유효한 옵션'],
            '다른 상품의 옵션' => [[['product_srl' => $this->_product, 'option_srl' => $otherOption]], '유효한 옵션'],
            '삭제된 옵션' => [[['product_srl' => $this->_product, 'option_srl' => Fixture::option($this->_product, ['status' => 'deleted'])]], '유효한 옵션'],
            '없는 상품' => [[['product_srl' => 999999999, 'option_srl' => 1]], '상품 정보를 가져오는데 실패'],
            '판매 중지 상품' => [[['product_srl' => $soldOut, 'option_srl' => Fixture::option($soldOut)]], '판매중이 아닌'],
        ] as $name => [$items, $message])
        {
            self::assertError($this->_order($items), $message, $name);
        }
        self::assertError((new OrderService())->createOrder((object)['pay_method' => 'n_account', 'purchase_info' => [$this->_item()]], null, Fixture::config()), '로그인이 필요');
        self::assertError($this->_order([$this->_item()], ['pay_method' => ['card']]), '결제 수단을 선택');
        Fixture::setConfig(['hotopay_purchase_enabled' => 'N']);
        self::assertError($this->_order([$this->_item()]), '점검중');
        self::assertSame([], Fixture::purchasesOf($this->_member));
        $this->_assertNothingLeaked('거부된 주문');
    }

    public function testMultiItemTotalAndTaxRounding(): void
    {
        $taxed = Fixture::product(['tax_rate' => 10]);
        $taxedOption = Fixture::option($taxed, ['price' => 1005, 'title' => '과세 옵션']);
        self::assertOk($this->_order([$this->_item(2), ['product_srl' => $taxed, 'option_srl' => $taxedOption, 'quantity' => 3]]));

        // 세금은 개당 반올림한다: 1005 + round(100.5) = 1106
        $purchase = Fixture::purchasesOf($this->_member)[0];
        self::assertSame([2000 + 1106 * 3, 2000 + 1005 * 3], [(int)$purchase->product_purchase_price, (int)$purchase->product_original_price]);
        $items = Fixture::items((int)$purchase->purchase_srl);
        self::assertSame([2000, 3318], array_map('intval', array_column($items, 'purchase_price')));
        self::assertSame([2000, 3015], array_map('intval', array_column($items, 'original_price')));
        self::assertSame(['기본 옵션', '과세 옵션'], array_column($items, 'option_name'));
        self::assertSame(['PENDING', 'n_account', 'n_account', 'N', '테스트 상품'], [$purchase->pay_status, $purchase->pay_method, $purchase->pay_pg, $purchase->is_billing, $purchase->title]);
    }

    /** 금액은 항상 서버에 저장된 가격으로 계산해야 한다. */
    public function testClientCannotSetPrice(): void
    {
        self::assertOk($this->_order([$this->_item(1) + ['price' => 1, 'purchase_price' => 1]], ['product_purchase_price' => 1, 'total' => 1, 'amount' => 1]));
        self::assertSame(1000, (int)Fixture::purchasesOf($this->_member)[0]->product_purchase_price);
    }

    public function testIntegerOverflowIsRejected(): void
    {
        $huge = Fixture::option($this->_product, ['price' => 2000000000, 'infinity_stock' => 'Y']);
        foreach ([PHP_INT_MAX, (string)PHP_INT_MAX, 9000000000] as $quantity)
        {
            self::assertError($this->_order([['product_srl' => $this->_product, 'option_srl' => $huge, 'quantity' => $quantity]]), '결제 금액이 올바르지 않습니다', '수량 ' . $quantity);
        }
        // 한 줄씩은 허용 범위여도 합계가 넘칠 수 있다.
        $half = ['product_srl' => $this->_product, 'option_srl' => $huge, 'quantity' => 3000000000];
        self::assertError($this->_order([$half, $half]), '결제 금액이 올바르지 않습니다');
        $negative = Fixture::option($this->_product, ['price' => -1000]);
        self::assertError($this->_order([['product_srl' => $this->_product, 'option_srl' => $negative]]), '결제 금액이 올바르지 않습니다', '음수 가격');
        self::assertSame([], Fixture::purchasesOf($this->_member));
    }

    public function testStockIsAggregatedPerOption(): void
    {
        self::assertError($this->_order([$this->_item(6), $this->_item(5)]), '재고가 부족', '같은 옵션을 여러 줄로 나누어도 합계로 확인한다');
        $this->_assertNothingLeaked('재고 부족');
        self::assertError($this->_order([$this->_item(11)]), '재고가 부족');
        self::assertOk($this->_order([$this->_item(6), $this->_item(4)]));
        self::assertSame(0, Fixture::stock($this->_option), '합계만큼 정확히 차감한다');
        self::assertSame(2, count(Fixture::items((int)Fixture::purchasesOf($this->_member)[0]->purchase_srl)));
        self::assertError($this->_order([$this->_item(1)]), '재고가 부족');

        $infinite = Fixture::option($this->_product, ['stock' => 0, 'infinity_stock' => 'Y']);
        self::assertOk($this->_order([['product_srl' => $this->_product, 'option_srl' => $infinite, 'quantity' => 100]]));
        self::assertSame(0, Fixture::stock($infinite), '무제한 재고는 차감하지 않는다');
    }

    public function testStockOfAllItemsIsRestoredWhenOneFails(): void
    {
        // 검증한 뒤 다른 주문이 재고를 먼저 차감한 상황: 두 번째 옵션의 차감만 실패한다.
        $second = Fixture::option($this->_product, ['stock' => 5]);
        Fixture::onTrigger('point.setPoint', 'before', function () { return new \BaseObject(-1, '포인트 모듈 오류'); });
        self::assertError($this->_order([$this->_item(3), ['product_srl' => $this->_product, 'option_srl' => $second, 'quantity' => 5]], ['use_point' => '100']), '포인트 차감에 실패');
        self::assertSame(5, Fixture::stock($second));
        $this->_assertNothingLeaked('포인트 차감 실패');
        self::assertSame([], Fixture::purchasesOf($this->_member));
        self::assertSame(0, \DB::getInstance()->getTransactionLevel());
    }

    public function testPointDiscount(): void
    {
        self::assertOk($this->_order([$this->_item(3)], ['use_point' => '1200']));
        $purchase = Fixture::purchasesOf($this->_member)[0];
        self::assertSame([1800, 3000, 1200, 'n_account'], [(int)$purchase->product_purchase_price, (int)$purchase->product_original_price, (int)$purchase->used_point, $purchase->pay_method]);
        $this->_assertNothingLeaked('포인트 할인', 7, 3800);

        foreach ([['3801', '포인트가 부족합니다'], ['-1', '사용할 포인트가 올바르지'], ['abc', '사용할 포인트가 올바르지'], ['1.5', '사용할 포인트가 올바르지'], [['1'], '사용할 포인트가 올바르지']] as [$point, $message])
        {
            self::assertError($this->_order([$this->_item(5)], ['use_point' => $point]), $message, '포인트 ' . json_encode($point));
        }
        self::assertError($this->_order([$this->_item(1)], ['use_point' => '1001']), '결제 금액보다 많습니다');
        Fixture::setConfig(['point_discount' => 'N']);
        self::assertError($this->_order([$this->_item(1)], ['use_point' => '1']), '포인트 사용이 불가능');
        Fixture::setConfig();
        $denied = Fixture::product(['allow_use_point' => 'N']);
        self::assertError($this->_order([$this->_item(1), ['product_srl' => $denied, 'option_srl' => Fixture::option($denied)]], ['use_point' => '1']), '포인트 사용이 불가능', '한 상품이라도 포인트를 허용하지 않는 경우');
        $this->_assertNothingLeaked('거부된 포인트 주문', 7, 3800);
    }

    public function testFullPointPaymentIsZeroWon(): void
    {
        self::assertOk($this->_order([$this->_item(2)], ['use_point' => '2000', 'pay_method' => 'card']));
        $purchase = Fixture::purchasesOf($this->_member)[0];
        self::assertSame([0, 2000, 'point', 'point'], [(int)$purchase->product_purchase_price, (int)$purchase->used_point, $purchase->pay_method, $purchase->pay_pg], '0원 주문은 point로 저장한다');
        self::assertSame(3000, Fixture::point($this->_member));
        self::assertError($this->_order([$this->_item(1)], ['pay_method' => 'point']), '사용할 수 없는 결제 수단', '결제할 금액이 남았는데 point로 요청한 경우');
    }

    /** PG에 주문을 준비하지 못하면 이미 차감한 재고와 포인트를 돌려줘야 한다. */
    public function testPrepareFailureRestoresEverything(): void
    {
        Fixture::currency('KRW', 'USD', null);
        Fixture::currency('USD', 'KRW', null);
        MockPgServer::on('POST', Pg::KAKAO . 'ready', 500, ['msg' => '카카오페이 점검 중']);
        MockPgServer::on('POST', Pg::PAYPLE . 'auth.php', 200, ['result' => 'error', 'result_msg' => '페이플 인증 오류']);
        foreach (['kakaopay' => '카카오페이 점검 중', 'paypl_card' => '페이플 인증 오류', 'paypal' => '환율 정보'] as $method => $message)
        {
            self::assertError($this->_order([$this->_item(2), $this->_item(1)], ['pay_method' => $method, 'use_point' => '500']), $message, $method);
            $this->_assertNothingLeaked($method . ' 준비 실패');
        }
        self::assertSame(['FAILED', 'FAILED', 'FAILED'], array_column(Fixture::purchasesOf($this->_member), 'pay_status'));
    }

    public function testPayMethodMustBeEnabled(): void
    {
        foreach ([['card', 'toss_enabled'], ['kakaopay', 'kakaopay_enabled'], ['paypal', 'paypal_enabled'], ['inic_card', 'inicis_enabled'], ['paypl_card', 'payple_enabled'], ['n_account', 'n_account_enabled']] as [$method, $name])
        {
            Fixture::setConfig([$name => 'N']);
            self::assertError($this->_order([$this->_item()], ['pay_method' => $method]), '사용할 수 없는 결제 수단', $method);
        }
        Fixture::setConfig();
        self::assertError($this->_order([$this->_item()], ['pay_method' => 'gpay']), '사용할 수 없는 결제 수단');
        $this->_assertNothingLeaked('비활성화된 결제수단');
    }

    public function testBillingProductRules(): void
    {
        $billing = Fixture::product(['is_billing' => 'Y']);
        $item = ['product_srl' => $billing, 'option_srl' => Fixture::option($billing)];
        self::assertError($this->_order([$this->_item(), $item], ['pay_method' => 'card']), '별도로 결제');
        foreach (['v_account', 'paypal', 'kakaopay', 'inic_card', 'n_account', 'point'] as $method)
        {
            self::assertError($this->_order([$item], ['pay_method' => $method]), '사용할 수 없는 결제 수단', '정기결제를 지원하지 않는 ' . $method);
        }
        self::assertError($this->_order([$item], ['pay_method' => 'card', 'use_point' => '100']), '정기결제 상품은 포인트로');
        Fixture::setConfig(['hotopay_license_key' => License::issue(null, '-1 day')]);
        self::assertError($this->_order([$item], ['pay_method' => 'card']), '관리자에게 문의', '라이선스가 없으면 정기결제를 받을 수 없다');
        Fixture::setConfig();

        $output = $this->_order([$item], ['pay_method' => 'card']);
        self::assertOk($output);
        self::assertContains('/payStatus/tossbill/success/', $output->get('json_response')['success_url'] ?? '');
        $purchase = Fixture::purchasesOf($this->_member)[0];
        self::assertSame(['Y', 'tossbill'], [$purchase->is_billing, $purchase->pay_pg]);
    }

    public function testPayPgIsPersisted(): void
    {
        Fixture::currency('KRW', 'USD', 0.001);
        Pg::onPaypalToken();
        Pg::onPaypleAuth();
        MockPgServer::on('POST', 'api-m.paypal.com/v2/checkout/orders', 201, ['id' => 'ORDER1', 'links' => [['rel' => 'approve', 'href' => 'https://paypal.test/']]]);
        MockPgServer::on('POST', Pg::KAKAO . 'ready', 200, ['tid' => 'T1']);
        $expected = ['card' => 'toss', 'v_account' => 'toss', 'paypal' => 'paypal', 'kakaopay' => 'kakaopay', 'inic_card' => 'inicis', 'paypl_card' => 'payple', 'n_account' => 'n_account'];
        foreach (array_keys($expected) as $method)
        {
            self::assertOk($this->_order([$this->_item()], ['pay_method' => $method]), $method);
        }
        self::assertSame($expected, array_column(Fixture::purchasesOf($this->_member), 'pay_pg', 'pay_method'));
    }

    public function testRewardPointIsStored(): void
    {
        Fixture::setConfig(['purchase_reward_point_percent' => 0.015]);
        self::assertOk($this->_order([$this->_item(3)], ['use_point' => '100']));
        self::assertSame(44, (int)Fixture::purchasesOf($this->_member)[0]->reward_point, '실제 결제 금액 2900원의 1.5%를 반올림한다');
    }

    public function testExtraInfo(): void
    {
        Fixture::extraInfo($this->_product, 'hptest_address', ['title' => '주소', 'required' => 'Y']);
        Fixture::extraInfo($this->_product, 'hptest_memo');
        self::assertError($this->_order([$this->_item()]), '주소을(를) 입력해주세요');
        $this->_assertNothingLeaked('필수 정보 누락');
        self::assertOk($this->_order([$this->_item()], ['hotopay_extra_info' => ['hptest_address' => '서울', 'hptest_memo' => ['a', 'b'], 'not_registered' => 'x']]));
        $info = \HotopayModel::getPurchaseExtraInfo((int)Fixture::purchasesOf($this->_member)[0]->purchase_srl);
        self::assertSame(['hptest_address' => '서울', 'hptest_memo' => 'a,b'], array_column($info, 'value', 'key_name'), '등록하지 않은 항목은 저장하지 않는다');
    }

    /** 이전 주문에서 고른 빌링키로 다른 주문이 결제되면 안 된다. */
    public function testStaleBillingKeyIsCleared(): void
    {
        $billing = Fixture::product(['is_billing' => 'Y']);
        $item = ['product_srl' => $billing, 'option_srl' => Fixture::option($billing)];
        $keyIdx = Fixture::billingKey($this->_member);
        self::assertOk($this->_order([$item], ['pay_method' => 'billing_key_' . $keyIdx]));
        self::assertSame([$keyIdx, 'toss', ''], [$_SESSION['hotopay_billing_key']->key_idx, $_SESSION['hotopay_billing_key']->pg, $_SESSION['hotopay_billing_key']->key], '토스 빌링키는 세션에 저장하지 않는다');

        self::assertError($this->_order([$item], ['pay_method' => 'n_account']), '사용할 수 없는 결제 수단');
        self::assertOk($this->_order([$item], ['pay_method' => 'card']));
        self::assertTrue(!isset($_SESSION['hotopay_billing_key']), '새 카드로 결제하면 이전 빌링키를 지운다');
    }

    public function testBillingKeyOwnership(): void
    {
        $billing = Fixture::product(['is_billing' => 'Y']);
        $item = ['product_srl' => $billing, 'option_srl' => Fixture::option($billing)];
        $strangerKey = Fixture::billingKey(Fixture::member());
        $tossKey = Fixture::billingKey($this->_member);
        foreach (['billing_key_' . $strangerKey, 'billing_key_999999999', 'billing_key_', 'billing_key_-1', "billing_key_{$tossKey} OR 1=1"] as $method)
        {
            self::assertError($this->_order([$item], ['pay_method' => $method]), '결제 정보가 올바르지 않습니다', $method);
        }
        self::assertError($this->_order([$this->_item()], ['pay_method' => 'billing_key_' . $tossKey]), '결제 정보가 올바르지 않습니다', '토스 빌링키로 일반결제');

        $paypleKey = Fixture::billingKey($this->_member, ['pg' => 'payple', 'key' => 'PAYERID', 'type' => 'password']);
        Pg::onPaypleAuth();
        self::assertOk($this->_order([$this->_item()], ['pay_method' => 'billing_key_' . $paypleKey]));
        self::assertSame(['payple', 'PAYERID'], [$_SESSION['hotopay_billing_key']->pg, $_SESSION['hotopay_billing_key']->key]);
    }

    public function testExpiredOrdersReleaseStockFirst(): void
    {
        self::assertOk($this->_order([$this->_item(10)], ['pay_method' => 'card']));
        $purchase = Fixture::purchasesOf($this->_member)[0];
        self::assertError($this->_order([$this->_item(1)]), '재고가 부족');
        Fixture::update('hotopay_purchase', 'purchase_srl', $purchase->purchase_srl, ['regdate' => time() - 86400 * 30]);
        self::assertOk($this->_order([$this->_item(1)]), '만료된 주문이 잡고 있던 재고로 주문할 수 있다');
        self::assertSame(['EXPIRED', 9], [Fixture::status($purchase), Fixture::stock($this->_option)]);
    }

    public function testControllerReturnsJson(): void
    {
        $user = Fixture::actAs($this->_member);
        Fixture::request(['pay_method' => 'card', 'purchase_info' => [$this->_item(2)]], 'JSON');
        $controller = \HotopayController::getInstance();
        $controller->procHotopayOrderProcess();
        $purchase = Fixture::purchasesOf($user->member_srl)[0];
        self::assertSame([PurchaseStateService::formatOrderId((int)$purchase->purchase_srl), '테스트 상품'], [$controller->get('order_id'), $controller->get('order_name')]);
        self::assertSame('/hotopay/payStatus/toss/success/' . $controller->get('order_id'), $controller->get('success_url'));
    }

    public function testPayProcessPage(): void
    {
        $run = function (int $orderId, ?int $memberSrl) {
            Fixture::actAs($memberSrl);
            Fixture::request(['order_id' => $orderId]);
            \Context::set('purchase', null);
            return \HotopayController::getInstance()->procHotopayPayProcess() ?? new \BaseObject();
        };
        foreach (['card' => ['카드', 'toss'], 'v_account' => ['가상계좌', 'toss'], 'inic_card' => ['이니시스', 'inicis'], 'n_account' => ['무통장 입금', 'n_account'], 'paypl_card' => ['페이플', 'payple']] as $method => $expected)
        {
            $purchase = Fixture::purchase($this->_member, ['pay_method' => $method, 'pay_data' => '{"AuthKey":"A"}']);
            self::assertOk($run((int)$purchase->purchase_srl, $this->_member), $method);
            $shown = \Context::get('purchase');
            self::assertSame([...$expected, 'A'], [$shown->pay_method_korean, $shown->pay_pg, $shown->pay_data->AuthKey], $method);
            self::assertSame('pay_process', preg_replace('/\.html$/', '', \HotopayController::getInstance()->getTemplateFile()));
        }

        $srl = (int)$purchase->purchase_srl;
        self::assertError($run($srl, Fixture::member()), '-1000', '다른 회원의 주문');
        self::assertError($run($srl, null), '-1000', '로그인하지 않은 경우');
        self::assertError($run($srl, Fixture::adminSrl()), '-1000', '관리자도 대신 결제할 수 없다');
        self::assertError($run(999999999, $this->_member), '-1000', '없는 주문');
        self::assertSame(null, \Context::get('purchase'), '거부한 주문의 정보를 화면에 넘기지 않는다');
        $_SESSION['hotopay_' . Pg::orderId($purchase)] = (object)['p_status' => 'success'];
        self::assertError($run($srl, $this->_member), '이미 진행된 결제');
        $_SESSION = [];
        Fixture::update('hotopay_purchase', 'purchase_srl', $srl, ['pay_status' => 'DONE']);
        self::assertError($run($srl, $this->_member), '이미 진행된 결제');
    }
}
