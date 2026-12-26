<?php

class Toss extends Hotopay {
    public static $TOSS_URL = 'https://api.tosspayments.com';
    private static $secret_key;

    public function __construct($is_billing = false)
    {
        $config = $this->getConfig();
        if ($is_billing)
        {
            self::$secret_key = $config->toss_payments_billing_secret_key;
        }
        else
        {
            self::$secret_key = $config->toss_payments_secret_key;
        }
    }

    public function getAccessToken()
    {
        return base64_encode(self::$secret_key.":");
    }

    /**
     * URL 경로에 삽입할 키가 올바른 형식인지 확인합니다. (paymentKey, billingKey)
     */
    private function _isValidPathKey($key): bool
    {
        return is_string($key) && preg_match('/^(?!\.{1,2}$)[\x21-\x7E]{1,200}$/D', $key);
    }

    /**
     * 키 형식이 올바르지 않아 API를 요청하지 않았을 때의 응답을 채웁니다.
     */
    private function _setInvalidKeyResponse(object $response): object
    {
        $response->error = -1;
        $response->message = '결제 키가 올바르지 않습니다.';
        $response->http_code = 400;
        $response->data = (object) array('code' => 'INVALID_REQUEST', 'message' => $response->message);

        return $response;
    }

    /**
     * paymentKey로 결제 정보를 조회합니다. (GET /v1/payments/{paymentKey})
     *
     * @param string $paymentKey
     * @return object error, message, http_code, data
     */
    public function getPaymentByPaymentKey(string $paymentKey): object
    {
        if (!$this->_isValidPathKey($paymentKey))
        {
            return $this->_setInvalidKeyResponse(new stdClass());
        }

        return $this->_requestPayment(rawurlencode($paymentKey));
    }

    private function _requestPayment(string $path): object
    {
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, self::$TOSS_URL."/v1/payments/".$path);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
        curl_setopt($ch, CURLOPT_HTTPHEADER, array('Authorization: Basic '.$this->getAccessToken()));
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
        $body = curl_exec($ch);

        $response = new stdClass();
        $response->http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $response->data = is_string($body) ? json_decode($body) : null;
        $response->error = ($response->http_code == 200 && is_object($response->data)) ? 0 : -1;
        $response->message = ($response->data->message) ?? 'success';

