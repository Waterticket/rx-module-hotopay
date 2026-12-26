<?php

namespace Rhymix\Modules\Hotopay\Tests\Cases\Integration;

use HotopayLib\Currency\driver\Exchangeratehost;
use HotopayLib\Currency\driver\Fixer;
use HotopayLib\Currency\driver\Hotoapi;
use Rhymix\Framework\Debug;
use Rhymix\Modules\Hotopay\Tests\Lib\Fixture;
use Rhymix\Modules\Hotopay\Tests\Lib\MockPgServer;
use Rhymix\Modules\Hotopay\Tests\Lib\Pg;
use Rhymix\Modules\Hotopay\Tests\Lib\TestCase;

/**
 * lib/의 PG 클라이언트가 실제로 보내는 HTTP 요청과 응답 처리
 *
 * Copyright (c) Waterticket
 */
class HttpPgClientTest extends TestCase
{
    private const TOKENS = ['test_sk_SECRETVALUE', 'paypal-SECRETVALUE', 'kakao-SECRETVALUE', 'iamport-SECRETVALUE', 'payple-SECRETVALUE', 'PAYPALTOKEN', 'IAMPORTTOKEN'];

    private \Paypal $_paypal;
    private \Iamport $_iamport;

    public function setUp(): void
    {
        parent::setUp();
        // 이전 테스트에서 발급받은 토큰을 재사용하지 않게 한다.
        $this->_paypal = new \Paypal();
        $this->_paypal->clearAccessToken();
        $this->_iamport = new \Iamport();
        $this->_iamport->clearAccessToken();
        ob_start();
    }

    public function tearDown(): void
    {
        // 웹훅 응답이나 화면에 섞여 나가지 않도록, PG 클라이언트는 아무것도 출력하지 않아야 한다.
        self::assertSame('', ob_get_clean(), 'PG 클라이언트의 출력');
        $log = Fixture::errorLog() . print_r(Debug::getEntries(), true);
        foreach (self::TOKENS as $token)
        {
            self::assertNotContains($token, $log, '로그에 남은 비밀 값');
        }
        parent::tearDown();
    }

    // ---- 토스페이먼츠 ----

    public function testTossPathKeys(): void
    {
        $toss = new \Toss();
        foreach (['', '.', '..', 'a b', "a\nb", '한글', str_repeat('a', 201)] as $key)
        {
            foreach ([$toss->getPaymentByPaymentKey($key), $toss->cancelPaymentByPaymentKey($key, []), $toss->acceptOrder(1, $key)] as $response)
            {
                self::assertSame([-1, 400, 'INVALID_REQUEST'], [$response->error, $response->http_code, $response->data->code], json_encode($key));
            }
        }
        foreach ([null, ['a'], 1] as $key)
        {
            self::assertSame(-1, $toss->cancelPaymentByPaymentKey($key, [])->error);
        }
        self::assertSame([], MockPgServer::requests(), '올바르지 않은 키로는 요청하지 않는다');

        // 경로를 벗어나는 문자는 인코딩하여 paymentKey 자리에만 들어가게 한다.
        MockPgServer::on('GET', '#^api\.tosspayments\.com/v1/payments/[^/?]+$#', 200, ['status' => 'DONE']);
        MockPgServer::on('POST', '#^api\.tosspayments\.com/v1/payments/[^/?]+/cancel$#', 200, ['status' => 'CANCELED']);
        foreach (['../../v1/billing', 'pk?cancel=1', 'pk#x', 'pk/cancel', '%2e%2e%2f'] as $key)
        {
            self::assertSame([0, 0], [$toss->getPaymentByPaymentKey($key)->error, $toss->cancelPaymentByPaymentKey($key, [])->error], $key);
            $requests = array_slice(MockPgServer::requests(), -2);
            self::assertSame([Pg::TOSS . rawurlencode($key), Pg::TOSS . rawurlencode($key) . '/cancel'], array_column($requests, 'url'));
            self::assertSame(['', ''], array_map(fn($request) => (string)$request->query, $requests));
        }
    }

