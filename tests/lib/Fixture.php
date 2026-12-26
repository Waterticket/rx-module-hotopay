<?php

namespace Rhymix\Modules\Hotopay\Tests\Lib;

use Rhymix\Framework\Cache;
use Rhymix\Framework\DB;
use Rhymix\Framework\Helpers\SessionHelper;

/**
 * HotoPay - 테스트 픽스처
 *
 * Copyright (c) Waterticket
 *
 * **만든 것만 지운다.** 개발자 사이트에서도 돌릴 수 있어야 하므로, 만든 회원·상품·게시판의 번호를 기억해 두었다가
 * 그 번호에 딸린 행과 파일만 지운다. 모듈 설정과 환율은 원래 값을 기억해 두었다가 되돌린다.
 */
class Fixture
{
    public const PREFIX = 'hptest';

    /** 행 수를 비교하여 찌꺼기를 확인할 테이블 */
    private const WATCHED_TABLES = [
        'hotopay_billing_key', 'hotopay_cart', 'hotopay_currency', 'hotopay_product', 'hotopay_product_extra_info', 'hotopay_product_option',
        'hotopay_purchase', 'hotopay_purchase_extra_info', 'hotopay_purchase_item', 'hotopay_subscription',
        'member', 'member_group', 'member_group_member', 'member_message', 'point', 'modules', 'documents', 'files',
        'ncenterlite_notify', 'spamfilter_log',
    ];

    private static array $_snapshot = [];
    private static array $_members = [];
    private static array $_groups = [];
    private static array $_products = [];
    private static array $_boards = [];
    private static array $_extraInfos = [];
    private static array $_currencies = [];
    private static array $_tempTables = [];
    private static string $_configTablePrefix = '';
    private static ?object $_storedConfig = null;

    // ---- 초기화와 정리 ----

    /** 테스트를 시작하기 전의 행 수와 모듈 설정을 저장한다. */
    public static function begin(): void
    {
        // 주문을 만들 때마다 모듈이 기한이 지난 주문을 모두 만료시킨다. 테스트하는 동안 기한이 지날 수도 있으므로 결제를 기다리는
        // 실제 주문이 하나라도 있으면 시작하지 않는다. 회원이 탈퇴한 주문도 만료 대상이다.
        $orders = self::query("SELECT COUNT(*) AS cnt FROM `hotopay_purchase` AS p LEFT JOIN `member` AS m ON p.member_srl = m.member_srl WHERE p.pay_status IN ('PENDING', 'WAITING_FOR_DEPOSIT') AND (m.member_srl IS NULL OR m.user_id NOT LIKE '" . self::PREFIX . "\\_%')");
        if ((int)$orders[0]->cnt > 0)
        {
            hpAbort(sprintf('이 사이트에 결제나 입금을 기다리는 실제 주문이 %d건 있습니다. 테스트가 이 주문을 만료시킬 수 있으므로 빈 DB에서 실행하세요.', $orders[0]->cnt));
        }

        self::$_snapshot = [
            'config' => self::_getStoredConfig(), 'rows' => self::_countRows(),
            'spamfilter_log_id' => (int)self::query('SELECT MAX(id) AS id FROM `spamfilter_log`')[0]->id,
            'message_srl' => (int)self::query('SELECT MAX(message_srl) AS srl FROM `member_message`')[0]->srl,
        ];
    }

    /** 관리자 알림을 받아야 하는 회원. 모듈의 조회 결과를 검증할 수 있도록 모듈 코드를 거치지 않고 찾는다. */
    public static function adminSrl(): int
    {
        return (int)self::query("SELECT MIN(member_srl) AS srl FROM `member` WHERE is_admin = 'Y' AND denied = 'N'")[0]->srl;
    }

    /** 모든 테스트가 끝난 뒤 정리한다. 여러 번 불러도 된다. */
    public static function finish(): void
    {
        self::cleanUp();
    }

    private static function _countRows(): array
    {
        return array_map(fn($table) => (int)self::query("SELECT COUNT(*) AS cnt FROM `{$table}`")[0]->cnt, array_combine(self::WATCHED_TABLES, self::WATCHED_TABLES));
    }

    private static function _getStoredConfig(): ?string
    {
        return self::query('SELECT config FROM `module_config` WHERE module = ?', ['hotopay'])[0]->config ?? null;
    }

    /** @return string[] 테스트가 끝난 뒤에도 남아 있는 데이터 */
    public static function findLeaks(): array
    {
        $leaks = [];
        foreach (self::_countRows() as $table => $count)
        {
            if ($count !== self::$_snapshot['rows'][$table])
            {
                $leaks[] = sprintf('%s 테이블의 행 수가 %d → %d', $table, self::$_snapshot['rows'][$table], $count);
            }
        }
        if (self::_getStoredConfig() !== self::$_snapshot['config'])
        {
            $leaks[] = '모듈 설정이 원래 값과 다름';
        }
        foreach (['files/attach', 'files/member_extra_info'] as $dir)
        {
            foreach (glob(\RX_BASEDIR . $dir . '/*' . self::PREFIX . '*') as $file)
            {
                $leaks[] = $file;
            }
        }
        return $leaks;
    }

