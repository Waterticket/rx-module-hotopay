<?php

namespace Rhymix\Modules\Hotopay\Drivers;

use HotopayModel;

/**
 * 토스페이먼츠 정기결제 (빌링)
 */
class TossBillingDriver extends AbstractPaymentGateway
{
    public function getCode(): string
    {
        return 'tossbill';
    }

    /** 저장된 빌링키로 결제하면 pay_method가 toss로 저장된다. */
    public function getSupportedMethods(): array
    {
        return ['card', 'toss'];
    }

    public function supportsOneTime(): bool
    {
        return false;
    }

    public function supportsBilling(): bool
    {
        return true;
    }

    public function isEnabled(object $config): bool
    {
        return ($config->toss_enabled ?? 'N') === 'Y' && ($config->toss_payments_billing_enabled ?? 'N') === 'Y'
            && !empty($config->toss_payments_billing_client_key) && !empty($config->toss_payments_billing_secret_key);
    }

    /** 결제창 스킨은 pay_pg가 toss이고 is_billing이 Y인지로 정기결제를 구분한다. */
    public function getProcessMetadata(object $purchase): array
    {
        return ['pay_method_korean' => $purchase->pay_method === 'card' ? '카드' : '토스결제', 'pay_pg' => 'toss'];
    }

    public function prepareOrder(object $purchase, object $vars, object $loggedInfo, object $config): \BaseObject
    {
        if (!$this->isLicenseValid($config))
        {
            return new \BaseObject(-1, '결제를 진행할 수 없습니다. 관리자에게 문의해주세요.');
        }

        $orderId = \Rhymix\Modules\Hotopay\Services\PurchaseStateService::getPgOrderId($purchase);
        return $this->successResult([
            'pay_data' => '',
            'json_response' => [
                'success_url' => '/hotopay/payStatus/tossbill/success/' . $orderId,
                'fail_url' => '/hotopay/payStatus/tossbill/fail/' . $orderId,
            ],
        ]);
    }

    public function approvePayment(object $purchase, object $vars, object $loggedInfo, object $config): \BaseObject
    {
        if ($rejection = $this->rejectUnapprovable($purchase, $vars))
        {
            return $rejection;
        }
        if (($purchase->is_billing ?? 'N') !== 'Y')
        {
            return new \BaseObject(-1, '결제 실패. (code: 1012)');
        }
        if (!$this->isLicenseValid($config))
        {
            return new \BaseObject(-1, '결제를 진행할 수 없습니다. 관리자에게 문의해주세요.');
        }

        // 한 건이라도 결제하기 전에 모든 상품을 검증한다.
        $items = $this->collectBillingItems($purchase);
        if (!$items)
        {
            return new \BaseObject(-1, 'INVALID_PERIOD 관리자에게 문의하세요');
        }

        $toss = new \Toss(true);
        $key = $this->_resolveBillingKey($toss, $purchase, $vars);
        if ($key instanceof \BaseObject)
        {
            return $key;
        }

        $attempts = [];
        $failure = null;
        try
        {
            foreach ($items as $item)
            {
                // 결제가 끝나기 전에 크론이 갱신 결제를 시도하지 않도록 ACTIVE가 아닌 상태로 추가한다.
                $subscription = $this->buildSubscription($purchase, $item, (int)$key->key_idx, 'PENDING');
                $subscription->item_name = sprintf('%s #%d', $purchase->title, $subscription->subscription_srl);
                HotopayModel::insertSubscription($subscription);

                // 상품마다 따로 결제하므로 주문의 PG 주문번호와 다른 번호를 사용한다. 토스는 짧은 주문번호를 거절한다.
                $subscription->pg_order_id = \Rhymix\Framework\Security::getRandomUUID();
                $attempt = (object)['subscription_srl' => $subscription->subscription_srl, 'order_id' => $subscription->pg_order_id, 'price' => $item->purchase_price, 'http_code' => null, 'payment' => null];
                $attempts[] = $attempt;
                HotopayModel::updatePurchaseItemSubscriptionSrl($item->item_srl, $subscription->subscription_srl);

                $response = $toss->requestBilling($subscription);
                $attempt->http_code = $response->http_code;
                $attempt->payment = $response->data;
                if (!$response->toBool() || ($response->data->status ?? '') !== 'DONE' || empty($response->data->paymentKey)
                    || !$this->isSameAmount($response->data->totalAmount ?? null, $item->purchase_price))
                {
                    $failure = $response->data->message ?? 'TOSS_BILLING_FAILED';
                    break;
                }

                HotopayModel::copyPurchaseExtraInfo($subscription->subscription_srl, $purchase->purchase_srl);
            }

            if ($failure === null)
            {
                foreach ($attempts as $attempt)
                {
                    HotopayModel::updateSubscription((object)['subscription_srl' => $attempt->subscription_srl, 'status' => 'ACTIVE']);
                }
            }
        }
        catch (\Throwable $e)
        {
            $failure = 'TOSS_BILLING_ERROR';
        }

        if ($failure !== null)
        {
            return $this->_compensate($toss, $purchase, $attempts, $failure);
        }

        $payments = array_column($attempts, 'payment');
        return $this->approvalResult($purchase, 'DONE', 'tossbill', [
            'pay_data' => json_encode($payments),
            'session_payload' => (object)[
                'method' => 'tossbill',
                'p_status' => 'success',
                'product_title' => $purchase->title,
                'orderId' => $vars->order_id,
                'pay_status' => 'DONE',
                'pay_data' => $payments,
                'amount' => $purchase->product_purchase_price,
                'payment' => $key->alias,
                'esti_billing_date' => date('Y-m-d', strtotime('+' . end($items)->billing_period . ' days')),
            ],
            'trigger_pay_data' => $payments,
            'billing_key_idx' => (int)$key->key_idx,
            'subscriptions_created' => true,
        ]);
    }

