<?php

namespace Rhymix\Modules\Hotopay\Services;

use HotopayModel;
use MemberController;
use ModuleHandler;
use PointController;
use Rhymix\Modules\Hotopay\Drivers\PaymentGatewayRegistry;

/**
 * 주문 상태 변경과 그에 따른 지급/회수 처리
 *
 * 허용되는 상태 변경은 다음과 같다. 나머지 상태에서는 다시 변경할 수 없다.
 * - PENDING -> WAITING_FOR_DEPOSIT | DONE | FAILED | CANCELED | EXPIRED
 * - WAITING_FOR_DEPOSIT -> DONE | FAILED | CANCELED | EXPIRED
 * - DONE -> REFUNDING -> REFUNDED (PG 환불에 실패하면 REFUNDING -> DONE)
 *
 * 환불 도중 중단되어 REFUNDING으로 남은 주문은 관리자의 환불 재시도나 PG 웹훅으로 REFUNDED가 될 수 있다.
 *
 * 상태를 변경한 요청만 재고, 포인트, 그룹을 처리하므로 여러 요청이 동시에 들어와도 한 번만 처리된다.
 * 성공 응답의 changed 변수는 이 요청에서 상태가 변경되었는지를 나타낸다.
 */
class PurchaseStateService
{
    private const OPEN_STATUSES = ['PENDING', 'WAITING_FOR_DEPOSIT'];

    /** @var array<int, true> 현재 요청에서 잠근 주문 */
    private static array $_heldLocks = [];

    public static function formatOrderId(int $purchaseSrl): string
    {
        return 'HT' . str_pad((string)$purchaseSrl, 4, '0', STR_PAD_LEFT);
    }

    /**
     * 정기결제 갱신에 사용할 주문번호를 만든다.
     *
     * 같은 구독의 같은 결제 예정일에는 항상 같은 값이므로, 다시 요청해도 PG에서 같은 주문으로 인식한다.
     */
    public static function formatRenewalOrderId(int $subscriptionSrl, string $estiBillingDate): string
    {
        return sprintf('HTR%dD%s', $subscriptionSrl, date('Ymd', strtotime($estiBillingDate)));
    }

    /** 갱신 주문번호에서 구독 번호를 추출한다. 형식이 다르면 0을 반환한다. */
    public static function parseRenewalOrderId(string $orderId): int
    {
        return preg_match('/^HTR([0-9]{1,18})D[0-9]{8}$/D', $orderId, $matches) ? (int)$matches[1] : 0;
    }

    /**
     * 화면에 표시하는 주문번호(HT)나 PG에 전달한 UUID로 주문을 찾아 purchase_srl을 반환한다. 찾을 수 없으면 0을 반환한다.
     *
     * UUID를 사용하는 주문도 HT 번호로 찾을 수 있으므로, 결제를 승인하거나 웹훅을 처리할 때는 getPgOrderId()와 일치하는지 확인해야 한다.
     *
     * @param mixed $orderId
     */
    public static function findPurchaseSrl($orderId): int
    {
        if (!is_string($orderId))
        {
            return 0;
        }
        if (preg_match('/^HT[0-9]{4,18}$/D', $orderId))
        {
            $purchaseSrl = (int)substr($orderId, 2);
            return self::formatOrderId($purchaseSrl) === $orderId ? $purchaseSrl : 0;
        }
        if (!preg_match('/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/D', $orderId))
        {
            return 0;
        }

        $output = executeQuery('hotopay.getPurchaseByPgOrderId', ['pg_order_id' => $orderId]);
        if (!$output->toBool())
        {
            throw new \Rhymix\Framework\Exceptions\QueryError($output->getMessage());
        }
        return (int)($output->data->purchase_srl ?? 0);
    }

    /**
     * PG에 전달한 주문번호를 반환한다.
     *
     * 새 주문의 UUID와 정기결제 갱신 번호는 extra_vars에 저장되어 있다. 저장된 번호가 없는 이전 주문은 HT 번호를 사용한다.
     */
    public static function getPgOrderId(object $purchase): string
    {
        $extraVars = is_string($purchase->extra_vars ?? null) ? @unserialize($purchase->extra_vars, ['allowed_classes' => ['stdClass']]) : null;
        return $extraVars->pg_order_id ?? self::formatOrderId((int)$purchase->purchase_srl);
    }