    /** 설정, 세션, 로그인 정보, 요청 변수, PG 접속 토큰을 초기화한다. */
    public static function reset(): void
    {
        $_SESSION = [];
        $_COOKIE['ht_update_check'] = '0'; // 관리자 화면이 GitHub에서 새 버전을 확인하지 않게 한다.
        unset($GLOBALS['__trigger_functions__']);
        self::blockConfigSaving();
        self::setConfig();
        self::request([]);
        self::actAs(null);
        foreach (['Paypal', 'Iamport'] as $class)
        {
            // 접속 토큰은 캐시에도 저장되므로, 테스트용 토큰이 사이트에서 쓰이지 않도록 함께 지운다.
            (new $class())->clearAccessToken();
            self::accessible(new \ReflectionProperty($class, 'AccessToken_Expires'))->setValue(null, 0);
        }
        file_put_contents(Runtime::path('error.log'), '');
    }

    /**
     * 비공개 속성이나 메서드에 접근할 수 있게 한다. PHP 8.1부터는 필요하지 않고, 8.5부터는 호출하면 사용 중단 알림이 발생한다.
     *
     * @param \ReflectionProperty|\ReflectionMethod $member
     * @return \ReflectionProperty|\ReflectionMethod
     */
    public static function accessible(\Reflector $member): \Reflector
    {
        if (PHP_VERSION_ID < 80100)
        {
            $member->setAccessible(true);
        }
        return $member;
    }

    public static function cleanUp(): void
    {
        $db = DB::getInstance();
        while ($db->getTransactionLevel() > 0)
        {
            $db->rollback();
        }

        foreach (self::$_boards as $moduleSrl)
        {
            self::_deleteFiles('module_srl', [$moduleSrl]);
            \ModuleController::getInstance()->deleteModule($moduleSrl);
            self::_delete('documents', 'module_srl', [$moduleSrl]);
        }
        if (self::$_members)
        {
            $purchases = self::_listSrls('hotopay_purchase', 'purchase_srl', 'member_srl', self::$_members);
            $subscriptions = self::_listSrls('hotopay_subscription', 'subscription_srl', 'member_srl', self::$_members);
            self::$_products = array_unique([...self::$_products, ...self::_listSrls('hotopay_product', 'product_srl', 'member_srl', self::$_members)]);
            self::_delete('hotopay_purchase_extra_info', 'purchase_srl', [...$purchases, ...$subscriptions]);
            self::_delete('hotopay_purchase_item', 'purchase_srl', $purchases);
            $adminSrl = self::adminSrl();
            foreach ([...array_map(fn($srl) => sprintf('%%주문번호: HT%04d<br%%', $srl), $purchases), ...array_map(fn($srl) => '%구독 번호: #' . $srl . '<br%', $subscriptions)] as $pattern)
            {
                $condition = 'WHERE receiver_srl = ? AND sender_srl = ? AND content LIKE ?';
                $messages = self::query("SELECT message_srl FROM `member_message` {$condition}", [$adminSrl, $adminSrl, $pattern]);
                self::_delete('ncenterlite_notify', 'target_srl', array_column($messages, 'message_srl'));
                self::query("DELETE FROM `member_message` {$condition}", [$adminSrl, $adminSrl, $pattern]);
            }
            // 라이선스 만료와 환율 갱신 실패 알림에는 주문번호가 없다.
            $messages = self::query("SELECT message_srl FROM `member_message` WHERE receiver_srl = ? AND sender_srl = ? AND message_srl > ? AND title LIKE 'Hotopay %'", [$adminSrl, $adminSrl, self::$_snapshot['message_srl']]);
            self::_delete('ncenterlite_notify', 'target_srl', array_column($messages, 'message_srl'));
            self::_delete('member_message', 'message_srl', array_column($messages, 'message_srl'));
            foreach (['hotopay_purchase', 'hotopay_subscription', 'hotopay_billing_key', 'hotopay_cart', 'point', 'member_group_member', 'member'] as $table)
            {
                self::_delete($table, 'member_srl', self::$_members);
            }
            self::_delete('ncenterlite_notify', 'member_srl', self::$_members);
            // 쪽지를 보낼 때마다 스팸 필터가 남기는 기록. 테스트는 항상 127.0.0.1에서 보낸다.
            self::query("DELETE FROM `spamfilter_log` WHERE id > ? AND action_type = 'message' AND ipaddress = '127.0.0.1'", [self::$_snapshot['spamfilter_log_id']]);
            self::_delete('member_message', 'receiver_srl', self::$_members);
            foreach ([...self::$_members, $adminSrl] as $memberSrl)
            {
                // 남은 쪽지 수에 맞춰 새 쪽지 알림 파일을 지우거나 고치고, 알림 목록의 캐시도 비운다.
                \CommunicationController::getInstance()->updateFlagFile($memberSrl);
                \NcenterliteController::getInstance()->removeFlagFile($memberSrl);
            }
            foreach (self::$_members as $memberSrl)
            {
                \MemberController::clearMemberCache($memberSrl);
                Cache::delete('member:point:' . $memberSrl);
                @unlink(\RX_BASEDIR . 'files/member_extra_info/point/' . getNumberingPath($memberSrl) . $memberSrl . '.cache.txt');
            }
        }
        if (self::$_products)
        {
            self::_deleteFiles('upload_target_srl', self::$_products);
            foreach (['hotopay_product', 'hotopay_product_option', 'hotopay_product_extra_info'] as $table)
            {
                self::_delete($table, 'product_srl', self::$_products);
            }
            foreach (self::$_products as $productSrl)
            {
                Cache::delete('hotopay:product:' . $productSrl);
            }
        }
        self::_delete('hotopay_product_extra_info', 'info_srl', self::$_extraInfos);
        if (self::$_groups)
        {
            self::_delete('member_group', 'group_srl', self::$_groups);
            Cache::delete('member:member_groups');
            unset($GLOBALS['__group_info__']);
        }
        foreach (self::$_currencies as [$base, $target, $row])
        {
            self::query('DELETE FROM `hotopay_currency` WHERE base_currency = ? AND target_currency = ?', [$base, $target]);
            if ($row)
            {
                self::query('INSERT INTO `hotopay_currency` (base_currency, base_value, target_currency, target_value, update_time) VALUES (?, ?, ?, ?, ?)', array_values((array)$row));
            }
        }
        foreach (self::$_tempTables as $table)
        {
            $db->getHandle()->exec("DROP TABLE IF EXISTS `{$table}`");
        }
        self::$_members = self::$_groups = self::$_products = self::$_boards = self::$_extraInfos = self::$_currencies = self::$_tempTables = [];

        self::reset();
    }

