<?php

namespace Rhymix\Modules\Hotopay\Tests\Cases\Integration;

use Rhymix\Modules\Hotopay\Services\PurchaseStateService;
use Rhymix\Modules\Hotopay\Tests\Lib\Fixture;
use Rhymix\Modules\Hotopay\Tests\Lib\License;
use Rhymix\Modules\Hotopay\Tests\Lib\MockPgServer;
use Rhymix\Modules\Hotopay\Tests\Lib\Pg;
use Rhymix\Modules\Hotopay\Tests\Lib\Runner;
use Rhymix\Modules\Hotopay\Tests\Lib\TestCase;

/**
 * 정기결제 갱신 크론, DB 마이그레이션, 빌링키 재암호화 스크립트
 *
 * Copyright (c) Waterticket
 */
class CronAndMigrationTest extends TestCase
{
    /** 갱신 대상인 구독 하나를 만든다. @return array [회원, 그룹, 옵션, 빌링키, 구독] */
    private static function _subscribe(array $product = [], array $key = [], array $subscription = []): array
    {
        $member = Fixture::member();
        $group = Fixture::group();
        \MemberController::addMemberToGroup($member, $group);
        $productSrl = Fixture::product($product + ['is_billing' => 'Y', 'product_buyer_group' => $group]);
        $option = Fixture::option($productSrl, ['stock' => 5]);
        $keyIdx = Fixture::billingKey($member, $key);
        return [$member, $group, $option, $keyIdx, Fixture::subscription($member, $productSrl, $option, $keyIdx, $subscription)];
    }

    /**
     * 크론을 실행한다. 크론은 사이트의 모든 구독을 처리하므로, 테스트가 만들지 않은 갱신 대상이 있으면 실행하지 않는다.
     *
     * @param array $job 워커에 추가로 전달할 값
     * @return ?object[]
     */
    private static function _runCron(int $count = 1, array $job = []): ?array
    {
        $foreign = Fixture::query("SELECT COUNT(*) AS cnt FROM `hotopay_subscription` AS s LEFT JOIN `member` AS m ON s.member_srl = m.member_srl WHERE s.status = 'ACTIVE' AND s.esti_billing_date <= CURRENT_TIMESTAMP AND (m.member_srl IS NULL OR m.user_id NOT LIKE '" . Fixture::PREFIX . "\\_%')");
        if ((int)$foreign[0]->cnt > 0)
        {
            Runner::skip('이 사이트에 갱신해야 할 실제 구독이 있습니다.');
            return null;
        }
        $results = Fixture::runParallel(array_fill(0, $count, ['action' => 'cron'] + $job));
        foreach ($results as $result)
        {
            self::assertSame('', $result->error);
            self::assertContains('Cron job finished', $result->output);
        }
        return $results;
    }

    private static function _subscription(int $srl): object
    {
        return Fixture::query('SELECT * FROM `hotopay_subscription` WHERE subscription_srl = ?', [$srl])[0];
    }

    // ---- 크론 ----

