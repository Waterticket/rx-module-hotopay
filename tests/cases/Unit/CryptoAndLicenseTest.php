<?php

namespace Rhymix\Modules\Hotopay\Tests\Cases\Unit;

use Rhymix\Modules\Hotopay\Tests\Lib\Fixture;
use Rhymix\Modules\Hotopay\Tests\Lib\License;
use Rhymix\Modules\Hotopay\Tests\Lib\Runtime;
use Rhymix\Modules\Hotopay\Tests\Lib\TestCase;

/**
 * 빌링키 암호화와 라이선스 검증
 *
 * Copyright (c) Waterticket
 */
class CryptoAndLicenseTest extends TestCase
{
    public function testSodiumRoundTrip(): void
    {
        $model = \HotopayModel::getInstance();
        foreach (['billing-key', 'a:b:c', '한글 키', str_repeat('x', 200), "\0\x01\xff", '0'] as $key)
        {
            $encrypted = $model->encryptKey($key);
            self::assertTrue(strpos($encrypted, 'sodium:') === 0, 'sodium: 접두사');
            self::assertNotContains(base64_encode($key), $encrypted);
            self::assertSame($key, $model->decryptKey($encrypted));
        }
    }

    public function testNonceIsUniquePerCall(): void
    {
        $encrypted = array_map(fn() => \HotopayModel::getInstance()->encryptKey('same-key'), range(1, 50));
        self::assertSame(50, count(array_unique($encrypted)), '같은 키를 암호화해도 결과가 달라야 한다');
        self::assertSame(50, count(array_unique(array_map(fn($value) => substr(base64_decode(substr($value, 7)), 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $encrypted))), 'nonce를 재사용하면 안 된다');
    }

    public function testTamperedCiphertextIsRejected(): void
    {
        $model = \HotopayModel::getInstance();
        $raw = base64_decode(substr($model->encryptKey('billing-key'), 7));
        // nonce, 인증 태그, 암호문 어느 한 비트만 바뀌어도 복호화할 수 없어야 한다.
        for ($i = 0; $i < strlen($raw); $i++)
        {
            $tampered = $raw;
            $tampered[$i] = chr(ord($tampered[$i]) ^ 1);
            self::assertThrows(\RuntimeException::class, fn() => $model->decryptKey('sodium:' . base64_encode($tampered)), $i . '번째 바이트 변조');
        }
        foreach ([
            '짧은 데이터' => 'sodium:' . base64_encode(substr($raw, 0, 39)),
            '잘린 데이터' => 'sodium:' . base64_encode(substr($raw, 0, -1)),
            'base64 오류' => 'sodium:!!!not-base64!!!',
            '빈 데이터' => 'sodium:',
            '알 수 없는 접두사' => 'rot13:abc',
            '접두사 없음' => 'plain-billing-key',
            '빈 문자열' => '',
        ] as $name => $value)
        {
            self::assertThrows(\RuntimeException::class, fn() => $model->decryptKey($value), $name);
        }
    }

    public function testErrorDoesNotLeakKey(): void
    {
        $exception = null;
        try
        {
            \HotopayModel::getInstance()->decryptKey('rot13:TOPSECRETKEY');
        }
        catch (\RuntimeException $e)
        {
            $exception = $e;
        }
        self::assertTrue($exception !== null, '알 수 없는 암호화 방식이면 예외가 발생해야 한다');
        self::assertNotContains('TOPSECRETKEY', (string)$exception, '예외와 스택 추적에 키가 포함되면 안 된다');
    }

    public function testNoneModeKeepsColons(): void
    {
        $model = \HotopayModel::getInstance();
        self::assertSame('none:a:b:c', $model->encryptKey('a:b:c', 'none'));
        self::assertSame('a:b:c', $model->decryptKey('none:a:b:c'));
        self::assertSame('', $model->decryptKey('none:'));
        self::assertThrows(\RuntimeException::class, fn() => $model->encryptKey('key', 'rot13'), '지원하지 않는 암호화 방식');
        Fixture::setConfig(['hotopay_billingkey_encryption' => 'none']);
        self::assertSame('none:key', $model->encryptKey('key'), '모듈 설정을 따른다');
    }

    public function testMasterKeyIsRequired(): void
    {
        $masterKey = config('crypto.encryption_key');
        $encrypted = \HotopayModel::getInstance()->encryptKey('billing-key');
        try
        {
            \Rhymix\Framework\Config::set('crypto.encryption_key', '');
            self::assertThrows(\RuntimeException::class, fn() => \HotopayModel::getInstance()->encryptKey('key'), '암호화 키가 없으면 평문으로 저장하지 않고 중단한다');
            \Rhymix\Framework\Config::set('crypto.encryption_key', 'another-key');
            self::assertThrows(\RuntimeException::class, fn() => \HotopayModel::getInstance()->decryptKey($encrypted), '사이트 암호화 키가 바뀐 경우');
        }
        finally
        {
            \Rhymix\Framework\Config::set('crypto.encryption_key', $masterKey);
        }
    }

    public function testValidLicense(): void
    {
        $validator = new \HotopayLicenseValidator();
        $key = License::issue();
        self::assertTrue($validator->validate($key));
        self::assertTrue($validator->validate("\r\n" . str_replace("\n", "\r\n", $key) . "\n"), '줄바꿈 형식이 달라도 유효하다');
        self::assertTrue($validator->validate(License::issue(null, 'today')), '만료일 당일까지 유효하다');
        $info = $validator->validate($key, true);
        self::assertSame(['v1', $_SERVER['HTTP_HOST'], 'pro'], [$info[0], $info[2], $info[4]]);
    }

    public function testInvalidLicenses(): void
    {
        $validator = new \HotopayLicenseValidator();
        $valid = License::issue();
        foreach ([
            '만료' => License::issue(null, '-1 day'),
            '다른 도메인' => License::issue('other.example.com'),
            '도메인 해시 불일치' => License::issue(null, '+1 year', 'pro', 'v1', '00000000'),
            '다른 종류' => License::issue(null, '+1 year', 'free'),
            '다른 버전' => License::issue(null, '+1 year', 'pro', 'v2'),
            '빈 값' => '',
            '형식 없음' => 'garbage',
            '표식만 있음' => "====== Begin Hotopay License Key ======\n======= End Hotopay License Key =======",
            '시작 표식 없음' => substr($valid, 10),
            '끝 표식 없음' => substr($valid, 0, -10),
            'base64 오류' => "====== Begin Hotopay License Key ======\n!!!!\n======= End Hotopay License Key =======",
        ] as $name => $key)
        {
            self::assertFalse($validator->validate($key), $name);
        }
        self::assertFalse($validator->validate('garbage', true), '읽을 수 없는 키는 정보도 반환하지 않는다');

        // 서명 부분의 글자를 하나씩 바꿔 본다.
        for ($i = 50; $i < 300; $i += 25)
        {
            $tampered = $valid;
            $tampered[$i] = $tampered[$i] === 'A' ? 'B' : 'A';
            self::assertFalse($validator->validate($tampered), $i . '번째 글자 변조');
        }
    }

    public function testLicenseIsBoundToCurrentDomain(): void
    {
        $key = License::issue();
        $host = $_SERVER['HTTP_HOST'];
        try
        {
            $_SERVER['HTTP_HOST'] = 'attacker.example.com';
            self::assertFalse((new \HotopayLicenseValidator())->validate($key));
        }
        finally
        {
            $_SERVER['HTTP_HOST'] = $host;
        }
    }

    /** 배포되는 검증 클래스가 테스트용 개인키로 만든 라이선스를 받아들이면 안 된다. */
    public function testShippedValidatorRejectsForeignSignature(): void
    {
        $file = Runtime::path('shipped_validator.php');
        file_put_contents($file, str_replace('class HotopayLicenseValidator', 'class HotopayShippedLicenseValidator', file_get_contents(dirname(__DIR__, 3) . '/lib/HotopayLicenseValidator.php')));
        require_once $file;
        unlink($file);
        self::assertFalse((new \HotopayShippedLicenseValidator())->validate(License::issue()));
        self::assertFalse((new \HotopayShippedLicenseValidator())->validate(License::issue(), true));
    }

    public function testNoDynamicCodeExecution(): void
    {
        $root = dirname(__DIR__, 3);
        foreach ([...glob($root . '/*.php'), ...glob($root . '/{services,drivers,lib,lib/*}/*.php', GLOB_BRACE)] as $file)
        {
            // 따옴표나 괄호 같은 한 글자 토큰은 배열이 아니라 문자열이다.
            $calls = array_filter(token_get_all(file_get_contents($file)), fn($token) => is_array($token) && ($token[0] === T_EVAL || ($token[0] === T_STRING && in_array(strtolower($token[1]), ['create_function', 'shell_exec', 'passthru', 'proc_open', 'popen'], true))));
            self::assertSame([], array_column($calls, 1), basename($file) . '에 동적으로 코드를 실행하는 구문이 있으면 안 된다');
        }
    }
}