    public function testTossResponses(): void
    {
        $toss = new \Toss();
        $purchase = Fixture::purchase(Fixture::member(), ['product_purchase_price' => 12345]);
        foreach (['200' => [200, ['status' => 'DONE'], [], 0, 200], '400' => [400, ['code' => 'X', 'message' => '오류'], [], -1, 400], '500' => [500, 'Internal Server Error', [], -1, 500],
            '깨진 JSON' => [200, '{"status":', [], -1, 200], '연결 끊김' => [200, '', ['drop' => true], -1, 0]] as $name => [$status, $body, $options, $error, $httpCode])
        {
            MockPgServer::reset();
            MockPgServer::on('GET', Pg::TOSS . 'pk', $status, $body, $options);
            MockPgServer::on('POST', Pg::TOSS . 'pk', $status, $body, $options);
            $response = $toss->getPaymentByPaymentKey('pk');
            self::assertSame([$error, $httpCode], [$response->error, $response->http_code], $name);
            self::assertSame($httpCode, $toss->acceptOrder((int)$purchase->purchase_srl, 'pk')->http_code, $name);
            $request = MockPgServer::requests('', 'POST')[0];
            self::assertSame(['orderId' => Pg::orderId($purchase), 'amount' => 12345], ['orderId' => $request->json->orderId, 'amount' => (int)$request->json->amount]);
            self::assertSame('Basic ' . base64_encode('test_sk_SECRETVALUE:'), $request->headers['authorization']);
        }
    }

    public function testTossRefundOfCanceledPayment(): void
    {
        $member = Fixture::member();
        $already = ['code' => 'ALREADY_CANCELED_PAYMENT', 'message' => '이미 취소된 결제입니다.'];
        $oneTime = Fixture::purchase($member, ['pay_status' => 'DONE', 'pay_data' => '{"paymentKey":"pk1"}']);
        MockPgServer::on('POST', Pg::TOSS . 'pk1/cancel', 400, $already);
        MockPgServer::on('GET', Pg::TOSS . 'pk1', 200, ['status' => 'CANCELED', 'paymentKey' => 'pk1'], ['times' => 1]);
        $response = (new \Toss())->cancelOrder((int)$oneTime->purchase_srl, '사유');
        self::assertSame([0, 'CANCELED'], [$response->error, $response->data[0]->status], '실제 결제 정보를 저장한다');

        // 이전 환불에서 첫 번째 결제만 취소되고 중단된 정기결제
        $billing = Fixture::purchase($member, ['is_billing' => 'Y', 'product_purchase_price' => 3000, 'pay_status' => 'REFUNDING', 'pay_data' => json_encode([['paymentKey' => 'b1', 'totalAmount' => 1000], ['paymentKey' => 'b2', 'totalAmount' => 2000]])]);
        MockPgServer::on('POST', Pg::TOSS . 'b1/cancel', 400, $already);
        MockPgServer::on('GET', Pg::TOSS . 'b1', 500);
        MockPgServer::on('POST', Pg::TOSS . 'b2/cancel', 200, ['status' => 'CANCELED'], ['times' => 1]);
        $response = (new \Toss(true))->cancelOrder((int)$billing->purchase_srl, '사유');
        self::assertSame([0, 'ALREADY_CANCELED_PAYMENT', 'CANCELED'], [$response->error, $response->data[0]->code, $response->data[1]->status], '나머지 결제도 취소한다');
        self::assertSame(2000, MockPgServer::requests(Pg::TOSS . 'b2/cancel')[0]->json->cancelAmount);

        // 하나라도 취소하지 못하면 환불 실패로 본다.
        MockPgServer::on('POST', Pg::TOSS . 'b2/cancel', 403, ['code' => 'FORBIDDEN', 'message' => '취소 불가']);
        $response = (new \Toss(true))->cancelOrder((int)$billing->purchase_srl, '사유');
        self::assertSame([-1, 403, '취소 불가'], [$response->error, $response->http_code, $response->message]);
        $empty = Fixture::purchase($member, ['is_billing' => 'Y', 'pay_status' => 'DONE', 'pay_data' => '[]']);
        self::assertSame(-1, (new \Toss(true))->cancelOrder((int)$empty->purchase_srl, '사유')->error, '취소할 결제가 없으면 성공이 아니다');
    }

