<?php

/**
 * Hotopay Pro 라이선스 키를 검증한다.
 *
 * 라이선스 키는 "버전|만료일|도메인|도메인 해시|종류" 형식의 문자열을 개인키로 암호화한 것이다.
 */
class HotopayLicenseValidator
{
    private const LICENSE_VERSION = 'v1';
    private const LICENSE_TYPE = 'pro';
    private const BEGIN_MARK = '====== Begin Hotopay License Key ======';
    private const END_MARK = '======= End Hotopay License Key =======';

    private const PUBLIC_KEY = "-----BEGIN PUBLIC KEY-----\r\n"
        . "MIIBIjANBgkqhkiG9w0BAQEFAAOCAQ8AMIIBCgKCAQEA8ZBUAXwOAvB/ty52L0sZ\r\n"
        . "Rc2LLxE7hCi+nRfSp83dwyhXzlPqHDY8F9nABjLU75riUmGhcVzMVUKilu6PaXN6\r\n"
        . "tuhTFoB+es1MedPv5tskBNZcmkp5S0t+eBnlFmNsPlfoyJSWn/Y8PchFfY3PQLhS\r\n"
        . "LepH6b/jvXxiCTRsatr1hFmzYcsuv/SbCMkb4ip3PU/pnilCpdbYcFxVZD0kavN6\r\n"
        . "2b+sYrdMPPBZ+zZggmlanfZ2We3G+o8ZbK4+A0j5Ah9JwhtwCqN4oAD8yWh+5krt\r\n"
        . "48VqcHAmAOnHVEIwizyj2gHjcRYBO9BWmodntq7oBDE6oAwjPrPz5CPlzwuLkTNE\r\n"
        . "2QIDAQAB\r\n"
        . "-----END PUBLIC KEY-----";

    private function _hash($value)
    {
        return substr(sha1($value), 2, 8);
    }

    private function _decrypt($data)
    {
        $result = '';
        openssl_public_decrypt($data, $result, self::PUBLIC_KEY);

        return $result;
    }

    /**
     * @param string $license_key
     * @param bool $return_info true이면 유효 여부를 확인하지 않고 라이선스 정보를 배열로 반환한다. [버전, 만료일, 도메인, 도메인 해시, 종류]
     * @return bool|array
     */
    public function validate($license_key, $return_info = false)
    {
        $license_key = trim($license_key);
        if (strpos($license_key, self::BEGIN_MARK) !== 0 || strpos($license_key, self::END_MARK) !== strlen($license_key) - strlen(self::END_MARK))
        {
            return false;
        }

        $encoded = str_replace([self::BEGIN_MARK, self::END_MARK], '', $license_key);
        $encoded = strtr(preg_replace('/\r\n|\r|\n/', '', $encoded), '-_', '+/');
        $info = explode('|', $this->_decrypt(base64_decode($encoded)));
        if (count($info) !== 5)
        {
            return false;
        }
        if ($return_info)
        {
            return $info;
        }

        [$version, $expiry_date, $domain, $domain_hash, $type] = $info;
        $current_domain = $_SERVER['HTTP_HOST'];

        return $version === self::LICENSE_VERSION
            && $type === self::LICENSE_TYPE
            && !(date('Y-m-d') > $expiry_date)
            && $domain === $current_domain
            && $this->_hash($current_domain) === $domain_hash;
    }
}