    public function testConcurrentCronChargesOnce(): void
    {
        [$member, $group, $option, $keyIdx, $subscription] = self::_subscribe();
        Fixture::purchaseExtraInfo($subscription, 'address', '서울');
        $due = self::_subscription($subscription)->esti_billing_date;
        $orderId = PurchaseStateService::formatRenewalOrderId($subscription, $due);
        MockPgServer::on('POST', Pg::TOSS_BILLING . 'BILLINGKEY' . $keyIdx, 200, ['status' => 'DONE', 'paymentKey' => 'renew1', 'orderId' => $orderId, 'totalAmount' => 1000, 'receipt' => ['url' => 'https://receipt.test/r']], ['delay' => 0.5]);
        if (!self::_runCron(3))
        {
            return;
        }

        $requests = MockPgServer::requests(Pg::TOSS_BILLING . 'BILLINGKEY' . $keyIdx);
        self::assertSame(1, count($requests), '크론 세 개를 동시에 실행해도 한 번만 청구한다');
        self::assertSame([$orderId, 1000, 'HTMEMBER' . $member], [$requests[0]->json->orderId, (int)$requests[0]->json->amount, $requests[0]->json->customerKey], '결제 예정일마다 정해진 주문번호를 사용한다');

        $purchases = Fixture::purchasesOf($member);
        self::assertSame([1, 'DONE', 'tossbill', 'Y'], [count($purchases), $purchases[0]->pay_status, $purchases[0]->pay_pg, $purchases[0]->is_billing]);
        self::assertSame($orderId, PurchaseStateService::getPgOrderId($purchases[0]), '환불과 웹훅에서 사용할 주문번호를 저장한다');
        self::assertSame($subscription, (int)Fixture::items((int)$purchases[0]->purchase_srl)[0]->subscription_srl);
        self::assertSame(['서울'], array_column(\HotopayModel::getPurchaseExtraInfo((int)$purchases[0]->purchase_srl), 'value'));
        $row = self::_subscription($subscription);
        self::assertSame(['ACTIVE', date('Y-m-d H:i:s', strtotime('+30 days', strtotime($due)))], [$row->status, $row->esti_billing_date], '실제 결제한 시각이 아닌 예정일을 기준으로 다음 날짜를 정한다');
        self::assertSame([4, true], [Fixture::stock($option), Fixture::isInGroup($member, $group)]);

        self::_runCron();
        self::assertSame(1, count(MockPgServer::requests()), '다시 실행해도 청구하지 않는다');

        // 갱신 주문도 웹훅으로 환불할 수 있어야 한다.
        MockPgServer::on('GET', Pg::TOSS . 'renew1', 200, Pg::tossPayment($purchases[0], ['orderId' => $orderId, 'status' => 'CANCELED']));
        $output = (new \Rhymix\Modules\Hotopay\Services\PaymentService())->handleWebhook('toss_status', (object)['eventType' => 'PAYMENT_STATUS_CHANGED', 'data' => ['status' => 'CANCELED', 'orderId' => $orderId, 'totalAmount' => 1000, 'paymentKey' => 'renew1']], Fixture::config());
        self::assertOk($output);
        self::assertSame(['REFUNDED', 'CANCELED_REFUND', false], [Fixture::status($purchases[0]), self::_subscription($subscription)->status, Fixture::isInGroup($member, $group)]);
    }

    /** 저장에 실패해도 크론은 계속 실행되므로, 실제 쿼리로 임시 테이블에 저장하게 하여 확인한다. */
    public function testRunTimeIsSaved(): void
    {
        $tempPrefix = Fixture::tempTable('module_config');
        $start = time();
        $results = self::_runCron(1, ['config_table_prefix' => $tempPrefix]);
        if (!$results)
        {
            return;
        }
        self::assertSame('hotopay', $results[0]->result);
        $config = Fixture::storedConfigRow($tempPrefix);
        self::assertTrue(($config->last_cron_execution_time ?? 0) >= $start, '실행한 시각');
        self::assertTrue(($config->last_cron_execution_success_time ?? 0) >= $start, '완료한 시각');
        self::assertSame('test_sk_SECRETVALUE', $config->toss_payments_secret_key ?? null, '다른 설정을 유지한다');
    }

    /** 크론이 시작할 때 읽은 설정으로 덮어쓰면, 그동안 관리자가 저장한 PG 키가 사라진다. */
    public function testAdminChangeDuringCronIsKept(): void
    {
        [$member, , , $keyIdx] = self::_subscribe();
        MockPgServer::on('POST', Pg::TOSS_BILLING . 'BILLINGKEY' . $keyIdx, 200, ['status' => 'DONE', 'paymentKey' => 'ok', 'totalAmount' => 1000]);
        Fixture::setConfig(['hotopay_license_key' => License::issue(null, '+3 days'), 'admin_member_srl' => $member]);
        $tempPrefix = Fixture::tempTable('module_config');
        $start = time();
        if (!self::_runCron(1, ['config_table_prefix' => $tempPrefix, 'admin_change' => ['shop_name' => '바뀐 상점', 'toss_payments_secret_key' => 'test_sk_CHANGED']]))
        {
            return;
        }
        self::assertSame(['DONE'], array_column(Fixture::purchasesOf($member), 'pay_status'));
        $config = Fixture::storedConfigRow($tempPrefix);
        self::assertSame(['바뀐 상점', 'test_sk_CHANGED', 'paypal-SECRETVALUE'], [$config->shop_name, $config->toss_payments_secret_key, $config->paypal_secret_key], '관리자가 바꾼 설정과 나머지 설정을 유지한다');
        foreach (['last_cron_execution_time', 'last_cron_execution_success_time', 'hotopay_last_license_expire_alert_date'] as $name)
        {
            self::assertTrue(($config->$name ?? 0) >= $start, $name);
        }
    }

