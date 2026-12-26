<?php

// 해당 파일을 임의로 수정하거나, 외부 API를 통해 원격 호출하는 것을 "강력하게" 권장하지 않습니다.
// 보안상 취약점에 노출될 수 있습니다.

// It is "strongly" discouraged to modify these files arbitrarily, or to make remote calls to them via external APIs.
// You may be exposed to security vulnerabilities.

// Check Security
require "../../common/scripts/common.php";
set_time_limit(0);

class HotopayCronJob extends Hotopay {
    private $config;
    private $oDB;
    private $oHotopayModel;

    public function __construct()
    {
        parent::__construct();
        // getInstance()를 거치지 않고 만들면 비어 있어 setConfig()가 설정을 저장하지 못한다.
        $this->module = 'hotopay';
        $this->config = $this->getConfig();
        $this->oDB = DB::getInstance();
        $this->oHotopayModel = HotopayModel::getInstance();

        $stmt = $this->oDB->query('SELECT domain FROM domains WHERE is_default_domain = "Y" LIMIT 1');
        $domain = $stmt->fetchAll();
        $_SERVER['HTTP_HOST'] = $domain[0]->domain;
        define("RX_BASEURL", "https://".$_SERVER['HTTP_HOST']);
    }

    public function run()
    {
        echo "====== Hotopay Cron ======" . PHP_EOL;
        $this->printLog("Start Time: " . date("Y-m-d H:i:s"));
        $this->printLog("Shop Name: " . $this->config->shop_name);
        $this->printLog("Domain: " . $_SERVER['HTTP_HOST']);
        $start_time = microtime(true);

        $this->updateLastCronRunTime();
        $this->checkLicenseRenewalDate();
        $this->cancelExpiredPurchases();
        $this->updateCurrency();
        $this->renewSubscriptions();
        $this->updateLastCronSuccessTime();
        $this->callHotopayCronAfterTrigger();

        $end_time = microtime(true);
        $this->printLog("Cron job finished");
        $this->printLog("End Time: " . date("Y-m-d H:i:s"));
        $this->printLog("Execute Duration: " . round($end_time - $start_time, 3) . "s");
        echo "==========================" . PHP_EOL . PHP_EOL;
    }

    private function printLog(string $message, ...$args)
    {
        // 상품명이나 PG 메시지에 포함된 %를 서식으로 해석하지 않도록 인자가 있을 때만 서식을 적용한다.
        echo "[" . date("Y-m-d H:i:s") . "] " . ($args ? sprintf($message, ...$args) : $message) . PHP_EOL;
    }

    private function updateLastCronRunTime()
    {
        $this->_saveCronConfigFields(['last_cron_execution_time' => time()]);
    }

    private function updateLastCronSuccessTime()
    {
        $this->_saveCronConfigFields(['last_cron_execution_success_time' => time()]);
    }

    /** 크론을 실행하는 동안 관리자가 변경한 설정을 유지하고, 지정한 값만 저장한다. */
    private function _saveCronConfigFields(array $fields): void
    {
        try
        {
            $config = $this->_getFreshConfig();
        }
        catch (\Rhymix\Framework\Exceptions\DBError $e)
        {
            $this->printLog("Warning: Failed to save %s; %s", implode(', ', array_keys($fields)), $e->getMessage());
            return;
        }

        foreach ($fields as $name => $value)
        {
            $config->$name = $value;
        }
        $this->config = $config;
        $this->setConfig($config);
    }

    private function checkLicenseRenewalDate()
    {
        $validator = new HotopayLicenseValidator();
        $isLicenseValid = $validator->validate($this->config->hotopay_license_key);
        if (!$isLicenseValid)
        {
            $this->printLog("Warning: Your Hotopay license is invalid");
            return;
        }

        $license_info = $validator->validate($this->config->hotopay_license_key, true);
        $expiry_date = round((strtotime($license_info[1]) - time())/86400);

        if ($expiry_date <= 30)
        {
            $this->printLog("Warning: Your Hotopay license will expire in %d days", $expiry_date);
        }
        else
        {
            $this->printLog("Success: Your Hotopay license will expire in %d days", $expiry_date);
            return;
        }

        if ($expiry_date <= 7)
        {
            if ($this->config->hotopay_last_license_expire_alert_date + (3600 * 24) <= time() + 10)
            {
                $this->_saveCronConfigFields(['hotopay_last_license_expire_alert_date' => time()]);
                $this->printLog("Warning: Send license expire alert");
                $this->sendLicenseExpireAlert($expiry_date);
            }
        }
    }

