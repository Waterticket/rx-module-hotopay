<?php

namespace Rhymix\Modules\Hotopay\Tests\Cases\Unit;

use Rhymix\Modules\Hotopay\Drivers\AbstractPaymentGateway;
use Rhymix\Modules\Hotopay\Drivers\PaymentGatewayInterface;
use Rhymix\Modules\Hotopay\Drivers\PaymentGatewayRegistry;
use Rhymix\Modules\Hotopay\Services\OrderService;
use Rhymix\Modules\Hotopay\Services\PurchaseStateService;
use Rhymix\Modules\Hotopay\Tests\Lib\Fixture;
use Rhymix\Modules\Hotopay\Tests\Lib\TestCase;

/**
 * PG 드라이버 저장소와 주문번호 형식
 *
 * Copyright (c) Waterticket
 */
class DriverRegistryTest extends TestCase
{
    /** 결제수단 => [일반결제 드라이버, 정기결제 드라이버] */
    private const METHODS = [
        'card' => ['toss', 'tossbill'], 'toss' => ['toss', 'tossbill'], 'v_account' => ['toss', null], 'ts_account' => ['toss', null],
        'voucher' => ['toss', null], 'cellphone' => ['toss', null], 'toss_paypal' => ['toss', null], 'paypal' => ['paypal', null], 'kakaopay' => ['kakaopay', null],
        'inic_card' => ['inicis', null], 'inic_trans' => ['inicis', null], 'inic_vbank' => ['inicis', null], 'inic_phone' => ['inicis', null],
        'inic_cultureland' => ['inicis', null], 'inic_smartculture' => ['inicis', null], 'inic_happymoney' => ['inicis', null],
        'paypl_card' => ['payple', 'payple'], 'paypl_transfer' => ['payple', 'payple'], 'n_account' => ['n_account', null], 'point' => ['point', null],
    ];

    public function testAllDriversAreRegistered(): void
    {
        $drivers = PaymentGatewayRegistry::getDrivers();
        self::assertSame(['toss', 'tossbill', 'paypal', 'kakaopay', 'inicis', 'payple', 'n_account', 'point'], array_keys($drivers));
        foreach ($drivers as $code => $driver)
        {
            self::assertTrue($driver instanceof PaymentGatewayInterface, $code);
            self::assertSame($code, $driver->getCode());
            self::assertSame($driver, PaymentGatewayRegistry::getByCode($code));
        }
        self::assertSame(null, PaymentGatewayRegistry::getByCode('unknown'));
    }

    private static function _codeOf(?PaymentGatewayInterface $driver): ?string
    {
        return $driver ? $driver->getCode() : null;
    }

    public function testResolveByMethodAndPurchase(): void
    {
        foreach (self::METHODS as $method => [$oneTime, $billing])
        {
            self::assertSame($oneTime, self::_codeOf(PaymentGatewayRegistry::resolveForMethod($method)), $method . ' 일반결제');
            self::assertSame($billing, self::_codeOf(PaymentGatewayRegistry::resolveForMethod($method, true)), $method . ' 정기결제');
            self::assertSame($oneTime, self::_codeOf(PaymentGatewayRegistry::resolveForPurchase((object)['pay_method' => $method, 'is_billing' => 'N'])));
        }
        self::assertSame('tossbill', PaymentGatewayRegistry::resolveForPurchase((object)['pay_method' => 'card', 'is_billing' => 'Y'])->getCode());
        self::assertSame('point', PaymentGatewayRegistry::resolveForPurchase((object)['pay_method' => 'point', 'is_billing' => 'Y'])->getCode(), '0원 정기결제 주문');
        self::assertSame('toss', PaymentGatewayRegistry::resolveForPurchase((object)['pay_method' => 'card'])->getCode(), 'is_billing이 없는 예전 주문');
        self::assertSame(null, PaymentGatewayRegistry::resolveForMethod('gpay'));
    }

