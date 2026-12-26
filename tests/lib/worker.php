<?php

/**
 * HotoPay - 별도 프로세스로 실행하는 작업
 *
 * Copyright (c) Waterticket
 *
 * 웹에서 들어온 요청 하나를 흉내 낸다. 표준 입력으로 작업을 받고, 준비가 되면 READY를 찍은 뒤 출발 신호를
 * 기다린다. 결과는 HP_WORKER_RESULT로 시작하는 한 줄로 돌려준다. 웹훅처럼 die()로 끝나는 작업도 결과를 남긴다.
 *
 * php -S의 라우터로 실행하면 업로드한 파일을 실제 HTTP 요청으로 받아 상품을 등록한다. is_uploaded_file()을 통과하는
 * 다른 방법이 없기 때문이다.
 */

define('HP_IS_WORKER', true);
// Rhymix의 업로드 필터가 거부한 파일은 $_FILES에서 사라진다. 모듈이 직접 하는 검증을 확인하기 위해 그 전의 값을 넘긴다.
$files = $_FILES;
if (PHP_SAPI === 'cli-server')
{
    // 사이트가 HTTPS를 강제하더라도 리다이렉트하지 않게 한다. 요청 주소는 라우팅에 사용하지 않는다.
    $_SERVER['HTTPS'] = 'on';
    $_SERVER['REQUEST_URI'] = '/';
}
require_once dirname(__DIR__) . '/bootstrap.php';

use Rhymix\Modules\Hotopay\Services\OrderService;
use Rhymix\Modules\Hotopay\Services\PaymentService;
use Rhymix\Modules\Hotopay\Services\PurchaseStateService;
use Rhymix\Modules\Hotopay\Tests\Lib\Fixture;
use Rhymix\Modules\Hotopay\Tests\Lib\Runner;
use Rhymix\Modules\Hotopay\Tests\Lib\Runtime;

$job = unserialize(base64_decode(PHP_SAPI === 'cli' ? fgets(STDIN) : $_POST['job']));
// 크론과 환율 갱신은 설정 전체를 저장하므로, 워커에서도 사이트의 PG 키를 덮어쓰지 못하게 한다.
Fixture::blockConfigSaving($job['config_table_prefix'] ?? '');
Fixture::setConfig($job['config']);
if (!empty($job['admin_change']))
{
    // 크론이 정기결제를 갱신하는 도중에 관리자가 설정을 저장한 상황
    Fixture::onTrigger('hotopay.renewSubscription', 'before', fn() => Fixture::changeConfigRow($job['admin_change']));
}
Fixture::actAs($job['member_srl'] ?: null);
$vars = Fixture::request($job['vars'] + $files);
$_SESSION = $job['session'];
$srl = $job['purchase_srl'] ?? 0;

if (PHP_SAPI === 'cli')
{
    Runner::write("READY\n");
    fgets(STDIN);
}

// 작업을 시작하기 전에 중단된 워커가 성공한 것으로 보이지 않게 한다.
$state = (object)['result' => null, 'error' => '작업을 시작하지 못했습니다.'];
ob_start();
register_shutdown_function(function () use ($state) {
    $output = '';
    while (ob_get_level())
    {
        $output = ob_get_clean() . $output;
    }
    echo "\nHP_WORKER_RESULT:" . json_encode([
        'result' => $state->result,
        'error' => $state->error,
        'output' => mb_convert_encoding($output, 'UTF-8', 'UTF-8'),
        'http' => http_response_code(),
        'failures' => Runner::getFailureMessages(),
    ], JSON_PARTIAL_OUTPUT_ON_ERROR) . "\n";
});

// posix 확장이 없으면 Rhymix는 같은 이름의 임시 파일로 UID를 확인하므로, 크론을 동시에 실행했을 때 서로의 파일을 지운다.
if (!function_exists('posix_geteuid'))
{
    function posix_geteuid(): int
    {
        return fileowner(Runtime::path('worker_' . getmypid() . '_uid')) ?: 0;
    }
    touch(Runtime::path('worker_' . getmypid() . '_uid'));
}

/** BaseObject를 부모 프로세스가 확인할 수 있는 형식으로 바꾼다. */
$summarize = fn($output) => $output instanceof BaseObject ? ['ok' => $output->toBool(), 'message' => $output->getMessage(), 'vars' => $output->getVariables()] : $output;

$run = function () use ($job, $vars, $srl) {
    switch ($job['action'])
    {
        case 'createOrder':
            return (new OrderService())->createOrder($vars, Context::get('logged_info'), Fixture::config());

        case 'activate':
            return (new PurchaseStateService())->activatePurchase($srl);

        case 'fail':
            return (new PurchaseStateService())->failOrCancelPurchase($srl, $job['status'] ?? 'FAILED');

        case 'webhook':
            return (new PaymentService())->handleWebhook($job['event'], $vars, Fixture::config());

        case 'cancel':
            return (new PurchaseStateService())->cancelPurchase($srl);

        case 'payStatus':
            return (new PaymentService())->processPayStatus($vars, Context::get('logged_info'), Fixture::config());

        case 'controller':
            // 컨트롤러의 액션. 웹훅은 여기서 die()로 끝난다.
            return HotopayController::getInstance()->{$job['method']}();

        case 'insertProduct':
            return HotopayAdminController::getInstance()->procHotopayAdminInsertProduct($vars, true);

        case 'cron':
            chdir(dirname(__DIR__, 2));
            require dirname(__DIR__, 2) . '/hotopay.cron.php';
            return $oHotopayCronjob->module;

        case 'sleep':
            // 멈춘 워커를 강제로 끝내는지 확인할 때 쓴다.
            return sleep($job['seconds']);

        case 'reencrypt':
            // 실제 빌링키를 건드리지 않도록, 접두사를 바꿔 테스트가 만든 임시 테이블에서 실행한다.
            $_SERVER['argv'] = ['reencryptBillingKeys.php', ...$job['args']];
            Fixture::useTablePrefix($job['table_prefix']);
            require dirname(__DIR__, 2) . '/scripts/reencryptBillingKeys.php';
            return null;

        default:
            throw new UnexpectedValueException('알 수 없는 작업입니다: ' . $job['action']);
    }
};

try
{
    $state->error = '';
    $state->result = $summarize($run());
}
catch (Throwable $e)
{
    $state->error = get_class($e) . ': ' . $e->getMessage();
}
