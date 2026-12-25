<?php

namespace Rhymix\Modules\Hotopay\Drivers;

/**
 * 카카오페이
 */
class KakaoPayDriver extends AbstractPaymentGateway
{
    public function getCode(): string
    {
        return 'kakaopay';
    }

    public function getSupportedMethods(): array
    {
        return ['kakaopay'];
    }

    public function isEnabled(object $config): bool
    {
        return ($config->kakaopay_enabled ?? 'N') === 'Y' && !empty($config->kakaopay_admin_key) && !empty($config->kakaopay_cid_key);
    }

    public function getProcessMetadata(object $purchase): array
    {
        return ['pay_method_korean' => '카카오페이', 'pay_pg' => 'kakaopay'];
    }

    /** 준비와 승인의 partner_user_id가 같아야 하므로, 로그인 세션이 아닌 주문 회원의 아이디를 사용한다. */
    private function _getOwnerUserId(object $purchase): string
    {
        return (\MemberModel::getMemberInfoByMemberSrl($purchase->member_srl)->user_id ?? '') ?: 'hotopay_user';
    }

    public function prepareOrder(object $purchase, object $vars, object $loggedInfo, object $config): \BaseObject
    {
        $response = (new \KakaoPay())->createOrder($purchase, $purchase->purchase_srl, $this->_getOwnerUserId($purchase));
        if ($response->error != 0 || empty($response->data->tid))
        {
            return new \BaseObject(-1, $response->data->msg ?? '카카오페이 결제를 준비하지 못했습니다.');
        }
        return $this->successResult(['pay_data' => json_encode($response), 'json_response' => []]);
    }

    public function approvePayment(object $purchase, object $vars, object $loggedInfo, object $config): \BaseObject
    {
        if ($rejection = $this->rejectUnapprovable($purchase, $vars))
        {
            return $rejection;
        }

        $tid = $this->decodePayDataList($purchase)[0]->data->tid ?? null;
        if (empty($vars->pg_token) || !is_string($vars->pg_token) || !$tid)
        {
            return new \BaseObject(-1, '결제 실패. (code: 1005)');
        }

        $response = (new \KakaoPay())->acceptOrder($purchase->purchase_srl, $vars->pg_token, $this->_getOwnerUserId($purchase));
        $payment = $response->data;
        // 응답을 받지 못했거나 읽을 수 없으면 실제로 결제되었을 수 있다. 4xx 오류 응답만 PG가 거절한 것으로 본다.
        if (!is_object($payment) || $response->http_code >= 500 || ($response->http_code < 400 && empty($payment->approved_at)))
        {
            return $this->reviewResult('결제 승인 결과를 확인할 수 없습니다. 관리자에게 문의해주세요.', false);
        }
        if ($response->http_code >= 400)
        {
            return $this->failedResult($purchase, 'kakao', (string)($payment->code ?? 'KAKAOPAY_FAILED'), $payment->msg ?? '카카오페이 결제에 실패하였습니다.', [
                'trigger_pay_data' => $payment,
            ]);
        }

        if (!$this->isOrderId($payment->partner_order_id ?? null, $purchase)
            || ($payment->tid ?? null) !== $tid
            || !$this->isSameAmount($payment->amount->total ?? null, $purchase->product_purchase_price))
        {
            // 이미 승인된 결제이므로 관리자가 확인할 수 있도록 응답을 저장한다.
            return $this->failedResult($purchase, 'kakao', 'PAYMENT_MISMATCH', '결제 정보가 주문과 일치하지 않습니다.', [
                'pay_data' => json_encode($payment),
                'trigger_pay_data' => $payment,
                'needs_review' => true,
            ]);
        }

        $sessionPayload = clone $payment;
        $sessionPayload->method = 'kakaopay';
        $sessionPayload->p_status = 'success';
        $sessionPayload->product_title = $purchase->title;
        $sessionPayload->orderId = $vars->order_id;

        return $this->approvalResult($purchase, 'DONE', 'kakao', [
            'pay_data' => json_encode($payment),
            'session_payload' => $sessionPayload,
            'trigger_pay_data' => $payment,
        ]);
    }

    public function cancelPayment(object $purchase, string $cancelReason, int $cancelAmount, array $bankInfo, object $config): \BaseObject
    {
        return $this->cancelResult((new \KakaoPay())->cancelOrder($purchase->purchase_srl, $cancelReason, $cancelAmount));
    }
}
