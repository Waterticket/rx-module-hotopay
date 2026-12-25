<?php

namespace Rhymix\Modules\Hotopay\Drivers;

/**
 * 무통장 입금
 */
class NAccountDriver extends AbstractPaymentGateway
{
    public function getCode(): string
    {
        return 'n_account';
    }

    public function getSupportedMethods(): array
    {
        return ['n_account'];
    }

    public function isEnabled(object $config): bool
    {
        return ($config->n_account_enabled ?? 'N') === 'Y' && !empty($config->n_account_string);
    }

    public function getProcessMetadata(object $purchase): array
    {
        return ['pay_method_korean' => '무통장 입금', 'pay_pg' => 'n_account'];
    }

    public function prepareOrder(object $purchase, object $vars, object $loggedInfo, object $config): \BaseObject
    {
        // 제어 문자와 HTML 태그 구분자를 제거한다. 올바르지 않은 UTF-8이면 null이 되어 기본값을 사용한다.
        $depositorName = is_string($vars->depositor_name ?? null) ? preg_replace('/[\p{Cc}\p{Cf}<>]/u', '', $vars->depositor_name) : '';
        $depositorName = mb_substr(trim($depositorName ?? ''), 0, 30);
        if ($depositorName === '')
        {
            $depositorName = mb_substr(($loggedInfo->user_name ?? '') ?: '구매자' . random_int(100, 999), 0, 6);
        }

        return $this->successResult(['pay_data' => json_encode(['depositor_name' => $depositorName]), 'json_response' => []]);
    }

    public function approvePayment(object $purchase, object $vars, object $loggedInfo, object $config): \BaseObject
    {
        if ($rejection = $this->rejectUnapprovable($purchase, $vars))
        {
            return $rejection;
        }

        $detail = (object)[
            'orderId' => $vars->order_id,
            'p_status' => 'success',
            'method' => 'n_account',
            'totalAmount' => $purchase->product_purchase_price,
            'depositor_name' => $this->decodePayDataList($purchase)[0]->depositor_name ?? '',
            'product_title' => $purchase->title,
        ];
        return $this->approvalResult($purchase, 'WAITING_FOR_DEPOSIT', 'n_account', [
            'session_payload' => $detail,
            'trigger_pay_data' => $detail,
        ]);
    }

    /** 실제 환불은 관리자가 직접 이체한다. */
    public function cancelPayment(object $purchase, string $cancelReason, int $cancelAmount, array $bankInfo, object $config): \BaseObject
    {
        return $this->successResult([]);
    }
}