    /** 세션에서 선택한 빌링키를 확인하거나 새 빌링키를 발급받아 저장한다. */
    private function _resolveBillingKey(\Toss $toss, object $purchase, object $vars): object
    {
        if (isset($_SESSION['hotopay_billing_key']))
        {
            $key = HotopayModel::getBillingKey((int)($_SESSION['hotopay_billing_key']->key_idx ?? 0));
            unset($_SESSION['hotopay_billing_key']);
            if (empty($key->key_idx) || $key->pg !== 'toss')
            {
                return new \BaseObject(-1, '결제 실패. (code: 1017)');
            }
            if ($key->member_srl != $purchase->member_srl)
            {
                return new \BaseObject(-1, '결제 실패. (code: 1018)');
            }
            return $key;
        }

        // 빌링 결제 시 customerKey로 HTMEMBER{member_srl}을 사용하므로 발급 시에도 일치해야 한다.
        if (($vars->customerKey ?? null) !== 'HTMEMBER' . $purchase->member_srl || !is_string($vars->authKey ?? null) || $vars->authKey === '')
        {
            return new \BaseObject(-1, '결제 실패. (code: 1013)');
        }
        if ($purchase->pay_method !== 'card')
        {
            return new \BaseObject(-1, '결제 실패. (code: 1015)');
        }

        $response = $toss->requestBillingKey($vars->customerKey, $vars->authKey);
        if (!$response->toBool() || empty($response->data->billingKey) || empty($response->data->card->number))
        {
            return new \BaseObject(-1, '결제 실패. ' . ($response->data->message ?? '') . ' (code: 1014)');
        }

        $card = $response->data->card;
        $fields = [
            'key' => HotopayModel::getInstance()->encryptKey($response->data->billingKey),
            'key_hash' => strtoupper(hash('sha256', $purchase->member_srl . $card->number)),
        ];

        // 같은 카드 번호로 저장된 다른 PG의 키를 덮어쓰지 않도록 토스 키만 갱신한다.
        $key = array_values(array_filter(HotopayModel::getBillingKeys((int)$purchase->member_srl), fn($item) => $item->pg === 'toss' && $item->number === $card->number))[0] ?? null;
        if ($key)
        {
            HotopayModel::updateBillingKey((object)($fields + ['key_idx' => $key->key_idx]));
            return $key;
        }

        $key = (object)($fields + [
            'key_idx' => getNextSequence(),
            'member_srl' => $purchase->member_srl,
            'pg' => 'toss',
            'type' => 'billing',
            'payment_type' => 'card',
            'alias' => (($card->ownerType ?? '') . ($card->cardType ?? '')) ?: 'CARD',
            'number' => $card->number,
            'regdate' => time(),
        ]);
        HotopayModel::insertBillingKey($key);
        return $key;
    }

    /** 일부 상품의 결제가 실패했을 때 이미 결제된 건을 취소하고 구독을 해지한다. */
    private function _compensate(\Toss $toss, object $purchase, array $attempts, string $failure): \BaseObject
    {
        $compensationFailed = false;
        $payments = [];
        foreach ($attempts as $attempt)
        {
            $isCharged = $attempt->http_code == 200 && !empty($attempt->payment->paymentKey);
            $isCanceled = $isCharged && $toss->cancelPaymentByPaymentKey($attempt->payment->paymentKey, ['cancelReason' => '정기결제 등록 실패로 인한 자동 취소'])->error == 0;
            // 응답을 받지 못한 요청은 실제로 결제되었을 수 있으므로 관리자 확인이 필요하다.
            $isUnverified = $attempt->http_code !== null && ($attempt->http_code == 0 || $attempt->http_code >= 500);
            $compensationFailed = $compensationFailed || ($isCharged && !$isCanceled) || $isUnverified;

            $payments[] = [
                'subscription_srl' => $attempt->subscription_srl,
                'orderId' => $attempt->order_id,
                'paymentKey' => $attempt->payment->paymentKey ?? null,
                'amount' => $attempt->price,
                'charged' => $isCharged,
                'canceled' => $isCanceled,
                'unverified' => $isUnverified,
            ];

            try
            {
                HotopayModel::updateSubscription((object)['subscription_srl' => $attempt->subscription_srl, 'status' => $isCharged ? 'CANCELED_REFUND' : 'FAILED_INITIAL']);
            }
            catch (\Throwable $e)
            {
                // 구독은 PENDING 상태로 남아 갱신되지 않으므로, 나머지 결제 취소를 계속 진행한다.
                $compensationFailed = true;
            }
        }

        $payData = (object)['code' => 'TOSS_BILLING_FAILED', 'message' => $failure, 'payments' => $payments, 'compensation_failed' => $compensationFailed];
        return $this->failedResult($purchase, 'tossbill', $failure, '결제를 실패하였습니다. (code: 1016)', [
            'pay_data' => json_encode($payData),
            'trigger_pay_data' => $payData,
            'compensation_failed' => $compensationFailed,
        ]);
    }

    public function cancelPayment(object $purchase, string $cancelReason, int $cancelAmount, array $bankInfo, object $config): \BaseObject
    {
        return $this->cancelResult((new \Toss(true))->cancelOrder($purchase->purchase_srl, $cancelReason, $cancelAmount));
    }
}