    private static function _listSrls(string $table, string $column, string $condition, array $values): array
    {
        return array_column(self::query("SELECT {$column} FROM `{$table}` WHERE {$condition} IN (" . implode(',', array_map('intval', $values)) . ')'), $column);
    }

    private static function _delete(string $table, string $column, array $values): void
    {
        if ($values)
        {
            self::query("DELETE FROM `{$table}` WHERE {$column} IN (" . implode(',', array_map('intval', $values)) . ')');
        }
    }

    private static function _deleteFiles(string $column, array $values): void
    {
        foreach (self::_listSrls('files', 'file_srl', $column, $values) as $fileSrl)
        {
            \FileController::getInstance()->deleteFile($fileSrl);
        }
    }

    // ---- 설정과 요청 ----

    /**
     * 모듈이 설정을 DB에 저장하지 못하게 한다.
     *
     * 크론과 관리자 화면은 설정 전체를 저장한다. 개발자 사이트의 PG 키가 테스트용 값으로 바뀌면 안 되므로, 이
     * 프로세스의 메모리에만 저장하고 다시 읽을 때도 그 값을 돌려준다. (Hotopay::setConfig(), _getFreshConfig() 참고)
     *
     * @param string $tablePrefix 실제 쿼리와 캐시까지 확인할 때 tempTable('module_config')이 반환한 접두사. 사이트의 캐시에
     *                            테스트용 설정이 남지 않도록, 이 프로세스의 캐시 접두사도 함께 바꾼다.
     */
    public static function blockConfigSaving(string $tablePrefix = ''): void
    {
        if ($tablePrefix !== self::$_configTablePrefix)
        {
            $property = self::accessible(new \ReflectionProperty(Cache::class, '_prefix'));
            $property->setValue(null, $tablePrefix . substr(Cache::getPrefix(), strlen(self::$_configTablePrefix)));
            self::accessible(new \ReflectionProperty(Cache::class, '_group_versions'))->setValue(null, []);
        }
        self::$_configTablePrefix = $tablePrefix;
        self::$_storedConfig = null;
        $GLOBALS['_module_instances_']['ModuleModel'] = new class('module') extends \ModuleModel {
            public static function getModuleConfig($module)
            {
                return $module === 'hotopay' ? Fixture::loadStoredConfig() : parent::getModuleConfig($module);
            }
        };
        $GLOBALS['_module_instances_']['ModuleController'] = new class('module') extends \ModuleController {
            public function insertModuleConfig($module, $config)
            {
                return $module === 'hotopay' ? Fixture::saveStoredConfig($config) : parent::insertModuleConfig($module, $config);
            }
        };
    }

    /** 임시 접두사를 지정했으면 그 테이블에, 아니면 메모리에만 저장한다. */
    public static function saveStoredConfig(object $config): \BaseObject
    {
        self::$_storedConfig = clone $config;
        return self::$_configTablePrefix === '' ? new \BaseObject() : self::_withConfigTable(fn() => (new \ModuleController())->insertModuleConfig('hotopay', $config));
    }

    /** saveStoredConfig()로 저장한 설정을 읽는다. 아직 저장하지 않았으면 사이트의 설정을 읽는다. */
    public static function loadStoredConfig(): ?object
    {
        if (self::$_storedConfig === null)
        {
            return \ModuleModel::getModuleConfig('hotopay');
        }
        return self::$_configTablePrefix === '' ? clone self::$_storedConfig : self::_withConfigTable(fn() => \ModuleModel::getModuleConfig('hotopay'));
    }

