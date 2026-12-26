<?php

namespace Rhymix\Modules\Hotopay\Tests\Cases\Integration;

use Rhymix\Modules\Hotopay\Services\PurchaseStateService;
use Rhymix\Modules\Hotopay\Tests\Lib\Fixture;
use Rhymix\Modules\Hotopay\Tests\Lib\License;
use Rhymix\Modules\Hotopay\Tests\Lib\MockPgServer;
use Rhymix\Modules\Hotopay\Tests\Lib\Pg;
use Rhymix\Modules\Hotopay\Tests\Lib\TestCase;

/**
 * 주문 상태 변경, 지급과 회수, 만료, 환불
 *
 * Copyright (c) Waterticket
 */
class StateMachineAndRefundTest extends TestCase
{
    private const STATUSES = ['PENDING', 'WAITING_FOR_DEPOSIT', 'DONE', 'FAILED', 'CANCELED', 'EXPIRED', 'REFUNDING', 'REFUNDED'];
    private const OPEN = ['PENDING', 'WAITING_FOR_DEPOSIT'];

    private PurchaseStateService $_service;
    private int $_member;
    private int $_group;
    private int $_product;
    private int $_option;

    public function setUp(): void
    {
        parent::setUp();
        $this->_service = new PurchaseStateService();
        $this->_member = Fixture::member(1000);
        $this->_group = Fixture::group();
        $this->_product = Fixture::product(['product_buyer_group' => $this->_group]);
        $this->_option = Fixture::option($this->_product, ['stock' => 5]);
    }

    /** 재고 2개와 포인트 300점을 사용한 주문. 적립 예정 포인트는 50점이다. */
    private function _purchase(string $status = 'PENDING', array $values = []): object
    {
        return Fixture::purchase($this->_member, $values + ['pay_status' => $status, 'pay_method' => 'n_account', 'used_point' => 300, 'reward_point' => 50, 'product_purchase_price' => 1700],
            [[$this->_product, $this->_option, 2, 2000]]);
    }

    private function _assertState(object $purchase, string $status, int $stock, int $point, bool $isInGroup, string $message): void
    {
        self::assertSame([$status, $stock, $point, $isInGroup], [Fixture::status($purchase), Fixture::stock($this->_option), Fixture::point($this->_member), Fixture::isInGroup($this->_member, $this->_group)],
            $message . ' — [상태, 재고, 포인트, 그룹]');
    }

    // ---- 상태 변경 ----

    public function testTransitionMatrix(): void
    {
        $actions = [
            'WAITING_FOR_DEPOSIT' => [fn($srl) => $this->_service->transitionToWaitingForDeposit($srl), ['PENDING']],
            'DONE' => [fn($srl) => $this->_service->activatePurchase($srl), self::OPEN],
            'FAILED' => [fn($srl) => $this->_service->failOrCancelPurchase($srl, 'FAILED'), self::OPEN],
            'CANCELED' => [fn($srl) => $this->_service->failOrCancelPurchase($srl, 'CANCELED'), self::OPEN],
            'EXPIRED' => [fn($srl) => $this->_service->expirePurchase($srl), self::OPEN],
            'REFUNDED' => [fn($srl) => $this->_service->refundPurchase($srl, null), ['DONE', 'REFUNDING']],
        ];
        foreach ($actions as $to => [$action, $allowed])
        {
            foreach (self::STATUSES as $from)
            {
                $purchase = $this->_purchase($from);
                $stock = Fixture::stock($this->_option);
                $point = Fixture::point($this->_member);
                $output = $action((int)$purchase->purchase_srl);
                $isAllowed = in_array($from, $allowed, true);
                self::assertSame($isAllowed ? $to : $from, Fixture::status($purchase), "{$from} → {$to}");
                self::assertSame($isAllowed, (bool)$output->get('changed'), "{$from} → {$to}의 changed");
                if (!$isAllowed)
                {
                    self::assertSame([$stock, $point], [Fixture::stock($this->_option), Fixture::point($this->_member)], "{$from} → {$to} 거부 시 재고와 포인트");
                }
            }
        }
        // H2: 종료된 주문은 완료할 수 없다. 이미 완료된 주문은 성공으로 응답하되 다시 지급하지 않는다.
        foreach (['FAILED', 'CANCELED', 'EXPIRED', 'REFUNDING', 'REFUNDED'] as $status)
        {
            self::assertError($this->_service->activatePurchase((int)$this->_purchase($status)->purchase_srl), '결제를 완료할 수 없는 주문 상태');
        }
        self::assertOk($this->_service->activatePurchase((int)$this->_purchase('DONE')->purchase_srl));
        foreach (['DONE', 'REFUNDED', 'PENDING', ''] as $status)
        {
            self::assertError($this->_service->failOrCancelPurchase((int)$this->_purchase()->purchase_srl, $status), 'msg_invalid_request', '종료 상태가 아닌 값');
        }
    }