    public function testResolveByWebhookEvent(): void
    {
        foreach (['toss_deposit' => 'toss', 'toss_status' => 'toss', 'iamport' => 'inicis', 'payple' => 'payple'] as $event => $code)
        {
            self::assertSame($code, self::_codeOf(PaymentGatewayRegistry::resolveForWebhook($event)), $event);
        }
        self::assertSame(null, PaymentGatewayRegistry::resolveForWebhook('unknown'));
        // 웹훅이 없는 드라이버는 이벤트를 받아도 거부한다.
        self::assertError(PaymentGatewayRegistry::getByCode('kakaopay')->handleWebhook('kakaopay', new \stdClass(), Fixture::config()), 'Unsupported');
    }

    public function testAllowedMethodsWhenEverythingIsEnabled(): void
    {
        foreach (self::METHODS as $method => [$oneTime, $billing])
        {
            self::assertTrue(PaymentGatewayRegistry::isMethodAllowed($method, false, Fixture::config()), $method . ' 일반결제');
            self::assertSame($billing !== null, PaymentGatewayRegistry::isMethodAllowed($method, true, Fixture::config()), $method . ' 정기결제');
        }
        foreach (['', 'gpay', 'CARD', 'card ', 'inic_', 'paypl_', 'billing_key_1', 'tossbill'] as $method)
        {
            self::assertFalse(PaymentGatewayRegistry::isMethodAllowed($method, false, Fixture::config()), '알 수 없는 결제수단: ' . $method);
        }
    }

    public function testDisabledGatewaysAreRejected(): void
    {
        // 설정 하나만 꺼도(또는 키 하나만 비어도) 거부해야 한다. [결제수단, 정기결제 여부, 설정]
        foreach ([
            ['card', false, ['toss_enabled' => 'N']],
            ['card', false, ['toss_payments_secret_key' => '']],
            ['card', false, ['toss_payments_list' => [2, 3]]],
            ['toss', false, ['toss_payments_list' => [1]]],
            ['card', true, ['toss_payments_billing_enabled' => 'N']],
            ['card', true, ['toss_payments_billing_secret_key' => '']],
            ['card', true, ['toss_enabled' => 'N']],
            ['paypal', false, ['paypal_enabled' => 'N']],
            ['paypal', false, ['paypal_secret_key' => '']],
            ['kakaopay', false, ['kakaopay_enabled' => 'N']],
            ['kakaopay', false, ['kakaopay_admin_key' => '']],
            ['inic_card', false, ['inicis_enabled' => 'N']],
            ['inic_card', false, ['iamport_enabled' => 'N']],
            ['inic_card', false, ['inicis_list' => ['vbank']]],
            ['paypl_card', false, ['payple_enabled' => 'N']],
            ['paypl_card', false, ['payple_list' => ['transfer']]],
            ['paypl_card', true, ['payple_billing_enabled' => 'N']],
            ['paypl_transfer', true, ['payple_billing_payments_list' => ['card']]],
            ['n_account', false, ['n_account_enabled' => 'N']],
            ['n_account', false, ['n_account_string' => '']],
        ] as [$method, $isBilling, $values])
        {
            self::assertFalse(PaymentGatewayRegistry::isMethodAllowed($method, $isBilling, Fixture::setConfig($values)), $method . ' ' . json_encode($values));
        }
        self::assertTrue(PaymentGatewayRegistry::isMethodAllowed('toss', false, Fixture::setConfig(['toss_payments_list' => [], 'toss_payments_widget_enabled' => 'Y'])), '결제 위젯은 목록과 상관없이 toss로 요청한다');
        self::assertTrue(PaymentGatewayRegistry::isMethodAllowed('point', false, new \stdClass()), '포인트는 PG 설정이 필요 없다');
    }

