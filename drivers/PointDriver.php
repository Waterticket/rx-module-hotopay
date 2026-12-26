<?php

namespace Rhymix\Modules\Hotopay\Drivers;

use HotopayModel;

/**
 * 포인트 전액 결제 (결제 금액 0원)
 */
class PointDriver extends AbstractPaymentGateway
{
    public function getCode(): string
    {
        return 'point';
    }

    public function getSupportedMethods(): array
    {
        return ['point'];
    }

    public function isEnabled(object $config): bool
    {
        return true;
    }

    public function getProcessMetadata(object $purchase): array
    {
        return ['pay_method_korean' => '포인트 결제', 'pay_pg' => 'point'];
    }

    public function prepareOrder(object $purchase, object $vars, object $loggedInfo, object $config): \BaseObject
    {
        if (!$this->isSameAmount($purchase->product_purchase_price, 0))
        {
            return new \BaseObject(-1, '포인트 결제 정보가 올바르지 않습니다.');
        }
        return $this->successResult(['pay_data' => '', 'json_response' => []]);
    }

    public function approvePayment(object $purchase, object $vars, object $loggedInfo, object $config): \BaseObject
    {
        if ($rejection = $this->rejectUnapprovable($purchase, $vars))
        {
            return $rejection;
        }

        // 수량 검증이 추가되기 전에 생성된 주문도 있으므로 저장된 상품 목록을 다시 검증한다.
        $items = HotopayModel::getPurchaseItems($purchase->purchase_srl);
        $isValid = $purchase->pay_method === 'point' && $this->isSameAmount($purchase->product_purchase_price, 0)
            && is_numeric($purchase->used_point) && $purchase->used_point >= 0
            && is_array($items) && $items
            && count(array_filter($items, fn($item) => filter_var($item->quantity, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) !== false
                && is_numeric($item->purchase_price) && $item->purchase_price >= 0)) === count($items)
            && $this->isSameAmount(array_sum(array_column($items, 'purchase_price')), $purchase->used_point);
        if (!$isValid)
        {
            return new \BaseObject(-1, '포인트 결제 정보가 올바르지 않습니다.');
        }

        return $this->approvalResult($purchase, 'DONE', 'point', [
            'session_payload' => (object)[
                'orderId' => $vars->order_id,
                'p_status' => 'success',
                'method' => 'point',
                'product_title' => $purchase->title,
                'amount' => 0,
            ],
        ]);
    }

    /** 사용한 포인트는 환불 처리 과정의 refundUsedPoint()에서 반환하므로 여기서 지급하면 중복된다. */
    public function cancelPayment(object $purchase, string $cancelReason, int $cancelAmount, array $bankInfo, object $config): \BaseObject
    {
        return $this->successResult([]);
    }
}
