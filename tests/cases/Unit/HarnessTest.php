<?php

namespace Rhymix\Modules\Hotopay\Tests\Cases\Unit;

use Rhymix\Modules\Hotopay\Tests\Lib\Fixture;
use Rhymix\Modules\Hotopay\Tests\Lib\MockPgServer;
use Rhymix\Modules\Hotopay\Tests\Lib\TestCase;

/**
 * 하네스 자체의 검증. 목 서버나 픽스처가 조용히 동작하지 않으면 나머지 테스트의 통과가 의미 없다.
 *
 * Copyright (c) Waterticket
 */
class HarnessTest extends TestCase
{
    public function testMockServerInterceptsRealPgHost(): void
    {
        MockPgServer::on('GET', 'api.tosspayments.com/v1/payments/pk1', 200, ['status' => 'DONE']);
        $response = (new \Toss())->getPaymentByPaymentKey('pk1');
        self::assertSame(0, $response->error);
        self::assertSame('DONE', $response->data->status ?? null);
        $requests = MockPgServer::requests();
        self::assertSame(1, count($requests));
        self::assertSame('Basic ' . base64_encode('test_sk_SECRETVALUE:'), $requests[0]->headers['authorization'] ?? null);
    }

    public function testMockServerFailureModes(): void
    {
        MockPgServer::on('GET', 'api.tosspayments.com/v1/payments/once', 200, ['status' => 'FIRST'], ['times' => 1]);
        MockPgServer::on('GET', 'api.tosspayments.com/v1/payments/once', 500, 'broken');
        MockPgServer::on('GET', 'api.tosspayments.com/v1/payments/drop', 200, [], ['drop' => true]);
        MockPgServer::on('GET', 'api.tosspayments.com/v1/payments/cut', 200, '{"status":', ['truncate' => true]);
        MockPgServer::on('GET', 'api.tosspayments.com/v1/payments/slow', 200, ['status' => 'DONE'], ['delay' => 0.3]);
        $toss = new \Toss();
        self::assertSame('FIRST', $toss->getPaymentByPaymentKey('once')->data->status ?? null);
        self::assertSame(500, $toss->getPaymentByPaymentKey('once')->http_code);
        self::assertSame(0, $toss->getPaymentByPaymentKey('drop')->http_code, '응답 없이 끊긴 연결');
        self::assertSame(null, $toss->getPaymentByPaymentKey('cut')->data, '본문을 받다가 끊긴 연결');
        $start = microtime(true);
        self::assertSame('DONE', $toss->getPaymentByPaymentKey('slow')->data->status ?? null);
        self::assertTrue(microtime(true) - $start >= 0.3, '응답을 지연시켜야 합니다');
    }

    public function testHungWorkerIsKilled(): void
    {
        $start = microtime(true);
        self::assertThrows(\RuntimeException::class, fn() => Fixture::runParallel([['action' => 'sleep', 'seconds' => 30]], 2));
        self::assertTrue(microtime(true) - $start < 10, '제한 시간이 지나면 워커가 끝나기를 기다리지 않는다');
    }

    public function testAdminMemberExists(): void
    {
        self::assertSame('Y', \MemberModel::getMemberInfoByMemberSrl(Fixture::adminSrl())->is_admin ?? null, '관리자 알림을 받을 최고관리자가 있어야 합니다');
    }

    public function testFixtureRoundTrip(): void
    {
        $member = Fixture::member(500);
        $purchase = Fixture::purchase($member, ['product_purchase_price' => 3000]);
        self::assertSame('PENDING', $purchase->pay_status);
        self::assertSame('toss', $purchase->pay_pg);
        self::assertSame(500, Fixture::point($member));
        $result = Fixture::runWorker(['action' => 'activate', 'purchase_srl' => (int)$purchase->purchase_srl]);
        self::assertSame('', $result->error);
        self::assertSame('DONE', Fixture::status($purchase));
        self::assertSame(1, count(Fixture::messagesTo($member)), '구매자 알림');
    }
}
