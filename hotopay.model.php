<?php

/**
 * Hoto Pay
 *
 * Copyright (c) Waterticket
 *
 * Generated with https://www.poesis.org/tools/modulegen/
 */
class HotopayModel extends Hotopay
{
    public static function getProduct(int $product_srl)
    {
		$cache_key = 'hotopay:product:' . $product_srl;
		$product = Rhymix\Framework\Cache::get($cache_key);
        if(!$product->product_srl) {
            $args = new stdClass();
            $args->product_srl = $product_srl;
            $output = executeQuery('hotopay.getProducts', $args);

            if(!$output->toBool() || empty($output->data))
            {
                return new \BaseObject(-1, "Product does not exist.");
            }

            $output->data->extra_vars = unserialize($output->data->extra_vars);
            $product = $output->data;
        }

        $product->product_option = self::getProductOptions($product_srl);

        Rhymix\Framework\Cache::set($cache_key, $product);
        return $product;
    }

    public static function getProducts(array $product_srls)
    {
        $args = new stdClass();
        $args->product_srl = $product_srls;
        $output = executeQueryArray('hotopay.getProducts', $args);

        if(!$output->toBool() || empty($output->data))
        {
            return new \BaseObject(-1, "Product does not exist.");
        }

        foreach($output->data as &$val)
        {
            $cache_key = 'hotopay:product:' . $val->product_srl;
            $cache = Rhymix\Framework\Cache::get($cache_key);
            if($cache)
            {
                $cache->product_option = self::getProductOptions($val->product_srl);
                $val = $cache;
                continue;
            }

            $val->product_option = self::getProductOptions($val->product_srl);
            $val->extra_vars = unserialize($val->extra_vars);
            Rhymix\Framework\Cache::set($cache_key, $val);
        }

        return $output->data;
    }

    public static function getProductsAll()
    {
        $output = executeQueryArray('hotopay.getProductsAll');

        if(!$output->toBool() || empty($output->data))
        {
            return new \BaseObject(-1, "Product does not exist.");
        }

        return $output->data;
    }

	public static function getProductOptions($product_srl)
    {
        $args = new stdClass();
        $args->product_srl = $product_srl;
        $args->status = ['visible'];
        $output = executeQueryArray('hotopay.getProductOptions', $args);

        if(!$output->toBool())
        {
            return $output;
        }

        $product_options = array();

        foreach($output->data as $key => $val)
        {
            $val->extra_vars = unserialize($val->extra_vars);
            $product_options[$val->option_srl] = $val;
        }

        return $product_options;
    }

    public static function getPurchase($purchase_srl)
    {
        $args = new stdClass();
        $args->purchase_srl = $purchase_srl;
        $purchase = executeQuery('hotopay.getPurchase', $args);
        if(!$purchase->toBool())
        {
            return new \BaseObject(-1, "결제 데이터가 존재하지 않습니다.");
        }

        return $purchase->data;
    }

    public static function getPurchaseItems($purchase_srl)
    {
        $args = new stdClass();
        $args->purchase_srl = $purchase_srl;
        $output = executeQueryArray('hotopay.getPurchaseItem', $args);
        if(!$output->toBool())
        {
            return new \BaseObject(-1, "결제 데이터가 존재하지 않습니다.");
        }

        return $output->data;
    }

    public static function getProductsByPurchaseSrl($purchase_srl)
    {
        $items = self::getPurchaseItems($purchase_srl);
        $products = array();
        foreach($items as $item)
        {
            $products[] = $item->product_srl;
        }

        return self::getProducts($products);
    }

    public static function getOptionsByPurchaseSrl($purchase_srl)
    {
        $items = self::getPurchaseItems($purchase_srl);
        $option_srls = [];
        foreach ($items as $item)
        {
            $option_srls[] = $item->option_srl;
        }

        $args = new stdClass();
        $args->option_srl = $option_srls;
        $output = executeQueryArray('hotopay.getOptions', $args);
        if(!$output->toBool())
        {
            return new \BaseObject(-1, "결제 데이터가 존재하지 않습니다.");
        }

        $option_data = [];
        foreach ($output->data as $val)
        {
            $val->extra_vars = unserialize($val->extra_vars);
            $option_data[$val->product_srl] = $val;
        }

        return $option_data;
    }

    public static function getOption(int $option_srl): object
    {
        $args = new stdClass();
        $args->option_srl = $option_srl;
        $output = executeQuery('hotopay.getOptions', $args);
        if(!$output->toBool() || empty($output->data))
        {
            return new \BaseObject(-1, "결제 데이터가 존재하지 않습니다.");
        }

        $output->data->extra_vars = unserialize($output->data->extra_vars);

        return $output->data;
    }

    public static function payStatusCodeToString($code)
    {
        switch($code)
        {
            case 'PENDING':
                return "결제 대기중";
                break;

            case 'REFUNDING':
                return "환불 처리중";
                break;

            case 'FAILED_INITIAL':
                return "초기 결제 실패";
                break;

            case 'WAITING_FOR_DEPOSIT':
                return "입금 대기중";
                break;

            case 'DONE':
                return "결제 완료";
                break;

            case "CANCELED":
                return "결제 취소";
                break;

            case "EXPIRED":
                return "결제 만료";
                break;

            case "FAILED":
                return "결제 실패";
                break;

            case "REFUNDED":
                return "환불됨";
                break;

            default:
                return $code;
                break;
        }
    }

