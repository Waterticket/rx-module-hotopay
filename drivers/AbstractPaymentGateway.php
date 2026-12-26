<?php

namespace Rhymix\Modules\Hotopay\Drivers;

use HotopayModel;
use Rhymix\Modules\Hotopay\Services\PurchaseStateService;

/**
 * PG 드라이버 공통 기능
 */
abstract class AbstractPaymentGateway implements PaymentGatewayInterface
{
    protected const SECRET_MASK = '*** secret ***';

    public function __construct()
    {
        // hotopay.class.php가 lib/autoload.php와 라이선스 검증 클래스를 불러온다.
        class_exists(\Hotopay::class);
    }

    public function supportsOneTime(): bool
    {
        return true;
    }

    public function supportsBilling(): bool
    {
        return false;
    }

    public function handleWebhook(string $event, object $vars, object $config): \BaseObject
    {
        return new \BaseObject(-1, 'Unsupported webhook event');
    }

    protected function formatOrderId(int $purchaseSrl): string
    {
        return 'HT' . str_pad((string)$purchaseSrl, 4, '0', STR_PAD_LEFT);
    }

    /** 주문번호가 올바르지 않으면 0을 반환한다. */
    protected function parsePurchaseSrl(string $orderId): int
    {
        return preg_match('/^HT[0-9]{4,18}$/D', $orderId) ? (int)substr($orderId, 2) : 0;
    }

    protected function isLicenseValid(object $config): bool
    {
        return (bool)(new \HotopayLicenseValidator())->validate($config->hotopay_license_key ?? '');
    }

    /**
     * @param mixed $actual
     * @param mixed $expected
     */
    protected function isSameAmount($actual, $expected): bool
    {
        return is_numeric($actual) && is_numeric($expected) && (float)$actual === (float)$expected;
    }

    /**
     * 주문번호가 문자열로 존재하고 주문과 정확히 일치하는지 확인한다.
     *
     * @param mixed $orderId
     */
    protected function isOrderId($orderId, object $purchase): bool
    {
        return $orderId === PurchaseStateService::getPgOrderId($purchase);
    }

    /** 승인을 진행할 수 없는 주문이면 오류를, 진행할 수 있으면 null을 반환한다. */
    protected function rejectUnapprovable(object $purchase, object $vars): ?\BaseObject
    {
        if (!$this->isOrderId($vars->order_id ?? null, $purchase))
        {
            return new \BaseObject(-1, '잘못된 주문번호입니다.');
        }
        if ($purchase->pay_status === 'DONE')
        {
            return new \BaseObject(-1, '이미 결제가 완료되었습니다.');
        }
        if ($purchase->pay_status !== 'PENDING')
        {
            return new \BaseObject(-1, '결제를 진행할 수 없는 주문 상태입니다.');
        }
        return null;
    }

    /** @return object[] 저장된 결제 데이터 목록 (정기결제는 여러 건일 수 있음) */
    protected function decodePayDataList(object $purchase): array
    {
        $payData = json_decode($purchase->pay_data ?? '');
        return array_values(array_filter(is_array($payData) ? $payData : [$payData], 'is_object'));
    }

    /** @param mixed $orderId */
    protected function findPurchase($orderId): ?object
    {
        $subscriptionSrl = is_string($orderId) ? PurchaseStateService::parseRenewalOrderId($orderId) : 0;
        if ($subscriptionSrl)
        {
            // 갱신에 실패한 주문에는 PG 주문번호를 저장하지 않으므로 결제된 주문만 일치한다.
            $stmt = \DB::getInstance()->query('SELECT purchase_srl FROM hotopay_purchase_item WHERE subscription_srl = ? ORDER BY purchase_srl DESC', [$subscriptionSrl]);
            foreach (array_column($stmt->fetchAll(\PDO::FETCH_ASSOC), 'purchase_srl') as $srl)
            {
                $purchase = HotopayModel::getPurchase($srl);
                if (!empty($purchase->purchase_srl) && $this->isOrderId($orderId, $purchase))
                {
                    return $purchase;
                }
            }
            return null;
        }

        $purchaseSrl = is_string($orderId) ? $this->parsePurchaseSrl($orderId) : 0;
        $purchase = $purchaseSrl ? HotopayModel::getPurchase($purchaseSrl) : null;
        return empty($purchase->purchase_srl) || !$this->isOrderId($orderId, $purchase) ? null : $purchase;
    }

    protected function successResult(array $data): \BaseObject
    {
        $output = new \BaseObject();
        $output->data = $data;
        return $output;
    }

