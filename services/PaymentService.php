<?php

namespace Rhymix\Modules\Hotopay\Services;

use HotopayModel;
use ModuleHandler;
use Rhymix\Modules\Hotopay\Drivers\PaymentGatewayRegistry;
use Rhymix\Modules\Hotopay\Drivers\PaypleDriver;

/**
 * 결제 승인 결과와 PG 웹훅 처리
 *
 * PG 통신과 검증은 드라이버가, 상태 변경과 지급/회수는 PurchaseStateService가 담당한다.
 */
class PaymentService
{
    /** 외부 사이트를 거치지 않고 결제하므로, 주문한 회원의 로그인 세션이 반드시 필요한 드라이버 */
    private const SESSION_BOUND_DRIVERS = ['point', 'n_account', 'tossbill'];

    private PurchaseStateService $_stateService;
    private NotificationService $_notificationService;

    public function __construct()
    {
        $this->_stateService = new PurchaseStateService();
        $this->_notificationService = new NotificationService();
    }

    /**
     * 결제창에서 돌아온 요청을 처리한다.
     *
     * 성공하면 결과 화면으로 이동할 주문번호를 order_id 변수로 반환한다. (결제가 거절된 경우도 포함)
     */
    public function processPayStatus(object $vars, ?object $loggedInfo, object $config): \BaseObject
    {
        $purchaseSrl = PurchaseStateService::findPurchaseSrl($vars->order_id ?? null);
        if (!$purchaseSrl)
        {
            return new \BaseObject(-1, '잘못된 주문번호입니다.');
        }

        return $this->_stateService->withPurchaseLock($purchaseSrl, function() use ($purchaseSrl, $vars, $loggedInfo, $config) {
            $purchase = HotopayModel::getPurchase($purchaseSrl);
            if (empty($purchase->purchase_srl))
            {
                return new \BaseObject(-1, '결제 데이터가 존재하지 않습니다.');
            }

            // 이미 결제되었을 수 있는 주문을 다시 승인하거나 취소하면 결제 실패로 잘못 처리될 수 있다.
            if ($purchase->pay_status === 'PENDING' && !empty(json_decode($purchase->pay_data ?? '')->approval_unknown))
            {
                return new \BaseObject(-1, '결제 승인 결과를 확인하고 있는 주문입니다. 관리자에게 문의해주세요.');
            }

            $isOwner = !empty($loggedInfo->member_srl) && (int)$loggedInfo->member_srl === (int)$purchase->member_srl;
            return ($vars->pay_status ?? '') === 'success'
                ? $this->_approve($purchase, $vars, $loggedInfo, $isOwner, $config)
                : $this->_abort($purchase, $vars, $isOwner);
        });
    }

    /**
     * 결과 화면에서 사용할 데이터를 세션에 저장하고 성공 응답을 만든다.
     *
     * @param object|array $payload
     */
    private function _storeResult(object $purchase, $payload): \BaseObject
    {
        $orderId = PurchaseStateService::getPgOrderId($purchase);
        $payload = (object)$payload;
        // 결과 화면에는 PG 주문번호 대신 회원이 주문 목록에서 보는 번호를 표시한다.
        $payload->orderId = PurchaseStateService::formatOrderId((int)$purchase->purchase_srl);
        $_SESSION['hotopay_' . $orderId] = $payload;
        $output = new \BaseObject();
        $output->add('order_id', $orderId);
        return $output;
    }

    /** 결제 실패 또는 사용자의 취소를 처리한다. */
    private function _abort(object $purchase, object $vars, bool $isOwner): \BaseObject
    {
        if (!$isOwner)
        {
            return new \BaseObject(-1, '주문한 회원으로 로그인해주세요.');
        }

        $code = is_string($vars->code ?? null) ? preg_replace('/[^A-Za-z0-9_.-]/', '', $vars->code) : '';
        $message = is_string($vars->message ?? null) ? $vars->message : '';
        $isCancelRequest = ($vars->pay_status ?? '') === 'cancel';
        $targetStatus = $isCancelRequest || $code === 'PAY_PROCESS_CANCELED' ? 'CANCELED' : 'FAILED';

        $output = $this->_stateService->failOrCancelPurchase((int)$purchase->purchase_srl, $targetStatus);
        if (!$output->toBool())
        {
            return $output;
        }
        if (!$output->get('changed'))
        {
            return new \BaseObject(-1, '잘못된 접근입니다.');
        }

        return $this->_storeResult($purchase, [
            'p_status' => 'failed',
            'code' => $isCancelRequest ? 'CANCELED' : $code,
            // 주소에 포함된 값을 스킨에서 그대로 출력하므로 여기서 이스케이프한다.
            'message' => escape(mb_substr($message, 0, 300), false),
            'status' => $targetStatus,
        ]);
    }