    /** 라이선스 만료, 환율 갱신 실패, 정기결제 오류 알림을 실제 관리자에게 보낸다. */
    public function testAlertsAreSentToAdmin(): void
    {
        $receiver = Fixture::member();
        foreach ([[], ['admin_member_srl' => $receiver]] as $values)
        {
            [, , , , $broken] = self::_subscribe([], ['key' => 'sodium:' . base64_encode(random_bytes(60))]);
            MockPgServer::on('GET', 'api.hoto.dev/exchange.json', 200, ['success' => true, 'base' => 'XAA', 'rates' => ['XBB' => 'abc']]);
            Fixture::setConfig($values + ['hotopay_license_key' => License::issue(null, '+3 days'), 'hotopay_currency_renew_api_type' => 'hotoapi', 'hotopay_currency_renew_time' => 0]);
            $admin = $values ? $receiver : Fixture::adminSrl();
            $lastMessage = (int)Fixture::query('SELECT MAX(message_srl) AS srl FROM `member_message`')[0]->srl;
            if (!self::_runCron())
            {
                return;
            }
            $messages = Fixture::query("SELECT sender_srl, receiver_srl, title, content FROM `member_message` WHERE message_srl > ? AND message_type = 'R' ORDER BY message_srl", [$lastMessage]);
            self::assertSame([[$admin, $admin], [$admin, $admin], [$admin, $admin]], array_map(fn($message) => [(int)$message->sender_srl, (int)$message->receiver_srl], array_slice($messages, 0, 3)), '보낸 회원과 받은 회원');
            foreach (['만료 안내', '환율 갱신 실패', '확인이 필요한 정기결제'] as $index => $title)
            {
                self::assertContains($title, $messages[$index]->title ?? '');
            }
            self::assertContains('구독 번호: #' . $broken . '<br', $messages[2]->content ?? '');
            // 다음 실행에서 다시 처리하지 않게 한다.
            Fixture::update('hotopay_subscription', 'subscription_srl', $broken, ['status' => 'CANCELED']);
        }
    }

    public function testOutdatedDatabaseIsNotCharged(): void
    {
        [$member, , , , $subscription] = self::_subscribe();
        Fixture::setConfig(['hotopay_db_version' => 8]);
        $results = self::_runCron();
        if (!$results)
        {
            return;
        }
        self::assertContains('database is outdated', $results[0]->output);
        self::assertSame([[], [], 'ACTIVE'], [MockPgServer::requests(), Fixture::purchasesOf($member), self::_subscription($subscription)->status]);
    }

    public function testExpiredLicenseIsNotCharged(): void
    {
        [$member] = self::_subscribe();
        Fixture::setConfig(['hotopay_license_key' => License::issue(null, '-1 day')]);
        $results = self::_runCron();
        if (!$results)
        {
            return;
        }
        self::assertContains('due to the Hotopay license key', $results[0]->output);
        self::assertSame([[], []], [MockPgServer::requests(), Fixture::purchasesOf($member)]);
    }

