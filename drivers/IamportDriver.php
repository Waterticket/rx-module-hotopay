<?php

namespace Rhymix\Modules\Hotopay\Drivers;

/**
 * 아임포트(포트원)를 통한 KG이니시스 결제
 */
class IamportDriver extends AbstractPaymentGateway
{
    public function getCode(): string
    {
        return 'inicis';
    }

    public function getSupportedMethods(): array
    {
        return ['inic_card', 'inic_trans', 'inic_vbank', 'inic_phone', 'inic_cultureland', 'inic_smartculture', 'inic_happymoney'];
    }

    public function isEnabled(object $config): bool
    {
        return ($config->inicis_enabled ?? 'N') === 'Y' && ($config->iamport_enabled ?? 'N') === 'Y'
            && !empty($config->iamport_mid) && !empty($config->iamport_rest_api_key) && !empty($config->iamport_rest_api_secret);
    }

    public function getProcessMetadata(object $purchase): array
    {
        return ['pay_method_korean' => '이니시스', 'pay_pg' => 'inicis'];
    }

    /** 결제창은 스킨의 JavaScript에서 직접 열기 때문에 서버에서 준비할 데이터가 없다. */
    public function prepareOrder(object $purchase, object $vars, object $loggedInfo, object $config): \BaseObject
    {
        return $this->successResult(['pay_data' => '', 'json_response' => []]);
    }

    /** 아임포트 서버에서 조회한 결제가 이 주문에 대한 결제인지 확인한다. 금액은 별도로 확인해야 한다. */
    private function _isPaymentForPurchase(object $payment, string $impUid, object $purchase): bool
    {
        return $this->isOrderId($payment->merchant_uid ?? null, $purchase)
            && ($payment->imp_uid ?? null) === $impUid
            && (empty($payment->currency) || strtoupper($payment->currency) === 'KRW');
    }

    /** 같은 imp_uid가 다른 주문에 이미 사용되었는지 확인한다. 확인할 수 없으면 사용된 것으로 본다. */
    private function _isUsedByOtherPurchase(string $impUid, object $purchase): bool
    {
        try
        {
            $stmt = \DB::getInstance()->query('SELECT COUNT(*) FROM hotopay_purchase WHERE iamport_uid = ? AND purchase_srl != ?', [$impUid, $purchase->purchase_srl]);
            $count = (int)$stmt->fetchColumn();
            // 조회 결과를 닫지 않으면 이후에 트랜잭션을 시작할 수 없어 관리자 알림을 보내지 못한다.
            $stmt->closeCursor();
            return $count > 0;
        }
        catch (\Throwable $e)
        {
            return true;
        }
    }

    public function approvePayment(object $purchase, object $vars, object $loggedInfo, object $config): \BaseObject
    {
        if ($rejection = $this->rejectUnapprovable($purchase, $vars))
        {
            return $rejection;
        }
        if (!$this->isOrderId($vars->merchant_uid ?? null, $purchase))
        {
            return new \BaseObject(-1, '결제 실패. (code: 1006)');
        }

        $impUid = $vars->imp_uid ?? null;
        if (empty($impUid) || !is_string($impUid) || $this->_isUsedByOtherPurchase($impUid, $purchase))
        {
            return new \BaseObject(-1, '결제 실패. (code: 1007)');
        }

        $payment = (new \Iamport())->getPaymentByImpUid($impUid);
        if (!is_object($payment))
        {
            return new \BaseObject(-1, '결제 정보를 확인할 수 없습니다. 잠시 후 페이지를 새로고침해주세요.');
        }
        $status = $payment->status ?? '';
        if (!$this->_isPaymentForPurchase($payment, $impUid, $purchase))
        {
            $message = '결제 정보가 주문과 일치하지 않습니다.';
            return $status === 'paid' ? $this->reviewResult($message, true) : new \BaseObject(-1, $message);
        }

        $outcome = 'FAILED';
        if ($status === 'cancelled')
        {
            $outcome = 'CANCELED';
        }
        elseif ($this->isSameAmount($payment->amount ?? null, $purchase->product_purchase_price))
        {
            if ($status === 'paid')
            {
                $outcome = 'DONE';
            }
            elseif ($status === 'ready' && $purchase->pay_method === 'inic_vbank')
            {
                $outcome = 'WAITING_FOR_DEPOSIT';
            }
        }

        $data = [
            'pay_data' => json_encode($payment),
            'trigger_pay_data' => $payment,
            'iamport_uid' => $impUid,
            // 결제되었는데도 완료할 수 없는 경우는 금액이 주문과 다를 때뿐이다.
            'needs_review' => $outcome === 'FAILED' && $status === 'paid',
        ];
        if ($outcome === 'FAILED' || $outcome === 'CANCELED')
        {
            return $this->failedResult($purchase, 'inicis', 'IAMPORT_FAILED', '결제를 실패하였습니다. (code: 1008)', $data, $outcome);
        }

        return $this->approvalResult($purchase, $outcome, 'inicis', $data + [
            'receipt_url' => $outcome === 'DONE' ? ($payment->receipt_url ?? '') : null,
            'session_payload' => (object)[
                'method' => 'inicis',
                'p_status' => 'success',
                'product_title' => $purchase->title,
                'orderId' => $vars->order_id,
                'pay_status' => $outcome,
                'pay_data' => $payment,
            ],
        ]);
    }

