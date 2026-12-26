<?php

/**
 * HotoPay - 테스트 부트스트랩
 *
 * Copyright (c) Waterticket
 *
 * 두 가지 경로를 지원한다.
 *
 * 1. **CI (설치본 없음)** - files/config/config.php가 없으면 환경변수로 받은 DB에 라이믹스를 무인 설치한다.
 * 2. **개발자 사이트 (설치본 있음)** - 이미 설치된 사이트를 그대로 쓴다. 테스트는 자기가 만든 데이터만
 *    바꾸고 지운다(Lib\Fixture 참고).
 *
 * 어느 쪽이든 임시 인증서와 라이선스 키를 만든 뒤(Lib\Runtime) 새 프로세스에서 다시 시작하고,
 * Context::init()과 hotopay 설치까지 끝낸 상태로 돌려준다.
 */

// 웹에서는 실행할 수 없다. cli-server는 테스트가 직접 띄운 업로드 검증용 서버(lib/worker.php)만 허용한다.
if (PHP_SAPI !== 'cli' && !(PHP_SAPI === 'cli-server' && getenv('HP_RUNTIME_DIR') && ($_SERVER['REMOTE_ADDR'] ?? '') === '127.0.0.1'))
{
    exit('이 스크립트는 CLI에서만 실행합니다.');
}

// 테스트 러너와 픽스처는 PSR-4 오토로더 경로 밖이라 직접 읽는다.
require_once __DIR__ . '/lib/Runtime.php';
require_once __DIR__ . '/lib/License.php';
require_once __DIR__ . '/lib/MockPgServer.php';
require_once __DIR__ . '/lib/Pg.php';
require_once __DIR__ . '/lib/Runner.php';
require_once __DIR__ . '/lib/Fixture.php';
require_once __DIR__ . '/lib/TestCase.php';

use Rhymix\Modules\Hotopay\Tests\Lib\License;
use Rhymix\Modules\Hotopay\Tests\Lib\Runner;
use Rhymix\Modules\Hotopay\Tests\Lib\Runtime;

/**
 * 원인을 남기고 종료 코드 1로 끝낸다.
 *
 * @return never
 */
function hpAbort(string $message)
{
    file_put_contents('php://stderr', $message . "\n");
    exit(1);
}

/**
 * 오토로더를 읽고 Context를 띄운다.
 *
 * 라이믹스 기본 처리기는 예외를 로그로 찍고 exit(0)으로 끝내기 때문에(common/framework/Debug.php), 부트스트랩이
 * 통째로 죽어도 CI가 성공으로 읽는다. 오토로더가 처리기를 등록한 직후에 우리 것으로 덮어쓴다.
 */
function hpBootContext(string $baseDir): void
{
    require_once $baseDir . 'common/autoload.php';

    set_exception_handler(function (\Throwable $e) {
        hpAbort(sprintf("\n처리되지 않은 예외 — 종료 코드 1로 끝냅니다.\n  %s: %s\n  at %s:%d\n%s",
            get_class($e), $e->getMessage(), $e->getFile(), $e->getLine(), $e->getTraceAsString()));
    });

    hpApplyCacheSetting();

    // 테스트가 실제 메일과 문자를 보내지 않게 한다. 이 프로세스에서만 바뀐다.
    Rhymix\Framework\Config::set('mail.type', 'dummy');
    Rhymix\Framework\Config::set('sms.type', 'dummy');

    Context::init();
}

/**
 * HP_CACHE로 라이믹스의 캐시 설정을 이 프로세스에서만 바꾼다. 사이트의 설정 파일은 고치지 않는다.
 *
 * off는 캐시 서버를 쓰지 않는 라이믹스 기본 상태, memcached는 HP_CACHE_SERVER에 접속한 상태다.
 * 지정하지 않으면 사이트 설정을 그대로 쓴다.
 *
 * 코어는 memcached를 쓸 수 없으면 조용히 dummy로 바꾸거나 저장에 실패한다. 그대로 두면 캐시 없이
 * 돌고도 memcached 테스트가 통과한 것처럼 보이므로, 실제로 저장되는지 확인하고 안 되면 끝낸다.
 */