    /** 같은 DB 서버를 사용하는 다른 사이트와 겹치지 않는 잠금 이름을 만든다. (MySQL 잠금 이름은 최대 64자) */
    public static function buildLockName(string $type, int $srl): string
    {
        return sprintf('hotopay_%s_%s_%d', $type, substr(sha1(config('db.master.database') . '.' . config('db.master.prefix')), 0, 16), $srl);
    }

    /**
     * 같은 주문을 동시에 처리하지 않도록 잠근 상태에서 콜백을 실행하고, 콜백의 반환값을 반환한다.
     *
     * 이미 현재 요청에서 잠근 주문이면 바로 실행한다. 잠글 수 없으면 콜백을 실행하지 않고 오류를 반환한다.
     *
     * @return mixed
     */
    public function withPurchaseLock(int $purchaseSrl, callable $callback, int $timeout = 10)
    {
        if (isset(self::$_heldLocks[$purchaseSrl]))
        {
            return $callback();
        }

        $db = \DB::getInstance();
        $lockName = self::buildLockName('purchase', $purchaseSrl);
        try
        {
            $stmt = $db->query('SELECT GET_LOCK(?, ?)', [$lockName, $timeout]);
            $isLocked = (int)$stmt->fetchColumn() === 1;
            $stmt->closeCursor();
        }
        catch (\Throwable $e)
        {
            error_log('[hotopay] GET_LOCK failed: ' . $e->getMessage());
            $isLocked = false;
        }
        if (!$isLocked)
        {
            return (new \BaseObject(-1, '다른 요청에서 이 주문을 처리하고 있습니다. 잠시 후 다시 시도해주세요.'))->setHttpStatusCode(503);
        }

        self::$_heldLocks[$purchaseSrl] = true;
        try
        {
            return $callback();
        }
        finally
        {
            unset(self::$_heldLocks[$purchaseSrl]);
            try
            {
                $db->query('SELECT RELEASE_LOCK(?)', [$lockName])->closeCursor();
            }
            catch (\Throwable $e)
            {
                // DB 연결이 끊어지면 잠금도 자동으로 해제된다.
            }
        }
    }

    /** 트랜잭션 단계가 $level이 될 때까지 되돌린다. 안쪽에서 begin()만 하고 끝내지 않은 트랜잭션도 함께 정리한다. */
    public static function rollbackToLevel(int $level): void
    {
        $db = \DB::getInstance();
        while ($db->getTransactionLevel() > $level)
        {
            try
            {
                $db->rollback();
            }
            catch (\Throwable $e)
            {
                // 교착 상태 등으로 DB가 트랜잭션을 이미 되돌렸으면 rollback()은 단계를 줄이지 못하고 예외를 던진다.
                // 이때 commit()은 DB에 아무 명령도 보내지 않고 단계만 줄인다.
                $db->commit();
            }
        }
    }

    /**
     * DB의 트랜잭션이 실제로 유지되고 있는지 확인한다.
     *
     * PHP 8.0 미만의 PDO::inTransaction()은 교착 상태 등으로 DB가 스스로 되돌린 트랜잭션을 알지 못한다.
     * 그래서 트랜잭션이 끝나면 함께 사라지는 저장점을 해제해 보고 판단한다.
     */
    private static function _isTransactionAlive(string $savepoint): bool
    {
        $db = \DB::getInstance();
        if (!$db->getHandle()->inTransaction())
        {
            return false;
        }
        if (PHP_VERSION_ID >= 80000)
        {
            return true;
        }
        $db->getHandle()->exec("RELEASE SAVEPOINT `{$savepoint}`");
        return !$db->isError();
    }

