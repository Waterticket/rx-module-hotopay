<?php

namespace Rhymix\Modules\Hotopay\Tests\Lib;

/**
 * HotoPay - 테스트 러너
 *
 * Copyright (c) Waterticket
 *
 * 의존성 없는 최소 러너다. 테스트를 돌리려고 서버에 도구를 깔아야 하면 아무도 돌리지 않는다.
 * 대신 assert 어휘는 PHPUnit과 같은 이름을 쓴다.
 */
class Runner
{
    /**
     * 결제 동작에는 영향이 없는 기존 코드의 경고. [파일, 메시지 정규식]
     *
     * 여기에 없는 경고는 모두 실패로 센다. services/와 drivers/의 경고는 추가하지 않는다.
     */
    private const KNOWN_WARNINGS = [
        // 회원 정보에 없는 속성을 읽어 customerEmail이 항상 비어 있다. (email_address의 오타)
        ['lib/Toss/Toss.php', '/^Undefined property: stdClass::\$email$/'],
        // 처음 설치하는 사이트에는 mid가 hotopay인 페이지가 아직 없다. 바로 이어서 만든다.
        ['hotopay.class.php', '/^Attempt to read property "module_srl" on null$/'],
        // Rhymix가 이미 정의한 상수이므로 크론의 define()은 효과가 없다.
        ['hotopay.cron.php', '/^Constant RX_BASEURL already defined/'],
        // 결제를 요청하지 않은 갱신(재고 부족 등)에는 PG 응답이 없다. null로 전달된다.
        ['hotopay.cron.php', '/^Undefined property: stdClass::\$pay_data$/'],
        // 관리자 화면은 purchase_srl과 purchase_id 중 하나만 보낸다.
        ['hotopay.admin.controller.php', '/^Undefined property: stdClass::\$purchase_id$/'],
        // 정렬 기준을 고르지 않은 주문 목록
        ['hotopay.admin.view.php', '/^Undefined property: stdClass::\$sort_(index|order)$/'],
        // 템플릿에서 아직 만들지 않은 변수를 확인하는 경우. 템플릿의 변수는 Context의 속성으로 컴파일된다.
        ['tpl/purchase_list.html.compiled.php', '/^Undefined property: stdClass::\$oMemberModel$/'],
        // 결제가 끝난 뒤 이동할 주소를 다른 모듈이 지정하지 않은 경우
        ['hotopay.view.php', '/^Undefined array key "__hotopay_purchase_(success|failed)_after_url__"$/'],
        // 결제 완료 화면에는 purchase를 전달하지 않아 적립 포인트 안내가 표시되지 않는다. status는 토스의 응답에만 있다.
        ['skins/default/order_success.html.compiled.php', '/^(Undefined property: stdClass::\$(purchase|status)|Attempt to read property "reward_point" on null)$/'],
        // 캐시에 없는 상품. null->product_srl은 null이므로 DB에서 읽는다.
        ['hotopay.model.php', '/^Attempt to read property "product_srl" on null$/'],
    ];

    /** @var array<array{0: string, 1: bool}> */
    private static array $_results = [];
    private static array $_failures = [];
    private static array $_knownWarnings = [];
    private static string $_current = '(부트스트랩)';
    private static array $_skips = [];
    private static int $_assertions = 0;

    /**
     * 화면에 출력한다. echo를 쓰면 PHP가 헤더를 이미 보낸 것으로 보아 http_response_code()가 경고를 낸다.
     */
    public static function write(string $message): void
    {
        file_put_contents('php://stdout', $message);
    }

    /**
     * 모듈 코드에서 난 경고와 사용 중단 알림을 실패로 기록한다.
     *
     * 없는 속성을 읽는 류의 경고는 금액이나 상태를 null로 계산했다는 뜻이라, 단언이 우연히 맞더라도 넘기면 안 된다.
     */
    public static function captureErrors(): void
    {
        set_error_handler(function (int $level, string $message, string $file, int $line) {
            $file = str_replace('\\', '/', $file);
            if (!(error_reporting() & $level) || !str_contains($file, '/modules/hotopay/') || str_contains($file, '/modules/hotopay/tests/'))
            {
                return true;
            }

            $location = substr($file, strpos($file, '/modules/hotopay/') + 17);
            foreach (self::KNOWN_WARNINGS as [$knownFile, $pattern])
            {
                if ($location === $knownFile && !($level & (E_DEPRECATED | E_USER_DEPRECATED)) && preg_match($pattern, $message))
                {
                    self::$_knownWarnings[$location . ':' . $line . ' ' . $message] = true;
                    return true;
                }
            }
            self::fail(($level & (E_DEPRECATED | E_USER_DEPRECATED) ? 'PHP 사용 중단 알림: ' : 'PHP 경고: ') . $message . ' @ ' . $location . ':' . $line);
            return true;
        });
    }

    /** @return string[] 워커 프로세스가 부모에게 전달할 실패 목록 */
    public static function getFailureMessages(): array
    {
        return array_column(self::$_failures, 1);
    }