    /** 결제되었을 수 있는 구독을 다시 청구하거나 해지하면 안 된다. */
    public function testAmbiguousResultIsHeld(): void
    {
        [$tossMember, $tossGroup, , $tossKey, $toss] = self::_subscribe();
        [$paypleMember, $paypleGroup, , , $payple] = self::_subscribe([], ['pg' => 'payple', 'key' => 'PAYERID']);
        MockPgServer::on('POST', Pg::TOSS_BILLING . 'BILLINGKEY' . $tossKey, 200, '', ['drop' => true]);
        MockPgServer::on('GET', '#^' . preg_quote(Pg::TOSS) . 'orders/HTR#', 500);
        Pg::onPaypleAuth();
        MockPgServer::on('POST', Pg::PAYPLE . 'PayAct.php', 200, '', ['drop' => true]);
        if (!self::_runCron())
        {
            return;
        }
        foreach ([[$toss, $tossMember, $tossGroup], [$payple, $paypleMember, $paypleGroup]] as [$subscription, $member, $group])
        {
            self::assertSame(['PENDING_RENEW', true, []], [self::_subscription($subscription)->status, Fixture::isInGroup($member, $group), Fixture::purchasesOf($member)]);
            $alerts = Fixture::adminAlerts($subscription);
            self::assertSame(1, count($alerts));
            self::assertContains('HTR' . $subscription . 'D', $alerts[0] ?? '', '관리자가 PG에서 조회할 주문번호를 알려준다');
        }
        $count = count(MockPgServer::requests());
        self::_runCron();
        self::assertSame($count, count(MockPgServer::requests()), '관리자가 확인하기 전에는 다시 청구하지 않는다');
    }

    public function testLostResponseIsRecoveredByLookup(): void
    {
        [$member, , , $keyIdx, $subscription] = self::_subscribe();
        $orderId = PurchaseStateService::formatRenewalOrderId($subscription, self::_subscription($subscription)->esti_billing_date);
        MockPgServer::on('POST', Pg::TOSS_BILLING . 'BILLINGKEY' . $keyIdx, 200, '', ['drop' => true]);
        MockPgServer::on('GET', Pg::TOSS . 'orders/' . $orderId, 200, ['status' => 'DONE', 'orderId' => $orderId, 'totalAmount' => 1000, 'paymentKey' => 'renew1']);
        if (self::_runCron())
        {
            self::assertSame(['DONE'], array_column(Fixture::purchasesOf($member), 'pay_status'));
            self::assertSame([], Fixture::adminAlerts($subscription));
        }
    }

    public function testDeclineRevokesGroup(): void
    {
        [$tossMember, $tossGroup, $option, $tossKey, $toss] = self::_subscribe();
        [$paypleMember, $paypleGroup, , , $payple] = self::_subscribe([], ['pg' => 'payple', 'key' => 'PAYERID']);
        MockPgServer::on('POST', Pg::TOSS_BILLING . 'BILLINGKEY' . $tossKey, 400, ['code' => 'REJECT_CARD_PAYMENT', 'message' => '잔액 부족']);
        Pg::onPaypleAuth();
        MockPgServer::on('POST', Pg::PAYPLE . 'PayAct.php', 200, ['PCD_PAY_RST' => 'error', 'PCD_PAY_CODE' => 'E1', 'PCD_PAY_MSG' => '잔액 부족', 'PCD_PAYER_ID' => 'PAYERID']);
        if (!self::_runCron())
        {
            return;
        }
        foreach ([[$toss, $tossMember, $tossGroup], [$payple, $paypleMember, $paypleGroup]] as [$subscription, $member, $group])
        {
            self::assertSame(['FAILED_RENEW', false, ['FAILED_RENEW']], [self::_subscription($subscription)->status, Fixture::isInGroup($member, $group), array_column(Fixture::purchasesOf($member), 'pay_status')]);
        }
        self::assertSame(5, Fixture::stock($option));
    }

