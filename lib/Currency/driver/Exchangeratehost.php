<?php
namespace HotopayLib\Currency\driver;

class Exchangeratehost {
    private $api_key;

    public function __construct(string $api_key) {
        $this->api_key = $api_key;
    }

    public function getLatestCurrency(string $base = 'USD', array $symbols = ['KRW','JPY','CNY','EUR','USD'])
    {
        $curl = curl_init();

        curl_setopt_array($curl, array(
            CURLOPT_URL => "https://api.exchangerate.host/latest?access_key=".rawurlencode($this->api_key)."&symbols=".implode(',', $symbols)."&base=$base",
            CURLOPT_HTTPHEADER => array(
                "Content-Type: application/json",
            ),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_ENCODING => "",
            CURLOPT_MAXREDIRS => 10,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_CUSTOMREQUEST => "GET"
        ));

        $response = curl_exec($curl);
        $http_code = curl_getinfo($curl, CURLINFO_HTTP_CODE);
        if ($http_code != 200)
            throw new \Exception("Exchangeratehost API Error: HTTP $http_code");

        $result = json_decode($response);

        if (empty($result->success) || empty($result->base) || empty($result->rates) || !is_object($result->rates))
            throw new \Exception("Exchangeratehost API Error: Invalid response");

        $arranged_data = array();
        $base = $result->base;
        foreach ($result->rates as $key => $value) {
            if (!is_numeric($value) || !is_finite((float)$value) || (float)$value <= 0)
                throw new \Exception("Exchangeratehost API Error: Invalid exchange rate ($key)");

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