    public function testCustomDriverCanBeRegistered(): void
    {
        $property = Fixture::accessible(new \ReflectionProperty(PaymentGatewayRegistry::class, '_drivers'));
        $original = PaymentGatewayRegistry::getDrivers();
        try
        {
            $driver = new class extends AbstractPaymentGateway {
                public function getCode(): string { return 'hptest'; }
                public function getSupportedMethods(): array { return ['hptest_card']; }
                public function isEnabled(object $config): bool { return ($config->hptest_enabled ?? 'N') === 'Y'; }
                public function getProcessMetadata(object $purchase): array { return []; }
                public function prepareOrder(object $purchase, object $vars, object $loggedInfo, object $config): \BaseObject { return $this->successResult(['pay_data' => '{"hptest":1}']); }
                public function approvePayment(object $purchase, object $vars, object $loggedInfo, object $config): \BaseObject { return $this->approvalResult($purchase, 'DONE', 'hptest', []); }
                public function cancelPayment(object $purchase, string $cancelReason, int $cancelAmount, array $bankInfo, object $config): \BaseObject { return $this->successResult([]); }
            };
            PaymentGatewayRegistry::register($driver);
            self::assertSame(9, count(PaymentGatewayRegistry::getDrivers()), '기본 드라이버는 유지된다');
            self::assertSame($driver, PaymentGatewayRegistry::resolveForMethod('hptest_card'));
            self::assertSame(null, PaymentGatewayRegistry::resolveForMethod('hptest_card', true), '정기결제를 지원한다고 선언하지 않았다');
            self::assertFalse(PaymentGatewayRegistry::isMethodAllowed('hptest_card', false, Fixture::config()));

            // 등록만 하면 주문 생성에서도 바로 사용할 수 있다.
            $member = Fixture::member();
            $product = Fixture::product();
            $output = (new OrderService())->createOrder((object)['pay_method' => 'hptest_card', 'purchase_info' => [['product_srl' => $product, 'option_srl' => Fixture::option($product)]]],
                Fixture::actAs($member), Fixture::setConfig(['hptest_enabled' => 'Y']));
            self::assertOk($output);
            $purchase = Fixture::purchasesOf($member)[0];
            self::assertSame(['hptest', '{"hptest":1}'], [$purchase->pay_pg, $purchase->pay_data]);
        }
        finally
        {
            $property->setValue(null, $original);
        }
        self::assertSame(null, PaymentGatewayRegistry::getByCode('hptest'));
    }

    public function testOrderIdFormat(): void
    {
        self::assertSame('HT0007', PurchaseStateService::formatOrderId(7));
        self::assertSame('HT123456', PurchaseStateService::formatOrderId(123456));
        self::assertSame('HTR12D20260131', PurchaseStateService::formatRenewalOrderId(12, '2026-01-31 23:59:59'));
        self::assertSame(12, PurchaseStateService::parseRenewalOrderId('HTR12D20260131'));

        $driver = PaymentGatewayRegistry::getByCode('toss');
        $format = Fixture::accessible(new \ReflectionMethod($driver, 'formatOrderId'));
        foreach ([1, 999, 1000, 123456789012345678] as $srl)
        {
            self::assertSame($srl, PurchaseStateService::findPurchaseSrl($format->invoke($driver, $srl)));
        }
        foreach (['', 'HT', 'HT123', 'ht1234', '1234', 'HT-123', 'HT12a4', 'HT1234 ', "HT1234\n", ' HT1234', 'HT1234;DROP', 'HT1234567890123456789', 'HTR1D20260101', 'HT１２３４', 'HT00001234', null, ['HT1234'], '11111111-2222-4333-8444-555555555555', '11111111-2222-4333-8444-55555555555', "' OR 1=1"] as $orderId)
        {
            self::assertSame(0, PurchaseStateService::findPurchaseSrl($orderId), '잘못된 주문번호: ' . json_encode($orderId));
        }
        foreach (['HTR1D2026010', 'HTR1D202601011', 'HTRD20260101', "HTR1D20260101\n", 'HTRxD20260101', 'HT1234'] as $orderId)
        {
            self::assertSame(0, PurchaseStateService::parseRenewalOrderId($orderId), '잘못된 갱신 주문번호: ' . json_encode($orderId));
        }
    }

    public function testPgOrderIdOfRenewal(): void
    {
        self::assertSame('HT0012', PurchaseStateService::getPgOrderId((object)['purchase_srl' => 12, 'extra_vars' => null]));
        self::assertSame('HT0012', PurchaseStateService::getPgOrderId((object)['purchase_srl' => 12, 'extra_vars' => 'broken']));
        self::assertSame('HTR5D20260101', PurchaseStateService::getPgOrderId((object)['purchase_srl' => 12, 'extra_vars' => serialize((object)['pg_order_id' => 'HTR5D20260101'])]));
    }
}