    public static function purchaseMethodToString($pay_method)
    {
        switch($pay_method)
        {
            case "n_account":
                return "무통장 입금";

            case "ts_account":
                return "계좌이체";

            case "v_account":
                return "가상계좌";

            case "card":
                return "신용카드";

            case "voucher":
                return "문화상품권";

            case "cellphone":
                return "휴대폰";

            case "paypal":
                return "페이팔";

            case "kakaopay":
                return "카카오페이";

            case "gpay":
                return "구글 페이";

            case "toss":
                return "토스앱";

            case "toss_paypal":
                return "토스해외간편결제(페이팔)";

            case "inic_card":
                return "신용카드";

            case "inic_trans":
                return "실시간계좌이체";

            case "inic_vbank":
                return "가상계좌";

            case "inic_phone":
                return "휴대폰소액결제";

            case "inic_cultureland":
                return "문화상품권";

            case "inic_smartculture":
                return "스마트문상";

            case "inic_happymoney":
                return "해피머니";

            case "paypl_card":
                return "신용카드";

            case "paypl_transfer":
                return "계좌이체";

            case "point":
                return "포인트";

            default:
                return $pay_method;
        }
    }

    public static function stringCut($str,$length)
    {
        $result = "";

        if(mb_strlen($str) > $length) {
            $result = mb_substr($str, 0, $length - 1);
            $result = $result."...";
        }else{
            $result = $str;
        }

        return $result;
    }

