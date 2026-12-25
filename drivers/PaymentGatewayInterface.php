<?php

namespace Rhymix\Modules\Hotopay\Drivers;

/**
 * PG 드라이버 인터페이스
 *
 * 드라이버는 PG 통신과 검증만 담당하며, 주문 상태 변경/재고/포인트/알림/트리거/세션 저장은 호출자가 처리한다.
 * (예외: 정기결제 드라이버는 빌링키와 구독 데이터를 직접 저장한다.)
 *
 * $purchase는 hotopay_purchase 테이블의 행이며, pay_data는 디코딩하지 않은 JSON 문자열이어야 한다.
 */
interface PaymentGatewayInterface
{
    /** payStatus 라우트의 pay_pg 값과 일치하는 드라이버 코드 */
    public function getCode(): string;

    /** @return string[] 지원하는 pay_method 목록 */
    public function getSupportedMethods(): array;

    public function supportsOneTime(): bool;

    public function supportsBilling(): bool;

    public function isEnabled(object $config): bool;

    /** @return array{pay_method_korean: string, pay_pg: string} 결제창 스킨에 전달할 값 */
    public function getProcessMetadata(object $purchase): array;

    /**
     * 결제창을 열기 전 PG에 주문을 준비한다.
     *
     * 성공 시 data: ['pay_data' => string, 'json_response' => array]
     */
    public function prepareOrder(object $purchase, object $vars, object $loggedInfo, object $config): \BaseObject;

    /**
     * 결제를 승인하고 PG 서버의 응답으로 검증한다.
     *
     * error가 0이 아니면 요청이 거부되었거나 결과를 확정할 수 없는 것이므로, 호출자는 주문 상태를 변경하지 않아야 한다.
     * 이때 data의 needs_review가 true이면 이미 결제되었을 수 있으므로 관리자에게 알려야 하고,
     * can_retry가 false이면 승인을 다시 시도하지 않아야 한다.
     * error가 0이면 data는 다음 값을 가진 배열이다.
     * - outcome: 'DONE' | 'WAITING_FOR_DEPOSIT' | 'FAILED' | 'CANCELED'
     * - pay_data: ?string (null이면 기존 pay_data 유지)
     * - skip_update_pay_data: bool
     * - receipt_url: ?string
     * - session_payload: object|array
     * - trigger_pay_pg: string, trigger_amount: int|float, trigger_pay_data: object|array
     * - billing_key_idx: ?int, subscriptions_created: bool
     * - iamport_uid: string (IamportDriver만 해당, 호출자가 저장해야 함)
     * - needs_review: bool (PG에서는 승인되었지만 주문과 일치하지 않는 결제에서만 존재, true면 관리자 확인 필요)
     * - compensation_failed: bool (보상 취소가 필요한 실패에서만 존재, true면 수동 환불 필요)
     */
    public function approvePayment(object $purchase, object $vars, object $loggedInfo, object $config): \BaseObject;

    /**
     * PG에 환불을 요청한다. $cancelAmount가 0 이하이면 전액 환불이다.
     *
     * data는 PG의 환불 응답 원본이다.
     */
    public function cancelPayment(object $purchase, string $cancelReason, int $cancelAmount, array $bankInfo, object $config): \BaseObject;

    /**
     * 웹훅을 검증하고 수행해야 할 동작을 반환한다.
     *
     * error가 0이 아니면 getHttpStatusCode()가 PG에 응답할 HTTP 상태 코드이다.
     * error가 0이면 data는 다음 값을 가진 배열이다.
     * - action: 'NONE' | 'DONE' | 'FAILED' | 'CANCELED' | 'EXPIRED' | 'REFUND'
     * - purchase: ?object (검증 시점의 주문), purchase_srl: int, previous_status: string
     * - pay_data: ?object (REFUND일 때 저장할, 검증된 PG 응답), receipt_url: ?string
     * - iamport_uid: string (IamportDriver의 DONE일 때만)
     */
    public function handleWebhook(string $event, object $vars, object $config): \BaseObject;
}