    /** C3: 실패나 취소를 반복하여 포인트와 재고를 늘릴 수 없어야 한다. */
    public function testRepeatedFailReturnsOnce(): void
    {
        $purchase = $this->_purchase();
        $srl = (int)$purchase->purchase_srl;
        self::assertTrue($this->_service->failOrCancelPurchase($srl, 'FAILED', '{"code":"X"}')->get('changed'));
        $this->_assertState($purchase, 'FAILED', 7, 1300, false, '결제 실패');
        self::assertSame('{"code":"X"}', Fixture::purchaseRow($srl)->pay_data);
        foreach (['FAILED', 'CANCELED', 'EXPIRED', 'FAILED'] as $status)
        {
            self::assertFalse($this->_service->failOrCancelPurchase($srl, $status, '{}')->get('changed'));
        }
        $this->_service->expirePurchase($srl);
        $this->_assertState($purchase, 'FAILED', 7, 1300, false, '반복한 실패 처리');
        self::assertSame('{"code":"X"}', Fixture::purchaseRow($srl)->pay_data, '처음 저장한 결제 데이터를 유지한다');
    }

    /** H10: 지급은 한 번만 해야 한다. */
    public function testActivationIsIdempotent(): void
    {
        [$associate, $regular] = [Fixture::group(), Fixture::group()];
        Fixture::setConfig(['change_group_to_regular_when_pay' => 'Y', 'associate_group_srl' => $associate, 'regular_group_srl' => $regular]);
        \MemberController::addMemberToGroup($this->_member, $associate);
        Fixture::cartItem($this->_member, $this->_product, $this->_option, 2);
        $calls = ['before' => 0, 'after' => 0];
        foreach (array_keys($calls) as $position)
        {
            Fixture::onTrigger('hotopay.activePurchase', $position, function ($obj) use (&$calls, $position) {
                self::assertSame($this->_member, $obj->member_srl);
                $calls[$position]++;
            });
        }

        $purchase = $this->_purchase();
        for ($i = 0; $i < 3; $i++)
        {
            $output = \HotopayController::getInstance()->_ActivePurchase($purchase->purchase_srl);
            self::assertOk($output);
            self::assertSame($i === 0, $output->get('changed'));
        }
        $this->_assertState($purchase, 'DONE', 5, 1050, true, '결제 완료');
        self::assertSame([true, false], [Fixture::isInGroup($this->_member, $regular), Fixture::isInGroup($this->_member, $associate)], '준회원 그룹에서 정회원 그룹으로 옮긴다');
        self::assertSame(['before' => 1, 'after' => 1], $calls);
        self::assertSame([], \HotopayModel::getCartItems($this->_member));
        self::assertSame(1, count(Fixture::messagesTo($this->_member)));
    }

    public function testRewardPointRequiresLicense(): void
    {
        Fixture::setConfig(['hotopay_license_key' => License::issue(null, '-1 day')]);
        $purchase = $this->_purchase();
        self::assertOk($this->_service->activatePurchase((int)$purchase->purchase_srl));
        $this->_assertState($purchase, 'DONE', 5, 1000, true, '라이선스가 만료된 사이트');
    }

    public function testMissingPurchase(): void
    {
        foreach ([fn() => $this->_service->activatePurchase(999999999), fn() => $this->_service->failOrCancelPurchase(999999999), fn() => $this->_service->refundPurchase(999999999)] as $action)
        {
            self::assertError($action(), '결제 데이터가 존재하지 않습니다');
        }
        self::assertError($this->_service->cancelPurchase(999999999), 'member_srl을 찾을 수 없습니다');
    }

    // ---- 지급 실패 ----