    private function sendLicenseExpireAlert(int $expiry_date)
    {
        $title = "Hotopay Pro {$expiry_date}일 후 만료 안내";
        $body = "Hotopay Pro 라이선스가 {$expiry_date}일 후 만료됩니다. <br><br>만료 시 Pro 기능을 이용할 수 없게 되니 만료 전에 라이선스를 갱신해주세요. <br><br>갱신 방법은 <a href='https://potatosoft.kr/notice/11343' target='_blank'>홈페이지</a>에서 확인 가능합니다. <br>";

        $admin_member_srl = \Rhymix\Modules\Hotopay\Services\NotificationService::getAdminMemberSrl($this->config);
        $oCommController = CommunicationController::getInstance();
        $oCommController->sendMessage($admin_member_srl, $admin_member_srl, $title, $body);
    }

    private function cancelExpiredPurchases()
    {
        $updateExpiredStatus = HotopayModel::updateExpiredPurchaseStatus();
        if (!$updateExpiredStatus->toBool())
        {
            $this->printLog("Error: Failed to cancel expired purchases; " . $updateExpiredStatus->message);
        }
        else
        {
            $this->printLog("Success: Change old purchases status to EXPIRED");
        }
    }

    private function updateCurrency()
    {
        try
        {
            $output = $this->oHotopayModel->updateCurrency();
            if ($output === true)
            {
                $this->printLog("Success: Update currency");
            }
            else
            {
                $this->printLog("Warning: Failed to update currency; " . $output->message);
            }
        }
        catch (Exception $e)
        {
            $this->printLog("Warning: Failed to update currency; " . $e->getMessage());
            $this->sendFailedToUpdateCurrencyAlert($e->getMessage());
            return false;
        }

        $one_usd_to_krw = $this->oHotopayModel->changeCurrency('USD', 'KRW', 1);
        if ($one_usd_to_krw === false)
        {
            $this->printLog("Warning: Failed to change currency; 1 USD to KRW");
            return;
        }
        else
        {
            $this->printLog("Test: 1 USD = %.2f KRW", $one_usd_to_krw);
        }

        $one_thousand_krw_to_usd = $this->oHotopayModel->changeCurrency('KRW', 'USD', 1000);
        if ($one_thousand_krw_to_usd === false)
        {
            $this->printLog("Warning: Failed to change currency; 1,000 KRW to USD");
            return;
        }
        else
        {
            $this->printLog("Test: 1,000 KRW = %.2f USD", $one_thousand_krw_to_usd);
        }
    }

    private function sendFailedToUpdateCurrencyAlert($message)
    {
        $title = "Hotopay 환율 갱신 실패 알림";
        $body = "Hotopay Cron 실행 과정에서 환율 정보 갱신을 실패하였습니다. <br><br>환율 정보가 중요하다면 API 통신을 확인해주시길 바라며, 그렇지 않다면 환율 갱신 수단을 \"설정 안함\"으로 변경하는 것을 권장드립니다. <br><br>에러 메시지: {$message} <br>";

        $admin_member_srl = \Rhymix\Modules\Hotopay\Services\NotificationService::getAdminMemberSrl($this->config);
        $oCommController = CommunicationController::getInstance();
        $oCommController->sendMessage($admin_member_srl, $admin_member_srl, $title, $body);
    }

    private function renewSubscriptions()
    {
        // 모듈 업데이트 전에는 결제한 뒤 주문을 저장할 수 없으므로 청구하지 않는다.
        if (($this->config->hotopay_db_version ?? 0) < self::HOTOPAY_NEEDED_DB_VERSION || !$this->oDB->isColumnExists('hotopay_purchase', 'pay_pg'))
        {
            return $this->printLog("Error: Skip renewing subscriptions; The Hotopay database is outdated. Run the module update on the admin page first");
        }

        // 같은 DB 서버를 사용하는 다른 사이트의 크론과 겹치지 않도록 사이트마다 다른 잠금 이름을 사용
        $lock_name = 'hotopay_cron_renew_' . md5(RX_BASEDIR . config('db.master.database') . config('db.master.prefix'));
        if (!$this->getLock($lock_name))
        {
            return $this->printLog("Skip: Another cron job is renewing subscriptions");
        }

        try
        {
            $stmt = $this->oDB->query("SELECT subscription_srl FROM hotopay_subscription WHERE esti_billing_date <= CURRENT_TIMESTAMP AND status = 'ACTIVE'");
            $subscription_srls = array_column($stmt->fetchAll(), 'subscription_srl');
            if (empty($subscription_srls))
            {
                return $this->printLog("Skip: No subscriptions to renew");
            }

            $validator = new HotopayLicenseValidator();
            if (!$validator->validate($this->config->hotopay_license_key))
            {
                return $this->printLog("Error: Skip renewing subscriptions due to the Hotopay license key");
            }

            foreach ($subscription_srls as $subscription_srl)
            {
                $this->renewSubscriptionWithLock((int)$subscription_srl);
            }
        }
        finally
        {
            $this->releaseLock($lock_name);
        }
    }

