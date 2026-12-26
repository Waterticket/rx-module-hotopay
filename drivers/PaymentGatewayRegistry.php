<?php

namespace Rhymix\Modules\Hotopay\Drivers;

/**
 * PG 드라이버 저장소
 */
class PaymentGatewayRegistry
{
    /** 웹훅 이벤트를 처리하는 드라이버 코드. 목록에 없는 이벤트는 드라이버 코드로 간주한다. */
    private const WEBHOOK_DRIVERS = [
        'toss_deposit' => 'toss',
        'toss_status' => 'toss',
        'iamport' => 'inicis',
    ];

    /** config->toss_payments_list에 저장되는 결제수단 번호 */
    private const TOSS_METHOD_NUMBERS = [
        'card' => 1,
        'v_account' => 2,
        'voucher' => 3,
        'cellphone' => 4,
        'toss' => 5,
        'ts_account' => 6,
        'toss_paypal' => 7,
    ];

    /** @var array<string, PaymentGatewayInterface> */
    private static array $_drivers = [];

    /** 드라이버를 추가한다. 코드가 같으면 기존 드라이버를 대체한다. */
    public static function register(PaymentGatewayInterface $driver): void
    {
        self::getDrivers();
        self::$_drivers[$driver->getCode()] = $driver;
    }

    /** @return array<string, PaymentGatewayInterface> */
    public static function getDrivers(): array
    {
        if (!self::$_drivers)
        {
            foreach ([
                new TossDriver(),
                new TossBillingDriver(),
                new PayPalDriver(),
                new KakaoPayDriver(),
                new IamportDriver(),
                new PaypleDriver(),
                new NAccountDriver(),
                new PointDriver(),
            ] as $driver)
            {
                self::$_drivers[$driver->getCode()] = $driver;
            }
        }
        return self::$_drivers;
    }

    public static function getByCode(string $code): ?PaymentGatewayInterface
    {
        return self::getDrivers()[$code] ?? null;
    }

    public static function resolveForMethod(string $payMethod, bool $isBilling = false): ?PaymentGatewayInterface
    {
        foreach (self::getDrivers() as $driver)
        {
            if (in_array($payMethod, $driver->getSupportedMethods(), true)
                && ($isBilling ? $driver->supportsBilling() : $driver->supportsOneTime()))
            {
                return $driver;
            }
        }
        return null;
    }

    public static function resolveForPurchase(object $purchase): ?PaymentGatewayInterface
    {
        // 결제 금액이 0원인 주문은 정기결제 상품이더라도 point로 저장된다.
        return self::resolveForMethod($purchase->pay_method, ($purchase->is_billing ?? 'N') === 'Y' && $purchase->pay_method !== 'point');
    }

    public static function resolveForWebhook(string $event): ?PaymentGatewayInterface
    {
        return self::getByCode(self::WEBHOOK_DRIVERS[$event] ?? $event);
    }

    /** 관리자 설정에서 해당 결제수단이 활성화되어 있는지 확인한다. */
    public static function isMethodAllowed(string $payMethod, bool $isBilling, object $config): bool
    {
        $driver = self::resolveForMethod($payMethod, $isBilling);
        if (!$driver || !$driver->isEnabled($config))
        {
            return false;
        }

        switch ($driver->getCode())
        {
            case 'toss':
                // 결제 위젯은 결제수단 목록과 상관없이 항상 toss로 요청한다.
                return ($payMethod === 'toss' && ($config->toss_payments_widget_enabled ?? 'N') === 'Y')
                    || in_array(self::TOSS_METHOD_NUMBERS[$payMethod] ?? 0, $config->toss_payments_list ?? []);

            case 'inicis':
                return in_array(substr($payMethod, 5), $config->inicis_list ?? [], true);

            case 'payple':
                return $isBilling
                    ? ($config->payple_billing_enabled ?? 'N') === 'Y' && in_array(substr($payMethod, 6), $config->payple_billing_payments_list ?? [], true)
                    : in_array(substr($payMethod, 6), $config->payple_list ?? [], true);

            default:
                return true;
        }
    }
}