    /**
     * 트랜잭션 안에서 콜백을 실행한다. 콜백이 오류를 반환하거나 예외가 발생하면 모든 변경을 되돌린다.
     *
     * @param int $memberSrl 되돌릴 때 포인트와 그룹 캐시를 갱신할 회원 번호
     */
    public function runInTransaction(int $memberSrl, callable $callback): \BaseObject
    {
        $failure = new \BaseObject(-1, '주문을 처리하는 중 오류가 발생했습니다. 잠시 후 다시 시도해주세요.');
        $db = \DB::getInstance();
        // 버퍼를 사용하지 않는 이전 조회 결과가 남아 있으면 트랜잭션을 시작할 수 없으므로 먼저 정리한다.
        $db->query('SELECT 1')->closeCursor();
        $levelBefore = $db->getTransactionLevel();
        $db->begin();
        if ($db->isError())
        {
            self::rollbackToLevel($levelBefore);
            return $failure;
        }

        $savepoint = 'hotopay_level_' . $levelBefore;
        if (PHP_VERSION_ID < 80000)
        {
            // 바깥 트랜잭션이 이미 끝났으면 저장점이 바로 사라진다. 이때 콜백을 실행하면 변경을 되돌릴 수 없다.
            $db->getHandle()->exec("SAVEPOINT `{$savepoint}`");
            if (!self::_isTransactionAlive($savepoint))
            {
                self::rollbackToLevel($levelBefore);
                return $failure;
            }
            $db->getHandle()->exec("SAVEPOINT `{$savepoint}`");
        }

        try
        {
            $output = $callback();
        }
        catch (\Throwable $e)
        {
            error_log('[hotopay] transaction failed: ' . $e->getMessage());
            $output = $failure;
        }

        // 콜백이 성공했더라도 DB가 트랜잭션을 이미 되돌렸으면 저장된 내용이 없으므로 실패로 처리한다.
        if ($output->toBool() && !self::_isTransactionAlive($savepoint))
        {
            error_log('[hotopay] transaction was already closed before commit');
            $output = $failure;
        }
        if ($output->toBool())
        {
            while ($db->getTransactionLevel() > $levelBefore)
            {
                $db->commit();
            }
            return $db->isError() ? $failure : $output;
        }

        self::rollbackToLevel($levelBefore);
        \PointModel::getPoint($memberSrl, true);
        MemberController::clearMemberCache($memberSrl);
        return $output;
    }

    /** 현재 상태가 $fromStatuses 중 하나일 때만 상태를 변경하고, 변경 여부를 반환한다. */
    private function _transition(int $purchaseSrl, array $fromStatuses, string $toStatus, ?string $payDataJson = null): bool
    {
        return \DB::getInstance()->query(
            'UPDATE hotopay_purchase SET pay_status = ?, pay_data = COALESCE(?, pay_data) WHERE purchase_srl = ? AND pay_status IN ('
                . implode(', ', array_fill(0, count($fromStatuses), '?')) . ')',
            [$toStatus, $payDataJson, $purchaseSrl, ...$fromStatuses]
        )->rowCount() === 1;
    }

    private function _result(bool $isChanged): \BaseObject
    {
        $output = new \BaseObject();
        $output->add('changed', $isChanged);
        return $output;
    }

    private function _findPurchase(int $purchaseSrl): ?object
    {
        $purchase = HotopayModel::getPurchase($purchaseSrl);
        return empty($purchase->purchase_srl) ? null : $purchase;
    }

    /** @return int[] 주문한 상품에 설정된 구매자 그룹 */
    private function _getBuyerGroups(int $purchaseSrl): array
    {
        $products = HotopayModel::getProductsByPurchaseSrl($purchaseSrl);
        return is_array($products) ? array_values(array_filter(array_map('intval', array_column($products, 'product_buyer_group')))) : [];
    }

    /**
     * 결제를 완료 상태로 변경하고 구매자에게 상품을 지급한다. 이미 완료된 주문이면 아무 작업도 하지 않는다.
     *
     * @param int $memberSrl 하위 호환을 위해 유지하는 값. 지급 대상은 항상 주문한 회원이다.
     */
    public function activatePurchase(int $purchaseSrl, int $memberSrl = -1, ?string $receiptUrl = null): \BaseObject
    {
        return $this->withPurchaseLock($purchaseSrl, function() use ($purchaseSrl, $receiptUrl) {
            $purchase = $this->_findPurchase($purchaseSrl);
            if (!$purchase)
            {
                return new \BaseObject(-1, '결제 데이터가 존재하지 않습니다.');
            }

            $triggerObj = (object)['member_srl' => (int)$purchase->member_srl, 'purchase_srl' => $purchaseSrl];
            $output = $this->runInTransaction($triggerObj->member_srl, fn() => $this->_fulfill($purchase, $triggerObj, $receiptUrl));
            if (!$output->toBool())
            {
                return $output;
            }
            if (!$output->get('changed'))
            {
                return ($this->_findPurchase($purchaseSrl)->pay_status ?? null) === 'DONE' ? $output : new \BaseObject(-1, '결제를 완료할 수 없는 주문 상태입니다.');
            }

            MemberController::clearMemberCache($triggerObj->member_srl);
            try
            {
                \HotopayController::getInstance()->clearPurchasedCartItem($purchase);
            }
            catch (\Throwable $e)
            {
                error_log(sprintf('[hotopay] failed to clear cart for purchase #%d: %s', $purchaseSrl, $e->getMessage()));
            }
            (new NotificationService())->notify('DONE', $purchase, 'DONE');
            ModuleHandler::triggerCall('hotopay.activePurchase', 'after', $triggerObj);

            return $output;
        });
    }

