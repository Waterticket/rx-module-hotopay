<?php

namespace Rhymix\Modules\Hotopay\Tests\Cases\Integration;

use Rhymix\Modules\Hotopay\Tests\Lib\Fixture;
use Rhymix\Modules\Hotopay\Tests\Lib\MockPgServer;
use Rhymix\Modules\Hotopay\Tests\Lib\Pg;
use Rhymix\Modules\Hotopay\Tests\Lib\TestCase;

/**
 * 실제 프로세스 여러 개를 동시에 실행하여 중복 지급과 초과 판매를 확인한다.
 *
 * Copyright (c) Waterticket
 *
 * 한 프로세스에서 순서대로 호출하면 MySQL의 잠금이 걸리지 않아 경합을 재현할 수 없다.
 */
class ConcurrencyTest extends TestCase
{
    private const WORKERS = 8;

    private int $_member;
    private int $_group;
    private int $_product;
    private int $_option;

    public function setUp(): void
    {
        parent::setUp();
        $this->_member = Fixture::member(1000);
        $this->_group = Fixture::group();
        $this->_product = Fixture::product(['product_buyer_group' => $this->_group]);
        $this->_option = Fixture::option($this->_product, ['stock' => 5]);
    }

    private function _purchase(array $values = []): object
    {
        return Fixture::purchase($this->_member, $values + ['used_point' => 300, 'reward_point' => 50, 'pay_data' => '{"paymentKey":"pk1"}'], [[$this->_product, $this->_option, 2, 1000]]);
    }

    /** 성공했다고 응답한 워커와 실제로 상태를 바꾼 워커의 수 */
    private static function _count(array $results): array
    {
        foreach ($results as $result)
        {
            self::assertSame('', $result->error, '워커의 예외');
        }
        return [count(array_filter($results, fn($result) => $result->result->ok)), count(array_filter($results, fn($result) => $result->result->vars->changed ?? false))];
    }

    public function testConcurrentActivation(): void
    {
        Fixture::cartItem($this->_member, $this->_product, $this->_option, 2);
        $purchase = $this->_purchase();
        $results = Fixture::runParallel(array_fill(0, self::WORKERS, ['action' => 'activate', 'purchase_srl' => (int)$purchase->purchase_srl]));
        self::assertSame([self::WORKERS, 1], self::_count($results), '[성공 응답, 실제 지급]');
        self::assertSame(['DONE', 1050, 5, true], [Fixture::status($purchase), Fixture::point($this->_member), Fixture::stock($this->_option), Fixture::isInGroup($this->_member, $this->_group)], '포인트를 한 번만 적립한다');
        self::assertSame(1, count(Fixture::messagesTo($this->_member)), '알림도 한 번만 보낸다');
        self::assertSame(1, count(Fixture::query('SELECT group_srl FROM `member_group_member` WHERE member_srl = ? AND group_srl = ?', [$this->_member, $this->_group])));
    }

    public function testConcurrentFailure(): void
    {
        $purchase = $this->_purchase();
        $results = Fixture::runParallel(array_map(fn($i) => ['action' => 'fail', 'purchase_srl' => (int)$purchase->purchase_srl, 'status' => $i % 2 ? 'FAILED' : 'CANCELED'], range(1, self::WORKERS)));
        self::assertSame([self::WORKERS, 1], self::_count($results), '[성공 응답, 실제 반환]');
        self::assertSame([7, 1300], [Fixture::stock($this->_option), Fixture::point($this->_member)], '재고와 포인트를 한 번만 돌려준다');
    }

    public function testActivationVersusFailure(): void
    {
        for ($round = 0; $round < 3; $round++)
        {
            Fixture::update('hotopay_product_option', 'option_srl', $this->_option, ['stock' => 5]);
            \PointController::setPoint($this->_member, 1000);
            $purchase = $this->_purchase();
            $results = Fixture::runParallel(array_map(fn($i) => ['action' => $i % 2 ? 'activate' : 'fail', 'purchase_srl' => (int)$purchase->purchase_srl], range(1, self::WORKERS)));
            self::assertSame(1, self::_count($results)[1], '한 요청만 상태를 바꾼다');
            $isDone = Fixture::status($purchase) === 'DONE';
            self::assertSame($isDone ? ['DONE', 5, 1050] : ['FAILED', 7, 1300], [Fixture::status($purchase), Fixture::stock($this->_option), Fixture::point($this->_member)], '지급과 반환이 함께 일어나면 안 된다');
        }
    }

    public function testDuplicateReturnFromPg(): void
    {
        $purchase = $this->_purchase();
        MockPgServer::on('POST', Pg::TOSS . 'pay_' . $purchase->purchase_srl, 200, Pg::tossPayment($purchase), ['delay' => 0.3]);
        $results = Fixture::runParallel(array_fill(0, self::WORKERS, ['action' => 'payStatus', 'member_srl' => $this->_member, 'vars' => (array)Pg::tossVars($purchase)]));
        self::assertSame(1, self::_count($results)[0], '결제 완료 화면을 여러 번 열어도 한 번만 승인한다');
        self::assertSame(1, count(MockPgServer::requests()));
        self::assertSame(['DONE', 1050], [Fixture::status($purchase), Fixture::point($this->_member)]);
    }