    private function getLock(string $lock_name): bool
    {
        $stmt = $this->oDB->query('SELECT GET_LOCK(?, 0)', [$lock_name]);
        $is_locked = (int)$stmt->fetchColumn() === 1;
        $stmt->closeCursor();
        return $is_locked;
    }

    private function releaseLock(string $lock_name): void
    {
        $this->oDB->query('SELECT RELEASE_LOCK(?)', [$lock_name])->closeCursor();
    }

    private function renewSubscriptionWithLock(int $subscription_srl): void
    {
        $lock_name = \Rhymix\Modules\Hotopay\Services\PurchaseStateService::buildLockName('subscription', $subscription_srl);
        if (!$this->getLock($lock_name))
        {
            $this->printLog("Skip: Subscription #%d is being processed", $subscription_srl);
            return;
        }

        $subscription = null;
        $transaction_level = $this->oDB->getTransactionLevel();
        try
        {
            // 목록을 조회한 뒤 해지되었거나 이미 갱신되었을 수 있으므로 다시 조회
            $stmt = $this->oDB->query(
                "SELECT subscription.*, billing_key.pg AS pg, billing_key.key AS billing_key, billing_key.payment_type AS payment_type,
                        product.product_name AS product_name, product.product_status AS product_status, product.product_buyer_group AS buyer_group,
                        product_option.title AS option_name, product_option.stock AS option_stock, product_option.billing_infinity_stock AS option_billing_infinity_stock, product_option.price * subscription.quantity AS original_price,
                        member.nick_name AS nick_name, member.email_address AS email_address, member.phone_number AS phone_number
                 FROM hotopay_subscription AS subscription
                 LEFT JOIN hotopay_billing_key AS billing_key ON subscription.billing_key_idx = billing_key.key_idx
                 LEFT JOIN hotopay_product AS product ON subscription.product_srl = product.product_srl
                 LEFT JOIN hotopay_product_option AS product_option ON subscription.option_srl = product_option.option_srl
                 LEFT JOIN member AS member ON subscription.member_srl = member.member_srl
                 WHERE subscription.subscription_srl = ? AND subscription.esti_billing_date <= CURRENT_TIMESTAMP AND subscription.status = 'ACTIVE'",
                [$subscription_srl]
            );
            $subscription = $stmt->fetchAll()[0] ?? null;
            if (!$subscription)
            {
                $this->printLog("Skip: Subscription #%d is no longer due", $subscription_srl);
                return;
            }

            // 같은 결제 예정일에는 항상 같은 주문번호로 요청해야 다시 시도해도 중복으로 청구되지 않는다.
            $subscription->pg_order_id = \Rhymix\Modules\Hotopay\Services\PurchaseStateService::formatRenewalOrderId((int)$subscription->subscription_srl, $subscription->esti_billing_date);
            $this->renewSubscription($subscription);
        }
        catch (Throwable $e)
        {
            // 교착 상태 등으로 DB가 트랜잭션을 이미 되돌렸어도 나머지 구독을 계속 처리할 수 있어야 한다.
            try
            {
                \Rhymix\Modules\Hotopay\Services\PurchaseStateService::rollbackToLevel($transaction_level);
            }
            catch (Throwable $rollback_error)
            {
                $this->printLog("Error: Failed to rollback; %s", $rollback_error->getMessage());
            }
            $this->printLog("Error: Failed to process subscription #%d; %s", $subscription_srl, $e->getMessage());

            if (!empty($subscription->is_charged))
            {
                $this->handleUnrecordedRenewal($subscription, $e->getMessage());
            }
            elseif ($subscription && empty($subscription->is_period_updated))
            {
                // 빌링키 복호화 실패처럼 다시 시도해도 해결되지 않는 오류를 관리자가 알 수 있어야 한다.
                $this->sendRenewalReviewAlert($subscription, '정기결제를 갱신하는 중 오류가 발생했습니다. 구독 상태가 활성이면 다음 크론 실행 때 다시 시도하므로, 빌링키와 PG사의 결제 내역을 확인해주세요. 오류: ' . $e->getMessage());
            }
        }
        finally
        {
            $this->releaseLock($lock_name);
        }
    }