    /** 완료 상태로 변경한 뒤 영수증, 그룹, 적립 포인트를 처리한다. 트랜잭션 안에서 호출해야 한다. */
    private function _fulfill(object $purchase, object $triggerObj, ?string $receiptUrl): \BaseObject
    {
        if (!$this->_transition((int)$purchase->purchase_srl, self::OPEN_STATUSES, 'DONE'))
        {
            return $this->_result(false);
        }

        $output = ModuleHandler::triggerCall('hotopay.activePurchase', 'before', $triggerObj);
        if (!$output->toBool())
        {
            return $output;
        }

        if ($receiptUrl !== null)
        {
            $output = executeQuery('hotopay.updatePurchaseReceiptUrl', ['purchase_srl' => $purchase->purchase_srl, 'receipt_url' => $receiptUrl]);
            if (!$output->toBool())
            {
                return $output;
            }
        }

        $config = HotopayModel::getInstance()->getConfig();
        $isRegularGroupUsed = $config->change_group_to_regular_when_pay === 'Y';
        $triggerObj->group_srls = $this->_getBuyerGroups((int)$purchase->purchase_srl);
        foreach ([...$triggerObj->group_srls, ...($isRegularGroupUsed && $config->regular_group_srl != 0 ? [$config->regular_group_srl] : [])] as $groupSrl)
        {
            $output = MemberController::addMemberToGroup($purchase->member_srl, $groupSrl);
            if ($output instanceof \BaseObject && !$output->toBool())
            {
                return $output;
            }
        }
        if ($isRegularGroupUsed && $config->associate_group_srl != 0)
        {
            $output = executeQuery('member.deleteMemberGroupMember', ['member_srl' => $purchase->member_srl, 'group_srl' => $config->associate_group_srl]);
            if (!$output->toBool())
            {
                return $output;
            }
        }

        if ($purchase->reward_point > 0 && (new \HotopayLicenseValidator())->validate($config->hotopay_license_key))
        {
            \Context::set('__point_message__', sprintf('포인트 적립 #%d', $purchase->purchase_srl));
            $output = PointController::setPoint($purchase->member_srl, $purchase->reward_point, 'add');
            if (!$output->toBool())
            {
                return $output;
            }
        }

        return $this->_result(true);
    }

    /** 결제 대기 중인 주문을 입금 대기 상태로 변경한다. */
    public function transitionToWaitingForDeposit(int $purchaseSrl, ?string $payDataJson = null): \BaseObject
    {
        try
        {
            return $this->_result($this->_transition($purchaseSrl, ['PENDING'], 'WAITING_FOR_DEPOSIT', $payDataJson));
        }
        catch (\Throwable $e)
        {
            error_log(sprintf('[hotopay] failed to update purchase #%d: %s', $purchaseSrl, $e->getMessage()));
            return new \BaseObject(-1, '주문 상태를 변경하지 못했습니다.');
        }
    }

    /**
     * 완료되지 않은 주문을 종료하고 재고와 사용한 포인트를 반환한다.
     *
     * @param string $targetStatus FAILED, CANCELED, EXPIRED 중 하나
     * @param ?string $payDataJson null이면 기존 pay_data를 유지한다.
     */
    public function failOrCancelPurchase(int $purchaseSrl, string $targetStatus = 'FAILED', ?string $payDataJson = null): \BaseObject
    {
        if (!in_array($targetStatus, ['FAILED', 'CANCELED', 'EXPIRED'], true))
        {
            return new \BaseObject(-1, 'msg_invalid_request');
        }
        $purchase = $this->_findPurchase($purchaseSrl);
        if (!$purchase)
        {
            return new \BaseObject(-1, '결제 데이터가 존재하지 않습니다.');
        }

        return $this->runInTransaction((int)$purchase->member_srl, function() use ($purchase, $purchaseSrl, $targetStatus, $payDataJson) {
            if (!$this->_transition($purchaseSrl, self::OPEN_STATUSES, $targetStatus, $payDataJson))
            {
                return $this->_result(false);
            }
            HotopayModel::rollbackOptionStock($purchaseSrl);
            $output = $this->_returnUsedPoint($purchase);
            return $output->toBool() ? $this->_result(true) : $output;
        });
    }