    /**
     * 다른 프로세스에서 관리자가 설정을 저장한 것처럼 임시 테이블의 행만 고친다.
     *
     * 이 프로세스의 메모리와 캐시에는 이전 설정이 그대로 남는다.
     */
    public static function changeConfigRow(array $values): void
    {
        $config = self::storedConfigRow(self::$_configTablePrefix);
        foreach ($values as $name => $value)
        {
            $config->$name = $value;
        }
        self::_withConfigTable(fn() => self::query('UPDATE `module_config` SET config = ? WHERE module = ?', [serialize($config), 'hotopay']));
    }

    /** 임시 테이블에 저장된 설정을 캐시를 거치지 않고 읽는다. */
    public static function storedConfigRow(string $tablePrefix): object
    {
        $rows = DB::getInstance()->getHandle()->query("SELECT module, config FROM `{$tablePrefix}module_config`")->fetchAll(\PDO::FETCH_OBJ);
        if (array_column($rows, 'module') !== ['hotopay'])
        {
            throw new \RuntimeException('임시 테이블에 hotopay 설정이 하나만 있어야 합니다: ' . json_encode(array_column($rows, 'module')));
        }
        return unserialize($rows[0]->config);
    }

    /** @return mixed */
    private static function _withConfigTable(callable $callback)
    {
        $previous = self::useTablePrefix(self::$_configTablePrefix);
        try
        {
            return $callback();
        }
        finally
        {
            self::useTablePrefix($previous);
        }
    }

    /** 이 프로세스에서만 트리거를 등록한다. 테스트가 끝나면 해제된다. */
    public static function onTrigger(string $name, string $position, callable $callback): void
    {
        \ModuleController::getInstance()->addTriggerFunction($name, $position, $callback);
    }

    /** 이 프로세스가 사용할 테이블 접두사를 바꾸고 이전 값을 반환한다. */
    public static function useTablePrefix(string $prefix): string
    {
        $property = self::accessible(new \ReflectionProperty(DB::class, '_prefix'));
        $previous = $property->getValue(DB::getInstance());
        $property->setValue(DB::getInstance(), $prefix);
        return $previous;
    }

    /** 이 프로세스에서만 통하는 모듈 설정. 호출할 때마다 모든 PG를 켠 기본값에서 다시 시작한다. */
    public static function setConfig(array $values = []): object
    {
        $property = self::accessible(new \ReflectionProperty(\Hotopay::class, '_config_cache'));
        $property->setValue(null, null);
        self::$_storedConfig = null;
        unset($GLOBALS['__ModuleConfig__']['hotopay']);
        $config = clone \HotopayModel::getInstance()->getConfig();
        foreach ($values + [
            'hotopay_purchase_enabled' => 'Y',
            'shop_name' => '테스트 상점',
            'board_module_srl' => [],
            'point_discount' => 'Y',
            'min_product_price' => 0,
            'purchase_reward_point_percent' => 0,
            'change_group_to_regular_when_pay' => 'N',
            'hotopay_license_key' => License::issue(),
            'hotopay_last_license_expire_alert_date' => 0,
            'hotopay_currency_renew_api_type' => 'none',
            'hotopay_currency_renew_time' => time(),
            'hotopay_billingkey_encryption' => 'sodium',
            'toss_enabled' => 'Y',
            'toss_payments_list' => [1, 2, 3, 4, 5, 6, 7],
            'toss_payments_client_key' => 'test_ck_client',
            'toss_payments_secret_key' => 'test_sk_SECRETVALUE',
            'toss_payments_widget_enabled' => 'N',
            'toss_payments_billing_enabled' => 'Y',
            'toss_payments_billing_client_key' => 'test_ck_billing',
            'toss_payments_billing_secret_key' => 'test_sk_BILLINGSECRET',
            'paypal_enabled' => 'Y',
            'paypal_client_key' => 'paypal-client',
            'paypal_secret_key' => 'paypal-SECRETVALUE',
            'kakaopay_enabled' => 'Y',
            'kakaopay_admin_key' => 'kakao-SECRETVALUE',
            'kakaopay_cid_key' => 'TC0ONETIME',
            'kakaopay_cid_secret_key' => 'kakao-CIDSECRET',
            'iamport_enabled' => 'Y',
            'iamport_mid' => 'imp00000000',
            'iamport_rest_api_key' => 'iamport-key',
            'iamport_rest_api_secret' => 'iamport-SECRETVALUE',
            'inicis_enabled' => 'Y',
            'inicis_mid' => 'INIpayTest',
            'inicis_list' => ['card', 'trans', 'vbank', 'phone', 'cultureland', 'smartculture', 'happymoney'],
            'payple_enabled' => 'Y',
            'payple_server' => 'demo',
            'payple_list' => ['card', 'transfer'],
            'payple_cst_id' => 'testcst',
            'payple_cust_key' => 'payple-SECRETVALUE',
            'payple_refund_key' => 'payple-REFUNDSECRET',
            'payple_referer_domain' => $_SERVER['HTTP_HOST'],
            'payple_purchase_type' => 'none',
            'payple_billing_enabled' => 'Y',
            'payple_billing_payments_list' => ['card', 'transfer'],
            'n_account_enabled' => 'Y',
            'n_account_string' => '테스트은행 123-456-789 홍길동',
            'admin_mailing' => 'Y',
            'purchase_success_notification_method' => [1, 2],
            'purchase_account_notification_method' => [1],
            'purchase_refund_notification_method' => [1],
        ] as $key => $value)
        {
            $config->$key = $value;
        }
        unset($GLOBALS['__ModuleConfig__']['hotopay']);
        self::saveStoredConfig($config);
        $property->setValue(null, $config);
        return $config;
    }