    public function testFailureDuringFulfilmentRollsBack(): void
    {
        foreach ([
            '앞 트리거의 오류' => ['hotopay.activePurchase', fn() => new \BaseObject(-1, '실패')],
            '앞 트리거의 예외' => ['hotopay.activePurchase', function () { throw new \RuntimeException('실패'); }],
            '포인트 지급 실패' => ['point.setPoint', fn() => new \BaseObject(-1, '실패')],
            '끝내지 않은 트랜잭션' => ['point.setPoint', function () { \DB::getInstance()->begin(); \DB::getInstance()->begin(); return new \BaseObject(-1, '실패'); }],
            'DB 오류' => ['hotopay.activePurchase', fn() => \DB::getInstance()->query('SELECT * FROM hotopay_no_such_table WHERE id = ?', [1])],
        ] as $name => [$trigger, $callback])
        {
            Fixture::reset();
            Fixture::onTrigger($trigger, 'before', $callback);
            $purchase = $this->_purchase();
            self::assertFalse($this->_service->activatePurchase((int)$purchase->purchase_srl, -1, 'https://receipt.test/')->toBool(), $name);
            $this->_assertState($purchase, 'PENDING', 5, 1000, false, $name);
            self::assertSame(['', 0], [(string)Fixture::purchaseRow((int)$purchase->purchase_srl)->receipt_url, \DB::getInstance()->getTransactionLevel()], $name);
            self::assertSame(1000, \PointModel::getPoint($this->_member), $name . ' 뒤 포인트 캐시');

            // 원인이 해결되면 다시 완료할 수 있어야 한다.
            Fixture::reset();
            self::assertOk($this->_service->activatePurchase((int)$purchase->purchase_srl), $name . ' 후 재시도');
            $this->_service->refundPurchase((int)$purchase->purchase_srl, null);
            Fixture::update('hotopay_product_option', 'option_srl', $this->_option, ['stock' => 5]);
            \PointController::setPoint($this->_member, 1000);
        }
    }

    public function testFailureDuringCancelRollsBack(): void
    {
        Fixture::onTrigger('point.setPoint', 'before', fn() => new \BaseObject(-1, '실패'));
        $purchase = $this->_purchase();
        self::assertError($this->_service->failOrCancelPurchase((int)$purchase->purchase_srl), '실패');
        $this->_assertState($purchase, 'PENDING', 5, 1000, false, '포인트를 돌려주지 못한 취소');
        $done = $this->_purchase('DONE');
        self::assertError($this->_service->refundPurchase((int)$done->purchase_srl), '실패');
        $this->_assertState($done, 'DONE', 5, 1000, false, '포인트를 돌려주지 못한 환불');
    }

    public function testNestedTransactions(): void
    {
        $db = \DB::getInstance();
        $purchase = $this->_purchase();
        $srl = (int)$purchase->purchase_srl;
        $touch = fn() => Fixture::update('hotopay_purchase', 'purchase_srl', $srl, ['title' => '바뀐 제목']);

        self::assertFalse($this->_service->runInTransaction($this->_member, function () use ($db, $touch) {
            $db->begin();
            $touch();
            throw new \RuntimeException('안쪽 begin() 뒤의 예외');
        })->toBool());
        self::assertSame(['테스트 상품', 0], [Fixture::purchaseRow($srl)->title, $db->getTransactionLevel()]);

        // 바깥에서 이미 트랜잭션을 시작했으면 그 단계까지만 되돌린다.
        $db->begin();
        $this->_service->runInTransaction($this->_member, function () use ($touch) { $touch(); return new \BaseObject(-1, '실패'); });
        self::assertSame(1, $db->getTransactionLevel());
        $db->rollback();

        self::assertOk($this->_service->runInTransaction($this->_member, function () use ($db, $touch) { $db->begin(); $touch(); return new \BaseObject(); }), '안쪽에서 끝내지 않은 begin()은 함께 저장한다');
        self::assertSame(['바뀐 제목', 0], [Fixture::purchaseRow($srl)->title, $db->getTransactionLevel()]);

        self::assertFalse($this->_service->runInTransaction($this->_member, function () use ($db) { $db->getHandle()->rollBack(); return new \BaseObject(); })->toBool(), 'DB가 이미 되돌린 트랜잭션을 성공으로 처리하지 않는다');
        self::assertSame(0, $db->getTransactionLevel());
        self::assertFalse($db->getHandle()->inTransaction());

        // 교착 상태처럼 PDO를 거치지 않고 DB가 스스로 트랜잭션을 끝낸 경우. PHP 7.4의 PDO::inTransaction()은 이를 알지 못한다.
        $end = function () use ($db) { $db->getHandle()->exec('ROLLBACK'); return new \BaseObject(); };
        self::assertFalse($this->_service->runInTransaction($this->_member, $end)->toBool(), 'DB가 스스로 되돌린 트랜잭션을 성공으로 처리하지 않는다');
        self::assertSame([0, false], [$db->getTransactionLevel(), $db->getHandle()->inTransaction()]);
        self::assertFalse($this->_service->runInTransaction($this->_member, fn() => $this->_service->runInTransaction($this->_member, $end))->toBool(), '안쪽에서 끝난 트랜잭션');
        self::assertSame([0, false], [$db->getTransactionLevel(), $db->getHandle()->inTransaction()]);
    }