function hpApplyCacheSetting(): void
{
    $type = getenv('HP_CACHE') ?: '';
    if ($type === '')
    {
        return;
    }
    if (!in_array($type, ['off', 'memcached'], true))
    {
        hpAbort("HP_CACHE는 off 또는 memcached여야 합니다: {$type}");
    }

    $config = ['type' => 'dummy'];
    if ($type === 'memcached')
    {
        $config = ['type' => 'memcached', 'ttl' => 86400, 'servers' => [getenv('HP_CACHE_SERVER') ?: 'memcached://127.0.0.1:11211']];
    }
    Rhymix\Framework\Config::set('cache', $config);
    Rhymix\Framework\Cache::init($config);

    if ($type === 'memcached')
    {
        $key = 'hotopay_test:' . bin2hex(random_bytes(8));
        Rhymix\Framework\Cache::set($key, $key, 60);
        if (Rhymix\Framework\Cache::getDriverName() !== 'memcached' || Rhymix\Framework\Cache::get($key) !== $key)
        {
            hpAbort("memcached를 쓸 수 없습니다. PHP 확장과 서버({$config['servers'][0]})를 확인하세요.");
        }
        Rhymix\Framework\Cache::delete($key);
    }
}

/** 빈 라이믹스 사본에 무인 설치한다. */
function hpInstallRhymix(string $baseDir, string $configFile): void
{
    $db = [];
    foreach (['HOST' => '127.0.0.1', 'PORT' => '3306', 'USER' => 'root', 'PASS' => '', 'NAME' => 'rhymix_test', 'PREFIX' => 'rx_'] as $name => $default)
    {
        $value = getenv('HP_DB_' . $name);
        $db[$name] = $value === false || $value === '' ? $default : $value;
    }
    echo "설치본이 없습니다. {$db['HOST']}:{$db['PORT']}/{$db['NAME']} 에 무인 설치합니다.\n";

    if (!is_dir($baseDir . 'files/env'))
    {
        mkdir($baseDir . 'files/env', 0755, true);
    }
    touch($baseDir . 'files/env/easyinstall_last');

    $installConfig = [
        'db_type' => 'mysqli_innodb',
        'db_port' => $db['PORT'],
        'db_hostname' => $db['HOST'],
        'db_userid' => $db['USER'],
        'db_password' => $db['PASS'],
        'db_database' => $db['NAME'],
        'db_table_prefix' => $db['PREFIX'],
        'db_charset' => 'utf8mb4',
        'use_rewrite' => 'N',
        'time_zone' => '+0900',
        'email_address' => 'admin@test.invalid',
        'password' => 'hotopay-test-1234',
        'password2' => 'hotopay-test-1234',
        'nick_name' => 'admin',
        'user_id' => 'admin',
        'lang_type' => 'ko',
    ];
    file_put_contents($baseDir . 'config/install.config.php', '<?php $install_config = ' . var_export($installConfig, true) . ';');

    // REQUEST_URI는 채우지 않는다. 그 값이 있으면 common/constants.php가 RX_BASEURL을 전제로 동작한다.
    $_SERVER['HTTP_HOST'] = $_SERVER['SERVER_NAME'] = 'localhost';
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    // CLI에서 RX_BASEURL은 설치된 사이트의 Context::init()에서만 정의되므로 설치할 때는 직접 정한다.
    define('RX_BASEURL', '/');

    hpBootContext($baseDir);
    $output = getController('install')->procInstall((object)$installConfig);
    if (!$output->toBool())
    {
        hpAbort('설치 실패: ' . $output->getMessage());
    }

    // 설정 파일이 없으면 다음 프로세스가 다시 "설치본 없음"으로 판단해 무한히 설치를 반복한다.
    if (!file_exists($configFile))
    {
        hpAbort('설치는 성공했다는데 files/config/config.php가 없습니다.');
    }

    // 설치본의 캐시는 끈다. APCu는 프로세스마다 따로라 동시성 테스트의 워커가 서로의 변경을 보지 못한다.
    // 사이트의 다른 설정에 테스트용 값이 섞이지 않도록 메일과 문자 설정은 설치 직후의 값으로 되돌린다.
    Rhymix\Framework\Config::set('mail.type', 'mailfunction');
    Rhymix\Framework\Config::set('cache', ['type' => 'file']);
    if (!Rhymix\Framework\Config::save())
    {
        hpAbort('테스트 전용 설정을 저장하지 못했습니다.');
    }
    echo "설치 완료. 테스트 프로세스를 다시 시작합니다.\n";
    putenv('HP_FRESH_INSTALL=1');
}