    public function testTossBillingUnknownResults(): void
    {
        $member = Fixture::member();
        $keyIdx = Fixture::billingKey($member, ['key' => 'key/with?chars']);
        $subscription = (object)['billing_key_idx' => $keyIdx, 'member_srl' => $member, 'price' => 1000, 'item_name' => '상품'];
        $url = Pg::TOSS_BILLING . rawurlencode('key/with?chars');
        foreach ([[200, ['status' => 'DONE'], false], [200, ['status' => 'IN_PROGRESS'], true], [400, ['code' => 'REJECT'], false], [400, ['code' => 'DUPLICATED_ORDER_ID'], true], [409, ['code' => 'X'], true], [429, ['code' => 'X'], true], [500, ['code' => 'X'], true], [200, '{', true]] as [$status, $body, $isUnknown])
        {
            MockPgServer::reset();
            MockPgServer::on('POST', $url, $status, $body);
            self::assertSame($isUnknown, (new \Toss(true))->requestBilling($subscription)->get('is_unknown'), $status . ' ' . json_encode($body));
        }
        // 주문번호로 조회했을 때 금액이 다르면 다른 결제이다.
        $subscription->pg_order_id = 'HTR1D20260101';
        MockPgServer::on('GET', Pg::TOSS . 'orders/HTR1D20260101', 200, ['status' => 'DONE', 'orderId' => 'HTR1D20260101', 'totalAmount' => 1]);
        self::assertTrue((new \Toss(true))->requestBilling($subscription)->get('is_unknown'));
    }

    public function testTossBillingSendsCustomer(): void
    {
        $member = Fixture::member(0, ['user_name' => '홍길동', 'email_address' => 'hptest_buyer@test.invalid']);
        $keyIdx = Fixture::billingKey($member);
        MockPgServer::on('POST', Pg::TOSS_BILLING . 'BILLINGKEY' . $keyIdx, 200, ['status' => 'DONE', 'paymentKey' => 'p1']);
        self::assertSame(0, (new \Toss(true))->requestBilling((object)['billing_key_idx' => $keyIdx, 'member_srl' => $member, 'price' => 1000, 'item_name' => '상품'])->error);
        $request = MockPgServer::requests(Pg::TOSS_BILLING . 'BILLINGKEY' . $keyIdx)[0]->json;
        self::assertSame(['hptest_buyer@test.invalid', '홍길동', 'HTMEMBER' . $member], [$request->customerEmail, $request->customerName, $request->customerKey]);

        // 탈퇴한 회원. PHP 경고가 나면 러너가 실패로 센다.
        (new \Toss(true))->requestBilling((object)['billing_key_idx' => $keyIdx, 'member_srl' => 999999999, 'price' => 1000, 'item_name' => '상품']);
        $request = MockPgServer::requests(Pg::TOSS_BILLING . 'BILLINGKEY' . $keyIdx)[1]->json;
        self::assertSame(['', ''], [$request->customerEmail, $request->customerName]);
    }

    // ---- PayPal ----

    private static function _paypalOrderRequest(): object
    {
        return (object)['purchase' => (object)['currency_code' => 'USD', 'total' => '10.00'], 'items' => [(object)['name' => '상품', 'description' => '설명', 'count' => 1, 'value' => '10.00']]];
    }

    public function testPaypalCreateOrder(): void
    {
        Pg::onPaypalToken();
        MockPgServer::on('POST', 'api-m.paypal.com/v2/checkout/orders', 201, ['id' => 'ORDER1', 'status' => 'CREATED', 'links' => [['rel' => 'approve', 'href' => 'https://paypal.test/a']]], ['times' => 1]);
        $order = $this->_paypal->createOrder(self::_paypalOrderRequest(), 1234);
        self::assertSame(['ORDER1', 'https://paypal.test/a'], [$order->id, $order->links->approve->href]);
        $request = MockPgServer::requests('api-m.paypal.com/v2/checkout/orders')[0];
        self::assertSame(['HT1234', '10.00', 'USD', 'Bearer PAYPALTOKEN'], [$request->json->purchase_units[0]->custom_id, $request->json->purchase_units[0]->amount->value, $request->json->purchase_units[0]->amount->currency_code, $request->headers['authorization']]);

        foreach ([[422, ['name' => 'ERROR']], [500, 'error'], [201, '{'], [201, []]] as [$status, $body])
        {
            MockPgServer::on('POST', 'api-m.paypal.com/v2/checkout/orders', $status, $body, ['times' => 1]);
            $order = $this->_paypal->createOrder(self::_paypalOrderRequest(), 1234);
            self::assertTrue(empty($order->id) && empty((array)($order->links ?? [])), "실패한 응답 {$status}");
        }
        self::assertSame(1, count(MockPgServer::requests('api-m.paypal.com/v1/oauth2/token')), '토큰은 만료될 때까지 재사용한다');
    }