    public function testCopyExtraInfoFailureKeepsOuterTransaction(): void
    {
        $db = \DB::getInstance();
        $source = (int)$this->_purchase()->purchase_srl;
        $target = (int)$this->_purchase()->purchase_srl;
        Fixture::purchaseExtraInfo($source, 'first', '1');
        self::assertOk(\HotopayModel::copyPurchaseExtraInfo($target, $source));
        self::assertSame(['first' => '1'], array_column(\HotopayModel::getPurchaseExtraInfo($target), 'value', 'key_name'));

        // 추가 정보는 읽을 수 있지만 시퀀스 테이블이 없어, 안쪽 트랜잭션을 시작한 뒤에 저장이 실패한다.
        $tempPrefix = Fixture::tempTable('hotopay_purchase_extra_info');
        $previous = Fixture::useTablePrefix($tempPrefix);
        Fixture::insert('hotopay_purchase_extra_info', ['info_srl' => 1, 'purchase_srl' => $source, 'key_name' => 'first', 'value' => '1', 'regdate' => date('Y-m-d H:i:s')]);
        Fixture::useTablePrefix($previous);

        $db->begin();
        Fixture::update('hotopay_purchase', 'purchase_srl', $source, ['title' => '바깥 변경']);
        Fixture::useTablePrefix($tempPrefix);
        try
        {
            self::assertThrows(\Rhymix\Framework\Exceptions\DBError::class, fn() => \HotopayModel::copyPurchaseExtraInfo($target, $source));
        }
        finally
        {
            Fixture::useTablePrefix($previous);
        }
        self::assertSame(1, $db->getTransactionLevel(), '안쪽의 실패가 바깥 트랜잭션을 끝내지 않는다');
        $db->rollback();
        self::assertSame('테스트 상품', Fixture::purchaseRow($source)->title);
    }

    public function testLockIsReentrantAndReleased(): void
    {
        $srl = (int)$this->_purchase()->purchase_srl;
        self::assertSame('inner', $this->_service->withPurchaseLock($srl, fn() => $this->_service->withPurchaseLock($srl, fn() => 'inner')));
        self::assertThrows(\LogicException::class, fn() => $this->_service->withPurchaseLock($srl, function () { throw new \LogicException('x'); }));
        $isFree = fn(string $name) => (int)Fixture::query('SELECT IS_FREE_LOCK(?) AS result', [$name])[0]->result;
        $name = PurchaseStateService::buildLockName('purchase', $srl);
        self::assertSame(1, $isFree($name), '예외가 발생해도 잠금을 해제한다');
        self::assertTrue(strlen(PurchaseStateService::buildLockName('subscription', PHP_INT_MAX)) <= 64, 'MySQL 잠금 이름의 최대 길이');
    }

    // ---- 만료 ----

    public function testPendingExpiryBoundary(): void
    {
        $seconds = (int)Fixture::config()->purchase_expire_seconds;
        $fresh = $this->_purchase('PENDING', ['regdate' => time() - $seconds + 30]);
        $old = $this->_purchase('PENDING', ['regdate' => time() - $seconds - 30]);
        $done = $this->_purchase('DONE', ['regdate' => time() - $seconds - 30]);
        $events = [];
        Fixture::onTrigger('hotopay.updatePurchaseStatus', 'after', function ($obj) use (&$events) { $events[] = [$obj->purchase_srl, $obj->pay_status]; });
        \HotopayModel::updateExpiredPurchaseStatus();
        \HotopayModel::updateExpiredPurchaseStatus();
        self::assertSame(['PENDING', 'EXPIRED', 'DONE'], array_map([Fixture::class, 'status'], [$fresh, $old, $done]));
        self::assertSame([7, 1300], [Fixture::stock($this->_option), Fixture::point($this->_member)], '만료된 주문 한 건만 한 번 반환한다');
        self::assertSame([[(int)$old->purchase_srl, 'EXPIRED']], $events);
    }