    public static function config(): object
    {
        return \HotopayModel::getInstance()->getConfig();
    }

    /** 로그인한 회원을 바꾼다. 모듈 인스턴스는 재사용되면서 이전 회원과 이전 응답을 기억하므로 새로 만들게 한다. */
    public static function actAs(?int $memberSrl): ?SessionHelper
    {
        $user = $memberSrl ? new SessionHelper($memberSrl) : null;
        \Context::set('logged_info', $user);
        \Context::set('is_logged', $user !== null);
        foreach (['HotopayController', 'HotopayView', 'HotopayAdminController', 'HotopayAdminView', 'FileController', 'DocumentController'] as $class)
        {
            unset($GLOBALS['_module_instances_'][$class]);
        }
        return $user;
    }

    /** 요청 변수를 바꾼다. 빈 문자열을 포함하여 넘긴 그대로 전달된다. */
    public static function request(array $vars, string $method = 'POST'): object
    {
        foreach (array_keys(\Context::getCurrentRequest()->args) as $key)
        {
            \Context::set($key, null);
        }
        \Context::getCurrentRequest()->args = $vars;
        \Context::setRequestMethod($method);
        \Context::setResponseMethod('HTML');
        http_response_code(200);
        foreach ($vars as $key => $value)
        {
            \Context::set($key, $value);
        }
        // Context::set()은 빈 문자열을 요청 변수에서 지우므로 다시 넣는다.
        \Context::getCurrentRequest()->args = $vars;
        return (object)$vars;
    }

    // ---- 데이터 생성 ----

    /** 회원 하나. 가입 트리거의 부수효과를 피하려고 직접 넣는다. */
    public static function member(int $point = 0, array $values = []): int
    {
        $memberSrl = getNextSequence();
        self::$_members[] = $memberSrl;
        $userId = self::PREFIX . '_' . $memberSrl;
        self::insert('member', $values + [
            'member_srl' => $memberSrl, 'user_id' => $userId, 'password' => 'x', 'email_address' => $userId . '@test.invalid', 'email_id' => $userId,
            'email_host' => 'test.invalid', 'user_name' => $userId, 'nick_name' => $userId, 'is_admin' => 'N', 'denied' => 'N', 'status' => 'APPROVED',
            'list_order' => -$memberSrl, 'regdate' => date('YmdHis'), 'last_login' => date('YmdHis'),
        ]);
        self::insert('point', ['member_srl' => $memberSrl, 'point' => $point]);
        return $memberSrl;
    }

    public static function group(): int
    {
        $groupSrl = getNextSequence();
        self::$_groups[] = $groupSrl;
        self::insert('member_group', ['group_srl' => $groupSrl, 'title' => self::PREFIX . $groupSrl, 'list_order' => $groupSrl, 'is_default' => 'N', 'is_admin' => 'N', 'regdate' => date('YmdHis')]);
        Cache::delete('member:member_groups');
        unset($GLOBALS['__group_info__']);
        return $groupSrl;
    }

    public static function product(array $values = []): int
    {
        $productSrl = getNextSequence();
        self::$_products[] = $productSrl;
        self::insert('hotopay_product', $values + [
            'product_srl' => $productSrl, 'product_name' => '테스트 상품', 'product_des' => '', 'product_status' => 'selling', 'product_pic_src' => '',
            'product_sale_price' => 1000, 'product_original_price' => 1000, 'product_option' => '', 'product_buyer_group' => 0, 'member_srl' => self::adminSrl(),
            'tax_rate' => 0, 'is_billing' => 'N', 'allow_use_point' => 'Y', 'extra_vars' => serialize(new \stdClass()), 'regdate' => time(),
        ]);
        return $productSrl;
    }

    public static function option(int $productSrl, array $values = []): int
    {
        $optionSrl = getNextSequence();
        self::insert('hotopay_product_option', $values + [
            'option_srl' => $optionSrl, 'product_srl' => $productSrl, 'title' => '기본 옵션', 'description' => '', 'price' => 1000, 'stock' => 10, 'infinity_stock' => 'N',
            'billing_infinity_stock' => 'N', 'billing_period_date' => 30, 'status' => 'visible', 'extra_vars' => serialize(new \stdClass()), 'regdate' => time(),
        ]);
        return $optionSrl;
    }