    /** 결제를 승인하고 결과에 따라 주문 상태를 변경한다. */
    private function _approve(object $purchase, object $vars, ?object $loggedInfo, bool $isOwner, object $config): \BaseObject
    {
        // 다른 PG의 승인 절차로 주문을 완료할 수 없도록, 주문에 저장된 결제수단의 드라이버만 허용한다.
        $driver = PaymentGatewayRegistry::resolveForPurchase($purchase);
        if (!$driver || $driver->getCode() !== ($vars->pay_pg ?? null))
        {
            return new \BaseObject(-1, '결제 실패. (code: 3002)');
        }
        if (!$isOwner && in_array($driver->getCode(), self::SESSION_BOUND_DRIVERS, true))
        {
            return new \BaseObject(-1, '주문한 회원으로 로그인해주세요.');
        }
        if ($purchase->pay_status !== 'PENDING')
        {
            return new \BaseObject(-1, $purchase->pay_status === 'DONE' ? '이미 결제가 완료되었습니다.' : '결제를 진행할 수 없는 주문입니다.');
        }

        $purchaseSrl = (int)$purchase->purchase_srl;
        try
        {
            $result = $driver->approvePayment($purchase, $vars, $loggedInfo ?? new \stdClass(), $config);
        }
        catch (\Throwable $e)
        {
            error_log(sprintf('[hotopay] approval failed for purchase #%d: %s', $purchaseSrl, $e->getMessage()));
            $this->_holdForReview($purchase, new \BaseObject(-1, '결제를 승인하는 중 오류가 발생했습니다.'));
            return new \BaseObject(-1, '결제 승인 결과를 확인할 수 없습니다. 관리자에게 문의해주세요.');
        }
        if (!$result->toBool())
        {
            if (!empty($result->data['needs_review']))
            {
                $this->_holdForReview($purchase, $result);
            }
            return $result;
        }

        $data = $result->data;
        $output = $this->_applyOutcome($purchase, $data);
        if (!empty($data['compensation_failed']))
        {
            $this->_notificationService->alertManualReview($purchaseSrl, '정기결제 등록에 실패했지만 이미 결제된 금액을 자동으로 취소하지 못했습니다. PG사에서 결제를 확인하고 환불해주세요.');
        }
        if (!$output->toBool())
        {
            // 이미 승인된 결제를 다시 시도하지 않도록 결제창을 막는다.
            $this->_storeResult($purchase, ['p_status' => 'failed', 'code' => 'ORDER_UPDATE_FAILED', 'message' => '주문을 처리하지 못했습니다. 관리자에게 문의해주세요.']);
            $this->_notificationService->alertManualReview($purchaseSrl, sprintf('PG사의 결제 결과(%s)를 주문에 반영하지 못했습니다. PG사에서 실제 결제 여부를 확인해주세요.', $data['outcome']));
            return $output;
        }

        $triggerObj = (object)[
            'purchase_srl' => $purchaseSrl,
            'pay_status' => $data['outcome'],
            'pay_data' => $data['trigger_pay_data'],
            'pay_pg' => $data['trigger_pay_pg'],
            'amount' => $data['trigger_amount'],
        ];
        ModuleHandler::triggerCall('hotopay.updatePurchaseStatus', 'after', $triggerObj);

        return $this->_storeResult($purchase, $data['session_payload']);
    }