    /**
     * 결제 기한이 지난 주문을 만료시키고 트리거를 호출한다.
     *
     * 결제를 승인하는 중인 주문은 기다리지 않고 건너뛴다.
     *
     * @param ?string $expectedStatus 기한을 확인했을 때의 상태. 그 사이 상태가 바뀌었으면 기한도 달라지므로 만료시키지 않는다.
     */
    public function expirePurchase(int $purchaseSrl, ?string $expectedStatus = null): \BaseObject
    {
        return $this->withPurchaseLock($purchaseSrl, function() use ($purchaseSrl, $expectedStatus) {
            // 만료 대상을 조회한 뒤 결제 승인 결과를 알 수 없게 되었을 수 있으므로 잠근 상태에서 다시 확인한다.
            $purchase = $this->_findPurchase($purchaseSrl);
            if (($expectedStatus !== null && ($purchase->pay_status ?? null) !== $expectedStatus) || !empty(json_decode($purchase->pay_data ?? '')->approval_unknown))
            {
                return $this->_result(false);
            }
            $output = $this->failOrCancelPurchase($purchaseSrl, 'EXPIRED');
            if ($output->get('changed'))
            {
                $triggerObj = (object)[
                    'purchase_srl' => $purchaseSrl,
                    'pay_status' => 'EXPIRED',
                    'pay_data' => new \stdClass(),
                    'pay_pg' => 'PG',
                    'amount' => $this->_findPurchase($purchaseSrl)->product_purchase_price ?? null,
                ];
                ModuleHandler::triggerCall('hotopay.updatePurchaseStatus', 'after', $triggerObj);
            }
            return $output;
        }, 0);
    }

    /**
     * PG에 환불을 요청하고, 성공하면 지급한 상품을 회수한다.
     *
     * 이전 환불이 중단되어 REFUNDING으로 남은 주문도 다시 시도할 수 있으며, 실패하면 REFUNDING을 유지한다.
     *
     * @param int $cancelAmount -1이면 전액 환불
     */
    public function cancelPurchase(int $purchaseSrl, string $cancelReason = 'Hotopay Refund', int $cancelAmount = -1, array $bankInfo = []): \BaseObject
    {
        // 이 요청에서 이미 환불하고 있는 주문(PG 통신이나 트리거에서 다시 호출한 경우)은 재시도로 보지 않는다.
        $isRunning = isset(self::$_heldLocks[$purchaseSrl]);
        return $this->withPurchaseLock($purchaseSrl, function() use ($purchaseSrl, $cancelReason, $cancelAmount, $bankInfo, $isRunning) {
            $purchase = $this->_findPurchase($purchaseSrl);
            if (empty($purchase->member_srl))
            {
                return new \BaseObject(-1, 'member_srl을 찾을 수 없습니다.');
            }
            $isResuming = $purchase->pay_status === 'REFUNDING' && !$isRunning;
            if (!$isResuming && !in_array($purchase->pay_status, ['DONE', 'APPROVED'], true))
            {
                return new \BaseObject(-1, '환불할 수 없는 주문 상태입니다.');
            }

            // 결제 금액이 0원인 포인트 주문은 관리자 화면에서 환불 금액이 0으로 전달된다.
            $price = (int)$purchase->product_purchase_price;
            if ($cancelAmount !== -1 && ($cancelAmount < 0 || $cancelAmount > $price || ($cancelAmount === 0 && $price !== 0)))
            {
                return new \BaseObject(-1, '환불 금액이 올바르지 않습니다.');
            }

            $driver = PaymentGatewayRegistry::resolveForPurchase($purchase);
            if (!$driver)
            {
                return new \BaseObject(-1, sprintf('환불할 수 없는 결제수단입니다. (%s)', $purchase->pay_method));
            }
            // 값이 같은 UPDATE는 변경된 행이 0으로 집계되므로, 이미 REFUNDING이면 상태를 바꾸지 않는다.
            if (!$isResuming && !$this->_transition($purchaseSrl, [$purchase->pay_status], 'REFUNDING'))
            {
                return new \BaseObject(-1, '이미 환불을 진행하고 있는 주문입니다.');
            }

            try
            {
                $output = $driver->cancelPayment($purchase, $cancelReason, $cancelAmount, $bankInfo, HotopayModel::getInstance()->getConfig());
            }
            catch (\Throwable $e)
            {
                error_log(sprintf('[hotopay] refund request failed for purchase #%d: %s', $purchaseSrl, $e->getMessage()));
                $output = new \BaseObject(-1, 'PG사 환불 요청에 실패했습니다.');
            }
            if (!$output->toBool())
            {
                $this->_transition($purchaseSrl, ['REFUNDING'], $purchase->pay_status);
                return $output;
            }

            $refundOutput = $this->refundPurchase($purchaseSrl, $output->data, true);
            if (!$refundOutput->toBool())
            {
                // 이미 PG에서 환불되었으므로 DONE으로 되돌리지 않는다. 응답을 저장하지 못한 경우일 수 있으니 응답 없이 다시 시도한다.
                $refundOutput = $this->refundPurchase($purchaseSrl, null, true);
                (new NotificationService())->alertManualReview($purchaseSrl, $refundOutput->toBool()
                    ? 'PG사의 환불 응답을 저장하지 못했습니다. 환불 처리는 완료되었습니다.'
                    : 'PG사에서 환불되었지만 재고, 포인트, 그룹을 회수하지 못했습니다. 주문이 REFUNDING 상태로 남아 있습니다.');
            }
            return $refundOutput;
        });
    }

