<?php

namespace Rhymix\Modules\Hotopay\Tests\Lib;

/**
 * HotoPay - 테스트 케이스의 공통 부모
 *
 * Copyright (c) Waterticket
 *
 * 테스트마다 설정, 세션, 목 서버를 초기화하고 끝나면 만든 데이터를 지운다.
 * 단언은 실패해도 예외를 던지지 않는다. 한 테스트의 여러 결과를 함께 보는 편이 원인을 좁히기 쉽다.
 */
abstract class TestCase
{
    public function setUp(): void
    {
        MockPgServer::reset();
        Fixture::reset();
    }

    public function tearDown(): void
    {
        foreach (MockPgServer::requests() as $request)
        {
            if ($request->unexpected)
            {
                Runner::fail(sprintf('등록하지 않은 외부 요청: %s %s', $request->method, $request->url));
            }
        }
        Fixture::cleanUp();
    }

    /** @param mixed $value */
    protected static function assertTrue($value, string $message = '참이어야 합니다'): void
    {
        Runner::assert($value === true, $message . ' — 실제: ' . self::_export($value));
    }

    /** @param mixed $value */
    protected static function assertFalse($value, string $message = '거짓이어야 합니다'): void
    {
        Runner::assert($value === false, $message . ' — 실제: ' . self::_export($value));
    }

    /**
     * @param mixed $expected
     * @param mixed $actual
     */
    protected static function assertSame($expected, $actual, string $message = '값이 같아야 합니다'): void
    {
        Runner::assert($expected === $actual, $message . "\n      기대: " . self::_export($expected) . "\n      실제: " . self::_export($actual));
    }

    protected static function assertContains(string $needle, string $haystack, string $message = '문자열이 포함되어야 합니다'): void
    {
        Runner::assert($needle === '' || strpos($haystack, $needle) !== false, $message . ' — ' . self::_export($needle) . ' / 실제: ' . self::_export(mb_substr($haystack, 0, 500)));
    }

    protected static function assertNotContains(string $needle, string $haystack, string $message = '문자열이 포함되면 안 됩니다'): void
    {
        $position = strpos($haystack, $needle);
        Runner::assert($position === false, $message . ' — ' . self::_export($needle) . ' / 위치: ' . self::_export(mb_strcut($haystack, max(0, (int)$position - 80), 240)));
    }

    protected static function assertThrows(string $class, callable $callback, string $message = '예외가 발생해야 합니다'): void
    {
        $thrown = null;
        try
        {
            $callback();
        }
        catch (\Throwable $e)
        {
            $thrown = $e;
        }
        Runner::assert($thrown instanceof $class, $message . ' — 기대: ' . $class . ' / 실제: ' . ($thrown ? get_class($thrown) . ': ' . $thrown->getMessage() : '예외 없음'));
    }

    /** BaseObject 형식의 응답이 성공인지 확인한다. */
    protected static function assertOk(object $output, string $message = '성공해야 합니다'): void
    {
        Runner::assert($output->toBool(), $message . ' — 실제 오류: ' . $output->getMessage());
    }

    /** BaseObject 형식의 응답이 실패인지, 오류 문구에 $contains(또는 언어 코드에 해당하는 문구)가 있는지 확인한다. */
    protected static function assertError(object $output, string $contains = '', string $message = '실패해야 합니다'): void
    {
        Runner::assert(!$output->toBool() && ($contains === '' || strpos($output->getMessage(), lang($contains)) !== false),
            $message . ($contains === '' ? '' : ' (' . $contains . ')') . ' — 실제: ' . ($output->toBool() ? '성공' : $output->getMessage()));
    }

    /** @param mixed $value */
    private static function _export($value): string
    {
        return is_object($value) || is_array($value) ? json_encode($value, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR) : var_export($value, true);
    }
}
