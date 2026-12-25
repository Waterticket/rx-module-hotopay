<?php

class Iamport extends Hotopay {
    public static $IAMPORT_URL = 'https://api.iamport.kr';

    private static $AccessToken = '';
    private static $AccessToken_Expires = 0;

    public function getAccessToken()
    {
        if(self::$AccessToken_Expires == 0)
        {
            if($this->getCache('Iamport_AccessToken'))
            {
                self::$AccessToken = $this->getCache('Iamport_AccessToken');
                self::$AccessToken_Expires = $this->getCache('Iamport_AccessToken_Expires');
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
        $this->deleteCache('Iamport_AccessToken');
        $this->deleteCache('Iamport_AccessToken_Expires');

        self::$AccessToken = '';
        self::$AccessToken_Expires = '';
    }

    private function _RequestAccessToken()
    {
        $config = $this->getConfig();
        $url = self::$IAMPORT_URL.'/users/getToken';
        $ch = curl_init();

        $post_data = [
            'imp_key' => $config->iamport_rest_api_key,
            'imp_secret' => $config->iamport_rest_api_secret,
        ];

        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
        curl_setopt($ch, CURLOPT_POST, 1);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $post_data);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);

        $headers = array();
        // $headers[] = 'Accept: application/json';
        // $headers[] = 'Content-Type: application/json';
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);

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
        if ($http_code != 200 || empty($result_data->response->access_token) || empty($result_data->response->expired_at))
        {
            // 실패한 응답은 캐시하지 않는다.
            self::$AccessToken = '';
            self::$AccessToken_Expires = 0;
            return;
        }

        self::$AccessToken = $result_data->response->access_token;
        self::$AccessToken_Expires = $result_data->response->expired_at - 300; // 5분정도 만료를 앞당김

        $this->setCache('Iamport_AccessToken', self::$AccessToken, self::$AccessToken_Expires - time());
        $this->setCache('Iamport_AccessToken_Expires', self::$AccessToken_Expires, self::$AccessToken_Expires - time());
    }
    
    // 결제내역 단건조회 API
    public function getPaymentByImpUid($imp_uid)
    {
        if (!is_string($imp_uid) || !preg_match('/^[A-Za-z0-9_\-]{1,64}$/D', $imp_uid))
        {
            return null;
        }

        $accessToken = $this->getAccessToken();
        if (!$accessToken)
        {
            return null;
        }

        $ch = curl_init();

        curl_setopt($ch, CURLOPT_URL, self::$IAMPORT_URL.'/payments/'.rawurlencode($imp_uid));
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'GET');
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);

        $headers = array();
        $headers[] = 'Content-Type: application/json';
        $headers[] = 'Authorization: Bearer '.$accessToken;
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);

        $result = curl_exec($ch);
        $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if (curl_errno($ch)) {
            debugPrint('Error:' . curl_error($ch));
        }

        if($http_code != 200)
        {
            debugPrint('Error: Http_code: '.$http_code);
        }

        $json_data = is_string($result) ? json_decode($result) : null;
        return ($http_code == 200) ? ($json_data->response ?? null) : null;
    }
}