    /** 분류(Unit, Integration)나 파일 이름 일부로 대상을 고른다. */
    public static function findFiles(string $caseDir, string $filter = ''): array
    {
        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($caseDir, \FilesystemIterator::SKIP_DOTS)) as $file)
        {
            $path = $file->getPathname();
            if (str_ends_with($path, 'Test.php') && ($filter === '' || stripos(substr($path, strlen($caseDir) + 1), $filter) !== false))
            {
                $files[] = $path;
            }
        }
        // 단위 테스트를 먼저 실행한다.
        usort($files, fn($a, $b) => [!str_contains($a, '/Unit/'), $a] <=> [!str_contains($b, '/Unit/'), $b]);
        return $files;
    }

    public static function run(string $caseDir, string $filter = ''): int
    {
        $start = microtime(true);
        foreach (self::findFiles($caseDir, $filter) as $file)
        {
            $name = substr($file, strlen($caseDir) + 1, -4);
            $class = 'Rhymix\\Modules\\Hotopay\\Tests\\Cases\\' . strtr($name, '/', '\\');
            $counts = [count(self::$_results), self::$_assertions, count(self::$_failures), microtime(true)];
            self::write(str_pad($name, 36));

            require_once $file;
            if (!class_exists($class, false))
            {
                self::$_current = $name;
                self::fail('클래스를 찾을 수 없습니다: ' . $class);
                self::$_results[] = [$name, false];
                self::write("F\n");
                continue;
            }
            self::_runClass(new $class());

            self::write(sprintf(" %d개 · 단언 %d개 · 실패 %d건 · %.1f초\n", count(self::$_results) - $counts[0], self::$_assertions - $counts[1],
                count(self::$_failures) - $counts[2], microtime(true) - $counts[3]));
        }

        Fixture::finish();
        self::$_current = '픽스처 정리';
        foreach (Fixture::findLeaks() as $leak)
        {
            self::fail('테스트 데이터가 남았습니다: ' . $leak);
        }
        return self::_report(microtime(true) - $start);
    }

    private static function _runClass(TestCase $instance): void
    {
        foreach (get_class_methods($instance) as $method)
        {
            if (!str_starts_with($method, 'test'))
            {
                continue;
            }

            self::$_current = (new \ReflectionClass($instance))->getShortName() . '::' . $method;
            $failureCount = count(self::$_failures);
            $counts = [self::$_assertions, count(self::$_skips)];
            foreach (['setUp', $method, 'tearDown'] as $step)
            {
                try
                {
                    // setUp이 실패해도 만들다 만 데이터를 지우기 위해 tearDown은 항상 실행한다.
                    if ($step !== $method || count(self::$_failures) === $failureCount)
                    {
                        $instance->$step();
                    }
                }
                catch (\Throwable $e)
                {
                    self::fail(($step === $method ? '' : $step . ': ') . get_class($e) . ': ' . $e->getMessage() . ' @ ' . str_replace(\RX_BASEDIR, '', $e->getFile()) . ':' . $e->getLine());
                }
            }

            // 예외가 발생해야만 단언하는 테스트가 아무것도 확인하지 않고 통과하는 것을 막는다.
            if (count(self::$_failures) === $failureCount && $counts === [self::$_assertions, count(self::$_skips)])
            {
                self::fail('단언을 한 번도 실행하지 않았습니다.');
            }
            $isPassed = count(self::$_failures) === $failureCount;
            self::$_results[] = [self::$_current, $isPassed];
            self::write($isPassed ? '.' : 'F');
        }
    }

    private static function _report(float $elapsed): int
    {
        $total = count(self::$_results);
        self::write("\n");

        // 한 개도 못 찾은 것은 통과가 아니다. 파일 이름 규칙이 바뀌었을 때 "0개 통과"로 초록불이 켜지는 것을 막는다.
        if ($total === 0)
        {
            self::write("테스트를 하나도 찾지 못했습니다 — cases/ 아래의 *Test.php를 확인하세요.\n");
            return 1;
        }

        foreach (self::$_failures as [$where, $message])
        {
            self::write("  ✗ {$where}\n    {$message}\n\n");
        }
        if (self::$_knownWarnings)
        {
            self::write("기존 코드의 알려진 경고 (실패로 세지 않음):\n  - " . implode("\n  - ", array_keys(self::$_knownWarnings)) . "\n\n");
        }
        if (self::$_skips)
        {
            self::write("건너뛴 테스트:\n  - " . implode("\n  - ", self::$_skips) . "\n\n");
        }
        self::write(sprintf("테스트 %d개 · 단언 %d개 · %.2f초 — %s\n", $total, self::$_assertions, $elapsed,
            self::$_failures ? sprintf('실패 %d건', count(self::$_failures)) : '전부 통과'));
        return self::$_failures ? 1 : 0;
    }

    /** 실패를 기록한다. 예외로 중단시키지 않고 모아서 보고한다. */
    public static function fail(string $message): void
    {
        self::$_failures[] = [self::$_current, $message];
    }

    /** 이 사이트에서는 안전하게 실행할 수 없는 테스트를 건너뛴다. CI에서는 검증이 빠진 것이므로 실패로 센다. */
    public static function skip(string $reason): void
    {
        if (getenv('CI') || getenv('HP_FRESH_INSTALL'))
        {
            self::fail('CI에서 건너뛸 수 없는 테스트입니다: ' . $reason);
            return;
        }
        self::$_skips[] = self::$_current . ': ' . $reason;
    }

    public static function assert(bool $isPassed, string $message): void
    {
        self::$_assertions++;
        if (!$isPassed)
        {
            // 같은 테스트의 여러 단언 중 어느 것이 깨졌는지 줄 번호로 찾을 수 있게 한다.
            $frame = array_find(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS), fn($frame) => str_ends_with($frame['file'] ?? '', 'Test.php'));
            self::fail($message . ($frame ? sprintf(' (%s:%d)', basename($frame['file']), $frame['line']) : ''));
        }
    }
}
