<?php

namespace Rhymix\Modules\Hotopay\Drivers;

use HotopayModel;
use Rhymix\Modules\Hotopay\Services\PurchaseStateService;

/**
 * 페이플 일반결제 및 정기결제
 */
class PaypleDriver extends AbstractPaymentGateway
{
    private ?\Payple $_callbackClient = null;

    /** 환불 웹훅을 검증할 때 사용할 클라이언트를 지정한 사본을 반환한다. */
    public function withCallbackClient(\Payple $client): self
    {
        $driver = clone $this;
        $driver->_callbackClient = $client;
        return $driver;
    }

    public function getCode(): string
    {
        return 'payple';
    }

    public function getSupportedMethods(): array
    {
        return ['paypl_card', 'paypl_transfer'];
    }

    public function supportsBilling(): bool
    {
        return true;
    }

    public function isEnabled(object $config): bool
    {
        return ($config->payple_enabled ?? 'N') === 'Y' && !empty($config->payple_cst_id) && !empty($config->payple_cust_key);
    }

    public function getProcessMetadata(object $purchase): array
    {
        return ['pay_method_korean' => '페이플', 'pay_pg' => 'payple'];
    }

    public function prepareOrder(object $purchase, object $vars, object $loggedInfo, object $config): \BaseObject
    {
        try
        {
            $response = (new \Payple())->getPartnerAuth();
        }
        catch (\Throwable $e)
        {
            return new \BaseObject(-1, $e->getMessage());
        }

        if ($response->error != 0)
        {
            return new \BaseObject(-1, $response->message === 'success' ? '페이플 인증에 실패했습니다.' : $response->message);
        }
        return $this->successResult(['pay_data' => json_encode($response->data), 'json_response' => []]);
    }

    /** 저장, 세션, 트리거에 사용할 수 있도록 비밀 값을 가린 사본을 만든다. */
    private function _maskSecrets(object $data): object
    {
        $masked = clone $data;
        foreach (['PCD_PAYER_ID', 'PCD_AUTH_KEY', 'PCD_PAY_REQKEY'] as $field)
        {
            if (isset($masked->{$field}))
            {
                $masked->{$field} = self::SECRET_MASK;
            }
        }
        return $masked;
    }

