<?php

namespace Rhymix\Modules\Hotopay\Tests\Cases\Unit;

use Rhymix\Modules\Hotopay\Tests\Lib\Fixture;
use Rhymix\Modules\Hotopay\Tests\Lib\MockPgServer;
use Rhymix\Modules\Hotopay\Tests\Lib\TestCase;

/**
 * 환율 계산과 알림 문구, 상태 이름
 *
 * Copyright (c) Waterticket
 */
class CurrencyAndModelTest extends TestCase
{
    /** 실제 통화 코드와 겹치지 않는 코드만 사용한다. */
    public function testDirectRate(): void
    {
        Fixture::currency('XAA', 'XBB', 1250.5);
        self::assertSame(2501.0, \HotopayModel::changeCurrency('XAA', 'XBB', 2));
        Fixture::currency('XAA', 'XBB', 1.0, 3.0);
        self::assertSame(3.33, \HotopayModel::changeCurrency('XAA', 'XBB', 10), '소수점 둘째 자리에서 반올림한다');
        self::assertSame(3.33333, \HotopayModel::changeCurrency('XAA', 'XBB', 10, 10), '소수점은 최대 다섯 자리이다');
        self::assertSame(3.0, \HotopayModel::changeCurrency('XAA', 'XBB', 10, 0));
    }

    public function testCrossRateThroughUsd(): void
    {
        Fixture::currency('USD', 'XAA', 1000);
        Fixture::currency('USD', 'XBB', 0.5);
        self::assertSame(5.0, \HotopayModel::changeCurrency('XAA', 'XBB', 10000));
        self::assertSame(10.0, \HotopayModel::changeCurrency('XAA', 'USD', 10000), 'USD → USD 환율이 저장되어 있다');
    }

    public function testInvalidRatesReturnFalse(): void
    {
        foreach ([[0, 1], [-5, 1], [5, 0], [5, -1]] as [$target, $base])
        {
            Fixture::currency('XAA', 'XBB', $target, $base);
            self::assertFalse(\HotopayModel::changeCurrency('XAA', 'XBB', 100), "직접 환율 {$base}:{$target}");
        }
        foreach ([[0, 1, 1, 1], [1, 0, 1, 1], [1, 1, -1, 1], [1, 1, 1, 0]] as $rates)
        {
            Fixture::currency('USD', 'XAA', $rates[0], $rates[1]);
            Fixture::currency('USD', 'XCC', $rates[2], $rates[3]);
            self::assertFalse(\HotopayModel::changeCurrency('XAA', 'XCC', 100), 'USD를 거친 환율 ' . json_encode($rates));
        }
        self::assertFalse(\HotopayModel::changeCurrency('XYZ', 'XZZ', 100), '저장되지 않은 통화');
        Fixture::currency('USD', 'XAA', 1000);
        self::assertFalse(\HotopayModel::changeCurrency('XAA', 'XZZ', 100), '한쪽만 저장된 통화');
    }

    /** DB는 NaN과 INF를 저장하지 못하므로, API에서 받은 값이 저장되기 전에 거부하는지 확인한다. */
    public function testNonFiniteRatesNeverReachDatabase(): void
    {
        foreach (['1e999', 'NAN', '-1', '0', 'abc'] as $rate)
        {
            MockPgServer::reset();
            MockPgServer::on('GET', 'api.hoto.dev/exchange.json', 200, ['success' => true, 'base' => 'XAA', 'rates' => ['XBB' => $rate]]);
            Fixture::setConfig(['hotopay_currency_renew_api_type' => 'hotoapi', 'hotopay_currency_renew_time' => 0]);
            self::assertThrows(\Exception::class, fn() => \HotopayModel::getInstance()->updateCurrency(), '환율 ' . $rate);
            self::assertFalse(\HotopayModel::changeCurrency('XAA', 'XBB', 1));
        }
    }

    /** 환율 API를 호출하는 동안 관리자가 저장한 설정을 되돌리면 안 된다. */
    public function testUpdateCurrencyKeepsConcurrentConfigChange(): void
    {
        $tempPrefix = Fixture::tempTable('module_config');
        Fixture::blockConfigSaving($tempPrefix);
        Fixture::setConfig(['hotopay_currency_renew_api_type' => 'hotoapi', 'hotopay_currency_renew_time' => 0]);
        Fixture::currency('XAA', 'XBB', null);
        MockPgServer::on('GET', 'api.hoto.dev/exchange.json', 200, ['success' => true, 'base' => 'XAA', 'rates' => ['XBB' => 7.5]]);
        self::assertSame('테스트 상점', getModel('module')->getModuleConfig('hotopay')->shop_name, '캐시에 이전 설정을 남긴다');
        Fixture::changeConfigRow(['shop_name' => '바뀐 상점', 'toss_payments_secret_key' => 'test_sk_CHANGED']);

        $start = time();
        self::assertTrue(\HotopayModel::getInstance()->updateCurrency());
        $config = Fixture::storedConfigRow($tempPrefix);
        self::assertSame(['바뀐 상점', 'test_sk_CHANGED', 'paypal-SECRETVALUE'], [$config->shop_name, $config->toss_payments_secret_key, $config->paypal_secret_key]);
        self::assertTrue($config->hotopay_currency_renew_time >= $start, '갱신 시각을 저장한다');
        self::assertSame('바뀐 상점', Fixture::config()->shop_name, '이후의 코드도 최신 설정을 사용한다');
    }

