<?php

namespace Rhymix\Modules\Hotopay\Tests\Lib;

use Rhymix\Modules\Hotopay\Services\PurchaseStateService;

/**
 * HotoPay - PG사의 정상 응답과 결제창에서 돌아올 때의 요청
 *
 * Copyright (c) Waterticket
 *
 * 모두 주문과 일치하는 정상 값을 만든다. 테스트는 $overrides로 확인하려는 값만 바꾼다.
 */
class Pg
{
    public const TOSS = 'api.tosspayments.com/v1/payments/';
    public const TOSS_BILLING = 'api.tosspayments.com/v1/billing/';
    public const PAYPAL = 'api-m.paypal.com/v2/checkout/orders/';
    public const KAKAO = 'kapi.kakao.com/v1/payment/';
    public const IAMPORT = 'api.iamport.kr/payments/';
    public const PAYPLE = 'democpay.payple.kr/php/';

    public static function orderId(object $purchase): string
    {
        return PurchaseStateService::formatOrderId((int)$purchase->purchase_srl);
    }

    /** 결제창에서 돌아온 요청 변수 */
    public static function vars(object $purchase, string $payPg, array $vars = []): object
    {
        return (object)($vars + ['order_id' => self::orderId($purchase), 'pay_pg' => $payPg, 'pay_status' => 'success']);
    }

    // ---- 토스페이먼츠 ----

    public static function tossPayment(object $purchase, array $overrides = []): array
    {
        return $overrides + [
            'paymentKey' => 'pay_' . $purchase->purchase_srl,
            'orderId' => self::orderId($purchase),
            'status' => 'DONE',
            'totalAmount' => (int)$purchase->product_purchase_price,
            'currency' => 'KRW',
            'method' => '카드',
            'secret' => 'ps_' . $purchase->purchase_srl,
            'receipt' => ['url' => 'https://receipt.test/' . $purchase->purchase_srl],
        ];
    }

    public static function tossVars(object $purchase, array $vars = []): object
    {
        return self::vars($purchase, 'toss', $vars + [
            'orderId' => self::orderId($purchase),
            'amount' => (string)(int)$purchase->product_purchase_price,
            'paymentKey' => 'pay_' . $purchase->purchase_srl,
        ]);
    }

    /** 빌링키로 결제하면 요청한 금액과 주문번호 그대로 승인된 것으로 응답한다. */
    public static function onTossBilling(string $billingKey, int $amount, string $paymentKey, array $overrides = []): void
    {
        MockPgServer::on('POST', self::TOSS_BILLING . $billingKey, 200, $overrides + [
            'paymentKey' => $paymentKey, 'status' => 'DONE', 'totalAmount' => $amount, 'receipt' => ['url' => 'https://receipt.test/' . $paymentKey],
        ], ['times' => 1]);
    }

    // ---- 페이팔 ----

    public static function onPaypalToken(): void
    {
        MockPgServer::on('POST', 'api-m.paypal.com/v1/oauth2/token', 200, ['access_token' => 'PAYPALTOKEN', 'expires_in' => 32400]);
    }

    public static function paypalOrder(object $purchase, array $overrides = [], string $value = '10.00'): array
    {
        return $overrides + ['id' => 'ORDER1', 'status' => 'APPROVED', 'purchase_units' => [['custom_id' => self::orderId($purchase), 'amount' => ['currency_code' => 'USD', 'value' => $value]]]];
    }

    /** @param array $payment 매입 내역에서 바꿀 값 */
    public static function paypalCapture(object $purchase, array $payment = [], string $status = 'COMPLETED'): array
    {
        return ['id' => 'ORDER1', 'status' => $status, 'purchase_units' => [['payments' => ['captures' => [$payment + [
            'id' => 'CAPTURE1',
            'status' => 'COMPLETED',
            'custom_id' => self::orderId($purchase),
            'amount' => ['currency_code' => 'USD', 'value' => '10.00'],
            'links' => [['rel' => 'self', 'href' => 'https://api.paypal.com/v2/payments/captures/CAPTURE1'], ['rel' => 'refund', 'href' => 'https://api.paypal.com/v2/payments/captures/CAPTURE1/refund']],
        ]]]]]];
    }

    // ---- 카카오페이 ----

    public static function kakaoPayData(): string
    {
        return json_encode(['error' => 0, 'data' => ['tid' => 'T123', 'next_redirect_pc_url' => 'https://pay.test/pc']]);
    }

    public static function kakaoPayment(object $purchase, array $overrides = []): array
    {
        return $overrides + ['aid' => 'A1', 'tid' => 'T123', 'partner_order_id' => self::orderId($purchase), 'amount' => ['total' => (int)$purchase->product_purchase_price], 'approved_at' => '2026-01-01T00:00:00'];
    }

    // ---- 아임포트 ----