    /** 결제한 뒤 오류가 발생하여 주문을 저장하지 못한 구독을 처리한다. */
    private function handleUnrecordedRenewal(object $subscription, string $message): void
    {
        try
        {
            if (empty($subscription->is_period_updated))
            {
                $this->holdSubscription($subscription, '결제되었지만 처리 중 오류가 발생했습니다: ' . $message);
                return;
            }
            $this->sendRenewalReviewAlert($subscription, '결제되었지만 처리 중 오류가 발생하여 주문 내역이 저장되지 않았을 수 있습니다. 주문 목록과 PG사의 결제 내역을 확인해주세요. 오류: ' . $message);
        }
        catch (Throwable $e)
        {
            error_log(sprintf('[hotopay] subscription #%d (%s) was charged but not recorded: %s', $subscription->subscription_srl, $subscription->pg_order_id, $e->getMessage()));
            $this->printLog("Error: Failed to hold subscription #%d; %s", $subscription->subscription_srl, $e->getMessage());
        }
    }

    /** 결제 여부를 알 수 없는 구독을 관리자가 확인할 때까지 다시 청구하지 않는다. 구매자의 그룹은 유지한다. */
    private function holdSubscription(object $subscription, string $reason): void
    {
        $this->changeSubscriptionStatus($subscription->subscription_srl, 'PENDING_RENEW');
        $this->printLog("Update Subscription Status: PENDING_RENEW");
        $this->sendRenewalReviewAlert($subscription, $reason . ' / PG사에서 위 주문번호의 결제 여부를 확인해주세요. 결제되었다면 다음 결제 예정일을 변경한 뒤 구독 상태를 활성으로 바꾸고, 결제되지 않았다면 구독 상태만 활성으로 바꾸면 다시 결제를 시도합니다.');
    }

    private function sendRenewalReviewAlert(object $subscription, string $reason): void
    {
        error_log(sprintf('[hotopay] manual review required for subscription #%d (%s): %s', $subscription->subscription_srl, $subscription->pg_order_id, $reason));

        $cache_key = 'hotopay:renewal_review:' . $subscription->pg_order_id . ':' . md5($reason);
        try
        {
            if (\Rhymix\Framework\Cache::get($cache_key))
            {
                return;
            }

            $body = sprintf('구독 번호: #%d<br>PG 주문번호: %s<br>결제 예정일: %s<br><br>%s', $subscription->subscription_srl, $subscription->pg_order_id, $subscription->esti_billing_date, escape($reason));
            $admin_member_srl = \Rhymix\Modules\Hotopay\Services\NotificationService::getAdminMemberSrl($this->config);
            CommunicationController::getInstance()->sendMessage($admin_member_srl, $admin_member_srl, '[HotoPay] 확인이 필요한 정기결제가 있습니다.', $body);
            \Rhymix\Framework\Cache::set($cache_key, true, 86400);
        }
        catch (Throwable $e)
        {
            $this->printLog("Warning: Failed to send renewal alert; %s", $e->getMessage());
        }
    }