    public function testDepositDeadlines(): void
    {
        $longAgo = time() - 86400 * 30;
        $cases = [
            '토스 기한 전' => ['v_account', $longAgo, ['virtualAccount' => ['dueDate' => date('c', time() + 60)]], false],
            '토스 기한 후' => ['v_account', time() - 60, ['virtualAccount' => ['dueDate' => date('c', time() - 30)]], true],
            '아임포트 기한 전' => ['inic_vbank', $longAgo, ['vbank_date' => time() + 60], false],
            '아임포트 기한 후' => ['inic_vbank', time() - 60, ['vbank_date' => time() - 30], true],
            '무통장 72시간 전' => ['n_account', time() - 72 * 3600 + 60, ['depositor_name' => '김'], false],
            '무통장 72시간 후' => ['n_account', time() - 72 * 3600 - 60, ['depositor_name' => '김'], true],
            '잘못된 기한' => ['v_account', $longAgo, ['virtualAccount' => ['dueDate' => 'invalid']], true],
        ];
        $purchases = [];
        foreach ($cases as $name => [$method, $regdate, $payData])
        {
            $purchases[$name] = $this->_purchase('WAITING_FOR_DEPOSIT', ['pay_method' => $method, 'regdate' => $regdate, 'pay_data' => json_encode($payData)]);
        }
        \HotopayModel::updateExpiredPurchaseStatus();
        foreach ($cases as $name => [, , , $isExpired])
        {
            self::assertSame($isExpired ? 'EXPIRED' : 'WAITING_FOR_DEPOSIT', Fixture::status($purchases[$name]), $name);
        }
    }

    public function testExpirySkipsChangedPurchase(): void
    {
        // 만료 대상을 조회한 뒤 가상계좌가 발급되었거나 승인 결과를 알 수 없게 된 경우
        $waiting = $this->_purchase('WAITING_FOR_DEPOSIT');
        self::assertFalse($this->_service->expirePurchase((int)$waiting->purchase_srl, 'PENDING')->get('changed'));
        $unknown = $this->_purchase('PENDING', ['pay_data' => '{"approval_unknown":true}']);
        self::assertFalse($this->_service->expirePurchase((int)$unknown->purchase_srl, 'PENDING')->get('changed'));
        self::assertSame(['WAITING_FOR_DEPOSIT', 'PENDING', 5], [Fixture::status($waiting), Fixture::status($unknown), Fixture::stock($this->_option)]);
    }

    // ---- 환불 ----

    private function _tossPurchase(string $status = 'DONE', array $values = []): object
    {
        $purchase = $this->_purchase('PENDING', $values + ['pay_method' => 'card', 'pay_data' => '{"paymentKey":"pk1"}']);
        $this->_service->activatePurchase((int)$purchase->purchase_srl);
        Fixture::update('hotopay_purchase', 'purchase_srl', $purchase->purchase_srl, ['pay_status' => $status]);
        return Fixture::purchaseRow((int)$purchase->purchase_srl);
    }

    public function testFullRefund(): void
    {
        $purchase = $this->_tossPurchase();
        $this->_assertState($purchase, 'DONE', 5, 1050, true, '환불 전');
        $refunds = 0;
        Fixture::onTrigger('hotopay.refundPurchase', 'after', function () use (&$refunds) { $refunds++; });
        MockPgServer::on('POST', Pg::TOSS . 'pk1/cancel', 200, ['status' => 'CANCELED', 'paymentKey' => 'pk1']);
        self::assertOk($this->_service->cancelPurchase((int)$purchase->purchase_srl, '단순 변심'));
        $this->_assertState($purchase, 'REFUNDED', 7, 1300, false, '환불 후: 사용한 300점을 돌려주고 적립한 50점을 회수한다');
        $request = MockPgServer::requests()[0];
        self::assertSame(['단순 변심', false], [$request->json->cancelReason, isset($request->json->cancelAmount)]);
        self::assertContains('CANCELED', Fixture::purchaseRow((int)$purchase->purchase_srl)->pay_data);

        self::assertError($this->_service->cancelPurchase((int)$purchase->purchase_srl), '환불할 수 없는 주문 상태');
        self::assertFalse($this->_service->refundPurchase((int)$purchase->purchase_srl)->get('changed'));
        self::assertSame([1, 1, 7, 1300], [$refunds, count(MockPgServer::requests()), Fixture::stock($this->_option), Fixture::point($this->_member)]);
    }