    public static function onIamport(object $purchase, array $overrides = [], int $status = 200): void
    {
        MockPgServer::on('POST', 'api.iamport.kr/users/getToken', 200, ['response' => ['access_token' => 'IAMPORTTOKEN', 'expired_at' => time() + 1800]]);
        MockPgServer::on('GET', self::IAMPORT . 'imp_' . $purchase->purchase_srl, $status, ['response' => $overrides + [
            'imp_uid' => 'imp_' . $purchase->purchase_srl, 'merchant_uid' => self::orderId($purchase), 'status' => 'paid', 'currency' => 'KRW',
            'amount' => (int)$purchase->product_purchase_price, 'receipt_url' => 'https://receipt.test/iamport',
        ]]);
    }

    public static function iamportVars(object $purchase, array $vars = []): object
    {
        return self::vars($purchase, 'inicis', $vars + ['merchant_uid' => self::orderId($purchase), 'imp_uid' => 'imp_' . $purchase->purchase_srl]);
    }

    // ---- 페이플 ----

    public static function payplePayData(): string
    {
        return json_encode(['result' => 'success', 'cst_id' => 'enc_cst', 'custKey' => 'enc_key', 'AuthKey' => 'AUTH1', 'return_url' => 'https://pay.test/return']);
    }

    public static function onPaypleAuth(array $overrides = [], int $status = 200): void
    {
        MockPgServer::on('POST', self::PAYPLE . 'auth.php', $status, $overrides + ['result' => 'success', 'cst_id' => 'enc_cst', 'custKey' => 'enc_key', 'AuthKey' => 'AUTH1', 'PCD_PAY_URL' => '/php/PayAct.php']);
    }

    public static function paypleVars(object $purchase, array $vars = []): object
    {
        return self::vars($purchase, 'payple', $vars + [
            'PCD_PAY_RST' => 'success', 'PCD_PAY_CODE' => '0000', 'PCD_PAY_MSG' => '카드인증완료', 'PCD_PAY_OID' => self::orderId($purchase), 'PCD_PAYER_ID' => 'PAYERSECRET',
            'PCD_AUTH_KEY' => 'AUTH1', 'PCD_PAY_REQKEY' => 'REQKEYSECRET', 'PCD_PAY_TOTAL' => (string)(int)$purchase->product_purchase_price,
        ]);
    }

    public static function payplePayment(object $purchase, array $overrides = []): array
    {
        return $overrides + [
            'PCD_PAY_RST' => 'success', 'PCD_PAY_CODE' => '0000', 'PCD_PAY_MSG' => '승인완료', 'PCD_PAY_OID' => self::orderId($purchase), 'PCD_PAYER_NO' => (string)$purchase->member_srl,
            'PCD_PAY_TYPE' => substr($purchase->pay_method, 6), 'PCD_PAYER_ID' => 'PAYERSECRET', 'PCD_PAY_TOTAL' => (string)(int)$purchase->product_purchase_price,
            'PCD_PAY_TIME' => '20260102030405', 'PCD_PAY_CARDNAME' => '비씨카드', 'PCD_PAY_CARDNUM' => '9410-****-****-1234', 'PCD_PAY_CARDRECEIPT' => 'https://receipt.test/payple',
        ];
    }

    /** 페이플의 결제 목록에 있는, 전액 환불된 결제 */
    public static function paypleRefund(object $purchase, array $overrides = []): array
    {
        return $overrides + [
            'PCD_PAY_OID' => PurchaseStateService::getPgOrderId($purchase), 'PCD_CST_ID' => 'testcst', 'PCD_PAYER_NO' => (string)$purchase->member_srl, 'PCD_PAY_TYPE' => substr($purchase->pay_method, 6),
            'PCD_PAY_AMOUNT' => (string)(int)$purchase->product_purchase_price, 'PCD_PAY_TOTAL' => '0', 'PCD_PAY_STATE' => '승인취소완료', 'PCD_PAYER_ID' => 'PAYERSECRET',
        ];
    }

    public static function onPaypleRefundList(array $payments): void
    {
        self::onPaypleAuth();
        MockPgServer::on('POST', self::PAYPLE . 'PayChkActList.php', 200, ['PCD_PAY_RST' => 'success', 'PCD_PAY_CODE' => 'PCHK0000', 'PCD_DATA' => ['PCD_CONTENT' => $payments, 'PCD_HAS_MORE' => false]]);
    }

    public static function paypleRefundVars(object $purchase, array $vars = []): array
    {
        return $vars + ['PCD_PAY_OID' => PurchaseStateService::getPgOrderId($purchase), 'PCD_REFUND_TOTAL' => (string)(int)$purchase->product_purchase_price, 'PCD_PAY_RST' => 'success', 'PCD_PAY_CODE' => 'PAYC0000'];
    }
}