    private function renewSubscription(object $subscription): void
    {
        $subscription->item_name = sprintf("%s (%s)", $subscription->product_name, $subscription->option_name);
        $subscription->hotopay_pay_method = $subscription->payment_type;
        if ($subscription->pg == 'payple')
        {
            $subscription->hotopay_pay_method = 'paypl_'.$subscription->payment_type;
        }

        echo PHP_EOL;
        $this->printLog("Start renewing subscription");
        $this->printLog("Billing Subscription: #" . $subscription->subscription_srl);
        $this->printLog("MemberSrl: #" . $subscription->member_srl);
        $this->printLog("Title: " . $subscription->item_name);
        $this->printLog("Estimate Renewal Date: " . $subscription->esti_billing_date);

        $optionValid = $this->checkOptionStock($subscription);
        if (!$optionValid)
        {
            $this->printLog("Error: Out of stock; Cancel Renewing");
            $this->printLog("Update Subscription Status: OUT_OF_STOCK");
            $this->changeSubscriptionStatus($subscription->subscription_srl, 'OUT_OF_STOCK');

            $purchase_srl = $this->addPurchase('OUT_OF_STOCK', $subscription);
            $this->printLog("Add Purchase: #" . $purchase_srl);
            return;
        }

        $trigger_obj = new stdClass();
        $trigger_obj->subscription_srl = $subscription->subscription_srl;
        $trigger_obj->member_srl = $subscription->member_srl;
        $trigger_obj->pg = $subscription->pg;
        $trigger_obj->product_srl = $subscription->product_srl;
        $trigger_obj->option_srl = $subscription->option_srl;
        $trigger_obj->quantity = $subscription->quantity;
        $trigger_obj->price = $subscription->price;
        $trigger_obj->billing_key_idx = $subscription->billing_key_idx;
        $trigger_obj->register_date = $subscription->register_date;
        $trigger_obj->esti_billing_date = $subscription->esti_billing_date;
        $output = ModuleHandler::triggerCall('hotopay.renewSubscription', 'before', $trigger_obj);
        if ($output->toBool() === false)
        {
            $this->printLog("Error: Failed renew subscription due to hotopay.renewSubscription before trigger; " . $output->message);
            $this->printLog("Update Subscription Status: FAILED_RENEW_TRIGGER");
            $this->changeSubscriptionStatus($subscription->subscription_srl, 'FAILED_RENEW_TRIGGER');

            $purchase_srl = $this->addPurchase('FAILED_RENEW_TRIGGER', $subscription);
            $this->printLog("Add Purchase: #" . $purchase_srl);

            $removeGroup = $this->removeMemberGroup($subscription->member_srl, $subscription->buyer_group);
            if (!$removeGroup->toBool())
            {
                $this->printLog("Error: Failed to remove member group; " . $removeGroup->message);
            }
            $this->printLog("Remove Member Group: " . $subscription->buyer_group);

            $trigger_obj->purchase_srl = $purchase_srl;
            $trigger_obj->billing_status = 'FAILED_RENEW_TRIGGER';
            ModuleHandler::triggerCall('hotopay.renewSubscription', 'after', $trigger_obj);
            return;
        }

        $this->printLog("Renewing Subscription...");
        $output = $this->requestBilling($subscription);
        if ($output->get('is_not_requested'))
        {
            $this->printLog("Warning: Payment was not requested; Subscription is unchanged and will be retried; " . $output->message);
            $this->sendRenewalReviewAlert($subscription, 'PG사에 결제를 요청하지 못했습니다. 다음 크론 실행 때 다시 시도합니다. 오류: ' . $output->message);
            return;
        }
        if ($output->get('is_unknown'))
        {
            $this->printLog("Warning: Payment result is unknown; " . $output->message);
            $this->holdSubscription($subscription, '결제 결과를 확인할 수 없습니다: ' . $output->message);
            return;
        }
        if (isset($output->data->PCD_PAYER_ID)) $output->data->PCD_PAYER_ID = '*** secret ***';
        $subscription->pay_data = $output->data;
        $subscription->receipt_url = $output->data->receipt_url;
        if ($output->error != 0 )
        {
            $this->printLog("Error: Failed to renew subscription; " . $output->message);
            $this->printLog("Update Subscription Status: FAILED_RENEW");
            $this->changeSubscriptionStatus($subscription->subscription_srl, 'FAILED_RENEW');

            $purchase_srl = $this->addPurchase('FAILED_RENEW', $subscription);
            $this->printLog("Add Purchase: #" . $purchase_srl);

            $removeGroup = $this->removeMemberGroup($subscription->member_srl, $subscription->buyer_group);
            if (!$removeGroup->toBool())
            {
                $this->printLog("Error: Failed to remove member group; " . $removeGroup->message);
            }
            $this->printLog("Remove Member Group: " . $subscription->buyer_group);

            $trigger_obj->purchase_srl = $purchase_srl;
            $trigger_obj->billing_status = 'FAILED_RENEW';
            ModuleHandler::triggerCall('hotopay.renewSubscription', 'after', $trigger_obj);
            return;
        }

        $this->printLog("Successfully renewed");
        $subscription->is_charged = true;
        $subscription->extra_vars = (object)['pg_order_id' => $subscription->pg_order_id]; // 환불과 웹훅에서 사용
        // 주문을 저장하지 못하더라도 다음 실행에서 다시 청구하지 않도록 결제 예정일부터 변경
        $next_esti_billing_date = $this->updateSubscriptionEstiBillingDate($subscription);
        $subscription->is_period_updated = true;
        $this->minusOptionStock($subscription, $subscription->quantity);
        $this->addPurchase('DONE', $subscription, $output->data->purchase_srl);
        $this->printLog("Add Purchase: #" . $output->data->purchase_srl);

        $trigger_obj->purchase_srl = $output->data->purchase_srl;
        $trigger_obj->billing_status = 'DONE';
        $trigger_obj->esti_billing_date = $next_esti_billing_date;
        $subscription->is_charged = false; // 주문까지 저장했으므로 이후 트리거의 오류는 결제와 관련이 없음
        ModuleHandler::triggerCall('hotopay.renewSubscription', 'after', $trigger_obj);
        $this->printLog("End renewing subscription");
    }