/** hotopay를 설치하거나 최신 DB 버전으로 올리고, 스키마와 트리거가 모두 있는지 확인한다. */
function hpPrepareModule(bool $isWorker): void
{
    if (!ModuleModel::getModuleInfoXml('hotopay'))
    {
        hpAbort('hotopay 모듈을 찾을 수 없습니다. modules/hotopay 경로를 확인하세요.');
    }

    // 워커 여러 개가 동시에 설치나 업데이트를 하지 않도록 첫 프로세스에서만 한다.
    if ($isWorker)
    {
        return;
    }

    $oDB = DB::getInstance();
    if (!$oDB->isTableExists('hotopay_purchase'))
    {
        Runner::write("hotopay 테이블이 없습니다. 설치합니다.\n");
        $output = getController('install')->installModule('hotopay', './modules/hotopay');
        if (!$output->toBool())
        {
            hpAbort('hotopay 설치 실패: ' . $output->getMessage());
        }
    }

    $oHotopay = getClass('hotopay');
    if ($oHotopay->checkUpdate())
    {
        Runner::write('hotopay 모듈을 업데이트합니다. (DB 버전 ' . $oHotopay->getConfig()->hotopay_db_version . " → 최신)\n");
        $output = $oHotopay->moduleUpdate();
        if ($output instanceof BaseObject && !$output->toBool())
        {
            hpAbort('hotopay 업데이트 실패: ' . $output->getMessage());
        }
        if ($oHotopay->checkUpdate())
        {
            hpAbort('업데이트한 뒤에도 checkUpdate()가 참입니다.');
        }
    }

    foreach (glob(dirname(__DIR__) . '/schemas/*.xml') as $schema)
    {
        // 라이믹스가 외부 엔티티 로더를 막기 때문에 simplexml_load_file()은 여기서 항상 실패한다.
        $xml = simplexml_load_string(file_get_contents($schema));
        if ($xml === false || !$oDB->isTableExists((string)$xml['name']))
        {
            hpAbort('hotopay 설치 후에도 테이블이 없습니다: ' . basename($schema, '.xml'));
        }
    }

    // 새 설치본은 moduleInstall()이 등록한다. 여기서도 빠져 있으면 실제 글쓰기 경로를 타는 테스트가 엉뚱하게 깨진다.
    if ($oHotopay->checkTriggers())
    {
        $oHotopay->registerTriggers();
    }
}

$baseDir = dirname(__DIR__, 3) . '/';
if (PHP_SAPI === 'cli')
{
    // 라이믹스 루트로 이동한 뒤에도 같은 명령을 다시 실행할 수 있어야 한다.
    $_SERVER['argv'][0] = realpath($_SERVER['SCRIPT_FILENAME']);
}
chdir($baseDir);
$configFile = $baseDir . 'files/config/config.php';

if (!file_exists($configFile))
{
    hpInstallRhymix($baseDir, $configFile);
}
if (!getenv('HP_RUNTIME_DIR'))
{
    Runtime::restart();
}

$_SERVER['HTTP_HOST'] = $_SERVER['SERVER_NAME'] = 'localhost';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
hpBootContext($baseDir);

// 라이선스, 페이플 Referer, 크론은 모두 사이트의 기본 도메인을 기준으로 동작한다.
$_SERVER['HTTP_HOST'] = $_SERVER['SERVER_NAME'] = Context::get('site_module_info')->domain;

// 모듈이 남기는 로그가 테스트 결과를 덮지 않도록 파일로 모은다. 비밀 값이 기록되는지 확인할 때도 쓴다.
ini_set('error_log', Runtime::path('error.log'));
ini_set('log_errors', '1');
error_reporting(E_ALL);
Runner::captureErrors();
License::load();

// 접속이 안 되는 상태로 진행하면 한참 뒤 단언이 깨지는 모습으로 드러나 원인을 찾는 데 시간이 든다.
if (!DB::getInstance()->isConnected())
{
    hpAbort('DB에 접속하지 못했습니다. ' . config('db.master.host') . '/' . config('db.master.database'));
}
hpPrepareModule(defined('HP_IS_WORKER'));
