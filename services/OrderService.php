<?php

namespace Rhymix\Modules\Hotopay\Services;

use HotopayModel;
use Rhymix\Modules\Hotopay\Drivers\PaymentGatewayRegistry;

/**
 * 주문 생성과 결제창 준비
 *
 * 주문에 필요한 모든 값을 먼저 검증한 뒤, 재고/포인트 차감과 주문 저장을 하나의 트랜잭션으로 처리한다.
 */
class OrderService
{
    /**
     * 외부에서 받은 값을 1 이상의 정수로 변환한다. 올바르지 않으면 null을 반환한다.
     *
     * @param mixed $value
     */
    public static function normalizePositiveInt($value): ?int
    {
        $isAllowedType = is_int($value) || is_string($value);
        return $isAllowedType ? filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1], 'flags' => FILTER_NULL_ON_FAILURE]) : null;
    }

    /**
     * 주문을 생성한다.
     *
     * 성공하면 order_id(결제 번호), pg_order_id(PG에 전달할 주문번호), order_name, json_response(위젯에 전달할 추가 값) 변수를 가진 객체를 반환한다.
     */
    public function createOrder(object $vars, ?object $loggedInfo, object $config): \BaseObject
    {
        if (empty($loggedInfo->member_srl))
        {
            return new \BaseObject(-1, '로그인이 필요합니다');
        }
        if ($config->hotopay_purchase_enabled !== 'Y')
        {
            return new \BaseObject(-1, '현재 결제 기능 점검중입니다. 잠시 뒤에 다시 시도 해주세요.');
        }
        if (empty($vars->pay_method) || !is_string($vars->pay_method))
        {
            return new \BaseObject(-1, '결제 수단을 선택해주세요.');
        }

        // 만료된 주문이 잡고 있는 재고와 포인트를 먼저 반환한다. (크론을 사용하지 않는 사이트 대응)
        HotopayModel::updateExpiredPurchaseStatus();

        $output = $this->_buildItems($vars->purchase_info ?? null, $config);
        if (!$output->toBool())
        {
            return $output;
        }
        $order = $output->get('order');

        $output = $this->_collectExtraInfo($order->product_srls, $vars->hotopay_extra_info ?? []);
        if (!$output->toBool())
        {
            return $output;
        }
        $order->extra_info = $output->get('extra_info');

        $output = $this->_validateUsePoint($vars->use_point ?? 0, $order, (int)$loggedInfo->member_srl);
        if (!$output->toBool())
        {
            return $output;
        }
        $order->use_point = $output->get('use_point');
        $totalPrice = $order->total_price - $order->use_point;

        $output = $this->_resolvePayMethod($vars->pay_method, $totalPrice, $order->is_billing, (int)$loggedInfo->member_srl, $config);
        if (!$output->toBool())
        {
            return $output;
        }

        $purchase = (object)[
            'purchase_srl' => getNextSequence(),
            'member_srl' => (int)$loggedInfo->member_srl,
            'is_billing' => $order->is_billing ? 'Y' : 'N',
            'title' => $order->title,
            // 이전 버전과의 호환을 위해 저장한다. 컬럼 길이가 짧으므로 한글을 이스케이프하지 않는다.
            'products' => json_encode(['t' => $order->title], JSON_UNESCAPED_UNICODE),
            'pay_method' => $output->get('pay_method'),
            'product_purchase_price' => $totalPrice,
            'product_original_price' => $order->original_price,
            'used_point' => $order->use_point,
            'pay_status' => 'PENDING',
            'regdate' => time(),
            'pay_data' => '',
            'extra_vars' => serialize((object)['use_point' => $order->use_point]),
            // 라이선스가 없으면 적립하지 않으므로, 적립 안내를 표시하거나 환불할 때 회수하지 않도록 0을 저장한다.
            'reward_point' => (new \HotopayLicenseValidator())->validate($config->hotopay_license_key) ? (int)round($config->purchase_reward_point_percent * $totalPrice) : 0,
        ];

        // 모듈을 업데이트하기 전에는 UUID로 주문을 찾을 수 없으므로 HT 주문번호를 그대로 사용한다.
        if (\DB::getInstance()->isColumnExists('hotopay_purchase', 'pg_order_id'))
        {
            $purchase->pg_order_id = \Rhymix\Framework\Security::getRandomUUID();
            $purchase->extra_vars = serialize((object)['use_point' => $order->use_point, 'pg_order_id' => $purchase->pg_order_id]);
        }

        $purchase->pay_pg = PaymentGatewayRegistry::resolveForPurchase($purchase)->getCode();

        $stateService = new PurchaseStateService();
        $storeOutput = $stateService->runInTransaction($purchase->member_srl, fn() => $this->_storeOrder($purchase, $order));
        if (!$storeOutput->toBool())
        {
            return $storeOutput;
        }

        $prepareOutput = $this->_prepareOrder($purchase, $vars, $loggedInfo, $config);
        if (!$prepareOutput->toBool())
        {
            $stateService->failOrCancelPurchase($purchase->purchase_srl, 'FAILED');
            return $prepareOutput;
        }

        // 이전 주문에서 선택한 빌링키가 이 주문에 사용되지 않도록 항상 갱신한다.
        unset($_SESSION['hotopay_billing_key']);
        if ($output->get('billing_key'))
        {
            $_SESSION['hotopay_billing_key'] = $output->get('billing_key');
        }

        $result = new \BaseObject();
        $result->add('order_id', $purchase->purchase_srl);
        $result->add('pg_order_id', PurchaseStateService::getPgOrderId($purchase));
        $result->add('order_name', $purchase->title);
        $result->add('json_response', $prepareOutput->data['json_response'] ?? []);
        return $result;
    }

    /**
     * 주문할 상품, 옵션, 수량, 재고를 검증하고 금액을 계산한다.
     *
     * @param mixed $purchaseInfo
     */
    private function _buildItems($purchaseInfo, object $config): \BaseObject
    {
        if (!is_array($purchaseInfo) || !$purchaseInfo)
        {
            return new \BaseObject(-1, '구매할 상품 정보가 없습니다.');
        }

        $requests = [];
        foreach ($purchaseInfo as $row)
        {
            $productSrl = is_array($row) ? self::normalizePositiveInt($row['product_srl'] ?? null) : null;
            $optionSrl = is_array($row) ? self::normalizePositiveInt($row['option_srl'] ?? null) : null;
            if ($productSrl === null || $optionSrl === null)
            {
                return new \BaseObject(-1, '유효한 옵션을 선택해주세요');
            }
            // 상품 주문 화면은 수량을 보내지 않으므로 1로 본다. 값을 보냈다면 비어 있어도 검증한다.
            $quantity = self::normalizePositiveInt(array_key_exists('quantity', $row) ? $row['quantity'] : 1);
            if ($quantity === null)
            {
                return new \BaseObject(-1, '상품 수량은 1 이상의 정수여야 합니다.');
            }
            $requests[] = [$productSrl, $optionSrl, $quantity];
        }

        $order = (object)[
            'product_srls' => array_values(array_unique(array_column($requests, 0))),
            'title' => '',
            'items' => [],
            'stock' => [],
            'total_price' => 0,
            'original_price' => 0,
            'is_billing' => false,
            'is_point_allowed' => $config->point_discount === 'Y',
        ];
        $products = HotopayModel::getProducts($order->product_srls);
        if (!is_array($products) || count($products) !== count($order->product_srls))
        {
            return new \BaseObject(-1, '상품 정보를 가져오는데 실패했습니다.');
        }
        $products = array_column($products, null, 'product_srl');

        $billingTypes = array_unique(array_map(fn($product) => $product->is_billing === 'Y', $products));
        if (count($billingTypes) > 1)
        {
            return new \BaseObject(-1, '정기결제 상품과 일반결제 상품은 별도로 결제해주세요.');
        }
        $order->is_billing = reset($billingTypes);
        if ($order->is_billing && !(new \HotopayLicenseValidator())->validate($config->hotopay_license_key))
        {
            return new \BaseObject(-1, '결제를 진행할 수 없습니다. 관리자에게 문의해주세요.');
        }

        foreach ($requests as [$productSrl, $optionSrl, $quantity])
        {
            $product = $products[$productSrl];
            if ($product->product_status !== 'selling')
            {
                return new \BaseObject(-1, '판매중이 아닌 상품이 있습니다.');
            }
            $option = is_array($product->product_option) ? ($product->product_option[$optionSrl] ?? null) : null;
            if (!$option)
            {
                return new \BaseObject(-1, '유효한 옵션을 선택해주세요');
            }

            // 같은 옵션을 여러 줄로 나누어 주문할 수 있으므로 옵션별 합계로 재고를 확인한다.
            if ($option->infinity_stock !== 'Y')
            {
                $order->stock[$optionSrl] = ($order->stock[$optionSrl] ?? 0) + $quantity;
                if ($order->stock[$optionSrl] > $option->stock)
                {
                    return new \BaseObject(-1, '재고가 부족한 항목이 있습니다.');
                }
            }

            $price = ($option->price + round($option->price * ($product->tax_rate / 100))) * $quantity;
            $originalPrice = $option->price * $quantity;
            $order->total_price += $price;
            $order->original_price += $originalPrice;
            if ($price < 0 || !is_finite((float)$order->total_price) || $order->total_price >= PHP_INT_MAX || $order->original_price >= PHP_INT_MAX)
            {
                return new \BaseObject(-1, '결제 금액이 올바르지 않습니다.');
            }

            $order->title = $order->title === '' ? $product->product_name : $order->title;
            $order->is_point_allowed = $order->is_point_allowed && !$order->is_billing && $product->allow_use_point === 'Y';
            $order->items[] = [
                'product_srl' => $productSrl,
                'option_srl' => $optionSrl,
                'option_name' => $option->title,
                'purchase_price' => (int)$price,
                'original_price' => (int)$originalPrice,
                'quantity' => $quantity,
                'subscription_srl' => 0,
                'extra_vars' => serialize($option->extra_vars ?: new \stdClass()),
            ];
        }
        $order->total_price = (int)$order->total_price;
        $order->original_price = (int)$order->original_price;

        $output = new \BaseObject();
        $output->add('order', $order);
        return $output;
    }

    /**
     * 추가 정보의 필수 항목을 확인하고, 등록된 항목만 key => value 형태로 반환한다.
     *
     * @param mixed $input
     */
    private function _collectExtraInfo(array $productSrls, $input): \BaseObject
    {
        $input = (array)$input;
        $extraInfo = [];
        foreach (HotopayModel::getProductExtraInfo([...$productSrls, 0]) as $info)
        {
            $value = $input[$info->key_name] ?? '';
            $value = is_array($value) ? implode(',', array_filter($value, 'is_scalar')) : (is_scalar($value) ? (string)$value : '');
            if ($info->required === 'Y' && empty($value))
            {
                return new \BaseObject(-1, $info->title . '을(를) 입력해주세요.');
            }
            if (isset($input[$info->key_name]))
            {
                $extraInfo[$info->key_name] = $value;
            }
        }

        $output = new \BaseObject();
        $output->add('extra_info', $extraInfo);
        return $output;
    }

    /** @param mixed $input */
    private function _validateUsePoint($input, object $order, int $memberSrl): \BaseObject
    {
        $usePoint = $input === '' ? 0 : filter_var($input, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        if ($usePoint === false)
        {
            return new \BaseObject(-1, '사용할 포인트가 올바르지 않습니다.');
        }
        if ($usePoint > 0 && $order->is_billing)
        {
            return new \BaseObject(-1, '정기결제 상품은 포인트로 결제할 수 없습니다.');
        }
        if ($usePoint > 0 && !$order->is_point_allowed)
        {
            return new \BaseObject(-1, '포인트 사용이 불가능합니다.');
        }
        if ($usePoint > $order->total_price)
        {
            return new \BaseObject(-1, '포인트가 결제 금액보다 많습니다.');
        }
        if ($usePoint > 0 && $usePoint > \PointModel::getPoint($memberSrl, true))
        {
            return new \BaseObject(-1, '포인트가 부족합니다.');
        }

        $output = new \BaseObject();
        $output->add('use_point', $usePoint);
        return $output;
    }

    /** 저장된 빌링키를 실제 결제수단으로 바꾸고, 관리자가 활성화한 결제수단인지 확인한다. */
    private function _resolvePayMethod(string $payMethod, int $totalPrice, bool $isBilling, int $memberSrl, object $config): \BaseObject
    {
        $output = new \BaseObject();
        if ($totalPrice === 0)
        {
            $output->add('pay_method', 'point');
            return $output;
        }

        if (strpos($payMethod, 'billing_key_') === 0)
        {
            $keyIdx = self::normalizePositiveInt(substr($payMethod, 12));
            $key = $keyIdx ? HotopayModel::getBillingKey($keyIdx) : null;
            $pg = $key->pg ?? '';
            $payMethod = $pg === 'payple' ? 'paypl_' . $key->payment_type : ($pg === 'toss' ? 'toss' : '');
            // 토스 빌링키는 정기결제에서만 사용할 수 있다.
            if ($payMethod === '' || empty($key->key) || (int)$key->member_srl !== $memberSrl || ($key->pg === 'toss' && !$isBilling))
            {
                return new \BaseObject(-1, '결제 정보가 올바르지 않습니다.');
            }

            // 페이플은 결제창에 빌링키를 전달해야 하므로 스킨에서 사용할 수 있도록 복호화하여 저장한다.
            $output->add('billing_key', (object)[
                'key_idx' => $keyIdx,
                'member_srl' => $memberSrl,
                'pg' => $key->pg,
                'type' => $key->type,
                'payment_type' => $key->payment_type,
                'key' => $key->pg === 'payple' ? HotopayModel::getInstance()->decryptKey($key->key) : '',
            ]);
        }

        // point는 결제 금액이 0원일 때만 사용할 수 있다.
        if ($payMethod === 'point' || !PaymentGatewayRegistry::isMethodAllowed($payMethod, $isBilling, $config))
        {
            return new \BaseObject(-1, '사용할 수 없는 결제 수단입니다.');
        }

        $output->add('pay_method', $payMethod);
        return $output;
    }

    /** 재고와 포인트를 차감하고 주문을 저장한다. 트랜잭션 안에서 호출해야 한다. */
    private function _storeOrder(object $purchase, object $order): \BaseObject
    {
        // 여러 주문이 서로를 기다리지 않도록 항상 같은 순서로 재고를 잠근다.
        ksort($order->stock);
        foreach ($order->stock as $optionSrl => $quantity)
        {
            if (!HotopayModel::minusOptionStock($optionSrl, $quantity)->toBool())
            {
                return new \BaseObject(-1, '재고가 부족한 항목이 있습니다.');
            }
        }

        if ($order->use_point > 0)
        {
            $output = $this->_deductPoint($purchase->member_srl, $order->use_point, $order->title);
            if (!$output->toBool())
            {
                return $output;
            }
        }

        foreach ($order->extra_info as $keyName => $value)
        {
            HotopayModel::insertPurchaseExtraInfo((object)[
                'info_srl' => getNextSequence(),
                'purchase_srl' => $purchase->purchase_srl,
                'key_name' => $keyName,
                'value' => $value,
                'regdate' => date('Y-m-d H:i:s'),
            ]);
        }

        $items = array_map(fn($item) => $item + ['item_srl' => getNextSequence(), 'purchase_srl' => $purchase->purchase_srl, 'regdate' => time()], $order->items);
        foreach ([...array_map(fn($item) => ['hotopay.insertPurchaseItem', $item], $items), ['hotopay.insertPurchase', $purchase]] as [$queryId, $args])
        {
            $output = executeQuery($queryId, $args);
            if (!$output->toBool())
            {
                throw new \Rhymix\Framework\Exceptions\QueryError($output->getMessage());
            }
        }
        return new \BaseObject();
    }

    /** 포인트 행을 잠근 상태에서 잔액을 확인하고 차감한다. */
    private function _deductPoint(int $memberSrl, int $usePoint, string $title): \BaseObject
    {
        $stmt = \DB::getInstance()->query('SELECT point FROM point WHERE member_srl = ? FOR UPDATE', [$memberSrl]);
        $point = (int)$stmt->fetchColumn();
        $stmt->closeCursor();
        if ($point < $usePoint)
        {
            return new \BaseObject(-1, '포인트가 부족합니다.');
        }

        // setPoint()는 캐시된 포인트를 기준으로 차감할 값을 조정하므로 캐시를 먼저 갱신한다.
        \PointModel::getPoint($memberSrl, true);
        \Context::set('__point_message_id__', 'module.hotopay.buy_point_discount');
        \Context::set('__point_message__', sprintf('[%s] 상품 구매시에 포인트를 사용하였습니다.', $title));
        return \PointController::setPoint($memberSrl, $usePoint, 'minus')->toBool() ? new \BaseObject() : new \BaseObject(-1, '포인트 차감에 실패했습니다.');
    }

    /** PG에 주문을 준비하고 결제창에 필요한 데이터를 저장한다. */
    private function _prepareOrder(object $purchase, object $vars, object $loggedInfo, object $config): \BaseObject
    {
        try
        {
            $output = PaymentGatewayRegistry::resolveForPurchase($purchase)->prepareOrder($purchase, $vars, $loggedInfo, $config);
            if (!$output->toBool() || ($output->data['pay_data'] ?? '') === '')
            {
                return $output;
            }
            $updateOutput = executeQuery('hotopay.updatePurchaseData', ['purchase_srl' => $purchase->purchase_srl, 'pay_data' => $output->data['pay_data']]);
            return $updateOutput->toBool() ? $output : new \BaseObject(-1, '결제 정보를 저장하지 못했습니다.');
        }
        catch (\Throwable $e)
        {
            error_log(sprintf('[hotopay] failed to prepare purchase #%d: %s', $purchase->purchase_srl, $e->getMessage()));
            return new \BaseObject(-1, '결제를 준비하지 못했습니다. 잠시 후 다시 시도해주세요.');
        }
    }

    /** 결제창 스킨에 전달할 주문 정보를 purchase 변수로 반환한다. */
    public function buildPayProcessViewData(int $orderId, object $loggedInfo, object $config): \BaseObject
    {
        $purchase = HotopayModel::getPurchase($orderId);
        if (empty($purchase->purchase_srl) || empty($loggedInfo->member_srl) || $purchase->member_srl != $loggedInfo->member_srl)
        {
            return new \BaseObject(-1, '결제 실패. (CODE: -1000)');
        }
        if ($purchase->pay_status !== 'PENDING' || !empty($_SESSION['hotopay_' . PurchaseStateService::getPgOrderId($purchase)]))
        {
            return new \BaseObject(-1, '이미 진행된 결제입니다.');
        }

        $driver = PaymentGatewayRegistry::resolveForPurchase($purchase);
        if (!$driver)
        {
            return new \BaseObject(-1, '사용할 수 없는 결제 수단입니다.');
        }

        $purchase->pay_data = json_decode($purchase->pay_data ?: 'null');
        foreach ($driver->getProcessMetadata($purchase) as $name => $value)
        {
            $purchase->{$name} = $value;
        }

        $output = new \BaseObject();
        $output->add('purchase', $purchase);
        return $output;
    }
}
