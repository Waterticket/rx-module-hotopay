<?php

class Payple extends Hotopay {
    public static $PAYPLE_URL = 'https://cpay.payple.kr'; // 서비스 도메인

    public function __construct()
    {
        $config = $this->getConfig();
        self::$PAYPLE_URL = 'https://cpay.payple.kr';
        if ($config->payple_server == 'demo')
        {
            self::$PAYPLE_URL = 'https://democpay.payple.kr'; // 테스트용 도메인
        }
    }

    /** Webhook fields are hints only; they are never proof of payment or ownership. */
    protected function requestJson(string $path, array $data): object
    {
        $config = $this->getConfig();
        $domain = $config->payple_referer_domain ?? '';
        if (!$domain || preg_match('/[\\r\\n]/', $domain))
        {
            throw new RuntimeException('Payple Referer domain must be configured.');
        }
        $ch = curl_init(self::$PAYPLE_URL . $path);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($data),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Cache-Control: no-cache', 'Referer: https://' . $domain],
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_SSLVERSION => CURL_SSLVERSION_TLSv1_2,
            CURLOPT_FOLLOWLOCATION => false,
        ]);
        $body = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $result = is_string($body) ? json_decode($body) : null;
        if ($status !== 200 || !is_object($result))
        {
            // The code is 4xx only if Payple explicitly rejected the request; otherwise the result is unknown.
            throw new RuntimeException('Payple verification unavailable.', is_object($result) ? $status : 0);
        }
        return $result;
    }

    /**
     * 페이플의 승인 응답에서 승인일(Ymd)을 반환한다. 승인일이 없거나 올바르지 않으면 null을 반환한다.
     *
     * @param mixed $payment
     */
    private function _getApprovalDate($payment): ?string
    {
        // Older versions may have saved an array of payment responses.
        if (is_array($payment)) $payment = end($payment);
        $date = substr(preg_replace('/[^0-9]/', '', $payment->PCD_PAY_TIME ?? ''), 0, 8);
        return strlen($date) === 8 && checkdate((int) substr($date, 4, 2), (int) substr($date, 6, 2), (int) substr($date, 0, 4)) ? $date : null;
    }

    /** PAY_DATE list responses include current state and remaining balance (single lookup does not). */
    public function getVerifiedRefund(object $purchase): object
    {
        $config = $this->getConfig();
        $date = $this->_getApprovalDate(json_decode($purchase->pay_data ?? ''));
        if ($date === null)
        {
            throw new RuntimeException('Stored Payple approval date is missing or invalid.');
        }
        $auth = $this->requestJson('/php/auth.php', [
            'cst_id' => $config->payple_cst_id,
            'custKey' => $config->payple_cust_key,
            'PCD_PAYCHK_LIST_FLAG' => 'Y',
        ]);
        if (($auth->result ?? '') !== 'success' || empty($auth->cst_id) || empty($auth->custKey) || empty($auth->AuthKey))
        {
            throw new RuntimeException('Payple verification authentication failed.');
        }
        $request = [
            'PCD_CST_ID' => $auth->cst_id, 'PCD_CUST_KEY' => $auth->custKey,
            'PCD_AUTH_KEY' => $auth->AuthKey, 'PCD_PAYCHK_LIST_FLAG' => 'Y',
            'PCD_START_DATE' => $date, 'PCD_END_DATE' => $date,
            'PCD_PAY_TYPE' => substr($purchase->pay_method, 6),
            'PCD_DATE_TYPE' => 'PAY_DATE', 'PCD_LIMIT' => 1000,
        ];
        $oid = \Rhymix\Modules\Hotopay\Services\PurchaseStateService::getPgOrderId($purchase);
        $seen = [];
        for ($page = 0; $page < 20; $page++)
        {
            $result = $this->requestJson('/php/PayChkActList.php', $request);
            if (($result->PCD_PAY_RST ?? 'success') !== 'success' || ($result->PCD_PAY_CODE ?? '') !== 'PCHK0000' || !is_array($result->PCD_DATA->PCD_CONTENT ?? null))
            {
                throw new RuntimeException('Invalid Payple verification response.');
            }
            foreach ($result->PCD_DATA->PCD_CONTENT as $payment)
            {
                if (($payment->PCD_PAY_OID ?? '') !== $oid) continue;
                if ((string) ($payment->PCD_CST_ID ?? '') !== (string) $config->payple_cst_id
                    || (string) ($payment->PCD_PAYER_NO ?? '') !== (string) $purchase->member_srl
                    || ($payment->PCD_PAY_TYPE ?? '') !== $request['PCD_PAY_TYPE']
                    || !self::sameAmount($payment->PCD_PAY_AMOUNT ?? null, $purchase->product_purchase_price)
                    || !self::sameAmount($payment->PCD_PAY_TOTAL ?? null, 0)
                    || ($payment->PCD_PAY_STATE ?? '') !== '승인취소완료')
                {
                    throw new RuntimeException('Payple full refund was not verified.');
                }
                return $payment;
            }
            if (($result->PCD_DATA->PCD_HAS_MORE ?? null) === false) break;
            $last = $result->PCD_DATA->PCD_LASTKEY ?? null;
            if (!is_string($last) || $last === '' || isset($seen[$last])) break;
            $seen[$last] = true;
            $request['PCD_LASTKEY'] = $last;
        }
        throw new RuntimeException('Payple transaction not found within verification limit.');
    }

    public static function sameAmount($actual, $expected): bool
    {
        return (is_int($actual) || is_string($actual)) && preg_match('/^[0-9]{1,10}$/D', (string) $actual)
            && (string) (int) $actual === (string) (int) $expected;
    }

    public function getPartnerAuth($PCD_PAYCANCEL_FLAG = false, $PCD_PAY_TYPE = '')
    {
        $config = $this->getConfig();
        $http_host = $_SERVER['HTTP_HOST'];

        if (empty($config->payple_referer_domain))
        {
            $config->payple_referer_domain = $http_host;
        }

        if ($http_host != $config->payple_referer_domain)
        {
            throw new Exception('Referer domain is not matched.');
        }

        $url = self::$PAYPLE_URL."/php/auth.php";
        $headers = array(
            'Content-Type: application/json;charset=utf-8',
            'Cache-Control: no-cache',
            'Referer: https://'.$config->payple_referer_domain,
        );
        $post_data = array(
            "cst_id" => $config->payple_cst_id,
            "custKey" => $config->payple_cust_key,
        );

        if ($PCD_PAYCANCEL_FLAG)
        {
            $post_data['PCD_PAYCANCEL_FLAG'] = 'Y';
        }

        if (!empty($PCD_PAY_TYPE))
        {
            $post_data['PCD_PAY_TYPE'] = $PCD_PAY_TYPE;
            $post_data['PCD_SIMPLE_FLAG'] = 'Y';
        }

        $post_field_string = json_encode($post_data);

        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
        curl_setopt($ch, CURLOPT_SSLVERSION, CURL_SSLVERSION_TLSv1_2);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $post_field_string);
        curl_setopt($ch, CURLOPT_POST, true);
        $response_json = curl_exec($ch);
        $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);

        $output = json_decode($response_json);

        $response = new stdClass();
        $response->error = ($http_code == 200 && ($output->result ?? '') == 'success') ? 0 : -1;
        $response->message = ($output->result_msg) ?? 'success';
        $response->http_code = $http_code;
        $response->data = $output;

        return $response;
    }

    public function confirmPaywork($vars, $purchase, $PCD_PAYER_ID)
    {
        $config = $this->getConfig();
        $http_host = $_SERVER['HTTP_HOST'];

        if (empty($config->payple_referer_domain))
        {
            $config->payple_referer_domain = $http_host;
        }

        if ($http_host != $config->payple_referer_domain)
        {
            return new BaseObject(-1, 'Referer domain is not matched.');
        }

        if (empty($vars->PCD_AUTH_KEY) || empty($vars->PCD_PAY_REQKEY) || empty($PCD_PAYER_ID))
        {
            return new BaseObject(-1, 'missing required parameters.');
        }

        $auth = json_decode($purchase->pay_data ?? '');
        if (!self::sameAmount($vars->PCD_PAY_TOTAL ?? null, $purchase->product_purchase_price)
            || ($vars->PCD_PAY_OID ?? '') !== \Rhymix\Modules\Hotopay\Services\PurchaseStateService::getPgOrderId($purchase)
            || !is_string($auth->AuthKey ?? null) || !is_string($vars->PCD_AUTH_KEY)
            || !hash_equals($auth->AuthKey, $vars->PCD_AUTH_KEY))
        {
            return new BaseObject(-1, '결제 인증 정보가 주문과 일치하지 않습니다.');
        }
        $path = $purchase->pay_method === 'paypl_transfer' ? '/php/PayConfirmAct.php?ACT_=PAYM' : '/php/PayCardConfirmAct.php?ACT_=PAYM';
        $post_data = array(
            "PCD_CST_ID" => $config->payple_cst_id,
            "PCD_CUST_KEY" => $config->payple_cust_key,
            "PCD_AUTH_KEY" => $vars->PCD_AUTH_KEY,
            "PCD_PAY_REQKEY" => $vars->PCD_PAY_REQKEY,
            "PCD_PAYER_ID" => $PCD_PAYER_ID,
        );

        try
        {
            $output = $this->requestJson($path, $post_data);
        }
        catch (\Throwable $e)
        {
            $error = new BaseObject(-1, 'Payple request failed.');
            $error->add('is_unknown', $e->getCode() < 400 || $e->getCode() >= 500);
            return $error;
        }

        if (($output->PCD_PAY_RST ?? '') != "success" || !in_array($output->PCD_PAY_CODE ?? '', ['0000', 'PCOF0000'], true))
        {
            return new BaseObject(-1, $output->PCD_PAY_MSG ?? 'Payple request failed.');
        }

        // The payment is already captured at this point, so a mismatch needs a manual review.
        $mismatch = null;
        if (($output->PCD_PAY_OID ?? '') !== \Rhymix\Modules\Hotopay\Services\PurchaseStateService::getPgOrderId($purchase)
            || (string) ($output->PCD_PAYER_NO ?? '') !== (string) $purchase->member_srl
            || ($output->PCD_PAY_TYPE ?? '') !== substr($purchase->pay_method, 6)
            || ($output->PCD_PAYER_ID ?? '') !== $PCD_PAYER_ID)
        {
            $mismatch = '결제 주문 또는 결제수단이 일치하지 않습니다.';
        }
        else if (!self::sameAmount($output->PCD_PAY_TOTAL ?? null, $vars->PCD_PAY_TOTAL))
        {
            $mismatch = '결제금액이 일치하지 않습니다. ERR1';
        }
        else if (!self::sameAmount($output->PCD_PAY_TOTAL ?? null, $purchase->product_purchase_price))
        {
            $mismatch = '결제금액이 일치하지 않습니다. ERR2';
        }

        $output_obj = $mismatch === null ? new BaseObject() : new BaseObject(-1, $mismatch);
        $output_obj->add('is_captured', $mismatch !== null);
        $output_obj->data = $output;
        return $output_obj;
    }

    /**
     * @param ?object $payment 아직 주문에 저장하지 않은 승인 응답. 생략하면 저장된 결제 데이터를 사용합니다.
     */
    public function cancelOrder($purchase_srl, $cancel_reason, $cancel_amount = -1, ?object $payment = null)
    {
        $config = $this->getConfig();
        $http_host = $_SERVER['HTTP_HOST'];

        if (empty($config->payple_referer_domain))
        {
            $config->payple_referer_domain = $http_host;
        }

        if ($http_host != $config->payple_referer_domain)
        {
            return new BaseObject(-1, 'Referer domain is not matched.');
        }

        $oHotopayModel = HotopayModel::getInstance();
        $purchase = $oHotopayModel->getPurchase($purchase_srl);
        $order_id = \Rhymix\Modules\Hotopay\Services\PurchaseStateService::getPgOrderId($purchase);
        if ($cancel_amount == -1)
        {
            $cancel_amount = $purchase->product_purchase_price;
        }

        $partner_auth = $this->getPartnerAuth(true);
        if ($partner_auth->error != 0)
        {
            return new BaseObject(-1, $partner_auth->message);
        }

        $partner_auth = $partner_auth->data;
        $cst_id = $partner_auth->cst_id;
        $cust_key = $partner_auth->custKey;
        $auth_key = $partner_auth->AuthKey;
        $PCD_PAY_URL = $partner_auth->PCD_PAY_URL;

        $url = self::$PAYPLE_URL.$PCD_PAY_URL;
        $headers = array(
            'Content-Type: application/json;charset=utf-8',
            'Cache-Control: no-cache',
            'Referer: https://'.$config->payple_referer_domain,
        );
        $post_data = array(
            "PCD_CST_ID" => $cst_id,
            "PCD_CUST_KEY" => $cust_key,
            "PCD_AUTH_KEY" => $auth_key,
            "PCD_REFUND_KEY" => $config->payple_refund_key,
            "PCD_PAYCANCEL_FLAG" => 'Y',
            "PCD_PAY_OID" => $order_id,
            // 자정을 넘겨 결제하면 주문일과 승인일이 다르다. 승인일이 저장되지 않은 이전 주문은 주문일을 사용한다.
            "PCD_PAY_DATE" => intval($this->_getApprovalDate($payment ?? json_decode($purchase->pay_data ?? '')) ?? date("Ymd", $purchase->regdate)),
            "PCD_REFUND_TOTAL" => $cancel_amount,
        );

        $post_field_string = json_encode($post_data);

        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
        curl_setopt($ch, CURLOPT_SSLVERSION, CURL_SSLVERSION_TLSv1_2);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $post_field_string);
        curl_setopt($ch, CURLOPT_POST, true);
        $response_json = curl_exec($ch);
        $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);

        $output = json_decode($response_json);
        $is_success = $http_code == 200 && is_object($output) && ($output->PCD_PAY_RST ?? '') == "success" && in_array($output->PCD_PAY_CODE ?? '', ['PAYC0000'], true);
        if(!$is_success)
        {
            return new BaseObject(-1, $output->PCD_PAY_MSG ?? 'Payple request failed.');
        }

        $cancel_obj = new stdClass();
        $cancel_obj->error = $is_success ? 0 : -1;
        $cancel_obj->message = $output->PCD_PAY_MSG;
        $cancel_obj->data = $output;

        return $cancel_obj;
    }

    /**
     * 저장된 빌링키로 결제합니다.
     *
     * 실패하면 결제되었을 수 있는 경우 is_unknown, 결제를 요청하기 전에 실패한 경우 is_not_requested 변수가 true입니다.
     *
     * @param object $subscription pg_order_id가 있으면 주문번호로 사용합니다.
     */
    public function requestBilling(object $subscription): object
    {
        $config = $this->getConfig();
        $billing_key = HotopayModel::getInstance()->decryptKey($subscription->billing_key);
        $auth_data = $this->getPartnerAuth(false, $subscription->payment_type);
        if ($auth_data->error != 0)
        {
            $error = new BaseObject(-1, $auth_data->message === 'success' ? '페이플 인증에 실패했습니다.' : $auth_data->message);
            $error->add('is_not_requested', true);
            return $error;
        }

        $auth_data = $auth_data->data;
        $cst_id = $auth_data->cst_id;
        $custKey = $auth_data->custKey;
        $AuthKey = $auth_data->AuthKey;
        $PCD_PAY_URL = $auth_data->PCD_PAY_URL;
        $purchase_srl = getNextSequence();

        $url = self::$PAYPLE_URL.$PCD_PAY_URL;
        $headers = array(
            'Content-Type: application/json;charset=utf-8',
            'Cache-Control: no-cache',
            'Referer: https://'.$config->payple_referer_domain,
        );
        $post_data = array(
            "PCD_CST_ID" => $cst_id,
            "PCD_CUST_KEY" => $custKey,
            "PCD_AUTH_KEY" => $AuthKey,
            "PCD_PAY_TYPE" => $subscription->payment_type,
            "PCD_PAYER_ID" => $billing_key, // 빌링키
            "PCD_PAY_GOODS" => $subscription->item_name,
            "PCD_SIMPLE_FLAG" => 'Y',
            "PCD_PAY_TOTAL" => $subscription->price,
            "PCD_PAY_OID" => $subscription->pg_order_id ?? "HT".str_pad($purchase_srl, 4, "0", STR_PAD_LEFT),
            "PCD_PAYER_NO" => $subscription->member_srl,
            "PCD_PAYER_NAME" => $subscription->nick_name,
            "PCD_PAYER_HP" => $subscription->phone_number,
            "PCD_PAYER_EMAIL" => $subscription->email_address,
        );

        $post_field_string = json_encode($post_data);

        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
        curl_setopt($ch, CURLOPT_SSLVERSION, CURL_SSLVERSION_TLSv1_2);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $post_field_string);
        curl_setopt($ch, CURLOPT_POST, true);
        $response_json = curl_exec($ch);
        $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);

        $output = is_string($response_json) ? json_decode($response_json) : null;
        $is_success = $http_code == 200 && is_object($output) && ($output->PCD_PAY_RST ?? '') == "success" && in_array($output->PCD_PAY_CODE ?? '', ['SPCD0000', 'SPAY0000'], true);
        if(!$is_success)
        {
            // 거절 응답을 정상적으로 받은 경우만 결제되지 않은 것으로 본다.
            $is_declined = is_object($output) && $http_code < 500 && ($output->PCD_PAY_RST ?? 'success') !== 'success';
            $error = new BaseObject(-1, $output->PCD_PAY_MSG ?? 'Payple request failed.');
            $error->add('is_unknown', !$is_declined);
            return $error;
        }

        $output->purchase_srl = $purchase_srl;

        $billing_obj = new BaseObject();
        $billing_obj->error = $is_success ? 0 : -1;
        $billing_obj->message = $output->PCD_PAY_MSG;
        $billing_obj->data = $output;

        return $billing_obj;
    }
}