<?php

namespace Rhymix\Modules\Hotopay\Drivers;

/**
 * 토스페이먼츠 일반결제
 */
class TossDriver extends AbstractPaymentGateway
{
    private const METHOD_NAMES = [
        'card' => '카드',
        'ts_account' => '계좌이체',
        'v_account' => '가상계좌',
        'voucher' => '문화상품권',
        'cellphone' => '휴대폰',
        'toss' => '토스결제',
        'toss_paypal' => '해외간편결제',
    ];

    public function getCode(): string
    {
        return 'toss';
    }

    public function getSupportedMethods(): array
    {
        return array_keys(self::METHOD_NAMES);
    }

    public function isEnabled(object $config): bool
    {
        return ($config->toss_enabled ?? 'N') === 'Y' && !empty($config->toss_payments_client_key) && !empty($config->toss_payments_secret_key);
    }

    public function getProcessMetadata(object $purchase): array
    {
        return ['pay_method_korean' => self::METHOD_NAMES[$purchase->pay_method] ?? $purchase->pay_method, 'pay_pg' => 'toss'];
    }

    public function prepareOrder(object $purchase, object $vars, object $loggedInfo, object $config): \BaseObject
    {
        $orderId = \Rhymix\Modules\Hotopay\Services\PurchaseStateService::getPgOrderId($purchase);
        return $this->successResult([
            'pay_data' => '',
            'json_response' => [
                'success_url' => '/hotopay/payStatus/toss/success/' . $orderId,
                'fail_url' => '/hotopay/payStatus/toss/fail/' . $orderId,
            ],
        ]);
    }

    /**
     * PG에서 받은 결제 정보가 주문과 일치하는지 확인한다.
     *
     * @param mixed $payment
     */
    private function _isPaymentForPurchase($payment, object $purchase): bool
    {
        return is_object($payment)
            && $this->isOrderId($payment->orderId ?? null, $purchase)
            && $this->isSameAmount($payment->totalAmount ?? null, $purchase->product_purchase_price)
            && ($payment->currency ?? 'KRW') === 'KRW';
    }

    public function approvePayment(object $purchase, object $vars, object $loggedInfo, object $config): \BaseObject
    {
        if ($rejection = $this->rejectUnapprovable($purchase, $vars))
        {
            return $rejection;
        }
        if (($purchase->is_billing ?? 'N') === 'Y' || $vars->order_id !== ($vars->orderId ?? null))
        {
            return new \BaseObject(-1, '결제 실패. (code: 1003)');
        }
        if (!$this->isSameAmount($vars->amount ?? null, $purchase->product_purchase_price) || !is_string($vars->paymentKey ?? null))
        {
            return new \BaseObject(-1, '결제 실패.');
        }

        $toss = new \Toss();
        $response = $toss->acceptOrder($purchase->purchase_srl, $vars->paymentKey);
        if ($response->error != 0 || !is_object($response->data))
        {
            // 응답 유실이나 중복 승인 요청(ALREADY_PROCESSED_PAYMENT)일 수 있으므로 PG의 실제 결제 상태를 기준으로 판단한다.
            $lookup = $toss->getPaymentByPaymentKey($vars->paymentKey);
            if ($lookup->error == 0 && in_array($lookup->data->status ?? '', ['DONE', 'WAITING_FOR_DEPOSIT'], true))
            {
                $response = $lookup;
            }
            elseif (($lookup->error != 0 || ($lookup->data->status ?? '') === 'IN_PROGRESS')
                && ($response->http_code < 400 || $response->http_code >= 500 || ($response->data->code ?? '') === 'ALREADY_PROCESSED_PAYMENT'))
            {
                return $this->reviewResult('결제 승인 결과를 확인할 수 없습니다. 잠시 후 페이지를 새로고침해주세요.', true);
            }
        }

        $payment = $response->data;
        if ($response->error != 0 || !is_object($payment))
        {
            return $this->failedResult($purchase, 'toss', $payment->code ?? 'TOSS_PAYMENT_FAILED', $payment->message ?? '결제를 실패하였습니다.', [
                'trigger_pay_data' => $payment ?? new \stdClass(),
            ]);
        }

        if (!$this->_isPaymentForPurchase($payment, $purchase) || !in_array($payment->status ?? '', ['DONE', 'WAITING_FOR_DEPOSIT'], true))
        {
            // 이미 승인된 결제이므로 관리자가 확인할 수 있도록 응답을 저장한다.
            return $this->failedResult($purchase, 'toss', 'PAYMENT_MISMATCH', '결제 정보가 주문과 일치하지 않습니다.', [
                'pay_data' => json_encode($payment),
                'trigger_pay_data' => $payment,
                'needs_review' => !in_array($payment->status ?? '', ['CANCELED', 'ABORTED', 'EXPIRED'], true),
            ]);
        }

        $sessionPayload = clone $payment;
        unset($sessionPayload->secret);
        $sessionPayload->p_status = 'success';
        $sessionPayload->product_title = $purchase->title;

        return $this->approvalResult($purchase, $payment->status, 'toss', [
            'pay_data' => json_encode($payment),
            'receipt_url' => $payment->status === 'DONE' ? ($payment->receipt->url ?? '') : null,
            'session_payload' => $sessionPayload,
            'trigger_pay_data' => $payment,
        ]);
    }

