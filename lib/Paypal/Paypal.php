<?php

class Paypal extends Hotopay {
    public static $PAYPAL_URL = 'https://api-m.paypal.com';

    private static $AccessToken = '';
    private static $AccessToken_Expires = 0;

    public function getAccessToken()
    {
        if(self::$AccessToken_Expires == 0)
        {
            if($this->getCache('Paypal_AccessToken'))
            {
                self::$AccessToken = $this->getCache('Paypal_AccessToken');
                self::$AccessToken_Expires = $this->getCache('Paypal_AccessToken_Expires');
            }
        }

        if(self::$AccessToken_Expires < time()) // 토큰 만료됨
        {
            $this->_RequestAccessToken();
        }

        return self::$AccessToken;
    }

    public function clearAccessToken()
    {
        $this->deleteCache('Paypal_AccessToken');
        $this->deleteCache('Paypal_AccessToken_Expires');

        self::$AccessToken = '';
        self::$AccessToken_Expires = '';
    }

    private function _RequestAccessToken()
    {
        $config = $this->getConfig();
        $url = self::$PAYPAL_URL.'/v1/oauth2/token';
        $ch = curl_init();

        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
        curl_setopt($ch, CURLOPT_POST, 1);
        curl_setopt($ch, CURLOPT_POSTFIELDS, "grant_type=client_credentials");
        curl_setopt($ch, CURLOPT_USERPWD, $config->paypal_client_key . ':' . $config->paypal_secret_key);

        $headers = array();
        $headers[] = 'Accept: application/json';
        $headers[] = 'Accept-Language: en_US';
        $headers[] = 'Content-Type: application/x-www-form-urlencoded';
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);

        $result = curl_exec($ch);
        $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        
        if (curl_errno($ch)) {
            debugPrint('Error:' . curl_error($ch));
        }

        if($http_code != 200)
        {
            debugPrint('Error: Http_code: '.$http_code);
        }

        $result_data = is_string($result) ? json_decode($result) : null;
        if ($http_code != 200 || empty($result_data->access_token) || empty($result_data->expires_in))
        {
            // 실패한 응답은 캐시하지 않는다.
            self::$AccessToken = '';
            self::$AccessToken_Expires = 0;
            return;
        }

        self::$AccessToken = $result_data->access_token;
        self::$AccessToken_Expires = time() + $result_data->expires_in - 300; // 5분정도 만료를 앞당김