    public function testPaypalOrderIds(): void
    {
        Pg::onPaypalToken();
        foreach (['', '../ORDER1', 'ORDER1/capture', 'ORDER1?a=1', 'ORDER1#', "ORDER1\n", null, ['a']] as $id)
        {
            self::assertSame([null, null], [$this->_paypal->getOrderDetails($id), $this->_paypal->captureOrder($id)], json_encode($id));
            $this->_paypal->authorizeOrder($id);
        }
        self::assertSame([], MockPgServer::requests());
    }

    public function testPaypalCaptureHttpCode(): void
    {
        Pg::onPaypalToken();
        foreach ([[201, ['status' => 'COMPLETED'], [], 201], [422, ['name' => 'ORDER_NOT_APPROVED'], [], 422], [500, ['name' => 'ERROR'], [], 500], [201, '{', [], null], [500, 'error', [], null], [201, '', ['drop' => true], null]] as [$status, $body, $options, $expected])
        {
            MockPgServer::on('POST', Pg::PAYPAL . 'ORDER1/capture', $status, $body, $options + ['times' => 1]);
            self::assertSame($expected, $this->_paypal->captureOrder('ORDER1')->_http_code ?? null, $status . ' ' . json_encode($body));
        }
    }

    public function testPaypalTokenFailureIsNotCached(): void
    {
        foreach ([[401, ['error' => 'invalid_client']], [200, []], [200, '{'], [500, 'error']] as [$status, $body])
        {
            MockPgServer::on('POST', 'api-m.paypal.com/v1/oauth2/token', $status, $body, ['times' => 1]);
            self::assertSame('', $this->_paypal->getAccessToken());
        }
        Pg::onPaypalToken();
        self::assertSame('PAYPALTOKEN', $this->_paypal->getAccessToken());
    }

    /** 저장된 환불 링크가 변조되었을 때 액세스 토큰을 다른 서버로 보내면 안 된다. */
    public function testPaypalRefundHost(): void
    {
        $member = Fixture::member();
        Pg::onPaypalToken();
        $refund = function (string $link) use ($member) {
            $purchase = Fixture::purchase($member, ['pay_method' => 'paypal', 'pay_data' => json_encode(['purchase_units' => [['payments' => ['captures' => [['links' => [['rel' => 'refund', 'href' => $link]]]]]]]])]);
            return $this->_paypal->cancelOrder((int)$purchase->purchase_srl, '사유');
        };
        foreach (['http://api.paypal.com/refund', 'https://evil.example.com/refund', 'https://api.paypal.com.evil.example.com/', 'https://api.paypal.com@evil.example.com/', 'https://user:pass@api.paypal.com/refund', 'https://api.paypal.com:8443/', 'https://evil.example.com/#api.paypal.com', '//evil.example.com/', 'file:///etc/passwd'] as $link)
        {
            self::assertError($refund($link), '환불 링크가 올바르지 않습니다', $link);
        }
        self::assertError($refund(''), '환불 링크');
        self::assertSame([], MockPgServer::requests(), '토큰도 발급받지 않는다');

        foreach (['api.paypal.com', 'api-m.paypal.com'] as $host)
        {
            MockPgServer::on('POST', $host . '/v2/payments/captures/C1/refund', 201, ['status' => 'COMPLETED'], ['times' => 1]);
            self::assertSame(0, $refund("https://{$host}/v2/payments/captures/C1/refund")->error, $host);
        }
        MockPgServer::on('POST', 'api.paypal.com/v2/payments/captures/C1/refund', 422, ['name' => 'CAPTURE_FULLY_REFUNDED']);
        self::assertSame(-1, $refund('https://api.paypal.com/v2/payments/captures/C1/refund')->error);
    }