    public function testPartialRefund(): void
    {
        $purchase = $this->_tossPurchase();
        MockPgServer::on('POST', Pg::TOSS . 'pk1/cancel', 200, ['status' => 'PARTIAL_CANCELED']);
        self::assertOk(\HotopayController::getInstance()->_CancelPurchase($purchase->purchase_srl, '', '500'));
        self::assertSame([500, 'Hotopay Refund'], [MockPgServer::requests()[0]->json->cancelAmount, MockPgServer::requests()[0]->json->cancelReason]);
        $this->_assertState($purchase, 'REFUNDED', 7, 1300, false, '일부만 환불해도 지급한 상품은 모두 회수한다');
    }

    public function testRefundAmountBounds(): void
    {
        $purchase = $this->_tossPurchase();
        foreach ([0, -2, 1701, PHP_INT_MAX, PHP_INT_MIN] as $amount)
        {
            self::assertError($this->_service->cancelPurchase((int)$purchase->purchase_srl, '', $amount), '환불 금액이 올바르지 않습니다', '금액 ' . $amount);
        }
        foreach (['', 'abc', '1.5', null, [1]] as $amount)
        {
            self::assertError(\HotopayController::getInstance()->_CancelPurchase($purchase->purchase_srl, '', $amount), '환불 금액이 올바르지 않습니다', '금액 ' . json_encode($amount));
        }
        self::assertSame(['DONE', []], [Fixture::status($purchase), MockPgServer::requests()]);
        MockPgServer::on('POST', Pg::TOSS . 'pk1/cancel', 200, ['status' => 'CANCELED']);
        self::assertOk($this->_service->cancelPurchase((int)$purchase->purchase_srl, '', 1700), '결제 금액 전체');
    }

    public function testRefundStatusGuard(): void
    {
        foreach (['PENDING', 'WAITING_FOR_DEPOSIT', 'FAILED', 'CANCELED', 'EXPIRED', 'REFUNDED'] as $status)
        {
            self::assertError($this->_service->cancelPurchase((int)$this->_purchase($status)->purchase_srl), '환불할 수 없는 주문 상태', $status);
        }
        // 이전 버전에서 저장한 APPROVED 주문은 PG에서 환불하지 못했을 때 원래 상태로 돌아가야 한다.
        $approved = $this->_tossPurchase('APPROVED');
        MockPgServer::on('POST', Pg::TOSS . 'pk1/cancel', 400, ['message' => '취소 기한 만료']);
        self::assertError($this->_service->cancelPurchase((int)$approved->purchase_srl), '취소 기한 만료');
        self::assertSame('APPROVED', Fixture::status($approved));
    }

    public function testPgRefundFailureRestoresStatus(): void
    {
        foreach (['거절' => [400, []], '서버 오류' => [500, []], '연결 끊김' => [200, ['drop' => true]]] as $name => [$status, $options])
        {
            MockPgServer::reset();
            $purchase = $this->_tossPurchase();
            $before = [Fixture::stock($this->_option), Fixture::point($this->_member)];
            MockPgServer::on('POST', Pg::TOSS . 'pk1/cancel', $status, ['message' => '오류'], $options);
            self::assertFalse($this->_service->cancelPurchase((int)$purchase->purchase_srl)->toBool(), $name);
            self::assertSame(['DONE', ...$before], [Fixture::status($purchase), Fixture::stock($this->_option), Fixture::point($this->_member)], $name);
        }
    }

    /** M3: 포인트로 전액 결제한 주문은 사용한 포인트만 한 번 돌려준다. */
    public function testPointRefund(): void
    {
        foreach ([-1, 0] as $amount)
        {
            \PointController::setPoint($this->_member, 1000);
            $stock = Fixture::stock($this->_option);
            $purchase = $this->_purchase('DONE', ['pay_method' => 'point', 'product_purchase_price' => 0, 'used_point' => 2000, 'reward_point' => 0]);
            self::assertOk($this->_service->cancelPurchase((int)$purchase->purchase_srl, '', $amount), '환불 금액 ' . $amount);
            $this->_assertState($purchase, 'REFUNDED', $stock + 2, 3000, false, '포인트 환불');
            self::assertError($this->_service->cancelPurchase((int)$purchase->purchase_srl, '', $amount));
            self::assertSame(3000, Fixture::point($this->_member));
        }
        self::assertError($this->_service->cancelPurchase((int)$this->_purchase('DONE', ['pay_method' => 'point', 'product_purchase_price' => 0])->purchase_srl, '', 1), '환불 금액이 올바르지');
    }

