<?php

namespace Rhymix\Modules\Hotopay\Tests\Lib;

/**
 * HotoPay - 테스트용 라이선스
 *
 * Copyright (c) Waterticket
 *
 * 정기결제와 포인트 적립은 라이선스가 있어야 동작하지만 실제 개인키는 테스트에 둘 수 없다. 그래서 실제
 * HotopayLicenseValidator 소스에서 **공개키만** 임시 키로 바꾼 클래스를 먼저 선언한다. 검증 로직은 실제 코드 그대로다.
 */
class License
{
    public static function load(): void
    {
        $source = file_get_contents(dirname(__DIR__, 2) . '/lib/HotopayLicenseValidator.php');
        $patched = preg_replace_callback('/(private const PUBLIC_KEY = ).+?;/s', fn($m) => $m[1] . var_export(file_get_contents(Runtime::path('license.pub')), true) . ';', $source, -1, $count);
        if ($count !== 1)
        {
            throw new \RuntimeException('HotopayLicenseValidator의 PUBLIC_KEY 상수를 찾을 수 없습니다.');
        }

        $file = Runtime::path('license_validator_' . getmypid() . '.php');
        file_put_contents($file, $patched);
        require_once $file;
        unlink($file);
    }

    /** 테스트용 개인키로 라이선스 키를 발급한다. 형식은 "버전|만료일|도메인|도메인 해시|종류"이다. */
    public static function issue(?string $domain = null, string $expiry = '+1 year', string $type = 'pro', string $version = 'v1', ?string $hash = null): string
    {
        $domain ??= $_SERVER['HTTP_HOST'];
        openssl_private_encrypt(implode('|', [$version, date('Y-m-d', strtotime($expiry)), $domain, $hash ?? substr(sha1($domain), 2, 8), $type]),
            $encrypted, file_get_contents(Runtime::path('license.key')));
        return "====== Begin Hotopay License Key ======\n" . chunk_split(strtr(base64_encode($encrypted), '+/', '-_'), 64, "\n") . '======= End Hotopay License Key =======';
    }
}