    // ---- 돌아올 주소 ----

    /** Host 헤더를 위조하여 결제 결과가 다른 사이트로 전달되게 하는 공격 */
    public function testCallbackUrlsIgnoreHostHeader(): void
    {
        $purchase = Fixture::purchase(Fixture::member(), ['pay_method' => 'kakaopay']);
        Pg::onPaypalToken();
        MockPgServer::on('POST', 'api-m.paypal.com/v2/checkout/orders', 201, ['id' => 'ORDER1']);
        MockPgServer::on('POST', Pg::KAKAO . 'ready', 200, ['tid' => 'T1']);
        $host = $_SERVER['HTTP_HOST'];
        $_SERVER['HTTP_HOST'] = 'evil.example.com';
        try
        {
            $this->_paypal->createOrder(self::_paypalOrderRequest(), 1234);
            (new \KakaoPay())->createOrder($purchase, (int)$purchase->purchase_srl, 'user');
        }
        finally
        {
            $_SERVER['HTTP_HOST'] = $host;
        }

        $paypal = MockPgServer::requests('api-m.paypal.com/v2/checkout/orders')[0]->json->application_context;
        $kakao = MockPgServer::requests(Pg::KAKAO . 'ready')[0]->form;
        // 결제창은 HTTPS 주소로만 돌아온다.
        $base = preg_replace('#^http://#', 'https://', rtrim(\Context::getDefaultUrl(), '/'));
        self::assertSame([$base . '/hotopay/payStatus/paypal/success/HT1234', $base . '/hotopay/payStatus/paypal/fail/HT1234'], [$paypal->return_url, $paypal->cancel_url]);
        foreach (['approval_url' => 'success', 'cancel_url' => 'cancel', 'fail_url' => 'fail'] as $name => $status)
        {
            self::assertSame("{$base}/hotopay/payStatus/kakaopay/{$status}/" . Pg::orderId($purchase), $kakao[$name]);
        }
    }

    // ---- 카카오페이 ----

    public function testKakaoPayResponses(): void
    {
        $purchase = Fixture::purchase(Fixture::member(), ['pay_method' => 'kakaopay', 'pay_data' => Pg::kakaoPayData()]);
        $kakao = new \KakaoPay();
        foreach ([[200, ['tid' => 'T1'], [], 0, 200], [400, ['code' => -780, 'msg' => '한도 초과'], [], -1, 400], [500, 'error', [], -1, 500], [200, '{', [], 0, 200], [200, '', ['drop' => true], -1, 0]] as [$status, $body, $options, $error, $httpCode])
        {
            MockPgServer::reset();
            MockPgServer::on('POST', Pg::KAKAO . 'ready', $status, $body, $options);
            MockPgServer::on('POST', Pg::KAKAO . 'approve', $status, $body, $options);
            foreach ([$kakao->createOrder($purchase, (int)$purchase->purchase_srl), $kakao->acceptOrder((int)$purchase->purchase_srl, 'TOKEN')] as $response)
            {
                self::assertSame([$error, $httpCode], [$response->error, $response->http_code], $status . ' ' . json_encode($body));
            }
            self::assertSame('KakaoAK kakao-SECRETVALUE', MockPgServer::requests()[0]->headers['authorization']);
        }
        self::assertSame(-1, $kakao->cancelOrder((int)$purchase->purchase_srl, '', -1)->error);
    }

    // ---- 아임포트 ----