    /**
     * 알림 문구의 치환자를 주문 정보로 바꾼다.
     *
     * @param bool $escapeHtml HTML로 전송하는 문구이면 true. 주문확인링크는 직접 만든 HTML이므로 이스케이프하지 않는다.
     */
    public function changeMessageRegisterKey($string, $purchase = null, bool $escapeHtml = false)
    {
        $config = $this->getConfig();
        if($purchase == null) $purchase = new stdClass();
        $pay_data = json_decode($purchase->pay_data ?? '');
        $account = '';
        $escape = fn($val) => $escapeHtml ? htmlspecialchars((string)$val, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') : $val;

        if(isset($pay_data->virtualAccount->accountNumber))
            $account = $pay_data->virtualAccount->bank.' '.$pay_data->virtualAccount->accountNumber;

        if($purchase->pay_method == 'n_account')
        {
            $n_account_arr = preg_split('/\r\n|\r|\n/', $config->n_account_string);
            $account = $n_account_arr[0];
        }

        if ($purchase->pay_method == 'inic_vbank')
        {
            $account = $pay_data->vbank_name.' '.$pay_data->vbank_num.' '.$pay_data->vbank_holder;
        }

        $string = str_replace("[쇼핑몰명]", $escape($config->shop_name), $string);
        $string = str_replace("[상품명]", $escape(mb_substr($purchase->title, 0, 50)), $string);
        $string = str_replace("[주문확인링크]", '<a href="'.mb_substr(Context::getDefaultUrl(),0,-1).getUrl("","mid","hotopay","act","dispHotopayOrderList").'" target="_blank" title="주문 확인하기">[주문 확인하기]</a>', $string);
        $string = str_replace("[계좌번호]", $escape($account), $string);
        $string = str_replace("[주문금액]", $escape(number_format($purchase->product_purchase_price)), $string);
        $string = str_replace("[주문번호]", $escape('HT'.$purchase->purchase_srl), $string);

        return $string;
    }

    public static function changeCurrency(string $original_currency, string $change_currency, $amount, int $round = 2)
    {
        if ($round > 5) $round = 5;
        $is_valid_rate = fn($rate) => is_numeric($rate) && is_finite((float)$rate) && $rate > 0;

        $original_to_change_query = executeQuery('hotopay.getCurrency', ['base_currency' => $original_currency, 'target_currency' => $change_currency]);
        if (!empty($original_to_change_query->data->base_currency))
        {
            $base = $original_to_change_query->data->base_value;
            $target = $original_to_change_query->data->target_value;
            if (!$is_valid_rate($base) || !$is_valid_rate($target))
            {
                return false;
            }

            return round(($amount / $base) * $target, $round);
        }

        $usd_to_original = executeQuery('hotopay.getCurrency', ['base_currency' => 'USD', 'target_currency' => $original_currency]);
        $usd_to_change = executeQuery('hotopay.getCurrency', ['base_currency' => 'USD', 'target_currency' => $change_currency]);

        if (!empty($usd_to_original->data->base_currency) && !empty($usd_to_change->data->base_currency))
        {
            $usd_base_in_original = $usd_to_original->data->base_value;
            $target_base_in_original = $usd_to_original->data->target_value;
            $base = $usd_to_change->data->base_value;
            $target = $usd_to_change->data->target_value;
            if (count(array_filter([$usd_base_in_original, $target_base_in_original, $base, $target], $is_valid_rate)) !== 4)
            {
                return false;
            }

            $original_amount_in_usd = ($amount / $target_base_in_original) * $usd_base_in_original;

            return round(($original_amount_in_usd / $base) * $target, $round);
        }

        return false;
    }

    public function updateCurrency()
    {
        $config = $this->getConfig();
        if ($config->hotopay_currency_renew_time + (3600 * 12) > time()) return new BaseObject(-1, 'Next renew is '.date('Y-m-d H:i:s', $config->hotopay_currency_renew_time + (3600 * 12)));

        $from = 'USD';
        $to = ['KRW','JPY','CNY','EUR','USD'];

        switch ($config->hotopay_currency_renew_api_type)
        {
            case 'fixerio':
                $driver = new \HotopayLib\Currency\driver\Fixer($config->fixer_io_api_key);
                $currency_data = $driver->getLatestCurrency($from, $to);
                break;

            case 'exchangeratehost':
                $driver = new \HotopayLib\Currency\driver\Exchangeratehost($config->exchangeratehost_api_key);
                $currency_data = $driver->getLatestCurrency($from, $to);
                break;

            case 'hotoapi':
                $driver = new \HotopayLib\Currency\driver\Hotoapi();
                $currency_data = $driver->getLatestCurrency($from, $to);
                break;

            case 'none':
            default:
                $currency_data = [];
                break;
        }
        

        foreach ($currency_data as $currency)
        {
            $currency['update_time'] = date('Y-m-d H:i:s');
            $output = executeQuery('hotopay.insertCurrency', $currency);
            if (!$output->toBool()) return $output;
        }
        
        // 환율 API의 응답을 기다리는 동안 관리자가 설정을 바꿨을 수 있다.
        $config = $this->_getFreshConfig();
        $config->hotopay_currency_renew_time = time();
        $this->setConfig($config);
        return true;
    }

    public static function minusOptionStock(int $option_srl, int $quantity = 1)
    {
        $stmt = DB::getInstance()->query(
            'UPDATE hotopay_product_option SET stock = stock - ? WHERE option_srl = ? AND stock >= ?',
            [abs($quantity), $option_srl, abs($quantity)]
        );

        return $stmt->rowCount() === 1 ? new BaseObject() : new BaseObject(-1, '재고가 부족한 항목이 있습니다.');
    }

    public static function plusOptionStock(int $option_srl, int $quantity = 1)
    {
        DB::getInstance()->query('UPDATE hotopay_product_option SET stock = stock + ? WHERE option_srl = ?', [abs($quantity), $option_srl]);

        return new BaseObject();
    }

    public static function rollbackOptionStock(int $purchase_srl)
    {
        // 재고가 무제한인 옵션은 주문할 때 재고를 차감하지 않으므로 되돌리지 않는다.
        foreach (self::getPurchaseItems($purchase_srl) as $item)
        {
            DB::getInstance()->query(
                "UPDATE hotopay_product_option SET stock = stock + ? WHERE option_srl = ? AND COALESCE(infinity_stock, 'N') <> 'Y'",
                [(int)$item->quantity, $item->option_srl]
            );
        }
    }

    public static function setOptionStock(int $option_srl, int $quantity = 1)
    {
        $args = new stdClass();
        $args->option_srl = $option_srl;
        $args->stock = $quantity;
        $output = executeQuery('hotopay.updateOptionStock', $args);

        return $output;
    }

    public static function getProductByDocumentSrl(int $document_srl): object
    {
        $args = new stdClass();
        $args->document_srl = $document_srl;

        $output = executeQuery('hotopay.getProductSrlByDocumentSrl', $args);
        if(!$output->toBool())
        {
            throw new \Rhymix\Framework\Exceptions\DBError($output->getMessage());
        }

        return self::getProduct((int)($output->data->product_srl ?? 0));
    }

    public static function getProductsByDocumentSrls($document_srls)
    {
        $args = new stdClass();
        $args->document_srl = $document_srls;

        $output = executeQueryArray('hotopay.getProductSrlByDocumentSrl', $args);
        if(!$output->toBool())
        {
            throw new \Rhymix\Framework\Exceptions\DBError($output->getMessage());
        }

        $product_srls = array();
        foreach($output->data as $product)
        {
            $product_srls[] = $product->product_srl;
        }

        $products = self::getProducts($product_srls);
        $returns = array();
        foreach($products as $product)
        {
            $returns[$product->document_srl] = $product;
        }

        return $returns;
    }

    /**
     * hotopay_cart 테이블에 아이템 하나를 추가한다.
     *
     * @param object $obj
     */
    public static function insertCartItem(object $obj): object
    {
        $oDB = DB::getInstance();
        $oDB->begin();

        $output = executeQuery('hotopay.insertCartItem', $obj);
        if(!$output->toBool())
        {
            $oDB->rollback();
            throw new \Rhymix\Framework\Exceptions\DBError(sprintf("DB Error: %s in %s line %s", $output->getMessage(), __FILE__, __LINE__));
        }
        $oDB->commit();

        return new BaseObject();
    }

    /**
     * hotopay_cart 테이블에서 멤버의 카트 아이템을 가져온다.
     *
     * @param int $member_srl
     */
    public static function getCartItems(int $member_srl): array
    {
        $args = new \stdClass();
        $args->member_srl = $member_srl;

        $output = executeQueryArray('hotopay.getCartItems', $args);
        if(!$output->toBool())
        {
            throw new \Rhymix\Framework\Exceptions\DBError(sprintf("DB Error: %s in %s line %s", $output->getMessage(), __FILE__, __LINE__));
        }

        return $output->data ?: array();
    }

    /**
     * hotopay_cart 테이블에서 아이템을 삭제한다.
     *
     * @param int $cart_item_srl
     * @param int $member_srl
     */
    public static function deleteCartItem(int $cart_item_srl, int $member_srl): object
    {
        $args = new \stdClass();
        $args->cart_item_srl = $cart_item_srl;
        $args->member_srl = $member_srl;

        $oDB = DB::getInstance();
        $oDB->begin();

        $output = executeQuery('hotopay.deleteCartItem', $args);
        if(!$output->toBool())
        {
            $oDB->rollback();
            throw new \Rhymix\Framework\Exceptions\DBError(sprintf("DB Error: %s in %s line %s", $output->getMessage(), __FILE__, __LINE__));
        }
        $oDB->commit();

        return new BaseObject();
    }

    /**
     * hotopay_cart 테이블에서 아이템을 업데이트한다.
     *
     * @param object $obj
     */
    public static function updateCartItem(object $obj): object
    {
        $oDB = DB::getInstance();
        $oDB->begin();

        $output = executeQuery('hotopay.updateCartItem', $obj);
        if(!$output->toBool())
        {
            $oDB->rollback();
            throw new \Rhymix\Framework\Exceptions\DBError(sprintf("DB Error: %s in %s line %s", $output->getMessage(), __FILE__, __LINE__));
        }
        $oDB->commit();

        return new BaseObject();
    }

    public static function getCartItemCount(int $member_srl): int
    {
        $args = new \stdClass();
        $args->member_srl = $member_srl;

        $output = executeQuery('hotopay.getCartItemCount', $args);
        if(!$output->toBool())
        {
            throw new \Rhymix\Framework\Exceptions\DBError(sprintf("DB Error: %s in %s line %s", $output->getMessage(), __FILE__, __LINE__));
        }

        return $output->data->count ?: 0;
    }

    public function getCartItemCountInCache(int $member_srl): int
    {
        $item_count = $this->getCache('cart_item_count_' . $member_srl);

        if ($item_count === false)
        {
            $item_count = self::getCartItemCount($member_srl);
            $this->setCache('cart_item_count_' . $member_srl, $item_count, 3600);
        }

        return $item_count;
    }

    /**
     * 입금 대기 주문의 입금 기한을 반환한다.
     *
     * PG가 알려준 기한이 없으면(무통장 입금 등) 결제 완료 화면에서 안내하는 72시간과 결제 만료 시간 중 긴 쪽을 사용한다.
     */
    private static function _getDepositDeadline(object $purchase, int $expire_seconds): int
    {
        $pay_data = json_decode($purchase->pay_data ?? '');

        // 토스페이먼츠
        $due_date = $pay_data->virtualAccount->dueDate ?? null;
        $deadline = is_string($due_date) ? strtotime($due_date) : false;
        if ($deadline !== false)
        {
            return $deadline;
        }

        // 아임포트
        $vbank_date = $pay_data->vbank_date ?? null;
        if (is_numeric($vbank_date) && $vbank_date > 0)
        {
            return (int)$vbank_date;
        }

        return $purchase->regdate + max($expire_seconds, 72 * 3600);
    }

    public static function updateExpiredPurchaseStatus(): object
    {
        // 만료 트리거에서 이 메소드를 다시 호출하더라도 중복으로 실행하지 않는다.
        static $is_running = false;
        if ($is_running)
        {
            return new BaseObject();
        }

        // 입금 대기 주문은 입금 기한이 주문마다 다르므로 모두 조회한 뒤 기한을 확인한다.
        $now = time();
        $expire_seconds = (int)(self::getInstance()->getConfig()->purchase_expire_seconds ?? 86400);
        $expired_purchases = array();
        foreach (array('PENDING' => $now - $expire_seconds, 'WAITING_FOR_DEPOSIT' => $now) as $pay_status => $regdate)
        {
            $output = executeQueryArray('hotopay.getExpiredPurchase', array('pay_status' => array($pay_status), 'regdate' => $regdate));
            if(!$output->toBool())
            {
                throw new \Rhymix\Framework\Exceptions\DBError(sprintf("DB Error: %s in %s line %s", $output->getMessage(), __FILE__, __LINE__));
            }
            foreach ($output->data as $purchase_data)
            {
                // 이미 결제되었을 수 있는 주문은 관리자가 PG에서 확인할 때까지 재고와 포인트를 반환하지 않는다.
                if (!empty(json_decode($purchase_data->pay_data ?? '')->approval_unknown))
                {
                    continue;
                }
                if ($pay_status === 'PENDING' || self::_getDepositDeadline($purchase_data, $expire_seconds) < $now)
                {
                    $expired_purchases[] = $purchase_data;
                }
            }
        }

        $is_running = true;
        try
        {
            $state_service = new \Rhymix\Modules\Hotopay\Services\PurchaseStateService();
            $trigger_obj = new stdClass();
            $trigger_obj->update_count = 0;
            foreach ($expired_purchases as $purchase_data)
            {
                if ($state_service->expirePurchase((int)$purchase_data->purchase_srl, $purchase_data->pay_status)->get('changed'))
                {
                    $trigger_obj->update_count++;
                }
            }

            if ($trigger_obj->update_count > 0)
            {
                ModuleHandler::triggerCall('hotopay.updateExpiredPurchaseStatus', 'after', $trigger_obj);
            }
        }
        finally
        {
            $is_running = false;
        }

        return new BaseObject();
    }

    /**
     * hotopay_billing_key 테이블에 BillingKey 하나를 추가한다.
     *
     * @param object $obj
     */
    public static function insertBillingKey(object $obj): object
    {
        $oDB = DB::getInstance();
        $oDB->begin();

        $output = executeQuery('hotopay.insertBillingKey', $obj);
        if(!$output->toBool())
        {
            $oDB->rollback();
            throw new \Rhymix\Framework\Exceptions\DBError(sprintf("DB Error: %s in %s line %s", $output->getMessage(), __FILE__, __LINE__));
        }
        $oDB->commit();

        return new BaseObject();
    }

    /**
     * hotopay_billing_key 테이블에서 BillingKey를 가져온다.
     *
     * @param int $key_idx
     */
    public static function getBillingKey(int $key_idx): object
    {
        $args = new \stdClass();
        $args->key_idx = $key_idx;

        $output = executeQuery('hotopay.getBillingKey', $args);
        if(!$output->toBool())
        {
            throw new \Rhymix\Framework\Exceptions\DBError(sprintf("DB Error: %s in %s line %s", $output->getMessage(), __FILE__, __LINE__));
        }

        return $output->data ?: new \stdClass();
    }

    /**
     * hotopay_billing_key 테이블에서 BillingKey를 가져온다.
     *
     * @param int $key_idx
     */
    public static function getBillingKeyByKeyHash(int $member_srl, string $key_hash): object
    {
        $args = new \stdClass();
        $args->member_srl = $member_srl;
        $args->key_hash = $key_hash;

        $output = executeQuery('hotopay.getBillingKeyByKeyHash', $args);
        if(!$output->toBool())
        {
            throw new \Rhymix\Framework\Exceptions\DBError(sprintf("DB Error: %s in %s line %s", $output->getMessage(), __FILE__, __LINE__));
        }

        return $output->data ?: new \stdClass();
    }

    public static function getBillingKeyByKeyNumber(int $member_srl, string $key_number): object
    {
        $args = new \stdClass();
        $args->member_srl = $member_srl;
        $args->number = $key_number;

        $output = executeQuery('hotopay.getBillingKeyByKeyNumber', $args);
        if(!$output->toBool())
        {
            throw new \Rhymix\Framework\Exceptions\DBError(sprintf("DB Error: %s in %s line %s", $output->getMessage(), __FILE__, __LINE__));
        }

        return $output->data ?: new \stdClass();
    }

    /**
     * hotopay_billing_key 테이블에서 BillingKey 여러 건을 가져온다.
     *
     * @param int $member_srl
     */
    public static function getBillingKeys(int $member_srl): array
    {
        $args = new \stdClass();
        $args->member_srl = $member_srl;

        $output = executeQueryArray('hotopay.getBillingKeys', $args);
        if(!$output->toBool())
        {
            throw new \Rhymix\Framework\Exceptions\DBError(sprintf("DB Error: %s in %s line %s", $output->getMessage(), __FILE__, __LINE__));
        }

        return $output->data ?: array();
    }

    /**
     * hotopay_billing_key 테이블에서 BillingKey를 리스트 형식으로 가져온다.
     * 
     * @param object $obj
     */
    public static function getBillingKeyList(object $obj): object
    {
        $obj->sort_index = $obj->sort_index ?? 'key_idx';
        $obj->order_type = $obj->order_type ?? 'desc';
        $obj->list_count = $obj->list_count ?? 20;
        $obj->page_count = $obj->page_count ?? 10;
        $obj->page = $obj->page ?? 1;

        $output = executeQueryArray('hotopay.getBillingKeyList', $obj);
        if(!$output->toBool())
        {
            throw new \Rhymix\Framework\Exceptions\DBError(sprintf("DB Error: %s in %s line %s", $output->getMessage(), __FILE__, __LINE__));
        }

        return $output;
    }

    /**
     * hotopay_billing_key 테이블에서 BillingKey를 업데이트한다.
     *
     * @param object $obj
     */
    public static function updateBillingKey(object $obj): object
    {
        $oDB = DB::getInstance();
        $oDB->begin();

        $output = executeQuery('hotopay.updateBillingKey', $obj);
        if(!$output->toBool())
        {
            $oDB->rollback();
            throw new \Rhymix\Framework\Exceptions\DBError(sprintf("DB Error: %s in %s line %s", $output->getMessage(), __FILE__, __LINE__));
        }
        $oDB->commit();

        return new BaseObject();
    }

    /**
     * hotopay_billing_key 테이블에서 BillingKey를 삭제한다.
     *
     * @param int $key_idx
     */
    public static function deleteBillingKey(int $key_idx): object
    {
        $args = new \stdClass();
        $args->key_idx = $key_idx;

        $oDB = DB::getInstance();
        $oDB->begin();

        $output = executeQuery('hotopay.deleteBillingKey', $args);
        if(!$output->toBool())
        {
            $oDB->rollback();
            throw new \Rhymix\Framework\Exceptions\DBError(sprintf("DB Error: %s in %s line %s", $output->getMessage(), __FILE__, __LINE__));
        }
        $oDB->commit();

        return new BaseObject();
    }

    public static function deleteBillingKeyByKeyHash(int $member_srl, string $key_hash): object
    {
        $args = new \stdClass();
        $args->member_srl = $member_srl;
        $args->key_hash = $key_hash;

        $oDB = DB::getInstance();
        $oDB->begin();

        $output = executeQuery('hotopay.deleteBillingKeyByKeyHash', $args);
        if(!$output->toBool())
        {
            $oDB->rollback();
            throw new \Rhymix\Framework\Exceptions\DBError(sprintf("DB Error: %s in %s line %s", $output->getMessage(), __FILE__, __LINE__));
        }
        $oDB->commit();

        return new BaseObject();
    }

    /**
     * hotopay_subscription 테이블에 Subscription 하나를 추가한다.
     * 
     * @param object $obj
     */
    public static function insertSubscription(object $obj): object
    {
        $oDB = DB::getInstance();
        $oDB->begin();

        $output = executeQuery('hotopay.insertSubscription', $obj);
        if(!$output->toBool())
        {
            $oDB->rollback();
            throw new \Rhymix\Framework\Exceptions\DBError(sprintf("DB Error: %s in %s line %s", $output->getMessage(), __FILE__, __LINE__));
        }
        $oDB->commit();

        return new BaseObject();
    }

    /**
     * hotopay_subscription 테이블에서 Subscription를 가져온다.
     * 
     * @param int $subscription_srl
     */
    public static function getSubscription(int $subscription_srl): object
    {
        $args = new \stdClass();
        $args->subscription_srl = $subscription_srl;

        $output = executeQuery('hotopay.getSubscription', $args);
        if(!$output->toBool())
        {
            throw new \Rhymix\Framework\Exceptions\DBError(sprintf("DB Error: %s in %s line %s", $output->getMessage(), __FILE__, __LINE__));
        }

        return $output->data ?: new \stdClass();
    }

    /**
     * hotopay_subscription 테이블에서 SubscriptionsByMemberSrl를 가져온다.
     * 
     * @param int $member_srl
     */
    public static function getSubscriptionsByMemberSrl(int $member_srl): array
    {
        $args = new \stdClass();
        $args->member_srl = $member_srl;

        $output = executeQueryArray('hotopay.getSubscriptionsByMemberSrl', $args);
        if(!$output->toBool())
        {
            throw new \Rhymix\Framework\Exceptions\DBError(sprintf("DB Error: %s in %s line %s", $output->getMessage(), __FILE__, __LINE__));
        }

        return $output->data ?: [];
    }

    /**
     * hotopay_subscription 테이블에서 유저의 활성화 상태인 구독을 가져온다.
     *
     * @param int $member_srl
     * @param int $product_srl
     */
    public static function getActiveSubscriptionsByMemberSrlWithProductSrlAndStatus(int $member_srl, int $product_srl): array
    {
        $args = new \stdClass();
        $args->member_srl = $member_srl;
        $args->product_srl = $product_srl;
        $args->status = ['ACTIVE'];

        $output = executeQueryArray('hotopay.getSubscriptionsByMemberSrlWithProductSrlAndStatus', $args);
        if(!$output->toBool())
        {
            throw new \Rhymix\Framework\Exceptions\DBError(sprintf("DB Error: %s in %s line %s", $output->getMessage(), __FILE__, __LINE__));
        }

        return $output->data ?: [];
    }

    /**
     * hotopay_subscription 테이블에서 Subscription를 리스트 형식으로 가져온다.
     * 
     * @param object $obj
     */
    public static function getSubscriptionList(object $obj): object
    {
        $obj->sort_index = $obj->sort_index ?? 'subscription_srl';
        $obj->order_type = $obj->order_type ?? 'desc';
        $obj->list_count = $obj->list_count ?? 20;
        $obj->page_count = $obj->page_count ?? 10;
        $obj->page = $obj->page ?? 1;

        $output = executeQueryArray('hotopay.getSubscriptionList', $obj);
        if(!$output->toBool())
        {
            throw new \Rhymix\Framework\Exceptions\DBError(sprintf("DB Error: %s in %s line %s", $output->getMessage(), __FILE__, __LINE__));
        }

        return $output;
    }


    /**
     * hotopay_subscription 테이블에서 Subscription를 업데이트한다.
     * 
     * @param object $obj
     */
    public static function updateSubscription(object $obj): object
    {
        $oDB = DB::getInstance();
        $oDB->begin();

        $output = executeQuery('hotopay.updateSubscription', $obj);
        if(!$output->toBool())
        {
            $oDB->rollback();
            throw new \Rhymix\Framework\Exceptions\DBError(sprintf("DB Error: %s in %s line %s", $output->getMessage(), __FILE__, __LINE__));
        }
        $oDB->commit();

        return new BaseObject();
    }

    /**
     * hotopay_subscription 테이블에서 Subscription를 삭제한다.
     * 
     * @param int $subscription_srl
     */
    public static function deleteSubscription(int $subscription_srl): object
    {
        $args = new \stdClass();
        $args->subscription_srl = $subscription_srl;

        $oDB = DB::getInstance();
        $oDB->begin();

        $output = executeQuery('hotopay.deleteSubscription', $args);
        if(!$output->toBool())
        {
            $oDB->rollback();
            throw new \Rhymix\Framework\Exceptions\DBError(sprintf("DB Error: %s in %s line %s", $output->getMessage(), __FILE__, __LINE__));
        }
        $oDB->commit();

        return new BaseObject();
    }

    /** 사이트 암호화 키에서 빌링키 전용 키를 만든다. */
    private function _getBillingKeySecret(): string
    {
        $master_key = config('crypto.encryption_key');
        if (empty($master_key) || !extension_loaded('sodium'))
        {
            throw new \RuntimeException('빌링키를 암호화하려면 sodium 확장 모듈과 사이트 암호화 키(crypto.encryption_key)가 필요합니다.');
        }

        return hash_hmac('sha256', 'hotopay:billing_key:v1', $master_key, true);
    }

    /**
     * 빌링키를 암호화하고 암호화 방식을 접두사로 붙인다.
     *
     * @param ?string $mode none, sodium, awskms 중 하나. null이면 모듈 설정을 따른다.
     */
    public function encryptKey(
        #[\SensitiveParameter]
        string $key,
        ?string $mode = null
    ): string
    {
        $config = $this->getConfig();
        $mode ??= $config->hotopay_billingkey_encryption;
        switch($mode)
        {
            case 'none':
                return sprintf("none:%s", $key);

            case 'sodium':
                $secret = $this->_getBillingKeySecret();
                $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
                return 'sodium:' . base64_encode($nonce . sodium_crypto_secretbox($key, $nonce, $secret));

            case 'awskms':
                return sprintf("awskms:%s", \Rhymix\Modules\Keyenc\Models\AWSKMS::EncryptShort($config->hotopay_aws_kms_arn, $key));

            default:
                throw new \RuntimeException('지원하지 않는 빌링키 암호화 방식입니다.');
        }
    }

    public function decryptKey(
        #[\SensitiveParameter]
        string $key
    ): string
    {
        $config = $this->getConfig();

        // 키에 콜론이 포함될 수 있으므로 접두사만 분리한다.
        $part = explode(':', $key, 2);
        switch(isset($part[1]) ? $part[0] : '')
        {
            case 'none':
                return $part[1];

            case 'sodium':
                $secret = $this->_getBillingKeySecret();
                $data = base64_decode($part[1], true);
                $decrypted = $data !== false && strlen($data) >= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES
                    ? sodium_crypto_secretbox_open(substr($data, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), substr($data, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $secret)
                    : false;
                if ($decrypted === false)
                {
                    throw new \RuntimeException('빌링키를 복호화할 수 없습니다. 데이터가 손상되었거나 사이트 암호화 키가 변경되었습니다.');
                }
                return $decrypted;

            case 'awskms':
                return \Rhymix\Modules\Keyenc\Models\AWSKMS::DecryptShort($config->hotopay_aws_kms_arn, $part[1]);

            default:
                throw new \RuntimeException('저장된 빌링키의 암호화 방식을 알 수 없습니다.');
        }
    }

    public static function insertProductExtraInfo(object $obj): object
    {
        $output = executeQuery('hotopay.insertProductExtraInfo', $obj);
        if(!$output->toBool())
        {
            throw new \Rhymix\Framework\Exceptions\DBError(sprintf("DB Error: %s in %s line %s", $output->getMessage(), __FILE__, __LINE__));
        }

        return new BaseObject();
    }

    /**
     * hotopay_product_extra_info 테이블에서 ProductExtraInfo를 업데이트한다.
     * 
     * @param object $obj
     */
    public static function updateProductExtraInfo(object $obj): object
    {
        $oDB = DB::getInstance();
        $oDB->begin();

        $output = executeQuery('hotopay.updateProductExtraInfo', $obj);
        if(!$output->toBool())
        {
            $oDB->rollback();
            throw new \Rhymix\Framework\Exceptions\DBError(sprintf("DB Error: %s in %s line %s", $output->getMessage(), __FILE__, __LINE__));
        }
        $oDB->commit();

        return new BaseObject();
    }

    /**
     * hotopay_product_extra_info 테이블에서 ProductExtraInfo를 삭제한다.
     * 
     * @param int $info_srl
     */
    public static function deleteProductExtraInfo(int $info_srl): object
    {
        $args = new \stdClass();
        $args->info_srl = $info_srl;

        $oDB = DB::getInstance();
        $oDB->begin();

        $output = executeQuery('hotopay.deleteProductExtraInfo', $args);
        if(!$output->toBool())
        {
            $oDB->rollback();
            throw new \Rhymix\Framework\Exceptions\DBError(sprintf("DB Error: %s in %s line %s", $output->getMessage(), __FILE__, __LINE__));
        }
        $oDB->commit();

        return new BaseObject();
    }

    /**
     * hotopay_product_extra_info 테이블에서 ProductExtraInfo를 가져온다.
     * 
     * @param array $product_srl
     */
    public static function getProductExtraInfo(array $product_srls): array
    {
        $args = new \stdClass();
        $args->product_srl = $product_srls;

        $output = executeQueryArray('hotopay.getProductExtraInfo', $args);
        if(!$output->toBool())
        {
            throw new \Rhymix\Framework\Exceptions\DBError(sprintf("DB Error: %s in %s line %s", $output->getMessage(), __FILE__, __LINE__));
        }

        return $output->data ?: array();
    }

    /**
     * hotopay_product_extra_info 테이블에서 ProductExtraInfoByKeyName를 가져온다.
     * 
     * @param string $key_name
     */
    public static function getProductExtraInfoByKeyName(string $key_name): object
    {
        $args = new \stdClass();
        $args->key_name = $key_name;

        $output = executeQuery('hotopay.getProductExtraInfoByKeyName', $args);
        if(!$output->toBool())
        {
            throw new \Rhymix\Framework\Exceptions\DBError(sprintf("DB Error: %s in %s line %s", $output->getMessage(), __FILE__, __LINE__));
        }

        return $output->data ?: new \stdClass();
    }

    /**
     * hotopay_product_extra_info 테이블에서 ProductExtraInfoByKeyName를 가져온다.
     * 
     * @param string $key_name
     */
    public static function getProductExtraInfoByInfoSrl(string $info_srl): object
    {
        $args = new \stdClass();
        $args->info_srl = $info_srl;

        $output = executeQuery('hotopay.getProductExtraInfoByInfoSrl', $args);
        if(!$output->toBool())
        {
            throw new \Rhymix\Framework\Exceptions\DBError(sprintf("DB Error: %s in %s line %s", $output->getMessage(), __FILE__, __LINE__));
        }

        return $output->data ?: new \stdClass();
    }

    /**
     * hotopay_product_extra_info 테이블에서 ProductExtraInfo를 리스트 형식으로 가져온다.
     * 
     * @param object $obj
     */
    public static function getProductExtraInfoList(object $obj): object
    {
        $obj->sort_index = $obj->sort_index ?? 'product_srl';
        $obj->order_type = $obj->order_type ?? 'desc';
        $obj->list_count = $obj->list_count ?? 20;
        $obj->page_count = $obj->page_count ?? 10;
        $obj->page = $obj->page ?? 1;

        $output = executeQueryArray('hotopay.getProductExtraInfoList', $obj);
        if(!$output->toBool())
        {
            throw new \Rhymix\Framework\Exceptions\DBError(sprintf("DB Error: %s in %s line %s", $output->getMessage(), __FILE__, __LINE__));
        }

        return $output;
    }

    /**
     * hotopay_purchase_extra_info 테이블에 PurchaseExtraInfo 하나를 추가한다.
     * 
     * @param object $obj
     */
    public static function insertPurchaseExtraInfo(object $obj): object
    {
        $output = executeQuery('hotopay.insertPurchaseExtraInfo', $obj);
        if(!$output->toBool())
        {
            throw new \Rhymix\Framework\Exceptions\DBError(sprintf("DB Error: %s in %s line %s", $output->getMessage(), __FILE__, __LINE__));
        }

        return new BaseObject();
    }

    /**
     * hotopay_purchase_extra_info 테이블에서 PurchaseExtraInfo를 가져온다.
     * 
     * @param int $purchase_srl
     */
    public static function getPurchaseExtraInfo(int $purchase_srl): array
    {
        $args = new \stdClass();
        $args->purchase_srl = $purchase_srl;

        $output = executeQueryArray('hotopay.getPurchaseExtraInfo', $args);
        if(!$output->toBool())
        {
            throw new \Rhymix\Framework\Exceptions\DBError(sprintf("DB Error: %s in %s line %s", $output->getMessage(), __FILE__, __LINE__));
        }

        return $output->data ?: [];
    }

    public static function copyPurchaseExtraInfo(int $target_srl, int $purchase_srl): BaseObject
    {
        $origin = self::getPurchaseExtraInfo($purchase_srl);

        $oDB = DB::getInstance();
        $level_before = $oDB->getTransactionLevel();
        $oDB->begin();

        try
        {
            foreach ($origin as $info)
            {
                unset($info->info_srl);
                $info->info_srl = getNextSequence();
                $info->purchase_srl = $target_srl;
                $info->regdate = date('Y-m-d H:i:s');
                self::insertPurchaseExtraInfo($info);
            }

            $oDB->commit();
        }
        catch (\Throwable $e)
        {
            \Rhymix\Modules\Hotopay\Services\PurchaseStateService::rollbackToLevel($level_before);
            throw $e;
        }

        return new BaseObject();
    }

    public static function updatePurchaseItemSubscriptionSrl(int $item_srl, int $subscription_srl): BaseObject
    {
        $args = new \stdClass();
        $args->item_srl = $item_srl;
        $args->subscription_srl = $subscription_srl;

        $output = executeQuery('hotopay.updatePurchaseItemSubscriptionSrl', $args);
        if(!$output->toBool())
        {
            throw new \Rhymix\Framework\Exceptions\DBError(sprintf("DB Error: %s in %s line %s", $output->getMessage(), __FILE__, __LINE__));
        }

        return new BaseObject();
    }

    /**
     * 전체 회원의 카트 목록을 가져온다.
     *
     * @param object|null $obj page, member_srl(배열 가능), product_srl, product_name
     */
    public static function getCartItemList(?object $obj = null)
    {
        $obj = $obj ?? new \stdClass();
        $obj->order_type = $obj->order_type ?? 'desc';

        $output = executeQueryArray('hotopay.getCartItemList', $obj);
        if(!$output->toBool())
        {
            throw new \Rhymix\Framework\Exceptions\DBError(sprintf("DB Error: %s in %s line %s", $output->getMessage(), __FILE__, __LINE__));
        }

        return $output;
    }
}