    protected function approvalResult(object $purchase, string $outcome, string $payPg, array $data): \BaseObject
    {
        return $this->successResult($data + [
            'outcome' => $outcome,
            'pay_data' => null,
            'skip_update_pay_data' => !isset($data['pay_data']),
            'receipt_url' => null,
            'session_payload' => [],
            'trigger_pay_pg' => $payPg,
            'trigger_amount' => $purchase->product_purchase_price + 0,
            'trigger_pay_data' => new \stdClass(),
            'billing_key_idx' => null,
            'subscriptions_created' => false,
        ]);
    }

    /** PG가 결제를 거절했거나 승인 결과가 주문과 일치하지 않을 때의 결과를 만든다. */
    protected function failedResult(object $purchase, string $payPg, string $code, string $message, array $data = [], string $outcome = 'FAILED'): \BaseObject
    {
        return $this->approvalResult($purchase, $outcome, $payPg, $data + [
            'session_payload' => [
                'p_status' => 'failed',
                'orderId' => $this->formatOrderId((int)$purchase->purchase_srl),
                'code' => $code,
                'message' => $message,
            ],
        ]);
    }

    /**
     * 결제되었을 수 있지만 결과를 확정할 수 없을 때의 오류를 만든다. 호출자는 주문을 유지하고 관리자에게 알려야 한다.
     *
     * @param bool $canRetry 같은 승인 요청을 다시 처리하면 PG에서 실제 결제 상태를 조회하는지 여부
     */
    protected function reviewResult(string $message, bool $canRetry): \BaseObject
    {
        $output = new \BaseObject(-1, $message);
        $output->data = ['needs_review' => true, 'can_retry' => $canRetry];
        return $output;
    }

    /** 라이브러리의 환불 응답을 BaseObject로 변환한다. */
    protected function cancelResult(object $response): \BaseObject
    {
        $output = new \BaseObject();
        if ($response->error != 0)
        {
            $output = new \BaseObject(-1, $response->message === 'success' ? 'PG사 환불 요청에 실패했습니다.' : $response->message);
        }
        $output->data = $response->data ?? [];
        return $output;
    }

    protected function webhookResult(string $action, ?object $purchase = null, array $data = []): \BaseObject
    {
        return $this->successResult($data + [
            'action' => $action,
            'purchase' => $purchase,
            'purchase_srl' => (int)($purchase->purchase_srl ?? 0),
            'previous_status' => $purchase->pay_status ?? '',
            'pay_data' => null,
            'receipt_url' => null,
        ]);
    }

    protected function webhookError(string $message, int $httpStatusCode = 400): \BaseObject
    {
        return (new \BaseObject(-1, $message))->setHttpStatusCode($httpStatusCode);
    }

    /**
     * 정기결제 주문의 상품 목록에 결제 주기(billing_period)를 채워 반환한다.
     *
     * 하나라도 유효하지 않으면 빈 배열을 반환하므로, 반드시 결제 요청 전에 호출해야 한다.
     * 주기가 0이면 크론이 실행될 때마다 결제되므로 1일 이상만 허용한다.
     *
     * @return object[]
     */
    protected function collectBillingItems(object $purchase): array
    {
        $items = HotopayModel::getPurchaseItems($purchase->purchase_srl);
        if (!is_array($items) || !$items)
        {
            return [];
        }

        // HotopayModel::getOptionsByPurchaseSrl()은 product_srl로 색인하여 같은 상품의 다른 옵션을 덮어쓰므로 사용하지 않는다.
        $output = executeQueryArray('hotopay.getOptions', ['option_srl' => array_column($items, 'option_srl')]);
        if (!$output->toBool())
        {
            return [];
        }

        $options = array_column($output->data ?: [], null, 'option_srl');
        foreach ($items as $item)
        {
            $item->billing_period = (int)($options[$item->option_srl]->billing_period_date ?? 0);
            if ($item->billing_period < 1 || $options[$item->option_srl]->product_srl != $item->product_srl)
            {
                return [];
            }
        }

        return $this->isSameAmount(array_sum(array_column($items, 'purchase_price')), $purchase->product_purchase_price) ? array_values($items) : [];
    }

    /** 로그인 세션이 아닌 주문의 회원을 구독 소유자로 지정한다. */
    protected function buildSubscription(object $purchase, object $item, int $billingKeyIdx, string $status): \stdClass
    {
        return (object)[
            'subscription_srl' => getNextSequence(),
            'member_srl' => $purchase->member_srl,
            'product_srl' => $item->product_srl,
            'option_srl' => $item->option_srl,
            'quantity' => $item->quantity,
            'price' => $item->purchase_price,
            'billing_key_idx' => $billingKeyIdx,
            'period' => $item->billing_period,
            'register_date' => date('Y-m-d H:i:s'),
            'last_billing_date' => date('Y-m-d H:i:s'),
            'esti_billing_date' => date('Y-m-d H:i:s', strtotime('+' . $item->billing_period . ' days')),
            'status' => $status,
        ];
    }
}