        $this->setCache('Paypal_AccessToken', self::$AccessToken, self::$AccessToken_Expires - time());
        $this->setCache('Paypal_AccessToken_Expires', self::$AccessToken_Expires, self::$AccessToken_Expires - time());
    }

    public function createOrder($order, $order_srl)
    {
        $order_id = $order->order_id ?? \Rhymix\Modules\Hotopay\Services\PurchaseStateService::formatOrderId((int)$order_srl);
        $accessToken = $this->getAccessToken();
        $base_url = $this->_getCallbackBaseUrl();
        $post_field = array(
            "intent" => "CAPTURE",
            "application_context" => array(
                "return_url" => "{$base_url}/hotopay/payStatus/paypal/success/{$order_id}",
                "cancel_url" => "{$base_url}/hotopay/payStatus/paypal/fail/{$order_id}",
                "brand_name" => "HotoPay",
                "locale" => "ko-KR",
                "landing_page" => "LOGIN",
                "user_action" => "PAY_NOW"
            ),
            "purchase_units" => array(
                array(
                    "custom_id" => $order_id,
                    "amount" => array(
                        "currency_code" => $order->purchase->currency_code,
                        "value" => $order->purchase->total,
                        "breakdown" => array("item_total"=>array("value" => $order->purchase->total, "currency_code" => $order->purchase->currency_code))
                    ),
                    "items" => array()
                )
            )
        );

        foreach($order->items as $item)
        {
            $temp_item = new stdClass();
            $temp_item->name = $item->name;
            $temp_item->description = $item->description;
            $temp_item->quantity = $item->count;
            $temp_item->unit_amount = array("value" => $item->value, "currency_code" => $order->purchase->currency_code);

            array_push($post_field['purchase_units'][0]['items'], $temp_item);
        }

        $ch = curl_init();

        curl_setopt($ch, CURLOPT_URL, self::$PAYPAL_URL.'/v2/checkout/orders');
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
        curl_setopt($ch, CURLOPT_POST, 1);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($post_field));

        $headers = array();
        $headers[] = 'Content-Type: application/json';
        $headers[] = 'Authorization: Bearer '.$accessToken;
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);

        $result = curl_exec($ch);
        if (curl_errno($ch)) {
            debugPrint('Error:' . curl_error($ch));
        }

        $result_data = is_string($result) ? json_decode($result) : null;

        $pay_object = new stdClass();
        $pay_object->id = $result_data->id ?? null;
        $pay_object->status = $result_data->status ?? null;
        $pay_object->links = new stdClass();

        if (!empty($result_data->links) && is_array($result_data->links))
        {
            foreach($result_data->links as $link)
            {
                $pay_object->links->{$link->rel} = $link;
            }
        }

        return $pay_object;
    }

    /**
     * PayPal 주문 ID가 올바른 형식인지 확인합니다.
     */
    private function _isValidOrderId($id): bool
    {
        return is_string($id) && preg_match('/^[A-Za-z0-9\-]{1,64}$/D', $id);
    }

    public function getOrderDetails($id)
    {
        if (!$this->_isValidOrderId($id))
        {
            return null;
        }

        $accessToken = $this->getAccessToken();
        $ch = curl_init();

        curl_setopt($ch, CURLOPT_URL, self::$PAYPAL_URL.'/v2/checkout/orders/'.rawurlencode($id));
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'GET');

        $headers = array();
        $headers[] = 'Content-Type: application/json';
        $headers[] = 'Authorization: Bearer '.$accessToken;
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);

        $result = curl_exec($ch);
        if (curl_errno($ch)) {
            debugPrint('Error:' . curl_error($ch));
        }

        return is_string($result) ? json_decode($result) : null;
    }

    public function authorizeOrder($id)
    {
        if (!$this->_isValidOrderId($id))
        {
            return;
        }

        $accessToken = $this->getAccessToken();
        $ch = curl_init();

        curl_setopt($ch, CURLOPT_URL, self::$PAYPAL_URL.'/v2/checkout/orders/'.rawurlencode($id).'/authorize');
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
        curl_setopt($ch, CURLOPT_POST, 1);

        $headers = array();
        $headers[] = 'Content-Type: application/json';
        $headers[] = 'Authorization: Bearer '.$accessToken;
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);

        $result = curl_exec($ch);
        if (curl_errno($ch)) {
            debugPrint('Error:' . curl_error($ch));
        }
    }

    /**
     * 주문을 매입합니다. 응답을 받은 경우 HTTP 상태 코드를 _http_code에 담아 반환하고, 통신에 실패하면 null을 반환합니다.
     */
    public function captureOrder($id)
    {
        if (!$this->_isValidOrderId($id))
        {
            return null;
        }

        $accessToken = $this->getAccessToken();
        $ch = curl_init();

        curl_setopt($ch, CURLOPT_URL, self::$PAYPAL_URL.'/v2/checkout/orders/'.rawurlencode($id).'/capture');
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
        curl_setopt($ch, CURLOPT_POST, 1);

        $headers = array();
        $headers[] = 'Content-Type: application/json';
        $headers[] = 'Authorization: Bearer '.$accessToken;
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);

        $result = curl_exec($ch);
        if (curl_errno($ch)) {
            debugPrint('Error:' . curl_error($ch));
        }
        $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);

        $decoded = is_string($result) ? json_decode($result) : null;
        if (!is_object($decoded))
        {
            return null;
        }

        $decoded->_http_code = $http_code;
        return $decoded;
    }

    public function cancelOrder($order_srl, $cancel_reason = '', $cancel_amount = 0)
    {
        $oHotopayModel = getModel('hotopay');
        $purchase = $oHotopayModel->getPurchase($order_srl);
        $order_id = 'HT'.str_pad($order_srl, 4, "0", STR_PAD_LEFT);
        $pay_data = json_decode($purchase->pay_data);
        $refund_link = '';
        
        foreach($pay_data->purchase_units[0]->payments->captures[0]->links ?? array() as $link)
        {
            if($link->rel == "refund")
            {
                $refund_link = $link->href;
                break;
            }
        }

        if($refund_link == '')
            return $this->createObject(-1, 'Paypal 환불 링크를 가져올 수 없습니다.');

        // PayPal은 api-m 호스트로 요청해도 api 호스트의 링크를 반환할 수 있으므로 두 공식 호스트만 허용한다.
        $paypal_host = parse_url(self::$PAYPAL_URL, PHP_URL_HOST);
        $refund_url = parse_url($refund_link);
        if (($refund_url['scheme'] ?? '') !== 'https'
            || !in_array($refund_url['host'] ?? '', array($paypal_host, preg_replace('/^api-m\./', 'api.', $paypal_host)), true)
            || isset($refund_url['user']) || ($refund_url['port'] ?? 443) !== 443)
        {
            return $this->createObject(-1, 'Paypal 환불 링크가 올바르지 않습니다.');
        }

        $post_field = array(
            "invoice_number" => $order_id,
        );

        if($cancel_reason != '')
        {
            $post_field["reason"] = $cancel_reason;
        }

        if($cancel_amount != 0)
        {
            $post_field["amount"] = array(
                "value" => $cancel_amount,
                "currency_code" => "USD"
            );
        }

        $accessToken = $this->getAccessToken();
        $ch = curl_init();

        curl_setopt($ch, CURLOPT_URL, $refund_link);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
        curl_setopt($ch, CURLOPT_POST, 1);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($post_field));

        $headers = array();
        $headers[] = 'Content-Type: application/json';
        $headers[] = 'Authorization: Bearer '.$accessToken;
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);

        $result = curl_exec($ch);
        $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if (curl_errno($ch)) {
            debugPrint('Error:' . curl_error($ch));
        }
        $response_data = is_string($result) ? json_decode($result) : null;

        $response = new stdClass();
        $response->error = ($http_code == 201) ? 0 : -1;
        $response->message = ($http_code == 201) ? 'success' : '환불을 실패하였습니다. 데이터를 확인해주세요.';
        $response->data = $response_data;

        return $response;
    }
}