    public function approvePayment(object $purchase, object $vars, object $loggedInfo, object $config): \BaseObject
    {
        if ($rejection = $this->rejectUnapprovable($purchase, $vars))
        {
            return $rejection;
        }
        if (!$this->isOrderId($vars->PCD_PAY_OID ?? null, $purchase))
        {
            return new \BaseObject(-1, '결제 실패. (code: 1010)');
        }

        // 결제를 승인하기 전에 라이선스와 모든 상품의 결제 주기를 검증한다.
        $isBilling = ($purchase->is_billing ?? 'N') === 'Y';
        $isKeySaved = $isBilling || ($config->payple_purchase_type ?? 'none') === 'password';
        if ($isKeySaved && !$this->isLicenseValid($config))
        {
            return new \BaseObject(-1, '결제를 진행할 수 없습니다. 관리자에게 문의해주세요.');
        }
        $items = $isBilling ? $this->collectBillingItems($purchase) : [];
        if ($isBilling && !$items)
        {
            return new \BaseObject(-1, 'INVALID_PERIOD 관리자에게 문의하세요');
        }

        $errorMessage = is_string($vars->PCD_PAY_MSG ?? null) ? $vars->PCD_PAY_MSG : '';
        $payment = null;
        $capturedData = [];
        $payple = new \Payple();
        if (($vars->PCD_PAY_RST ?? '') === 'success' && in_array($vars->PCD_PAY_CODE ?? '', ['0000', 'BILL0000'], true) && is_string($vars->PCD_PAYER_ID ?? null))
        {
            $response = $payple->confirmPaywork($vars, $purchase, $vars->PCD_PAYER_ID);
            if ($response->get('is_unknown'))
            {
                return $this->reviewResult('결제 승인 결과를 확인할 수 없습니다. 관리자에게 문의해주세요.', false);
            }
            $errorMessage = $response->getMessage();
            $payment = $response->toBool() ? $response->data : null;
            if ($response->get('is_captured'))
            {
                // 이미 승인된 결제이므로 관리자가 확인할 수 있도록 응답을 저장한다.
                $capturedData = ['pay_data' => json_encode($this->_maskSecrets($response->data)), 'needs_review' => true];
            }
        }
        if (!$payment)
        {
            return $this->failedResult($purchase, 'payple', 'PAYPLE_FAILED', '결제를 실패하였습니다. ' . $errorMessage . ' (code: 1011)', $capturedData + [
                'trigger_pay_data' => $this->_maskSecrets($vars),
            ]);
        }

        $maskedPayment = $this->_maskSecrets($payment);
        $keyIdx = null;
        $subscriptionSrls = [];
        try
        {
            $keyIdx = $isKeySaved ? $this->_saveBillingKey($purchase, $payment) : null;
            foreach ($items as $item)
            {
                $subscription = $this->buildSubscription($purchase, $item, (int)$keyIdx, 'ACTIVE');
                HotopayModel::insertSubscription($subscription);
                $subscriptionSrls[] = $subscription->subscription_srl;
                HotopayModel::updatePurchaseItemSubscriptionSrl($item->item_srl, $subscription->subscription_srl);
                HotopayModel::copyPurchaseExtraInfo($subscription->subscription_srl, $purchase->purchase_srl);
            }
        }
        catch (\Throwable $e)
        {
            // 일반결제는 결제수단 저장에 실패해도 결제 자체는 유효하다. 정기결제는 구독을 만들 수 없으므로 결제를 취소한다.
            if ($isBilling)
            {
                return $this->_compensate($payple, $purchase, $maskedPayment, $subscriptionSrls);
            }
        }

        return $this->approvalResult($purchase, 'DONE', 'payple', [
            'pay_data' => json_encode($maskedPayment),
            'receipt_url' => $payment->PCD_PAY_CARDRECEIPT ?? '',
            'session_payload' => (object)[
                'method' => 'payple',
                'p_status' => 'success',
                'product_title' => $purchase->title,
                'orderId' => $vars->order_id,
                'pay_status' => 'DONE',
                'pay_data' => $maskedPayment,
            ],
            'trigger_pay_data' => $maskedPayment,
            'billing_key_idx' => $keyIdx,
            'subscriptions_created' => $isBilling,
        ]);
    }

    /** 승인된 결제의 결제수단을 주문한 회원의 빌링키로 저장하고 key_idx를 반환한다. */
    private function _saveBillingKey(object $purchase, object $payment): int
    {
        $isTransfer = ($payment->PCD_PAY_TYPE ?? '') === 'transfer';
        $fields = [
            'key_hash' => strtoupper(hash('sha256', $purchase->member_srl . $payment->PCD_PAYER_ID)),
            'payment_type' => $isTransfer ? 'transfer' : 'card',
            'alias' => $isTransfer ? ($payment->PCD_PAY_BANKNAME ?? 'BANK') : ($payment->PCD_PAY_CARDNAME ?? 'CARD'),
            'number' => $isTransfer ? ($payment->PCD_PAY_BANKNUM ?? '0000*******0000') : ($payment->PCD_PAY_CARDNUM ?? '0000-****-****-0000'),
        ];

        $sessionKeyIdx = (int)($_SESSION['hotopay_billing_key']->key_idx ?? 0);
        unset($_SESSION['hotopay_billing_key']);

        $keys = array_filter(HotopayModel::getBillingKeys((int)$purchase->member_srl), fn($key) => $key->pg === 'payple');
        $sameKey = array_values(array_filter($keys, fn($key) => $key->key_hash === $fields['key_hash']))[0] ?? null;
        if ($sameKey)
        {
            return (int)$sameKey->key_idx;
        }

        $fields['key'] = HotopayModel::getInstance()->encryptKey($payment->PCD_PAYER_ID);
        // 세션에서 선택한 키는 주문한 회원의 페이플 키일 때만 갱신한다.
        if ($sessionKeyIdx && in_array($sessionKeyIdx, array_map('intval', array_column($keys, 'key_idx')), true))
        {
            HotopayModel::updateBillingKey((object)($fields + ['key_idx' => $sessionKeyIdx]));
            return $sessionKeyIdx;
        }

        $keyIdx = getNextSequence();
        HotopayModel::insertBillingKey((object)($fields + [
            'key_idx' => $keyIdx,
            'member_srl' => $purchase->member_srl,
            'pg' => 'payple',
            'type' => ($purchase->is_billing ?? 'N') === 'Y' ? 'billing' : 'password',
            'regdate' => time(),
        ]));
        return $keyIdx;
    }