    public function testInterruptedRefundCanBeResumed(): void
    {
        // PG에서는 환불되었지만 서버가 중단되어 REFUNDING으로 남은 주문: PG는 이미 취소된 결제라고 응답한다.
        $purchase = $this->_tossPurchase('REFUNDING');
        MockPgServer::on('POST', Pg::TOSS . 'pk1/cancel', 400, ['code' => 'ALREADY_CANCELED_PAYMENT', 'message' => '이미 취소된 결제입니다.']);
        MockPgServer::on('GET', Pg::TOSS . 'pk1', 200, Pg::tossPayment($purchase, ['status' => 'CANCELED']));
        self::assertOk($this->_service->cancelPurchase((int)$purchase->purchase_srl), '관리자의 재시도');
        $this->_assertState($purchase, 'REFUNDED', 7, 1300, false, '재시도한 환불');

        // 재시도도 실패하면 REFUNDING을 유지한다. 결제 완료로 되돌리면 이미 환불된 주문의 상품을 계속 사용할 수 있다.
        MockPgServer::reset();
        MockPgServer::on('POST', Pg::TOSS . 'pk1/cancel', 500);
        $stuck = $this->_tossPurchase('REFUNDING');
        self::assertFalse($this->_service->cancelPurchase((int)$stuck->purchase_srl)->toBool());
        self::assertSame('REFUNDING', Fixture::status($stuck));
    }

    public function testInterruptedRefundCanBeFinishedByWebhook(): void
    {
        $service = new \Rhymix\Modules\Hotopay\Services\PaymentService();
        $toss = $this->_tossPurchase('REFUNDING');
        MockPgServer::on('GET', Pg::TOSS . 'pk1', 200, Pg::tossPayment($toss, ['status' => 'CANCELED']));
        self::assertOk($service->handleWebhook('toss_status', (object)['eventType' => 'PAYMENT_STATUS_CHANGED', 'data' => ['status' => 'CANCELED', 'orderId' => Pg::orderId($toss), 'totalAmount' => 1700, 'paymentKey' => 'pk1']], Fixture::config()));
        self::assertSame('REFUNDED', Fixture::status($toss));

        $payple = $this->_purchase('REFUNDING', ['pay_method' => 'paypl_card', 'pay_data' => '{"PCD_PAY_TIME":"20260102030405"}']);
        Pg::onPaypleRefundList([Pg::paypleRefund($payple)]);
        self::assertOk($service->handleWebhook('payple', (object)Pg::paypleRefundVars($payple), Fixture::config()));
        self::assertSame('REFUNDED', Fixture::status($payple));
    }

    /** 환불 트리거에서 같은 주문을 다시 환불하더라도 재시도로 보고 PG에 또 요청하면 안 된다. */
    public function testReentrantRefundIsRejected(): void
    {
        $purchase = $this->_tossPurchase();
        MockPgServer::on('POST', Pg::TOSS . 'pk1/cancel', 200, ['status' => 'CANCELED']);
        $inner = null;
        Fixture::onTrigger('point.setPoint', 'before', function () use ($purchase, &$inner) { $inner ??= $this->_service->cancelPurchase((int)$purchase->purchase_srl); });
        self::assertOk($this->_service->cancelPurchase((int)$purchase->purchase_srl));
        self::assertError($inner);
        self::assertSame(1, count(MockPgServer::requests()));
    }

    public function testRefundThatCannotBeRecordedIsReported(): void
    {
        $purchase = $this->_tossPurchase();
        MockPgServer::on('POST', Pg::TOSS . 'pk1/cancel', 200, ['status' => 'CANCELED']);
        Fixture::onTrigger('point.setPoint', 'before', fn() => new \BaseObject(-1, '포인트 오류'));
        self::assertError($this->_service->cancelPurchase((int)$purchase->purchase_srl), '포인트 오류');
        $this->_assertState($purchase, 'REFUNDING', 5, 1050, true, 'PG에서 환불되었으므로 DONE으로 되돌리지 않는다');
        self::assertSame(1, count(Fixture::adminAlerts((int)$purchase->purchase_srl)));
    }

