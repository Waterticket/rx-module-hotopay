<?php
namespace HotopayLib\Currency\driver;

class Hotoapi {
    public function __construct() {
    }

    public function getLatestCurrency(string $base = 'USD', array $symbols = ['KRW','JPY','CNY','EUR','USD'])
    {
        $curl = curl_init();
        $domain = \RX_BASEURL;

        curl_setopt_array($curl, array(
            CURLOPT_URL => "https://api.hoto.dev/exchange.json?domain=".$domain."&symbols=".implode(',', $symbols)."&base=$base",
            CURLOPT_HTTPHEADER => array(
                "Content-Type: application/json",
            ),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_ENCODING => "",
            CURLOPT_MAXREDIRS => 10,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_CUSTOMREQUEST => "GET"
        ));

        $response = curl_exec($curl);
        $http_code = curl_getinfo($curl, CURLINFO_HTTP_CODE);
        if ($http_code != 200)
            throw new \Exception("Hotoapi API Error: HTTP $http_code");

        $result = json_decode($response);

        if (empty($result->success) || empty($result->base) || empty($result->rates) || !is_object($result->rates))
            throw new \Exception("Hotoapi API Error: Invalid response");

        $arranged_data = array();
        $base = $result->base;
        foreach ($result->rates as $key => $value) {
            if (!is_numeric($value) || !is_finite((float)$value) || (float)$value <= 0)
                throw new \Exception("Hotoapi API Error: Invalid exchange rate ($key)");

            $arranged_data[] = array(
                "base_currency" => $base,
                "base_value" => 1,
                "target_currency" => $key,
                "target_value" => $value,
            );
        }

        return $arranged_data;
    }
}