    /** 기존과 동일하게 아임포트 환불은 지원하지 않는다. */
    public function cancelPayment(object $purchase, string $cancelReason, int $cancelAmount, array $bankInfo, object $config): \BaseObject
    {
        return new \BaseObject(-1, sprintf('환불할 수 없는 결제수단입니다. (%s)', $purchase->pay_method));
    }

    /** 요청에 포함된 status는 신뢰하지 않고, 아임포트 서버에서 조회한 결제 상태로만 동작을 결정한다. */
    public function handleWebhook(string $event, object $vars, object $config): \BaseObject
    {
        if ($event !== 'iamport')
        {
            return parent::handleWebhook($event, $vars, $config);
        }

        $impUid = $vars->imp_uid ?? null;
        if (empty($impUid) || !is_string($impUid) || empty($vars->merchant_uid))
        {
            return $this->webhookError('parameter empty');
        }

        $purchase = $this->findPurchase($vars->merchant_uid);
        if (!$purchase || !in_array($purchase->pay_method, $this->getSupportedMethods(), true))
        {
            return $this->webhookError('unable to find purchase data');
        }

        $payment = (new \Iamport())->getPaymentByImpUid($impUid);
        if (!is_object($payment))
        {
            return $this->webhookError('unable to verify payment', 503);
        }
        if (!$this->_isPaymentForPurchase($payment, $impUid, $purchase)
            || !$this->isSameAmount($payment->amount ?? null, $purchase->product_purchase_price)
            || $this->_isUsedByOtherPurchase($impUid, $purchase))
        {
            return $this->webhookError("payment doesn't match");
        }

        // 같은 주문번호로 결제를 재시도하면 imp_uid가 달라진다. 이전 시도의 실패/취소가 현재 결제에 영향을 주지 않도록 한다.
        $isCurrentPayment = empty($purchase->iamport_uid) || $purchase->iamport_uid === $impUid;
        $isOpen = in_array($purchase->pay_status, ['PENDING', 'WAITING_FOR_DEPOSIT'], true);
        // 만료된 주문에 뒤늦게 입금된 경우도 처리한다.
        if ($payment->status === 'paid' && !in_array($purchase->pay_status, ['DONE', 'REFUNDING', 'REFUNDED'], true))
        {
            return $this->webhookResult('DONE', $purchase, ['receipt_url' => $payment->receipt_url ?? '', 'iamport_uid' => $impUid]);
        }
        if ($payment->status === 'failed' && $isCurrentPayment && $isOpen)
        {
            return $this->webhookResult('FAILED', $purchase);
        }
        if ($payment->status === 'cancelled' && $isCurrentPayment && ($isOpen || $purchase->pay_status === 'DONE'))
        {
            return $this->webhookResult('REFUND', $purchase, ['pay_data' => $payment]);
        }
        return $this->webhookResult('NONE', $purchase);
    }
}