    /** 결제는 승인되었지만 구독을 만들지 못했을 때 결제를 취소하고 생성된 구독을 해지한다. */
    private function _compensate(\Payple $payple, object $purchase, object $maskedPayment, array $subscriptionSrls): \BaseObject
    {
        try
        {
            $compensationFailed = $payple->cancelOrder($purchase->purchase_srl, '정기결제 등록 실패로 인한 자동 취소', -1, $maskedPayment)->error != 0;
        }
        catch (\Throwable $e)
        {
            $compensationFailed = true;
        }

        foreach ($subscriptionSrls as $subscriptionSrl)
        {
            try
            {
                HotopayModel::updateSubscription((object)['subscription_srl' => $subscriptionSrl, 'status' => 'CANCELED_REFUND']);
            }
            catch (\Throwable $e)
            {
                $compensationFailed = true;
            }
        }

        return $this->failedResult($purchase, 'payple', 'PAYPLE_FAILED', '정기결제 등록에 실패하였습니다. (code: 1011)', [
            'pay_data' => json_encode($maskedPayment),
            'trigger_pay_data' => $maskedPayment,
            'compensation_failed' => $compensationFailed,
        ]);
    }

    public function cancelPayment(object $purchase, string $cancelReason, int $cancelAmount, array $bankInfo, object $config): \BaseObject
    {
        try
        {
            return $this->cancelResult((new \Payple())->cancelOrder($purchase->purchase_srl, $cancelReason, $cancelAmount > 0 ? $cancelAmount : -1));
        }
        catch (\Throwable $e)
        {
            return new \BaseObject(-1, $e->getMessage());
        }
    }

    /**
     * 페이플 환불 알림
     *
     * REFUND 동작을 수행할 때는 주문 행을 잠근(SELECT ... FOR UPDATE) 뒤 purchase와 비교하여
     * pay_status, member_srl, product_purchase_price, pay_data가 바뀌지 않았는지 다시 확인해야 한다.
     */
    public function handleWebhook(string $event, object $vars, object $config): \BaseObject
    {
        if ($event !== 'payple')
        {
            return parent::handleWebhook($event, $vars, $config);
        }

        if (!is_string($vars->PCD_PAY_OID ?? null) || (!PurchaseStateService::findPurchaseSrl($vars->PCD_PAY_OID) && !PurchaseStateService::parseRenewalOrderId($vars->PCD_PAY_OID)))
        {
            return $this->webhookError('msg_invalid_request');
        }
        // 승인은 CERT 흐름에서만 처리하며, 인증되지 않은 웹훅으로는 처리하지 않는다.
        if (!isset($vars->PCD_REFUND_TOTAL))
        {
            return $this->webhookResult('NONE');
        }

        $purchase = $this->findPurchase($vars->PCD_PAY_OID);
        if (!$purchase
            || !in_array($purchase->pay_method ?? '', $this->getSupportedMethods(), true)
            || !\Payple::sameAmount($vars->PCD_REFUND_TOTAL, $purchase->product_purchase_price)
            || ($vars->PCD_PAY_RST ?? '') !== 'success'
            || ($vars->PCD_PAY_CODE ?? '') !== 'PAYC0000')
        {
            return $this->webhookError('msg_invalid_request');
        }
        if ($purchase->pay_status === 'REFUNDED')
        {
            return $this->webhookResult('NONE', $purchase);
        }
        if (!in_array($purchase->pay_status, ['DONE', 'REFUNDING'], true))
        {
            return $this->webhookError('msg_invalid_request', 409);
        }

        try
        {
            $verified = ($this->_callbackClient ?? new \Payple())->getVerifiedRefund($purchase);
        }
        catch (\Throwable $e)
        {
            return $this->webhookError('Payple 환불 내역을 확인할 수 없습니다.', 503);
        }

        // 웹훅으로 받은 값이 아닌 PG의 응답만 저장한다.
        unset($verified->PCD_PAYER_ID);
        return $this->webhookResult('REFUND', $purchase, ['pay_data' => $verified]);
    }
}