    /** 재고 2개를 6명이 동시에 주문한다. */
    public function testStockIsNeverOversold(): void
    {
        Fixture::update('hotopay_product_option', 'option_srl', $this->_option, ['stock' => 2]);
        $members = array_map(fn() => Fixture::member(), range(1, 6));
        $vars = ['pay_method' => 'n_account', 'purchase_info' => [['product_srl' => $this->_product, 'option_srl' => $this->_option, 'quantity' => 1]]];
        $results = Fixture::runParallel(array_map(fn($member) => ['action' => 'createOrder', 'member_srl' => $member, 'vars' => $vars], $members));
        self::assertSame([2, 0], [self::_count($results)[0], Fixture::stock($this->_option)], '[주문 성공, 남은 재고]');
        self::assertSame(2, count(array_merge(...array_map([Fixture::class, 'purchasesOf'], $members))));
        foreach ($results as $result)
        {
            self::assertTrue($result->result->ok || strpos($result->result->message, '재고가 부족') !== false, $result->result->message);
        }
    }

    /** 1000점을 가진 회원이 600점을 사용하는 주문을 6개 동시에 보낸다. */
    public function testPointIsNeverDoubleSpent(): void
    {
        // 같은 옵션을 주문하면 재고 행의 잠금 때문에 차례로 처리되어 포인트 경합이 일어나지 않는다.
        $options = array_map(fn() => Fixture::option($this->_product, ['stock' => 1]), range(1, 6));
        $results = Fixture::runParallel(array_map(fn($option) => ['action' => 'createOrder', 'member_srl' => $this->_member, 'vars' => [
            'pay_method' => 'n_account', 'use_point' => '600', 'purchase_info' => [['product_srl' => $this->_product, 'option_srl' => $option, 'quantity' => 1]],
        ]], $options));
        self::assertSame([1, 400, 5], [self::_count($results)[0], Fixture::point($this->_member), array_sum(array_map([Fixture::class, 'stock'], $options))], '[주문 성공, 남은 포인트, 남은 재고]');
        self::assertSame(400, \PointModel::getPoint($this->_member), '캐시된 포인트');
    }

    /** 두 옵션을 서로 반대 순서로 주문해도 교착 상태에 빠지지 않아야 한다. */
    public function testOppositeItemOrderDoesNotDeadlock(): void
    {
        $second = Fixture::option($this->_product, ['stock' => 100]);
        Fixture::update('hotopay_product_option', 'option_srl', $this->_option, ['stock' => 100]);
        $items = [['product_srl' => $this->_product, 'option_srl' => $this->_option], ['product_srl' => $this->_product, 'option_srl' => $second]];
        $results = Fixture::runParallel(array_map(fn($i) => ['action' => 'createOrder', 'member_srl' => Fixture::member(), 'vars' => ['pay_method' => 'n_account', 'purchase_info' => $i % 2 ? $items : array_reverse($items)]], range(1, self::WORKERS)));
        self::assertSame(self::WORKERS, self::_count($results)[0]);
        self::assertSame([100 - self::WORKERS, 100 - self::WORKERS], [Fixture::stock($this->_option), Fixture::stock($second)]);
    }

    public function testConcurrentRefundRequestsPgOnce(): void
    {
        foreach (['DONE', 'REFUNDING'] as $status)
        {
            MockPgServer::reset();
            Fixture::update('hotopay_product_option', 'option_srl', $this->_option, ['stock' => 5]);
            \PointController::setPoint($this->_member, 1000);
            $purchase = $this->_purchase(['pay_status' => $status]);
            MockPgServer::on('POST', Pg::TOSS . 'pk1/cancel', 200, ['status' => 'CANCELED'], ['delay' => 0.3]);
            $results = Fixture::runParallel(array_fill(0, self::WORKERS, ['action' => 'cancel', 'purchase_srl' => (int)$purchase->purchase_srl]));
            self::assertSame([1, 1], [self::_count($results)[0], count(MockPgServer::requests())], $status . ' 주문의 [환불 성공, PG 요청]');
            self::assertSame(['REFUNDED', 7, 1250], [Fixture::status($purchase), Fixture::stock($this->_option), Fixture::point($this->_member)], $status . ' 주문');
        }
    }

    public function testDuplicateWebhooks(): void
    {
        $purchase = $this->_purchase(['pay_method' => 'v_account', 'pay_status' => 'WAITING_FOR_DEPOSIT', 'pay_data' => '{"secret":"ps_1","paymentKey":"pk1"}']);
        MockPgServer::on('GET', Pg::TOSS . 'pk1', 200, Pg::tossPayment($purchase));
        $results = Fixture::runParallel(array_fill(0, self::WORKERS, ['action' => 'webhook', 'event' => 'toss_deposit', 'vars' => ['orderId' => Pg::orderId($purchase), 'secret' => 'ps_1', 'status' => 'DONE']]));
        self::assertSame(self::WORKERS, self::_count($results)[0], '중복된 웹훅에도 성공으로 응답한다');
        self::assertSame(['DONE', 1050, 1], [Fixture::status($purchase), Fixture::point($this->_member), count(Fixture::messagesTo($this->_member))]);
    }
}