    public function testPaypleRenewal(): void
    {
        [$member, , , , $subscription] = self::_subscribe([], ['pg' => 'payple', 'key' => 'PAYERID']);
        Pg::onPaypleAuth();
        MockPgServer::on('POST', Pg::PAYPLE . 'PayAct.php', 200, ['PCD_PAY_RST' => 'success', 'PCD_PAY_CODE' => 'SPCD0000', 'PCD_PAY_MSG' => '완료', 'PCD_PAYER_ID' => 'PAYERID', 'PCD_PAY_CARDRECEIPT' => 'https://receipt.test/p']);
        if (!self::_runCron())
        {
            return;
        }
        $purchase = Fixture::purchasesOf($member)[0];
        self::assertSame(['DONE', 'payple', 'paypl_card', 'https://receipt.test/p'], [$purchase->pay_status, $purchase->pay_pg, $purchase->pay_method, $purchase->receipt_url]);
        self::assertNotContains('PAYERID"', $purchase->pay_data, '빌링키를 저장하지 않는다');
        self::assertSame('PAYERID', MockPgServer::requests(Pg::PAYPLE . 'PayAct.php')[0]->json->PCD_PAYER_ID);
    }

    /** 결제를 요청하기 전에 실패했으면 구독을 유지하고 다음에 다시 시도한다. */
    public function testPaypleAuthFailureIsRetried(): void
    {
        [$member, $group, , , $subscription] = self::_subscribe([], ['pg' => 'payple', 'key' => 'PAYERID']);
        MockPgServer::on('POST', Pg::PAYPLE . 'auth.php', 500);
        if (self::_runCron())
        {
            self::assertSame(['ACTIVE', true, [], 1], [self::_subscription($subscription)->status, Fixture::isInGroup($member, $group), Fixture::purchasesOf($member), count(Fixture::adminAlerts($subscription))]);
        }
    }

    public function testUndecryptableKeyIsReported(): void
    {
        [$member, $group, , , $broken] = self::_subscribe([], ['key' => 'sodium:' . base64_encode(random_bytes(60))]);
        [$healthyMember, , , $healthyKey] = self::_subscribe();
        MockPgServer::on('POST', Pg::TOSS_BILLING . 'BILLINGKEY' . $healthyKey, 200, ['status' => 'DONE', 'paymentKey' => 'ok', 'totalAmount' => 1000]);
        if (!self::_runCron())
        {
            return;
        }
        self::assertSame(['ACTIVE', true, []], [self::_subscription($broken)->status, Fixture::isInGroup($member, $group), Fixture::purchasesOf($member)]);
        self::assertSame(1, count(Fixture::adminAlerts($broken)));
        self::assertSame(['DONE'], array_column(Fixture::purchasesOf($healthyMember), 'pay_status'), '나머지 구독은 계속 처리한다');
    }

    /** 상품명이나 PG 메시지의 %를 서식으로 해석하면 크론 전체가 중단된다. */
    public function testPercentSignDoesNotBreakLog(): void
    {
        [$member, , , $keyIdx, $subscription] = self::_subscribe(['product_name' => '100% 할인 %s %d %n']);
        MockPgServer::on('POST', Pg::TOSS_BILLING . 'BILLINGKEY' . $keyIdx, 400, ['code' => 'X', 'message' => '한도 %s 50%d 초과 %']);
        $results = self::_runCron();
        if ($results)
        {
            self::assertContains('100% 할인 %s %d %n', $results[0]->output);
            self::assertContains('한도 %s 50%d 초과 %', $results[0]->output);
            self::assertSame(['FAILED_RENEW', '100% 할인 %s %d %n (기본 옵션)'], [self::_subscription($subscription)->status, Fixture::purchasesOf($member)[0]->title]);
        }
    }

    public function testOutOfStock(): void
    {
        [$member, , $option, , $subscription] = self::_subscribe();
        Fixture::update('hotopay_product_option', 'option_srl', $option, ['stock' => 0]);
        if (self::_runCron())
        {
            self::assertSame(['OUT_OF_STOCK', ['OUT_OF_STOCK'], []], [self::_subscription($subscription)->status, array_column(Fixture::purchasesOf($member), 'pay_status'), MockPgServer::requests()]);
        }
    }

    // ---- 마이그레이션 ----