    private function changeSubscriptionStatus($subscription_srl, $status)
    {
        $stmt = $this->oDB->prepare("UPDATE hotopay_subscription SET status = :status WHERE subscription_srl = :subscription_srl");
        $stmt->bindValue(":status", $status);
        $stmt->bindValue(":subscription_srl", $subscription_srl);
        $stmt->execute();
    }

    private function addPurchase($status, $subscription, $purchase_srl = -1): int
    {
        $this->oDB->begin();
        if ($purchase_srl < 0)
        {
            $purchase_srl = getNextSequence();
        }

        $extra_vars = serialize($subscription->extra_vars ?? new stdClass());
        $pay_data = json_encode($subscription->pay_data ?? new stdClass());

        $driver = \Rhymix\Modules\Hotopay\Drivers\PaymentGatewayRegistry::resolveForPurchase((object)['pay_method' => $subscription->hotopay_pay_method, 'is_billing' => 'Y']);

        $stmt = $this->oDB->prepare("INSERT INTO hotopay_purchase (purchase_srl, member_srl, title, products, pay_method, pay_pg, product_purchase_price, product_original_price, pay_status, pay_data, is_billing, receipt_url, extra_vars, regdate)
                 VALUES (:purchase_srl, :member_srl, :title, :products, :pay_method, :pay_pg, :product_purchase_price, :product_original_price, :pay_status, :pay_data, :is_billing, :receipt_url, :extra_vars, :regdate)");
        $stmt->bindValue(":purchase_srl", $purchase_srl);
        $stmt->bindValue(":member_srl", $subscription->member_srl);
        $stmt->bindValue(":title", $subscription->item_name);
        $stmt->bindValue(":products", '');
        $stmt->bindValue(":pay_method", $subscription->hotopay_pay_method);
        $stmt->bindValue(":pay_pg", $driver ? $driver->getCode() : '');
        $stmt->bindValue(":product_purchase_price", $subscription->price);
        $stmt->bindValue(":product_original_price", $subscription->original_price);
        $stmt->bindValue(":pay_status", $status);
        $stmt->bindValue(":pay_data", $pay_data);
        $stmt->bindValue(":receipt_url", $subscription->receipt_url ?? '');
        $stmt->bindValue(":is_billing", 'Y');
        $stmt->bindValue(":extra_vars", $extra_vars);
        $stmt->bindValue(":regdate", time());
        $stmt->execute();

        $item_srl = getNextSequence();
        $stmt = $this->oDB->prepare("INSERT INTO hotopay_purchase_item (item_srl, purchase_srl, product_srl, option_srl, option_name, purchase_price, original_price, quantity, extra_vars, regdate)
            VALUES (:item_srl, :purchase_srl, :product_srl, :option_srl, :option_name, :purchase_price, :original_price, :quantity, :extra_vars, :regdate)");
        $stmt->bindValue(":item_srl", $item_srl);
        $stmt->bindValue(":purchase_srl", $purchase_srl);
        $stmt->bindValue(":product_srl", $subscription->product_srl);
        $stmt->bindValue(":option_srl", $subscription->option_srl);
        $stmt->bindValue(":option_name", $subscription->option_name);
        $stmt->bindValue(":purchase_price", $subscription->price);
        $stmt->bindValue(":original_price", $subscription->original_price);
        $stmt->bindValue(":quantity", $subscription->quantity);
        $stmt->bindValue(":extra_vars", $extra_vars);
        $stmt->bindValue(":regdate", time());
        $stmt->execute();

        $this->oHotopayModel->updatePurchaseItemSubscriptionSrl($item_srl, $subscription->subscription_srl);
        $this->oHotopayModel->copyPurchaseExtraInfo($purchase_srl, $subscription->subscription_srl);
        $this->oDB->commit();

        $trigger_obj = new stdClass();
        $trigger_obj->purchase_srl = $purchase_srl;
        $trigger_obj->pay_status = $status;
        $trigger_obj->pay_data = $subscription->pay_data;
        $trigger_obj->pay_pg = $subscription->pg;
        $trigger_obj->amount = $subscription->price;
        ModuleHandler::triggerCall('hotopay.updatePurchaseStatus', 'after', $trigger_obj);

        return $purchase_srl;
    }

    private function checkOptionStock(object $subscription): bool
    {
        if ($subscription->option_billing_infinity_stock == 'Y')
        {
            $this->printLog("Option Stock: infinity");
            return true;
        }
        else
        {
            $this->printLog("Option Stock: " . $subscription->option_stock);

            return ($subscription->option_stock >= $subscription->quantity);
        }
    }

    private function minusOptionStock(object $subscription, int $quantity = 1): bool
    {
        if ($subscription->option_billing_infinity_stock != 'Y')
        {
            $stmt = $this->oDB->prepare("UPDATE hotopay_product_option SET stock = stock - :quantity WHERE option_srl = :option_srl");
            $stmt->bindValue(":quantity", $quantity);
            $stmt->bindValue(":option_srl", $subscription->option_srl);
            $stmt->execute();

            $this->printLog("Minus Option Stock quantity: " . $quantity);
        }
        else
        {
            $this->printLog("Skip Minus Option Stock quantity due to infinity stock");
        }

        return true;
    }

    private function requestBilling(object $subscription): object
    {
        switch($subscription->pg)
        {
            case "toss":
                $oToss = new Toss(true);
                $output = $oToss->requestBilling($subscription);
                $output->data ??= new stdClass();
                $output->data->receipt_url = $output->data->receipt->url ?? "";
                break;

            case "payple":
                $oPayple = new Payple();
                $output = $oPayple->requestBilling($subscription);
                $output->data ??= new stdClass(); // 통신에 실패하면 data가 없음
                $output->data->receipt_url = $output->data->PCD_PAY_CARDRECEIPT ?? "";
                break;

            default:
                $output = new BaseObject(-1, "Unknown PG: " . $subscription->pg);
                $output->data = new stdClass();
                $output->data->receipt_url = "";
                break;
        }
        return $output;
    }

    private function updateSubscriptionEstiBillingDate(object $subscription): string
    {
        $esti_billing_date = date("Y-m-d H:i:s", strtotime("+" . $subscription->period . " days", strtotime($subscription->esti_billing_date)));
        $last_billing_date = date("Y-m-d H:i:s");
        $stmt = $this->oDB->prepare("UPDATE hotopay_subscription AS subscription SET subscription.esti_billing_date = :esti_billing_date, subscription.last_billing_date = :last_billing_date WHERE subscription.subscription_srl = :subscription_srl");
        $stmt->bindValue(":subscription_srl", $subscription->subscription_srl);
        $stmt->bindValue(":esti_billing_date", $esti_billing_date);
        $stmt->bindValue(":last_billing_date", $last_billing_date);
        $stmt->execute();

        $this->printLog("Update Esti billing date: %s -> %s", $subscription->esti_billing_date, $esti_billing_date);

        return $esti_billing_date;
    }

    private function removeMemberGroup(int $member_srl, int $group_srl): BaseObject
    {
        $args = new stdClass();
        $args->member_srl = $member_srl;
        $args->group_srl = $group_srl;
        $output = executeQuery('member.deleteMemberGroupMember', $args); // 그룹제거

        return $output;
    }

    private function callHotopayCronAfterTrigger()
    {
        $trigger_obj = new stdClass();
        ModuleHandler::triggerCall('hotopay.cron', 'after', $trigger_obj);
    }
}

$oHotopayCronjob = new HotopayCronJob();
$oHotopayCronjob->run();