    /** 결제되었을 수 있지만 승인 결과를 알 수 없는 주문을 그대로 두고 관리자에게 알린다. */
    private function _holdForReview(object $purchase, \BaseObject $result): void
    {
        $isHeld = empty($result->data['can_retry']);
        if ($isHeld)
        {
            $payData = json_decode($purchase->pay_data ?? '');
            $payData = is_object($payData) ? $payData : new \stdClass();
            $payData->approval_unknown = true;
            $output = executeQuery('hotopay.updatePurchaseData', ['purchase_srl' => $purchase->purchase_srl, 'pay_data' => json_encode($payData)]);
            if (!$output->toBool())
            {
                error_log(sprintf('[hotopay] failed to hold purchase #%d: %s', $purchase->purchase_srl, $output->getMessage()));
            }
        }
        $this->_notificationService->alertManualReview((int)$purchase->purchase_srl, sprintf(
            '이미 결제되었을 수 있지만 확인하지 못했습니다. (%s) PG사에서 실제 결제 여부를 확인해주세요. %s',
            $result->getMessage(),
            $isHeld
                ? '이 주문은 자동으로 만료되지 않습니다. 결제되었다면 결제를 확정하고, 결제되지 않았다면 주문을 취소해주세요.'
                : '결제되었다면 주문이 만료되기 전에 결제를 확정하거나 PG사에서 환불해주세요.'
        ));
    }

    /** 드라이버의 승인 결과를 주문에 반영한다. */
    private function _applyOutcome(object $purchase, array $data): \BaseObject
    {
        $purchaseSrl = (int)$purchase->purchase_srl;
        if (!empty($data['needs_review']))
        {
            $this->_notificationService->alertManualReview($purchaseSrl, 'PG사에서 결제가 승인되었거나 보류되었지만 주문 정보와 일치하지 않아 완료하지 않았습니다. PG사에서 결제를 확인하고 환불해주세요.');
        }
        $payDataJson = $data['skip_update_pay_data'] ? null : $data['pay_data'];
        if (!empty($data['iamport_uid']) && !$this->_saveIamportUid($purchaseSrl, $data['iamport_uid']))
        {
            return new \BaseObject(-1, '결제 정보를 저장하지 못했습니다. 관리자에게 문의해주세요.');
        }

        if ($data['outcome'] === 'DONE')
        {
            if ($payDataJson !== null && !executeQuery('hotopay.updatePurchaseData', ['purchase_srl' => $purchaseSrl, 'pay_data' => $payDataJson])->toBool())
            {
                // 결제는 완료되었으므로 상품은 지급하되, 자동 환불에 필요한 데이터가 없음을 관리자에게 알린다.
                $this->_notificationService->alertManualReview($purchaseSrl, 'PG사의 결제 응답을 저장하지 못했습니다. 이 주문은 자동으로 환불할 수 없습니다.');
            }
            return $this->_stateService->activatePurchase($purchaseSrl, (int)$purchase->member_srl, $data['receipt_url']);
        }

        if ($data['outcome'] === 'WAITING_FOR_DEPOSIT')
        {
            $output = $this->_stateService->transitionToWaitingForDeposit($purchaseSrl, $payDataJson);
            if ($output->get('changed'))
            {
                // 새로 저장된 가상계좌 번호를 알림에 포함하기 위해 다시 조회한다.
                $this->_notificationService->notify('WAITING_FOR_DEPOSIT', HotopayModel::getPurchase($purchaseSrl), $purchase->pay_method === 'n_account' ? 'N_ACCOUNT_PENDING' : null);
            }
            return $output;
        }

        return $this->_stateService->failOrCancelPurchase($purchaseSrl, $data['outcome'], $payDataJson);
    }

    private function _saveIamportUid(int $purchaseSrl, string $iamportUid): bool
    {
        return executeQuery('hotopay.updatePurchaseIamportUid', ['purchase_srl' => $purchaseSrl, 'iamport_uid' => $iamportUid])->toBool();
    }

    /**
     * PG 웹훅을 처리한다.
     *
     * 실패하면 getHttpStatusCode()가 PG에 응답할 HTTP 상태 코드이다.
     *
     * @param string $event toss_deposit, toss_status, iamport, payple 중 하나
     * @param ?\Payple $paypleClient 페이플 환불을 검증할 때 사용할 클라이언트. null이면 드라이버가 직접 생성한다.
     */
    public function handleWebhook(string $event, object $vars, object $config, ?\Payple $paypleClient = null): \BaseObject
    {
        $driver = PaymentGatewayRegistry::resolveForWebhook($event);
        if (!$driver)
        {
            return (new \BaseObject(-1, 'Unsupported webhook event'))->setHttpStatusCode(400);
        }

        if ($paypleClient && $driver instanceof PaypleDriver)
        {
            $driver = $driver->withCallbackClient($paypleClient);
        }

        try
        {
            $result = $driver->handleWebhook($event, $vars, $config);
            if (!$result->toBool())
            {
                return $result;
            }
            if ($result->data['action'] === 'NONE')
            {
                return new \BaseObject();
            }
            $output = $this->_stateService->withPurchaseLock($result->data['purchase_srl'], fn() => $this->_applyWebhook($event, $result->data));
        }
        catch (\Throwable $e)
        {
            error_log(sprintf('[hotopay] %s webhook failed: %s', $event, $e->getMessage()));
            $output = new \BaseObject(-1, 'unable to process webhook');
        }

        // 상태 코드가 지정되지 않은 오류는 PG가 웹훅을 다시 보내도록 한다.
        return !$output->toBool() && $output->getHttpStatusCode() < 400 ? $output->setHttpStatusCode(503) : $output;
    }