    /** DB 오류로 읽지 못한 설정을 저장하면 PG 키가 모두 사라진다. */
    public function testUnreadableConfigIsNotSaved(): void
    {
        $tempPrefix = Fixture::tempTable('module_config');
        Fixture::blockConfigSaving($tempPrefix);
        Fixture::setConfig();
        \DB::getInstance()->getHandle()->exec("DELETE FROM `{$tempPrefix}module_config`");
        self::assertThrows(\Rhymix\Framework\Exceptions\DBError::class, fn() => Fixture::accessible(new \ReflectionMethod(\Hotopay::class, '_getFreshConfig'))->invoke(\HotopayModel::getInstance()));
        self::assertSame('test_sk_SECRETVALUE', Fixture::config()->toss_payments_secret_key, '이전 설정을 계속 사용한다');
    }

    public function testUpdateCurrencyStoresRates(): void
    {
        Fixture::currency('XAA', 'XBB', null);
        MockPgServer::on('GET', 'api.hoto.dev/exchange.json', 200, ['success' => true, 'base' => 'XAA', 'rates' => ['XBB' => 7.5]]);
        Fixture::setConfig(['hotopay_currency_renew_api_type' => 'hotoapi', 'hotopay_currency_renew_time' => 0]);
        self::assertTrue(\HotopayModel::getInstance()->updateCurrency());
        self::assertSame(15.0, \HotopayModel::changeCurrency('XAA', 'XBB', 2));
        self::assertError(\HotopayModel::getInstance()->updateCurrency(), 'Next renew', '12시간 이내에는 다시 요청하지 않는다');
        self::assertSame(1, count(MockPgServer::requests()));
    }

    public function testMessageEscaping(): void
    {
        $purchase = (object)['purchase_srl' => 77, 'title' => '<b>상품</b> & "특가"', 'pay_method' => 'n_account', 'pay_data' => '', 'product_purchase_price' => 12345];
        Fixture::setConfig(['shop_name' => '<상점>', 'n_account_string' => "은행 <1>\n둘째 줄"]);
        $template = '[쇼핑몰명]|[상품명]|[계좌번호]|[주문금액]|[주문번호]';
        $model = \HotopayModel::getInstance();
        self::assertSame('<상점>|<b>상품</b> & "특가"|은행 <1>|12,345|HT77', $model->changeMessageRegisterKey($template, $purchase));
        self::assertSame('&lt;상점&gt;|&lt;b&gt;상품&lt;/b&gt; &amp; &quot;특가&quot;|은행 &lt;1&gt;|12,345|HT77', $model->changeMessageRegisterKey($template, $purchase, true));

        $link = $model->changeMessageRegisterKey('[주문확인링크]', $purchase, true);
        self::assertContains('<a href="', $link, '직접 만든 링크는 이스케이프하지 않는다');
    }

    public function testMessageShowsIssuedAccount(): void
    {
        $model = \HotopayModel::getInstance();
        $purchase = (object)['purchase_srl' => 77, 'title' => '상품', 'product_purchase_price' => 1000];
        $toss = (object)((array)$purchase + ['pay_method' => 'v_account', 'pay_data' => json_encode(['virtualAccount' => ['bank' => '<국민>', 'accountNumber' => '123']])]);
        self::assertSame('<국민> 123', $model->changeMessageRegisterKey('[계좌번호]', $toss));
        self::assertSame('&lt;국민&gt; 123', $model->changeMessageRegisterKey('[계좌번호]', $toss, true));
        $inicis = (object)((array)$purchase + ['pay_method' => 'inic_vbank', 'pay_data' => json_encode(['vbank_name' => '신한', 'vbank_num' => '456', 'vbank_holder' => '홍'])]);
        self::assertSame('신한 456 홍', $model->changeMessageRegisterKey('[계좌번호]', $inicis));
    }

    public function testStatusAndMethodNames(): void
    {
        foreach (['PENDING', 'WAITING_FOR_DEPOSIT', 'DONE', 'FAILED', 'CANCELED', 'EXPIRED', 'REFUNDING', 'REFUNDED', 'FAILED_INITIAL'] as $status)
        {
            self::assertTrue((bool)preg_match('/^[가-힣 ]+$/u', \HotopayModel::payStatusCodeToString($status)), $status . '의 한글 이름');
        }
        self::assertSame('결제 완료', \HotopayModel::payStatusCodeToString('DONE'));
        self::assertSame('UNKNOWN', \HotopayModel::payStatusCodeToString('UNKNOWN'), '알 수 없는 상태는 그대로 표시한다');
        foreach (\Rhymix\Modules\Hotopay\Drivers\PaymentGatewayRegistry::getDrivers() as $driver)
        {
            foreach ($driver->getSupportedMethods() as $method)
            {
                self::assertTrue(\HotopayModel::purchaseMethodToString($method) !== $method, $method . '의 한글 이름');
            }
        }
    }
}