    /** v8의 hotopay_purchase 테이블에 마이그레이션을 실행한다. */
    private static function _migrate(string $tempPrefix): void
    {
        $prefix = Fixture::useTablePrefix($tempPrefix);
        try
        {
            Fixture::accessible(new \ReflectionMethod(\Hotopay::class, '_migratePurchaseTable'))->invoke(getClass('hotopay'));
        }
        finally
        {
            Fixture::useTablePrefix($prefix);
        }
    }

    private static function _createV8Table(): array
    {
        $tempPrefix = Fixture::tempTable('hotopay_purchase');
        $handle = \DB::getInstance()->getHandle();
        $table = $tempPrefix . 'hotopay_purchase';
        self::assertTrue($handle->exec("ALTER TABLE `{$table}` DROP INDEX `unique_iamport_uid`, MODIFY `pay_data` varchar(5000), MODIFY `iamport_uid` varchar(20) DEFAULT ''") !== false, \DB::getInstance()->getError()->getMessage());
        $insert = $handle->prepare("INSERT INTO `{$table}` (purchase_srl, member_srl, title, products, pay_method, pay_pg, is_billing, iamport_uid, product_purchase_price, product_original_price, pay_status, pay_data, regdate) VALUES (?, 1, '', '', ?, '', ?, ?, 1000, 1000, 'DONE', '{}', 0)");
        return [$tempPrefix, $table, fn(int $srl, string $method, string $isBilling = 'N', string $uid = '') => $insert->execute([$srl, $method, $isBilling, $uid])];
    }

    private static function _rows(string $table): array
    {
        return array_column(\DB::getInstance()->getHandle()->query("SELECT * FROM `{$table}` ORDER BY purchase_srl")->fetchAll(\PDO::FETCH_OBJ), null, 'purchase_srl');
    }

    public function testMigrationToV9(): void
    {
        [$tempPrefix, $table, $insert] = self::_createV8Table();
        $expected = [1 => ['card', 'N', 'toss'], 2 => ['card', 'Y', 'tossbill'], 3 => ['paypl_card', 'Y', 'payple'], 4 => ['inic_card', 'N', 'inicis'], 5 => ['kakaopay', 'N', 'kakaopay'], 6 => ['point', 'N', 'point'], 7 => ['gpay', 'N', '']];
        foreach ($expected as $srl => [$method, $isBilling])
        {
            $insert($srl, $method, $isBilling, $srl === 4 ? 'imp_4' : '');
        }

        // 여러 번 실행해도 결과가 같아야 한다.
        for ($i = 0; $i < 2; $i++)
        {
            self::_migrate($tempPrefix);
            self::assertSame(array_map(fn($row) => $row[2], $expected), array_map(fn($row) => $row->pay_pg, self::_rows($table)), 'pay_pg를 결제할 때와 같은 기준으로 채운다');
        }

        $handle = \DB::getInstance()->getHandle();
        self::assertSame([null, 'imp_4'], [self::_rows($table)[1]->iamport_uid, self::_rows($table)[4]->iamport_uid], '빈 값은 NULL로 바꾼다');
        $long = str_repeat('가', 10000);
        $handle->prepare("UPDATE `{$table}` SET pay_data = ?, iamport_uid = ? WHERE purchase_srl = 5")->execute([$long, str_repeat('u', 100)]);
        self::assertSame([$long, 100], [self::_rows($table)[5]->pay_data, strlen(self::_rows($table)[5]->iamport_uid)], '5000바이트가 넘는 PG 응답을 저장할 수 있다');
        self::assertThrows(\Throwable::class, fn() => $handle->prepare("UPDATE `{$table}` SET iamport_uid = ? WHERE purchase_srl = 1")->execute(['imp_4']), '중복된 imp_uid는 DB에서도 막는다');
        self::assertSame(5, count(array_filter(self::_rows($table), fn($row) => $row->iamport_uid === null)), 'NULL은 여러 개 저장할 수 있다');
    }