    /**
     * 이미 만들어진 주문 하나. 재고와 포인트는 차감하지 않는다.
     *
     * @param array $items [[product_srl, option_srl, 수량, 금액], ...]. 비어 있으면 상품과 옵션을 새로 만든다.
     */
    public static function purchase(int $memberSrl, array $values = [], array $items = []): object
    {
        $price = $values['product_purchase_price'] ?? 1000;
        $isBilling = $values['is_billing'] ?? 'N';
        if (!$items)
        {
            $productSrl = self::product(['is_billing' => $isBilling]);
            $items = [[$productSrl, self::option($productSrl, ['price' => $price]), 1, $price]];
        }

        $payMethod = $values['pay_method'] ?? 'card';
        $driver = \Rhymix\Modules\Hotopay\Drivers\PaymentGatewayRegistry::resolveForMethod($payMethod, $isBilling === 'Y' && $payMethod !== 'point');
        $purchaseSrl = getNextSequence();
        // 기본값은 UUID를 저장하지 않은 이전 주문이다. HP_ORDER_ID=uuid이면 새 주문과 같은 형식으로 만든다.
        if (getenv('HP_ORDER_ID') === 'uuid' && !isset($values['extra_vars']))
        {
            $values['pg_order_id'] = \Rhymix\Framework\Security::getRandomUUID();
            $values['extra_vars'] = serialize((object)['pg_order_id' => $values['pg_order_id']]);
        }
        self::insert('hotopay_purchase', $values + [
            'purchase_srl' => $purchaseSrl, 'member_srl' => $memberSrl, 'title' => '테스트 상품', 'products' => json_encode(['t' => '테스트 상품'], JSON_UNESCAPED_UNICODE),
            'pay_method' => $payMethod, 'product_purchase_price' => $price, 'product_original_price' => $price, 'used_point' => 0, 'pay_status' => 'PENDING', 'pay_data' => '',
            'pay_pg' => $driver ? $driver->getCode() : '',
            'is_billing' => $isBilling, 'reward_point' => 0, 'extra_vars' => serialize(new \stdClass()), 'regdate' => time(),
        ]);
        foreach ($items as [$itemProductSrl, $optionSrl, $quantity, $itemPrice])
        {
            self::insert('hotopay_purchase_item', [
                'item_srl' => getNextSequence(), 'purchase_srl' => $purchaseSrl, 'product_srl' => $itemProductSrl, 'option_srl' => $optionSrl, 'option_name' => '기본 옵션',
                'purchase_price' => $itemPrice, 'original_price' => $itemPrice, 'quantity' => $quantity, 'extra_vars' => serialize(new \stdClass()), 'regdate' => time(),
            ]);
        }
        return self::purchaseRow($purchaseSrl);
    }

    public static function billingKey(int $memberSrl, array $values = []): int
    {
        $keyIdx = getNextSequence();
        $rawKey = $values['key'] ?? 'BILLINGKEY' . $keyIdx;
        self::insert('hotopay_billing_key', [
            'key' => preg_match('/^(none|sodium|awskms):/', $rawKey) ? $rawKey : \HotopayModel::getInstance()->encryptKey($rawKey),
        ] + $values + [
            'key_idx' => $keyIdx, 'member_srl' => $memberSrl, 'pg' => 'toss', 'type' => 'billing', 'key_hash' => strtoupper(hash('sha256', $memberSrl . $rawKey)),
            'payment_type' => 'card', 'alias' => '테스트카드', 'number' => '1234-****-****-' . $keyIdx, 'regdate' => time(),
        ]);
        return $keyIdx;
    }

    public static function subscription(int $memberSrl, int $productSrl, int $optionSrl, int $keyIdx, array $values = []): int
    {
        $subscriptionSrl = getNextSequence();
        self::insert('hotopay_subscription', $values + [
            'subscription_srl' => $subscriptionSrl, 'member_srl' => $memberSrl, 'product_srl' => $productSrl, 'option_srl' => $optionSrl, 'quantity' => 1, 'price' => 1000,
            'billing_key_idx' => $keyIdx, 'period' => 30, 'register_date' => date('Y-m-d H:i:s', strtotime('-30 days')), 'last_billing_date' => date('Y-m-d H:i:s', strtotime('-30 days')),
            // 크론은 DB의 현재 시각과 비교하므로, DB와 PHP의 시간대가 달라도 이미 지난 시각을 넣는다.
            'esti_billing_date' => date('Y-m-d H:i:s', strtotime('-1 day')), 'status' => 'ACTIVE',
        ]);
        return $subscriptionSrl;
    }

    /** 상품의 추가 정보 항목 */
    public static function extraInfo(int $productSrl, string $keyName, array $values = []): void
    {
        self::$_extraInfos[] = $infoSrl = getNextSequence();
        self::insert('hotopay_product_extra_info', $values + [
            'info_srl' => $infoSrl, 'product_srl' => $productSrl, 'key_name' => $keyName, 'type' => 'text', 'title' => $keyName, 'description' => '', 'value' => '',
            'placeholder' => '', 'required' => 'N', 'regdate' => date('Y-m-d H:i:s'),
        ]);
    }

    public static function purchaseExtraInfo(int $targetSrl, string $keyName, string $value): void
    {
        self::insert('hotopay_purchase_extra_info', ['info_srl' => getNextSequence(), 'purchase_srl' => $targetSrl, 'key_name' => $keyName, 'value' => $value, 'regdate' => date('Y-m-d H:i:s')]);
    }

    public static function cartItem(int $memberSrl, int $productSrl, int $optionSrl, int $quantity = 1): void
    {
        self::insert('hotopay_cart', ['member_srl' => $memberSrl, 'product_srl' => $productSrl, 'option_srl' => $optionSrl, 'quantity' => $quantity, 'regdate' => time()]);
    }

