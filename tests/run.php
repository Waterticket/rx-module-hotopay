<?php

/**
 * HotoPay - 테스트 실행 진입점
 *
 * Copyright (c) Waterticket
 *
 *   php modules/hotopay/tests/run.php               전체
 *   php modules/hotopay/tests/run.php Unit          단위 테스트만
 *   php modules/hotopay/tests/run.php Integration   통합 테스트만
 *   php modules/hotopay/tests/run.php Concurrency   이름에 Concurrency가 든 파일만
 *
 * 종료 코드는 0(전부 통과) 또는 1(실패 있음)이다. 마지막 줄의 HOTOPAY_RESULT 표식까지 확인해야
 * "끝까지 실행됐다"를 보장할 수 있다 - 중간에 누군가 exit(0)을 불러도 성공처럼 보이기 때문이다.
 */

require_once __DIR__ . '/bootstrap.php';

use Rhymix\Modules\Hotopay\Tests\Lib\Fixture;
use Rhymix\Modules\Hotopay\Tests\Lib\MockPgServer;
use Rhymix\Modules\Hotopay\Tests\Lib\Runner;

Runner::write('hotopay 테스트 — DB: ' . config('db.master.database') . ', 캐시: ' . Rhymix\Framework\Cache::getDriverName() . "\n\n");

// 테스트가 중간에 죽거나 Ctrl+C로 끊겨도 픽스처는 반드시 걷는다.
register_shutdown_function([Fixture::class, 'finish']);
if (function_exists('pcntl_async_signals'))
{
    pcntl_async_signals(true);
    foreach ([SIGINT, SIGTERM, SIGHUP] as $signal)
    {
        pcntl_signal($signal, fn() => exit(1));
    }
}

MockPgServer::start();
Fixture::begin();
$result = Runner::run(__DIR__ . '/cases', $argv[1] ?? '');

Runner::write("\nHOTOPAY_RESULT: " . ($result === 0 ? 'PASS' : 'FAIL') . "\n");
exit($result);