    public function testIamport(): void
    {
        $purchase = Fixture::purchase(Fixture::member(), ['pay_method' => 'inic_card']);
        Pg::onIamport($purchase);
        self::assertSame('paid', $this->_iamport->getPaymentByImpUid('imp_' . $purchase->purchase_srl)->status);
        self::assertSame('Bearer IAMPORTTOKEN', MockPgServer::requests(Pg::IAMPORT . 'imp_' . $purchase->purchase_srl)[0]->headers['authorization']);
        $count = count(MockPgServer::requests());
        foreach (['', '../users/getToken', 'imp_1?x=1', 'imp_1#', 'imp 1', "imp_1\n", str_repeat('a', 65), null, ['imp_1']] as $impUid)
        {
            self::assertSame(null, $this->_iamport->getPaymentByImpUid($impUid), json_encode($impUid));
        }
        self::assertSame($count, count(MockPgServer::requests()));

        foreach ([[404, []], [500, 'error'], [200, '{'], [200, []]] as [$status, $body])
        {
            MockPgServer::on('GET', Pg::IAMPORT . 'imp_x', $status, $body, ['times' => 1]);
            self::assertSame(null, $this->_iamport->getPaymentByImpUid('imp_x'));
        }
        $this->_iamport->clearAccessToken();
        MockPgServer::reset();
        MockPgServer::on('POST', 'api.iamport.kr/users/getToken', 401, ['code' => -1]);
        self::assertSame(null, $this->_iamport->getPaymentByImpUid('imp_x'), '토큰이 없으면 조회하지 않는다');
        self::assertSame(1, count(MockPgServer::requests()));
    }

    // ---- 페이플 ----

    public function testPaypleRefundRequest(): void
    {
        $member = Fixture::member();
        $purchase = Fixture::purchase($member, ['pay_method' => 'paypl_card', 'pay_status' => 'DONE', 'product_purchase_price' => 5000, 'regdate' => mktime(12, 0, 0, 3, 4, 2026)]);
        Pg::onPaypleAuth();
        MockPgServer::on('POST', Pg::PAYPLE . 'PayAct.php', 200, ['PCD_PAY_RST' => 'success', 'PCD_PAY_CODE' => 'PAYC0000', 'PCD_PAY_MSG' => '환불'], ['times' => 1]);
        self::assertSame(0, (new \Payple())->cancelOrder((int)$purchase->purchase_srl, '사유')->error);
        $request = MockPgServer::requests(Pg::PAYPLE . 'PayAct.php')[0];
        self::assertSame([Pg::orderId($purchase), 20260304, 5000, 'payple-REFUNDSECRET', 'https://' . Fixture::config()->payple_referer_domain],
            [$request->json->PCD_PAY_OID, $request->json->PCD_PAY_DATE, (int)$request->json->PCD_REFUND_TOTAL, $request->json->PCD_REFUND_KEY, $request->headers['referer']]);
        self::assertSame('Y', MockPgServer::requests(Pg::PAYPLE . 'auth.php')[0]->json->PCD_PAYCANCEL_FLAG);

        foreach ([[200, ['PCD_PAY_RST' => 'error', 'PCD_PAY_MSG' => '환불 불가']], [200, ['PCD_PAY_RST' => 'success', 'PCD_PAY_CODE' => '0000']], [500, ['PCD_PAY_RST' => 'success', 'PCD_PAY_CODE' => 'PAYC0000']], [200, '{']] as [$status, $body])
        {
            MockPgServer::on('POST', Pg::PAYPLE . 'PayAct.php', $status, $body, ['times' => 1]);
            self::assertError((new \Payple())->cancelOrder((int)$purchase->purchase_srl, '사유'), '', json_encode($body));
        }

        // 정기결제 갱신 주문은 PG에 보낸 주문번호로 환불해야 한다.
        $renewal = Fixture::purchase($member, ['pay_method' => 'paypl_card', 'pay_status' => 'DONE', 'extra_vars' => serialize((object)['pg_order_id' => 'HTR9D20260101'])]);
        $orderId = \Rhymix\Modules\Hotopay\Services\PurchaseStateService::getPgOrderId($renewal);
        MockPgServer::on('POST', Pg::PAYPLE . 'PayAct.php', 200, ['PCD_PAY_RST' => 'success', 'PCD_PAY_CODE' => 'PAYC0000', 'PCD_PAY_MSG' => '환불']);
        (new \Payple())->cancelOrder((int)$renewal->purchase_srl, '사유');
        $requests = MockPgServer::requests(Pg::PAYPLE . 'PayAct.php');
        self::assertSame(['HTR9D20260101', 'HTR9D20260101'], [$orderId, end($requests)->json->PCD_PAY_OID]);
    }