    public static function board(): object
    {
        $output = \ModuleController::getInstance()->insertModule((object)[
            'module' => 'board', 'mid' => self::PREFIX . bin2hex(random_bytes(4)), 'browser_title' => '테스트 게시판', 'site_srl' => 0, 'layout_srl' => 0, 'skin' => 'default', 'mskin' => 'default',
        ]);
        if (!$output->toBool())
        {
            throw new \RuntimeException('게시판 생성 실패: ' . $output->getMessage());
        }
        self::$_boards[] = (int)$output->get('module_srl');
        return \ModuleModel::getModuleInfoByModuleSrl((int)$output->get('module_srl'));
    }

    /** 환율을 바꾼다. 원래 값은 정리할 때 되돌린다. $value가 null이면 삭제한다. */
    public static function currency(string $base, string $target, ?float $value, float $baseValue = 1): void
    {
        $row = self::query('SELECT base_currency, base_value, target_currency, target_value, update_time FROM `hotopay_currency` WHERE base_currency = ? AND target_currency = ?', [$base, $target])[0] ?? null;
        self::$_currencies[$base . $target] ??= [$base, $target, $row];
        self::query('DELETE FROM `hotopay_currency` WHERE base_currency = ? AND target_currency = ?', [$base, $target]);
        if ($value !== null)
        {
            self::insert('hotopay_currency', ['base_currency' => $base, 'base_value' => $baseValue, 'target_currency' => $target, 'target_value' => $value, 'update_time' => date('Y-m-d H:i:s')]);
        }
    }

    /** 실제 테이블을 건드리지 않도록, 구조가 같고 접두사가 다른 빈 테이블을 만든다. @return string 임시 접두사 */
    public static function tempTable(string $table): string
    {
        $prefix = config('db.master.prefix');
        $tempPrefix = $prefix . self::PREFIX . bin2hex(random_bytes(3)) . '_';
        self::$_tempTables[] = $tempPrefix . $table;
        if (DB::getInstance()->getHandle()->exec("CREATE TABLE `{$tempPrefix}{$table}` LIKE `{$prefix}{$table}`") === false)
        {
            throw new \RuntimeException(DB::getInstance()->getError()->getMessage());
        }
        return $tempPrefix;
    }

    // ---- DB 접근 ----

    /** @return object[] 버퍼를 사용하지 않는 연결이므로 결과를 항상 끝까지 읽는다. */
    public static function query(string $sql, array $params = []): array
    {
        // 인자 없이 실행한 쿼리가 실패하면 Rhymix는 예외를 던지지 않고 null을 반환한다.
        $stmt = $params ? DB::getInstance()->query($sql, $params) : DB::getInstance()->query($sql);
        if (!$stmt)
        {
            throw new \RuntimeException(DB::getInstance()->getError()->getMessage() . ': ' . $sql);
        }
        return $stmt->columnCount() ? $stmt->fetchAll(\PDO::FETCH_OBJ) : [];
    }

    public static function insert(string $table, array $values): void
    {
        self::query("INSERT INTO `{$table}` (`" . implode('`, `', array_keys($values)) . '`) VALUES (' . implode(', ', array_fill(0, count($values), '?')) . ')', array_values($values));
    }

    public static function update(string $table, string $column, int $srl, array $values): void
    {
        self::query("UPDATE `{$table}` SET " . implode(', ', array_map(fn($name) => "`{$name}` = ?", array_keys($values))) . " WHERE {$column} = ?", [...array_values($values), $srl]);
    }

    /** 모듈 코드를 거치지 않고 저장된 그대로 읽는다. */
    public static function purchaseRow(int $purchaseSrl): ?object
    {
        return self::query('SELECT * FROM `hotopay_purchase` WHERE purchase_srl = ?', [$purchaseSrl])[0] ?? null;
    }

    /** @param int|object $purchase */
    public static function status($purchase): ?string
    {
        return self::purchaseRow(is_object($purchase) ? (int)$purchase->purchase_srl : $purchase)->pay_status ?? null;
    }

    /** @return object[] */
    public static function purchasesOf(int $memberSrl): array
    {
        return self::query('SELECT * FROM `hotopay_purchase` WHERE member_srl = ? ORDER BY purchase_srl', [$memberSrl]);
    }

    /** @return object[] */
    public static function items(int $purchaseSrl): array
    {
        return self::query('SELECT * FROM `hotopay_purchase_item` WHERE purchase_srl = ? ORDER BY item_srl', [$purchaseSrl]);
    }

    /** @return object[] */
    public static function subscriptionsOf(int $memberSrl): array
    {
        return self::query('SELECT * FROM `hotopay_subscription` WHERE member_srl = ? ORDER BY subscription_srl', [$memberSrl]);
    }

    /** @return object[] */
    public static function billingKeysOf(int $memberSrl): array
    {
        return self::query('SELECT * FROM `hotopay_billing_key` WHERE member_srl = ? ORDER BY key_idx', [$memberSrl]);
    }

    public static function stock(int $optionSrl): int
    {
        return (int)self::query('SELECT stock FROM `hotopay_product_option` WHERE option_srl = ?', [$optionSrl])[0]->stock;
    }