    public function cancelPayment(object $purchase, string $cancelReason, int $cancelAmount, array $bankInfo, object $config): \BaseObject
    {
        if (in_array($purchase->pay_method, ['ts_account', 'toss_paypal'], true))
        {
            return new \BaseObject(-1, sprintf('환불할 수 없는 결제수단입니다. (%s)', $purchase->pay_method));
        }
        return $this->cancelResult((new \Toss())->cancelOrder($purchase->purchase_srl, $cancelReason, $cancelAmount, $bankInfo));
    }

    public function handleWebhook(string $event, object $vars, object $config): \BaseObject
    {
        switch ($event)
        {
            case 'toss_deposit':
                return $this->_handleDeposit($vars);

            case 'toss_status':
                return $this->_handleStatusChanged($vars);

            default:
                return parent::handleWebhook($event, $vars, $config);
        }
    }

    /** 가상계좌 입금/취소 알림 */
    private function _handleDeposit(object $vars): \BaseObject
    {
        if (!is_string($vars->orderId ?? null) || !is_string($vars->secret ?? null) || !is_string($vars->status ?? null))
        {
            return $this->webhookError('parameter empty');
        }

        $purchase = $this->findPurchase($vars->orderId);
        if (!$purchase)
        {
            return $this->webhookError('unable to find purchase data');
        }

        $payData = array_values(array_filter($this->decodePayDataList($purchase), fn($item) => is_string($item->secret ?? null) && $item->secret !== ''))[0] ?? null;
        if (!$payData || !hash_equals($payData->secret, $vars->secret))
        {
            return $this->webhookError("Key doesn't match");
        }

        $status = $vars->status;
        $receiptUrl = $payData->receipt->url ?? '';
        if (!empty($payData->paymentKey))
        {
            $response = (new \Toss(($purchase->is_billing ?? 'N') === 'Y'))->getPaymentByPaymentKey((string)$payData->paymentKey);
            if ($response->error != 0)
            {
                return $this->webhookError('unable to verify payment', 503);
            }
            if (!$this->_isPaymentForPurchase($response->data, $purchase))
            {
                return $this->webhookError("payment doesn't match");
            }
            $status = $response->data->status ?? '';
            $receiptUrl = $response->data->receipt->url ?? $receiptUrl;
        }

        // 이미 처리된 주문은 다시 처리하지 않는다. (DONE 중복 알림, 관리자 환불로 인한 CANCELED 알림)
        // 환불 도중 중단된 주문(REFUNDING)은 CANCELED 알림으로 환불을 마칠 수 있어야 한다.
        // 단, 만료된 주문에 뒤늦게 입금된 경우(DONE)는 처리해야 한다.
        if (!in_array($status, ['DONE', 'CANCELED', 'EXPIRED'], true)
            || in_array($purchase->pay_status, $status === 'DONE' ? ['DONE', 'REFUNDING', 'REFUNDED'] : ['REFUNDED', 'FAILED', 'CANCELED', 'EXPIRED'], true))
        {
            return $this->webhookResult('NONE', $purchase);
        }

        return $this->webhookResult($status, $purchase, ['receipt_url' => $status === 'DONE' ? $receiptUrl : null]);
    }

    /** 결제 상태 변경 알림 (PAYMENT_STATUS_CHANGED) */
    private function _handleStatusChanged(object $vars): \BaseObject
    {
        if (($vars->eventType ?? '') !== 'PAYMENT_STATUS_CHANGED')
        {
            return $this->webhookResult('NONE');
        }

        // Rhymix는 JSON 본문의 중첩 객체를 배열로 전달할 수 있다.
        $data = is_array($vars->data ?? null) ? (object)$vars->data : ($vars->data ?? null);
        if (!is_object($data))
        {
            return $this->webhookError('parameter empty');
        }
        if (!in_array($data->status ?? '', ['EXPIRED', 'CANCELED', 'PARTIAL_CANCELED'], true))
        {
            return $this->webhookResult('NONE');
        }

        $purchase = $this->findPurchase($data->orderId ?? null);
        if (!$purchase)
        {
            return $this->webhookError('unable to find purchase data');
        }
        if (!$this->isSameAmount($data->totalAmount ?? null, $purchase->product_purchase_price))
        {
            return $this->webhookError("price doesn't match");
        }

        $paymentKey = $data->paymentKey ?? null;
        if (!is_string($paymentKey) || $paymentKey === '' || !array_filter(
            $this->decodePayDataList($purchase),
            fn($item) => is_string($item->paymentKey ?? null) && $item->paymentKey !== '' && hash_equals($item->paymentKey, $paymentKey)
        ))
        {
            return $this->webhookError("payment key doesn't match");
        }

        $response = (new \Toss(($purchase->is_billing ?? 'N') === 'Y'))->getPaymentByPaymentKey($paymentKey);
        if ($response->error != 0)
        {
            return $this->webhookError('unable to verify payment', 503);
        }
        if (!$this->_isPaymentForPurchase($response->data, $purchase))
        {
            return $this->webhookError("payment doesn't match");
        }

        // 재고와 포인트가 이미 반환된 주문을 다시 환불하지 않는다. 환불 도중 중단된 주문(REFUNDING)은 계속 처리한다.
        $isClosed = in_array($purchase->pay_status, ['REFUNDED', 'FAILED', 'EXPIRED'], true);
        if (!$isClosed && ($response->data->status ?? '') === 'EXPIRED')
        {
            return $this->webhookResult('EXPIRED', $purchase);
        }
        if (!$isClosed && in_array($response->data->status ?? '', ['CANCELED', 'PARTIAL_CANCELED'], true))
        {
            return $this->webhookResult('REFUND', $purchase, ['pay_data' => $response->data]);
        }
        return $this->webhookResult('NONE', $purchase);
    }
}