    /** 웹훅을 검증하는 동안 상태가 바뀌었을 수 있으므로, 주문을 잠근 뒤 현재 상태를 기준으로 처리한다. */
    private function _applyWebhook(string $event, array $data): \BaseObject
    {
        $purchase = HotopayModel::getPurchase($data['purchase_srl']);
        if (empty($purchase->purchase_srl))
        {
            return (new \BaseObject(-1, 'unable to find purchase data'))->setHttpStatusCode(400);
        }

        if ($data['action'] === 'DONE')
        {
            return $this->_completeDeposit($purchase, $data);
        }
        if ($data['action'] === 'FAILED' || $data['action'] === 'EXPIRED')
        {
            return $this->_stateService->failOrCancelPurchase($data['purchase_srl'], $data['action']);
        }
        if ($event === 'payple')
        {
            return $this->_refundPayple($data['purchase'], $data['pay_data']);
        }
        if (in_array($purchase->pay_status, ['DONE', 'REFUNDING'], true))
        {
            return $this->_stateService->refundPurchase($data['purchase_srl'], $data['pay_data']);
        }
        // 결제가 완료되기 전에 취소된 주문은 지급한 상품이 없으므로 재고와 포인트만 반환한다.
        return $this->_stateService->failOrCancelPurchase($data['purchase_srl'], 'CANCELED', $data['pay_data'] === null ? null : json_encode($data['pay_data']));
    }

    private function _completeDeposit(object $purchase, array $data): \BaseObject
    {
        if (in_array($purchase->pay_status, ['DONE', 'REFUNDING', 'REFUNDED'], true))
        {
            return new \BaseObject();
        }
        if (!empty($data['iamport_uid']) && !$this->_saveIamportUid($data['purchase_srl'], $data['iamport_uid']))
        {
            return new \BaseObject(-1, 'unable to save payment');
        }

        // 만료되거나 취소된 주문은 재고와 포인트를 이미 반환했으므로 완료 처리하지 않는다.
        if (!in_array($purchase->pay_status, ['PENDING', 'WAITING_FOR_DEPOSIT'], true))
        {
            $this->_notificationService->alertManualReview($data['purchase_srl'], sprintf('이미 종료된 주문(%s)에 입금되었습니다. PG사에서 환불해주세요.', $purchase->pay_status));
            return (new \BaseObject(-1, 'purchase is already closed'))->setHttpStatusCode(409);
        }
        return $this->_stateService->activatePurchase($data['purchase_srl'], (int)$purchase->member_srl, $data['receipt_url']);
    }

    /** 주문 행을 잠그고, 페이플 서버에서 환불을 검증한 뒤 주문이 바뀌지 않았을 때만 환불 처리한다. */
    private function _refundPayple(object $verifiedPurchase, object $payData): \BaseObject
    {
        return $this->_stateService->runInTransaction((int)$verifiedPurchase->member_srl, function() use ($verifiedPurchase, $payData) {
            $stmt = \DB::getInstance()->query('SELECT * FROM hotopay_purchase WHERE purchase_srl = ? FOR UPDATE', [$verifiedPurchase->purchase_srl]);
            $current = $stmt->fetchObject();
            $stmt->closeCursor();
            if ($current && $current->pay_status === 'REFUNDED')
            {
                return new \BaseObject();
            }
            if (!$current || !in_array($current->pay_status, ['DONE', 'REFUNDING'], true) || array_filter(
                ['member_srl', 'product_purchase_price', 'pay_data'],
                fn($column) => (string)$current->{$column} !== (string)$verifiedPurchase->{$column}
            ))
            {
                return (new \BaseObject(-1, 'msg_invalid_request'))->setHttpStatusCode(409);
            }
            return $this->_stateService->refundPurchase((int)$current->purchase_srl, $payData);
        });
    }
}