    /**
     * 환불된 주문의 그룹, 재고, 포인트, 구독을 회수한다. PG에 환불을 요청하지는 않는다.
     *
     * @param mixed $outputData pay_data에 저장할 PG의 환불 응답. null이면 기존 pay_data를 유지한다.
     */
    public function refundPurchase(int $purchaseSrl, $outputData = [], bool $fromRefunding = false): \BaseObject
    {
        $purchase = $this->_findPurchase($purchaseSrl);
        if (!$purchase)
        {
            return new \BaseObject(-1, '결제 데이터가 존재하지 않습니다.');
        }

        $output = $this->runInTransaction((int)$purchase->member_srl, function() use ($purchase, $purchaseSrl, $outputData, $fromRefunding) {
            $payDataJson = $outputData === null ? null : json_encode($outputData);
            if (!$this->_transition($purchaseSrl, $fromRefunding ? ['REFUNDING'] : ['DONE', 'REFUNDING'], 'REFUNDED', $payDataJson))
            {
                return $this->_result(false);
            }

            foreach ($this->_getBuyerGroups($purchaseSrl) as $groupSrl)
            {
                $output = executeQuery('member.deleteMemberGroupMember', ['member_srl' => $purchase->member_srl, 'group_srl' => $groupSrl]);
                if (!$output->toBool())
                {
                    return $output;
                }
            }

            HotopayModel::rollbackOptionStock($purchaseSrl);
            $output = $this->_returnUsedPoint($purchase);
            if (!$output->toBool())
            {
                return $output;
            }

            foreach (HotopayModel::getPurchaseItems($purchaseSrl) as $item)
            {
                if ($item->subscription_srl > 0)
                {
                    $output = HotopayModel::updateSubscription((object)['subscription_srl' => $item->subscription_srl, 'status' => 'CANCELED_REFUND']);
                    if (!$output->toBool())
                    {
                        return $output;
                    }
                }
            }

            if ($purchase->reward_point > 0)
            {
                \Context::set('__point_message__', sprintf('포인트 회수 #%d', $purchaseSrl));
                $output = PointController::setPoint($purchase->member_srl, $purchase->reward_point, 'minus');
                if (!$output->toBool())
                {
                    return $output;
                }
            }
            return $this->_result(true);
        });

        if ($output->toBool() && $output->get('changed'))
        {
            MemberController::clearMemberCache($purchase->member_srl);
            $triggerObj = (object)['member_srl' => $purchase->member_srl, 'purchase_srl' => $purchaseSrl];
            ModuleHandler::triggerCall('hotopay.refundPurchase', 'after', $triggerObj);
            (new NotificationService())->notify('REFUNDED', $purchase, 'REFUNDED');
        }
        return $output;
    }

    private function _returnUsedPoint(object $purchase): \BaseObject
    {
        if ($purchase->used_point <= 0)
        {
            return new \BaseObject();
        }
        \Context::set('__point_message__', sprintf('상품 구매시 사용한 포인트 환불 #%d', $purchase->purchase_srl));
        return PointController::setPoint($purchase->member_srl, $purchase->used_point, 'plus');
    }

    /**
     * 구매할 때 사용한 포인트를 반환한다.
     *
     * 주문 상태를 확인하지 않으므로, 상태 변경과 함께 처리하려면 failOrCancelPurchase()나 refundPurchase()를 사용해야 한다.
     */
    public function refundUsedPoint(int $purchaseSrl): void
    {
        $purchase = $this->_findPurchase($purchaseSrl);
        if ($purchase)
        {
            $this->_returnUsedPoint($purchase);
        }
    }
}
