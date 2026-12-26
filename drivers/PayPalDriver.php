<?php

namespace Rhymix\Modules\Hotopay\Drivers;

use HotopayModel;

/**
 * PayPal
 */
class PayPalDriver extends AbstractPaymentGateway
{
    public function getCode(): string
    {
        return 'paypal';
    }

    public function getSupportedMethods(): array
    {
        return ['paypal'];
    }

    public function isEnabled(object $config): bool
    {
        return ($config->paypal_enabled ?? 'N') === 'Y' && !empty($config->paypal_client_key) && !empty($config->paypal_secret_key);
    }

    public function getProcessMetadata(object $purchase): array
    {
        return ['pay_method_korean' => 'PayPal', 'pay_pg' => 'paypal'];
    }

    public function prepareOrder(object $purchase, object $vars, object $loggedInfo, object $config): \BaseObject
    {
        $usdTotal = HotopayModel::changeCurrency('KRW', 'USD', $purchase->product_purchase_price);
        if ($usdTotal === false || $usdTotal <= 0)
        {
            return new \BaseObject(-1, '환율 정보를 가져올 수 없거나 PayPal로 결제할 수 없는 금액입니다.');
        }
        $usdTotal = number_format($usdTotal, 2, '.', '');

        $order = (new \Paypal())->createOrder((object)[
            'order_id' => \Rhymix\Modules\Hotopay\Services\PurchaseStateService::getPgOrderId($purchase),
            'purchase' => (object)['total' => $usdTotal, 'currency_code' => 'USD'],
            'items' => [
                (object)[
                    'name' => $purchase->title,
                    'description' => ($config->shop_name ?? 'HotoPay') . '에서 판매하는 상품입니다.',
                    'value' => $usdTotal,
                    'count' => 1,
                ],
            ],
        ], $purchase->purchase_srl);
        if (empty($order->id) || empty($order->links->approve->href))
        {
            return new \BaseObject(-1, 'PayPal 주문을 생성하지 못했습니다.');
        }

        return $this->successResult(['pay_data' => json_encode($order), 'json_response' => []]);
    }

    public function approvePayment(object $purchase, object $vars, object $loggedInfo, object $config): \BaseObject
    {
        if ($rejection = $this->rejectUnapprovable($purchase, $vars))
        {
            return $rejection;
        }

        $paypalOrderId = $this->decodePayDataList($purchase)[0]->id ?? null;
        if (empty($vars->token) || empty($vars->PayerID) || !$paypalOrderId)
        {
            return new \BaseObject(-1, '결제 실패. (code: 1004)');
        }

        $paypal = new \Paypal();
        $detail = $paypal->getOrderDetails($paypalOrderId);
        if (!is_object($detail) || empty($detail->status))
        {
            return new \BaseObject(-1, 'PayPal 주문 정보를 확인할 수 없습니다. 잠시 후 페이지를 새로고침해주세요.');
        }

        $unit = $detail->purchase_units[0] ?? null;
        if (!in_array($detail->status, ['APPROVED', 'COMPLETED'], true) || ($unit->amount->currency_code ?? '') !== 'USD'
            || (isset($unit->custom_id) && !$this->isOrderId($unit->custom_id, $purchase)))
        {
            return $this->failedResult($purchase, 'paypal', $detail->status, 'PayPal 결제에 실패하였습니다.', [
                'trigger_pay_data' => $detail,
                'needs_review' => $detail->status === 'COMPLETED',
            ]);
        }

        // COMPLETED는 이전 요청에서 매입되었지만 응답을 받지 못한 주문이다.
        $capture = $detail->status === 'APPROVED' ? $paypal->captureOrder($paypalOrderId) : null;
        if (!is_object($capture) || $capture->_http_code >= 500)
        {
            $capture = $paypal->getOrderDetails($paypalOrderId);
            if (($capture->status ?? '') !== 'COMPLETED')
            {
                return $this->reviewResult('PayPal 결제 결과를 확인할 수 없습니다. 잠시 후 페이지를 새로고침해주세요.', true);
            }
            $capture->_http_code = 200;
        }

        $payment = $capture->purchase_units[0]->payments->captures[0] ?? null;
        $isValid = in_array($capture->_http_code, [200, 201], true)
            && ($capture->status ?? '') === 'COMPLETED'
            && ($payment->status ?? '') === 'COMPLETED'
            && ($payment->amount->currency_code ?? '') === 'USD'
            && $this->isSameAmount($payment->amount->value ?? null, $unit->amount->value ?? null)
            && (!isset($payment->custom_id) || $this->isOrderId($payment->custom_id, $purchase));
        unset($capture->_http_code);

        if (!$isValid)
        {
            // 매입 내역이 있으면 관리자가 확인할 수 있도록 응답을 저장한다.
            return $this->failedResult($purchase, 'paypal', $payment->status ?? $capture->name ?? 'CAPTURE_FAILED', 'PayPal 결제에 실패하였습니다.', [
                'pay_data' => $payment ? json_encode($capture) : null,
                'trigger_pay_data' => $capture,
                // PENDING은 PayPal이 매입을 보류한 상태로, 나중에 결제가 완료될 수 있다.
                'needs_review' => in_array($payment->status ?? $capture->status ?? '', ['COMPLETED', 'PENDING'], true),
            ]);
        }

        $sessionPayload = clone $detail;
        $sessionPayload->orderId = $vars->order_id;
        $sessionPayload->p_status = 'success';
        $sessionPayload->method = 'paypal';
        $sessionPayload->product_title = $purchase->title;

        return $this->approvalResult($purchase, 'DONE', 'paypal', [
            'pay_data' => json_encode($capture),
            'session_payload' => $sessionPayload,
            'trigger_pay_data' => $detail,
        ]);
    }

    public function cancelPayment(object $purchase, string $cancelReason, int $cancelAmount, array $bankInfo, object $config): \BaseObject
    {
        $usdAmount = 0;
        if ($cancelAmount > 0 && $cancelAmount < $purchase->product_purchase_price)
        {
            $usdAmount = HotopayModel::changeCurrency('KRW', 'USD', $cancelAmount);
            if ($usdAmount === false || $usdAmount <= 0)
            {
                return new \BaseObject(-1, '환율 정보를 가져올 수 없거나 PayPal로 환불할 수 없는 금액입니다.');
            }
            $usdAmount = number_format($usdAmount, 2, '.', '');
        }
        return $this->cancelResult((new \Paypal())->cancelOrder($purchase->purchase_srl, $cancelReason, $usdAmount));
    }
}