    /** 자정을 넘겨 결제한 주문은 주문일이 아닌 승인일로 환불해야 한다. */
    public function testPaypleRefundUsesApprovalDate(): void
    {
        Pg::onPaypleAuth();
        MockPgServer::on('POST', Pg::PAYPLE . 'PayAct.php', 200, ['PCD_PAY_RST' => 'success', 'PCD_PAY_CODE' => 'PAYC0000', 'PCD_PAY_MSG' => '환불']);
        $order = fn(string $payData) => Fixture::purchase(Fixture::member(), ['pay_method' => 'paypl_card', 'is_billing' => 'Y', 'pay_status' => 'DONE', 'pay_data' => $payData, 'regdate' => mktime(23, 59, 0, 3, 4, 2026)]);
        $lastDate = function (): int {
            $requests = MockPgServer::requests(Pg::PAYPLE . 'PayAct.php');
            return end($requests)->json->PCD_PAY_DATE;
        };
        foreach ([
            '{"PCD_PAY_TIME":"20260305000100"}' => 20260305,
            '{"PCD_PAY_TIME":"2026-03-05 00:01:00"}' => 20260305,
            '[{"PCD_PAY_TIME":"20260305000100"}]' => 20260305,
            '' => 20260304,
            '{}' => 20260304,
            '[]' => 20260304,
            '{"PCD_PAY_TIME":"20261399"}' => 20260304,
        ] as $payData => $expected)
        {
            self::assertSame(0, (new \Payple())->cancelOrder((int)$order($payData)->purchase_srl, '사유')->error);
            self::assertSame($expected, $lastDate(), '저장된 데이터: ' . $payData);
        }

        // 정기결제 등록에 실패하면 승인 응답을 주문에 저장하기 전에 취소한다.
        $driver = \Rhymix\Modules\Hotopay\Drivers\PaymentGatewayRegistry::getByCode('payple');
        $output = Fixture::accessible(new \ReflectionMethod($driver, '_compensate'))->invoke($driver, new \Payple(), $order(Pg::payplePayData()), (object)['PCD_PAY_TIME' => '20260305000100'], []);
        self::assertSame([false, 20260305], [$output->data['compensation_failed'], $lastDate()]);
    }

    public function testPaypleRefundVerification(): void
    {
        $purchase = Fixture::purchase(Fixture::member(), ['pay_method' => 'paypl_card', 'pay_status' => 'DONE', 'pay_data' => '{"PCD_PAY_TIME":"20260102030405"}']);
        $list = Pg::PAYPLE . 'PayChkActList.php';
        $page = fn(array $payments, bool $hasMore, string $lastKey = '') => ['PCD_PAY_RST' => 'success', 'PCD_PAY_CODE' => 'PCHK0000', 'PCD_DATA' => ['PCD_CONTENT' => $payments, 'PCD_HAS_MORE' => $hasMore, 'PCD_LASTKEY' => $lastKey]];
        Pg::onPaypleAuth();
        MockPgServer::on('POST', $list, 200, $page([], true, 'K1'), ['times' => 1]);
        MockPgServer::on('POST', $list, 200, $page([Pg::paypleRefund($purchase)], false), ['times' => 1]);
        self::assertSame('승인취소완료', (new \Payple())->getVerifiedRefund($purchase)->PCD_PAY_STATE);
        $requests = MockPgServer::requests($list);
        self::assertSame(['20260102', '20260102', 'card', 'K1'], [$requests[0]->json->PCD_START_DATE, $requests[0]->json->PCD_END_DATE, $requests[0]->json->PCD_PAY_TYPE, $requests[1]->json->PCD_LASTKEY], '결제한 날짜의 목록을 다음 페이지까지 조회한다');

        MockPgServer::reset();
        Pg::onPaypleAuth();
        MockPgServer::on('POST', $list, 200, $page([], true, 'SAME'));
        self::assertThrows(\RuntimeException::class, fn() => (new \Payple())->getVerifiedRefund($purchase), '같은 페이지가 반복되면 중단한다');
        self::assertSame(2, count(MockPgServer::requests($list)));

        foreach (['', '{}', '{"PCD_PAY_TIME":"20261399"}', '{"PCD_PAY_TIME":"2026"}'] as $payData)
        {
            self::assertThrows(\RuntimeException::class, fn() => (new \Payple())->getVerifiedRefund((object)(['pay_data' => $payData] + (array)$purchase)), $payData);
        }
        foreach ([[500, 'error'], [200, '{'], [200, ['result' => 'error']], [302, []]] as [$status, $body])
        {
            MockPgServer::reset();
            MockPgServer::on('POST', Pg::PAYPLE . 'auth.php', $status, $body);
            self::assertThrows(\RuntimeException::class, fn() => (new \Payple())->getVerifiedRefund($purchase), "인증 실패 {$status}");
        }
    }

