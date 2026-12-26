<?php

namespace Rhymix\Modules\Hotopay\Tests\Lib;

/**
 * HotoPay - 테스트 실행 환경
 *
 * Copyright (c) Waterticket
 *
 * PG 라이브러리는 https://api.tosspayments.com 같은 주소를 그대로 요청한다. 주소를 바꾸지 않고 실제 cURL 코드를
 * 검증하기 위해, 모든 HTTP 요청을 목 서버(MockPgServer)로 보내는 프록시 환경변수와 목 서버의 인증서를 신뢰하는
 * PHP 설정(curl.cainfo)을 사용한다. curl.cainfo는 실행 중에 바꿀 수 없으므로 프로세스를 새로 시작해야 한다.
 *
 * 덕분에 테스트는 어떤 경우에도 외부 서버에 접속하지 않는다.
 */
class Runtime
{
    /** 임시 디렉터리 안의 파일 경로. 워커 프로세스도 같은 디렉터리를 쓴다. */
    public static function path(string $name): string
    {
        return getenv('HP_RUNTIME_DIR') . '/' . $name;
    }

    /** 목 서버의 인증서를 신뢰하는 PHP 실행 명령 */
    public static function phpCommand(): array
    {
        return [PHP_BINARY, '-d', 'curl.cainfo=' . self::path('tls.crt'), '-d', 'openssl.cafile=' . self::path('tls.crt'), '-d', 'display_errors=stderr'];
    }

    /**
     * 임시 키를 만들고 같은 명령을 새 프로세스에서 다시 실행한 뒤 그 종료 코드로 끝낸다.
     *
     * @return never
     */
    public static function restart()
    {
        $dir = sys_get_temp_dir() . '/hotopay_test_' . bin2hex(random_bytes(8));
        mkdir($dir, 0700);
        putenv('HP_RUNTIME_DIR=' . $dir);
        self::_createKeys();

        // Ctrl+C는 자식 프로세스가 처리한다. 부모가 먼저 끝나면 임시 디렉터리를 지울 수 없다.
        if (function_exists('pcntl_signal'))
        {
            pcntl_signal(SIGINT, SIG_IGN);
        }
        $status = 1;
        passthru(implode(' ', array_map('escapeshellarg', [...self::phpCommand(), ...$_SERVER['argv']])), $status);

        array_map('unlink', array_filter(glob($dir . '/*'), 'is_file'));
        rmdir($dir);
        exit($status);
    }

    private static function _createKeys(): void
    {
        $hosts = ['api.tosspayments.com', 'api-m.paypal.com', 'api.paypal.com', 'kapi.kakao.com', 'api.iamport.kr', 'cpay.payple.kr',
            'democpay.payple.kr', 'api.hoto.dev', 'api.apilayer.com', 'api.exchangerate.host', 'api.github.com', 'evil.example.com'];
        file_put_contents(self::path('openssl.cnf'), "[req]\ndistinguished_name=dn\nx509_extensions=v3\n[dn]\n[v3]\nbasicConstraints=critical,CA:TRUE\n"
            . 'subjectAltName=' . implode(',', array_map(fn($host) => 'DNS:' . $host, $hosts)) . "\n");
        $options = ['config' => self::path('openssl.cnf'), 'digest_alg' => 'sha256', 'private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048];

        $tlsKey = openssl_pkey_new($options);
        $csr = openssl_csr_new(['commonName' => 'hotopay test'], $tlsKey, $options);
        openssl_x509_export_to_file(openssl_csr_sign($csr, null, $tlsKey, 2, $options), self::path('tls.crt'));
        openssl_pkey_export_to_file($tlsKey, self::path('tls.key'), null, $options);

        $licenseKey = openssl_pkey_new($options);
        openssl_pkey_export_to_file($licenseKey, self::path('license.key'), null, $options);
        file_put_contents(self::path('license.pub'), openssl_pkey_get_details($licenseKey)['key']);
    }
}