        return $response;
    }

    /**
     * paymentKey에 해당하는 결제 한 건을 취소합니다. (POST /v1/payments/{paymentKey}/cancel)
     *
     * @param mixed $payment_key
     * @param array $post_field cancelReason, cancelAmount, refundReceiveAccount
     * @return object error, message, http_code, data
     */
    public function cancelPaymentByPaymentKey($payment_key, array $post_field): object
    {
        if (!$this->_isValidPathKey($payment_key))
        {
            return $this->_setInvalidKeyResponse(new stdClass());
        }

        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, self::$TOSS_URL."/v1/payments/".rawurlencode($payment_key)."/cancel");
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
        curl_setopt($ch, CURLOPT_HTTPHEADER, array(
            'Content-Type: application/json',
            'Authorization: Basic '.$this->getAccessToken()
        ));
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($post_field));
        curl_setopt($ch, CURLOPT_POST, true);
        $body = curl_exec($ch);

        $response = new stdClass();
        $response->http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $response->data = is_string($body) ? json_decode($body) : null;
        $response->error = ($response->http_code == 200) ? 0 : -1;
        $response->message = ($response->data->message) ?? 'success';

        return $response;
    }

    public function acceptOrder($purchase_srl, $payment_key)
    {
        if (!$this->_isValidPathKey($payment_key))
        {
            return $this->_setInvalidKeyResponse(new stdClass());
        }

        $oHotopayModel = getModel('hotopay');
        $purchase = $oHotopayModel->getPurchase($purchase_srl);
        $amount = $purchase->product_purchase_price;
        $order_id = \Rhymix\Modules\Hotopay\Services\PurchaseStateService::getPgOrderId($purchase);

        $url = self::$TOSS_URL."/v1/payments/".rawurlencode($payment_key);
        $headers = array(
            'Content-Type: application/json',
            'Authorization: Basic '.$this->getAccessToken()
        );
        $post_field_string = json_encode(array(
            "orderId" => $order_id,
            "amount" => $amount
        ));

        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $post_field_string);
        curl_setopt($ch, CURLOPT_POST, true);
        $response_json = curl_exec($ch);
        $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);

        $output = json_decode($response_json);

        $response = new stdClass();
        $response->error = ($http_code == 200) ? 0 : -1;
        $response->message = ($output->message) ?? 'success';
        $response->http_code = $http_code;
        $response->data = $output;

        return $response;
    }

    public function cancelOrder($purchase_srl, $cancel_reason, $cancel_amount = -1, $bank_info = array())
    {
        $oHotopayModel = getModel('hotopay');
        $purchase = $oHotopayModel->getPurchase($purchase_srl);
        $pay_data_list = json_decode($purchase->pay_data);

        if ($purchase->is_billing != 'Y' || $pay_data_list instanceof stdClass)
        {
            $pay_data_list = array($pay_data_list);
        }

        $post_field = array(
            "cancelReason" => $cancel_reason
        );

        if($purchase->pay_method == 'v_account')
        {
            // 가상계좌는 환불 계좌 필수
            if(empty($bank_info)) return $this->createObject(-1, "환불 계좌를 입력해주세요.");

            $post_field["refundReceiveAccount"] = array(
                "bank" => $bank_info["bank"],
                "accountNumber" => $bank_info["accountNumber"],
                "holderName" => $bank_info["holderName"],
            );
        }

        $outputList = array();
        $failed = null;
        foreach ($pay_data_list ?: array() as $pay_data)
        {
            $amount = $purchase->product_purchase_price;

            if($cancel_amount > 0 && $cancel_amount < $amount)
            {
                // 부분 환불
                $post_field["cancelAmount"] = $cancel_amount;
            }

            if ($purchase->is_billing == 'Y')
            {
                // 전체 취소
                unset($post_field["cancelAmount"]);
                if (isset($pay_data->totalAmount))
                {
                    $post_field["cancelAmount"] = $pay_data->totalAmount;
                }
            }

            $output = $this->cancelPaymentByPaymentKey($pay_data->paymentKey ?? null, $post_field);

            if ($output->error != 0 && ($output->data->code ?? '') === 'ALREADY_CANCELED_PAYMENT')
            {
                // 이전 요청에서 취소되었지만 응답을 받지 못한 결제이므로 성공으로 보고, 오류 대신 실제 결제 정보를 저장한다.
                $payment = $this->getPaymentByPaymentKey($pay_data->paymentKey);
                $outputList[] = $payment->error == 0 ? $payment->data : $output->data;
                continue;
            }

            $outputList[] = $output->data;
            if ($output->error != 0)
            {
                $failed ??= $output;
            }
        }

        $response = new stdClass();
        $response->error = (!$failed && $outputList) ? 0 : -1;
        $response->message = ($failed->message) ?? 'success';
        $response->http_code = $failed ? $failed->http_code : ($outputList ? 200 : 0);
        $response->data = $outputList;
        
        return $response;
    }

    public function requestBillingKey(string $customerKey, string $authKey): BaseObject
    {
        $url = self::$TOSS_URL."/v1/billing/authorizations/issue";
        $headers = array(
            'Content-Type: application/json',
            'Authorization: Basic '.$this->getAccessToken()
        );
        $post_field_string = json_encode(array(
            'authKey' => $authKey,
            'customerKey' => $customerKey
        ));

        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $post_field_string);
        curl_setopt($ch, CURLOPT_POST, true);
        $response = curl_exec($ch);
        $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);

        $output = json_decode($response);

        $response = new BaseObject();
        $response->error = ($http_code == 200) ? 0 : -1;
        $response->message = ($output->message) ?? 'success';
        $response->http_code = $http_code;
        $response->data = $output;

        return $response;
    }

    /**
     * 저장된 빌링키로 결제합니다.
     *
     * 결제되었을 수 있지만 결과를 알 수 없으면 is_unknown 변수가 true입니다.
     *
     * @param object $subscription pg_order_id가 있으면 주문번호로 사용하고, 응답을 받지 못했을 때 그 번호로 실제 결제 여부를 조회합니다.
     */
    public function requestBilling(object $subscription): BaseObject
    {
        $oHotopayModel = HotopayModel::getInstance();
        $billingKeyObject = HotopayModel::getBillingKey($subscription->billing_key_idx);
        $billingKey = $oHotopayModel->decryptKey($billingKeyObject->key);
        if (!$this->_isValidPathKey($billingKey))
        {
            return $this->_setInvalidKeyResponse(new BaseObject());
        }

        $customerKey = "HTMEMBER".$subscription->member_srl;
        $purchase_srl = getNextSequence();
        $orderId = $subscription->pg_order_id ?? "HT".str_pad($purchase_srl, 4, "0", STR_PAD_LEFT);
        $member = MemberModel::getMemberInfoByMemberSrl($subscription->member_srl);

        $url = self::$TOSS_URL."/v1/billing/".rawurlencode($billingKey);
        $headers = array(
            'Content-Type: application/json',
            'Authorization: Basic '.$this->getAccessToken()
        );
        $post_field_string = json_encode(array(
            'customerKey' => $customerKey,
            'amount' => $subscription->price,
            'orderId' => $orderId,
            'orderName' => $subscription->item_name,
            'customerEmail' => $member->email_address ?? '',
            'customerName' => $member->user_name ?? '',
            'taxFreeAmount' => 0,
        ));

        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $post_field_string);
        curl_setopt($ch, CURLOPT_POST, true);
        $response = curl_exec($ch);
        $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);

        $output = is_string($response) ? json_decode($response) : null;
        // 거절 응답을 정상적으로 받은 경우만 결제되지 않은 것으로 본다. 같은 주문번호가 이미 처리된 경우도 결제되었을 수 있다.
        $is_unknown = !is_object($output) || $http_code >= 500 || in_array($http_code, array(409, 429))
            || ($http_code < 400 && ($output->status ?? '') !== 'DONE')
            || in_array($output->code ?? '', array('DUPLICATED_ORDER_ID', 'DUPLICATED_REQUEST', 'ALREADY_PROCESSED_PAYMENT', 'ALREADY_PROCESSING_REQUEST', 'ALREADY_COMPLETED_PAYMENT'), true);
        if ($is_unknown && isset($subscription->pg_order_id))
        {
            $payment = $this->_requestPayment('orders/'.rawurlencode($orderId));
            if ($payment->error == 0 && ($payment->data->status ?? '') === 'DONE' && ($payment->data->orderId ?? '') === $orderId
                && ($payment->data->totalAmount ?? null) == $subscription->price)
            {
                $http_code = 200;
                $output = $payment->data;
                $is_unknown = false;
            }
        }
        if (!is_object($output))
        {
            $output = new stdClass();
        }
        $output->purchase_srl = $purchase_srl;

        $response = new BaseObject();
        $response->error = ($http_code == 200) ? 0 : -1;
        $response->message = ($output->message) ?? 'success';
        $response->http_code = $http_code;
        $response->data = $output;
        $response->add('is_unknown', $is_unknown);

        return $response;
    }
}