    public static function point(int $memberSrl): int
    {
        return (int)self::query('SELECT point FROM `point` WHERE member_srl = ?', [$memberSrl])[0]->point;
    }

    public static function isInGroup(int $memberSrl, int $groupSrl): bool
    {
        return (bool)self::query('SELECT group_srl FROM `member_group_member` WHERE member_srl = ? AND group_srl = ?', [$memberSrl, $groupSrl]);
    }

    /** @return string[] 해당 주문이나 구독에 대해 관리자가 받은 쪽지 */
    public static function adminAlerts(int $srl): array
    {
        return array_column(self::query("SELECT content FROM `member_message` WHERE receiver_srl = ? AND sender_srl = ? AND message_type = 'R' AND (content LIKE ? OR content LIKE ?) ORDER BY message_srl",
            [self::adminSrl(), self::adminSrl(), sprintf('%%주문번호: HT%04d<br%%', $srl), '%구독 번호: #' . $srl . '<br%']), 'content');
    }

    /** @return string[] 회원이 받은 쪽지 제목 */
    public static function messagesTo(int $memberSrl): array
    {
        return array_column(self::query("SELECT title FROM `member_message` WHERE receiver_srl = ? AND message_type = 'R' ORDER BY message_srl", [$memberSrl]), 'title');
    }

    public static function errorLog(): string
    {
        return file_get_contents(Runtime::path('error.log'));
    }

    // ---- 워커 프로세스 ----

    /**
     * 워커 프로세스 여러 개를 띄워 같은 순간에 작업을 시작시킨다.
     *
     * 워커가 멈추면 CI도 끝나지 않으므로, $timeout초 안에 모두 끝나지 않으면 강제로 종료하고 예외를 던진다.
     *
     * @param array[] $jobs 워커별 작업. worker.php 참고
     * @return object[] 워커별 결과. result, output(출력한 내용), http(응답 코드), error(예외)
     */
    public static function runParallel(array $jobs, float $timeout = 60): array
    {
        $deadline = microtime(true) + $timeout;
        // 부트스트랩에 걸리는 시간이 제각각이라, 모두 준비된 것을 확인한 뒤에 출발 신호를 준다.
        $processes = [];
        $results = [];
        try
        {
            foreach ($jobs as $job)
            {
                $job += ['config' => (array)self::config(), 'member_srl' => 0, 'vars' => [], 'session' => []];
                $process = proc_open([...Runtime::phpCommand(), __DIR__ . '/worker.php'], [['pipe', 'r'], ['pipe', 'w'], ['file', Runtime::path('worker.log'), 'a']], $pipes);
                $processes[] = [$process, $pipes];
                fwrite($pipes[0], base64_encode(serialize($job)) . "\n");
            }
            foreach ($processes as [, $pipes])
            {
                self::_readWorker($pipes[1], $deadline, true);
            }
            foreach ($processes as [, $pipes])
            {
                @fwrite($pipes[0], "GO\n");
            }

            foreach ($processes as [, $pipes])
            {
                $output = self::_readWorker($pipes[1], $deadline, false);
                $result = preg_match('/^HP_WORKER_RESULT:(.+)$/m', $output, $matches) ? json_decode($matches[1]) : null;
                if (!$result)
                {
                    throw new \RuntimeException('워커가 결과를 남기지 못하고 죽었습니다: ' . mb_substr($output, 0, 500) . "\n" . mb_substr(file_get_contents(Runtime::path('worker.log')), -2000));
                }
                array_map([Runner::class, 'fail'], $result->failures);
                $results[] = $result;
            }
        }
        finally
        {
            foreach ($processes as [$process, $pipes])
            {
                // 결과를 모두 받지 못했으면 남은 워커를 기다리지 않는다.
                if (count($results) < count($jobs))
                {
                    proc_terminate($process, 9);
                }
                array_map('fclose', $pipes);
                proc_close($process);
            }
        }

        // 워커가 바꾼 포인트와 그룹이 이 프로세스의 메모리에 남아 있지 않게 한다.
        array_map(fn($memberSrl) => \MemberController::clearMemberCache($memberSrl), self::$_members);
        return $results;
    }

    /**
     * 워커의 출력을 READY가 나오거나 출력이 끝날 때까지 읽는다.
     *
     * @param resource $pipe
     */
    private static function _readWorker($pipe, float $deadline, bool $isUntilReady): string
    {
        $output = '';
        while (!feof($pipe) && !($isUntilReady && preg_match('/^READY$/m', $output)))
        {
            $remaining = $deadline - microtime(true);
            if ($remaining <= 0)
            {
                throw new \RuntimeException('워커가 제한 시간 안에 끝나지 않아 종료했습니다: ' . mb_substr($output, 0, 500) . "\n" . mb_substr(file_get_contents(Runtime::path('worker.log')), -2000));
            }
            $read = [$pipe];
            $none = null;
            if (@stream_select($read, $none, $none, (int)$remaining, (int)(fmod($remaining, 1) * 1000000)))
            {
                $output .= fread($pipe, 65536);
            }
        }
        return $output;
    }

    public static function runWorker(array $job): object
    {
        return self::runParallel([$job])[0];
    }
}