    public function testRefundCancelsSubscription(): void
    {
        $keyIdx = Fixture::billingKey($this->_member);
        $subscription = Fixture::subscription($this->_member, $this->_product, $this->_option, $keyIdx);
        $other = Fixture::subscription($this->_member, $this->_product, $this->_option, $keyIdx);
        $purchase = $this->_purchase('DONE');
        \HotopayModel::updatePurchaseItemSubscriptionSrl((int)Fixture::items((int)$purchase->purchase_srl)[0]->item_srl, $subscription);
        self::assertOk($this->_service->cancelPurchase((int)$purchase->purchase_srl));
        self::assertSame([$subscription => 'CANCELED_REFUND', $other => 'ACTIVE'], array_column(Fixture::subscriptionsOf($this->_member), 'status', 'subscription_srl'));
    }

    public function testVirtualAccountRefundRequiresBankInfo(): void
    {
        $purchase = $this->_tossPurchase('DONE', ['pay_method' => 'v_account']);
        self::assertError($this->_service->cancelPurchase((int)$purchase->purchase_srl), '환불 계좌를 입력해주세요');
        self::assertSame('DONE', Fixture::status($purchase));
        MockPgServer::on('POST', Pg::TOSS . 'pk1/cancel', 200, ['status' => 'CANCELED']);
        self::assertOk($this->_service->cancelPurchase((int)$purchase->purchase_srl, '', -1, ['bank' => '88', 'accountNumber' => '123', 'holderName' => '김']));
        self::assertSame(['bank' => '88', 'accountNumber' => '123', 'holderName' => '김'], (array)MockPgServer::requests()[0]->json->refundReceiveAccount);
    }

    public function testInfiniteStockIsNotIncreased(): void
    {
        Fixture::update('hotopay_product_option', 'option_srl', $this->_option, ['infinity_stock' => 'Y']);
        $this->_service->failOrCancelPurchase((int)$this->_purchase()->purchase_srl);
        $this->_service->refundPurchase((int)$this->_purchase('DONE')->purchase_srl);
        self::assertSame(5, Fixture::stock($this->_option));
    }

    // ---- 관리자 화면 ----

    private function _changeStatus(object $purchase, string $status, array $vars = []): \BaseObject
    {
        Fixture::actAs(Fixture::adminSrl());
        Fixture::request($vars + ['purchase_srl' => $purchase->purchase_srl, 'status' => $status]);
        return \HotopayAdminController::getInstance()->procHotopayAdminPurchaseStatusChange() ?? new \BaseObject();
    }

    public function testAdminCancelUnpaidNeverRefunds(): void
    {
        foreach (['DONE', 'REFUNDING', 'REFUNDED', 'FAILED', 'CANCELED', 'EXPIRED'] as $status)
        {
            $purchase = $this->_purchase($status, ['pay_method' => 'card', 'pay_data' => '{"paymentKey":"pk1"}']);
            self::assertError($this->_changeStatus($purchase, 'CANCEL_UNPAID'), '이미 처리된 주문', $status);
            $this->_assertState($purchase, $status, 5, 1000, false, 'CANCEL_UNPAID ' . $status);
        }
        self::assertSame([], MockPgServer::requests());
        $unknown = $this->_purchase('PENDING', ['pay_data' => '{"approval_unknown":true}']);
        self::assertOk($this->_changeStatus($unknown, 'CANCEL_UNPAID'));
        $this->_assertState($unknown, 'CANCELED', 7, 1300, false, '승인 결과를 알 수 없던 주문을 미결제로 확인');
        self::assertOk($this->_changeStatus($this->_purchase('WAITING_FOR_DEPOSIT'), 'CANCEL_UNPAID'));
    }

    public function testAdminStatusChange(): void
    {
        $unknown = $this->_purchase('PENDING', ['pay_data' => '{"approval_unknown":true}']);
        self::assertOk($this->_changeStatus($unknown, 'DONE'), '관리자가 PG에서 결제를 확인한 주문');
        $this->_assertState($unknown, 'DONE', 5, 1050, true, '관리자의 결제 확정');
        self::assertOk($this->_changeStatus($unknown, 'CANCEL', ['cancel_amount' => '1700']));
        $this->_assertState($unknown, 'REFUNDED', 7, 1300, false, '관리자의 환불');
        self::assertError($this->_changeStatus($unknown, 'DONE'), '결제를 완료할 수 없는');

        $byId = $this->_purchase();
        self::assertOk($this->_changeStatus($byId, 'DONE', ['purchase_srl' => '', 'purchase_id' => PurchaseStateService::formatOrderId((int)$byId->purchase_srl)]), 'HT로 시작하는 주문번호');
        self::assertSame('DONE', Fixture::status($byId));
        self::assertError($this->_changeStatus((object)['purchase_srl' => 999999999], 'DONE'), 'msg_not_exist_data');
    }
}