    public function testPaypleServerSelection(): void
    {
        MockPgServer::on('POST', 'cpay.payple.kr/php/auth.php', 200, ['result' => 'success', 'AuthKey' => 'LIVE']);
        Fixture::setConfig(['payple_server' => 'cpay']);
        self::assertSame('LIVE', (new \Payple())->getPartnerAuth()->data->AuthKey);
        Fixture::setConfig(['payple_referer_domain' => 'other.example.com']);
        self::assertThrows(\Exception::class, fn() => (new \Payple())->getPartnerAuth(), '등록한 도메인이 아닌 경우');
        Fixture::setConfig();
        new \Payple();
    }

    // ---- 환율 ----

    private static function _currencyDrivers(): array
    {
        return ['api.apilayer.com/fixer/latest' => new Fixer('RATEKEY'), 'api.exchangerate.host/latest' => new Exchangeratehost('RATE&KEY'), 'api.hoto.dev/exchange.json' => new Hotoapi()];
    }

    public function testCurrencyDrivers(): void
    {
        foreach (self::_currencyDrivers() as $url => $driver)
        {
            MockPgServer::on('GET', $url, 200, ['success' => true, 'base' => 'USD', 'rates' => ['KRW' => 1400.5, 'JPY' => 150]]);
            self::assertSame([
                ['base_currency' => 'USD', 'base_value' => 1, 'target_currency' => 'KRW', 'target_value' => 1400.5],
                ['base_currency' => 'USD', 'base_value' => 1, 'target_currency' => 'JPY', 'target_value' => 150],
            ], $driver->getLatestCurrency('USD', ['KRW', 'JPY']), $url);
            parse_str((string)MockPgServer::requests($url)[0]->query, $query);
            self::assertSame(['USD', 'KRW,JPY'], [$query['base'], $query['symbols']]);
        }
        self::assertSame('RATEKEY', MockPgServer::requests('api.apilayer.com/fixer/latest')[0]->headers['apikey']);
        parse_str(MockPgServer::requests('api.exchangerate.host/latest')[0]->query, $query);
        self::assertSame('RATE&KEY', $query['access_key'], '키를 인코딩하여 다른 인자를 덮어쓰지 않는다');
    }

    /** 0이나 음수인 환율이 저장되면 상품을 0달러에 결제할 수 있다. */
    public function testCurrencyDriversRejectInvalidRates(): void
    {
        foreach (self::_currencyDrivers() as $url => $driver)
        {
            foreach ([0, -1, 'abc', null, '', [1], true, '1e999', '0.0'] as $rate)
            {
                MockPgServer::reset();
                MockPgServer::on('GET', $url, 200, ['success' => true, 'base' => 'USD', 'rates' => ['JPY' => 150, 'KRW' => $rate]]);
                self::assertThrows(\Exception::class, fn() => $driver->getLatestCurrency(), $url . ' 환율 ' . json_encode($rate));
            }
            foreach ([[200, ['success' => false]], [200, ['success' => true, 'base' => 'USD', 'rates' => []]], [200, ['success' => true, 'rates' => ['KRW' => 1]]], [200, '{'], [401, []], [500, 'error']] as [$status, $body])
            {
                MockPgServer::reset();
                MockPgServer::on('GET', $url, $status, $body);
                self::assertThrows(\Exception::class, fn() => $driver->getLatestCurrency(), $url . ' ' . json_encode($body));
            }
        }
    }
}