    public function testMigrationKeepsDuplicateRecords(): void
    {
        [$tempPrefix, $table, $insert] = self::_createV8Table();
        $insert(1, 'inic_card', 'N', 'imp_same');
        $insert(2, 'inic_card', 'N', 'imp_same');
        self::_migrate($tempPrefix);
        self::assertSame(['imp_same', 'imp_same'], array_values(array_column(self::_rows($table), 'iamport_uid')), '결제 기록을 고치지 않는다');
        self::assertContains('imp_same', Fixture::errorLog(), '인덱스를 만들지 못한 이유를 남긴다');
    }

    public function testInstalledSchemaIsLatest(): void
    {
        $db = \DB::getInstance();
        self::assertFalse(getClass('hotopay')->checkUpdate(), '부트스트랩에서 최신 버전까지 업데이트했다');
        self::assertSame(9, (int)Fixture::config()->hotopay_db_version);
        self::assertTrue($db->isColumnExists('hotopay_purchase', 'pay_pg'));
        self::assertSame('text', strtolower($db->getColumnInfo('hotopay_purchase', 'pay_data')->dbtype));
        self::assertTrue($db->isIndexExists('hotopay_purchase', 'unique_iamport_uid'));

        $member = Fixture::member();
        Fixture::purchase($member, ['iamport_uid' => null]);
        Fixture::purchase($member, ['iamport_uid' => null]);
        Fixture::purchase($member, ['iamport_uid' => 'imp_hptest']);
        self::assertThrows(\Throwable::class, fn() => Fixture::purchase($member, ['iamport_uid' => 'imp_hptest']));
    }

    // ---- 빌링키 재암호화 ----

    public function testReencryptScript(): void
    {
        $tempPrefix = Fixture::tempTable('hotopay_billing_key');
        $table = $tempPrefix . 'hotopay_billing_key';
        $handle = \DB::getInstance()->getHandle();
        $model = \HotopayModel::getInstance();
        $sodium = $model->encryptKey('already');
        $keys = [1 => 'none:plain', 2 => 'none:a:b:c', 3 => $sodium];
        $insert = $handle->prepare("INSERT INTO `{$table}` (key_idx, member_srl, pg, type, `key`, key_hash, payment_type, alias, number, regdate) VALUES (?, 1, 'toss', 'billing', ?, ?, 'card', '', '', 0)");
        foreach ($keys as $idx => $key)
        {
            $insert->execute([$idx, $key, 'HASH' . $idx]);
        }
        $read = fn(string $column = 'key') => array_column($handle->query("SELECT key_idx, `{$column}` AS value FROM `{$table}` ORDER BY key_idx")->fetchAll(\PDO::FETCH_OBJ), 'value', 'key_idx');
        $run = fn(array $args) => Fixture::runWorker(['action' => 'reencrypt', 'table_prefix' => $tempPrefix, 'args' => $args]);

        $result = $run(['--dry-run']);
        self::assertContains('[dry-run] 전체 3건, 대상 2건, 암호화 가능 2건', $result->output);
        self::assertSame($keys, $read(), '--dry-run은 아무것도 바꾸지 않는다');
        self::assertContains('사용법', $run(['--dryrun'])->output, '옵션을 잘못 입력하면 실행하지 않는다');
        self::assertSame($keys, $read());

        $result = $run([]);
        self::assertContains('암호화 완료 2건', $result->output);
        self::assertNotContains('plain', $result->output, '키를 출력하지 않는다');
        $encrypted = $read();
        self::assertSame(['plain', 'a:b:c', 'already'], array_values(array_map([$model, 'decryptKey'], $encrypted)));
        self::assertSame([true, true, $sodium], [strpos($encrypted[1], 'sodium:') === 0, strpos($encrypted[2], 'sodium:') === 0, $encrypted[3]]);
        self::assertSame([1 => 'HASH1', 2 => 'HASH2', 3 => 'HASH3'], $read('key_hash'));

        $insert->execute([4, 'mystery', 'HASH4']);
        self::assertContains('대상 0건', $run([])->output, '다시 실행해도 안전하다');
        self::assertSame($encrypted + [4 => 'mystery'], $read());
    }
}
