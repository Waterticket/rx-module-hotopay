<?php

namespace Rhymix\Modules\Hotopay\Services;

use HotopayModel;
use MemberModel;
use Rhymix\Framework\Cache;
use Rhymix\Framework\Korea;
use Rhymix\Framework\Mail;
use Rhymix\Framework\SMS;

/**
 * 결제 상태 알림 (쪽지, 메일, SMS)
 */
class NotificationService
{
    /** 결제 상태별 알림 설정 이름의 접두사 */
    private const CONFIG_PREFIXES = [
        'DONE' => 'purchase_success_notification_',
        'WAITING_FOR_DEPOSIT' => 'purchase_account_notification_',
        'REFUNDED' => 'purchase_refund_notification_',
    ];

    /** 결제 상태별 관리자 알림 문구: 메일 제목, 메일 첫 줄, SMS 분류 */
    private const ADMIN_MESSAGES = [
        'DONE' => ['회원의 결제가 완료되었습니다.', '결제 완료 알림 메일입니다.', '결제알림'],
        'REFUNDED' => ['회원의 결제가 환불되었습니다.', '결제 환불 알림 메일입니다.', '환불알림'],
        'N_ACCOUNT_PENDING' => ['회원의 가상계좌 입금이 대기 중입니다.', '가상계좌 입금 대기 알림 메일입니다.', '가상계좌 결제알림'],
    ];

    /**
     * 관리자 알림을 주고받을 회원 번호를 반환한다.
     *
     * 라이믹스 버전에 따라 최초 관리자의 번호가 다르므로, 설정에 admin_member_srl이 없으면 차단되지 않은 최고관리자 중 번호가 가장 작은 회원을 조회한다.
     */
    public static function getAdminMemberSrl(?object $config = null): int
    {
        $memberSrl = filter_var($config->admin_member_srl ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($memberSrl)
        {
            return $memberSrl;
        }

        $stmt = \Rhymix\Framework\DB::getInstance()->query("SELECT member_srl FROM member WHERE is_admin = 'Y' AND denied = 'N' ORDER BY member_srl ASC LIMIT 1");
        if (!$stmt)
        {
            return 4;
        }
        $memberSrl = (int)$stmt->fetchColumn();
        $stmt->closeCursor();
        return $memberSrl ?: 4;
    }

    /** 구매자와 관리자에게 알림을 보낸다. 알림 실패가 이미 확정된 결제 처리를 중단시키지 않도록 한다. */
    public function notify(string $status, object $purchase, ?string $adminStatus): void
    {
        try
        {
            $this->messageMailer($status, $purchase);
            if ($adminStatus !== null)
            {
                $this->adminMailer($adminStatus, $purchase);
            }
        }
        catch (\Throwable $e)
        {
            error_log(sprintf('[hotopay] %s notification failed for purchase #%d: %s', $status, $purchase->purchase_srl, $e->getMessage()));
        }
    }

    /**
     * 자동으로 처리할 수 없어 관리자의 확인이 필요한 주문을 기록하고 쪽지로 알린다.
     *
     * PG가 웹훅을 재전송할 때마다 쪽지가 쌓이지 않도록, 캐시를 사용할 수 있으면 같은 주문은 하루에 한 번만 알린다.
     */
    public function alertManualReview(int $purchaseSrl, string $reason): void
    {
        error_log(sprintf('[hotopay] manual review required for purchase #%d: %s', $purchaseSrl, $reason));

        $cacheKey = 'hotopay:manual_review:' . $purchaseSrl . ':' . md5($reason);
        if (Cache::get($cacheKey))
        {
            return;
        }

        try
        {
            $adminMemberSrl = self::getAdminMemberSrl(HotopayModel::getInstance()->getConfig());
            \CommunicationController::getInstance()->sendMessage(
                $adminMemberSrl,
                $adminMemberSrl,
                '[HotoPay] 확인이 필요한 결제가 있습니다.',
                sprintf('주문번호: %s<br><br>%s', PurchaseStateService::formatOrderId($purchaseSrl), escape($reason))
            );
            Cache::set($cacheKey, true, 86400);
        }
        catch (\Throwable $e)
        {
            error_log(sprintf('[hotopay] manual review alert failed for purchase #%d: %s', $purchaseSrl, $e->getMessage()));
        }
    }

    /**
     * 결제 상태에 따라 구매자에게 알림을 보낸다.
     *
     * @return void|false
     */
    public function messageMailer($status, $purchase)
    {
        if (!$purchase)
        {
            return false;
        }
        if (!isset(self::CONFIG_PREFIXES[$status]))
        {
            return;
        }

        $model = HotopayModel::getInstance();
        $config = $model->getConfig();
        $prefix = self::CONFIG_PREFIXES[$status];
        $methods = $config->{$prefix . 'method'} ?? [];
        $render = fn(string $name, bool $escapeHtml = false) => $model->changeMessageRegisterKey($config->{$prefix . 'message_' . $name}, $purchase, $escapeHtml);

        if (in_array(1, $methods))
        {
            // 쪽지 알림
            \CommunicationController::getInstance()->sendMessage(self::getAdminMemberSrl($config), $purchase->member_srl, $render('note_title'), $render('note'));
        }
        if (in_array(2, $methods))
        {
            // 메일 알림
            $this->sendMail($purchase->member_srl, $render('mail_title'), $render('mail', true));
        }
        if (in_array(3, $methods))
        {
            // SMS 알림
            $this->sendSMS($purchase->member_srl, $render('sms'));
        }
    }

    /** 결제 상태에 따라 관리자에게 알림을 보낸다. */
    public function adminMailer($status, $purchase): void
    {
        $config = HotopayModel::getInstance()->getConfig();
        if ($config->admin_mailing !== 'Y' || !in_array($status, $config->admin_mailing_status) || !isset(self::ADMIN_MESSAGES[$status]))
        {
            return;
        }
        if ($purchase->is_billing == 'Y' && $status == 'DONE' && !in_array('BILLING_DONE', $config->admin_mailing_status))
        {
            return;
        }

        [$subject, $heading, $smsType] = self::ADMIN_MESSAGES[$status];
        $member = MemberModel::getMemberInfoByMemberSrl($purchase->member_srl);
        $price = number_format($purchase->product_purchase_price);
        $payMethod = HotopayModel::purchaseMethodToString($purchase->pay_method);
        $adminMemberSrl = self::getAdminMemberSrl($config);

        $this->sendMail($adminMemberSrl, '[HotoPay] ' . $subject, $heading . '<br><br>' . implode('', array_map(
            fn($label, $value) => $label . ': ' . htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8') . '<br>',
            ['결제 코드', '회원 닉네임', '회원 이름', '결제 품목', '결제 금액', '결제 수단', '결제 시각'],
            ['HT' . $purchase->purchase_srl, $member->nick_name ?? '', $member->user_name ?? '', $purchase->title, $price, $payMethod, date('Y-m-d H:i:s', $purchase->regdate)]
        )));
        $this->sendSMS($adminMemberSrl, sprintf('[Hotopay] %s (%s/%s) %s', $smsType, $payMethod, $price, mb_substr($purchase->title, 0, 18)));
    }

    /** 회원 정보에 있는 메일 주소로 메일을 보낸다. */
    public function sendMail($memberSrl, $title, $content)
    {
        $member = MemberModel::getMemberInfoByMemberSrl($memberSrl);
        if (empty($member->email_address))
        {
            return false;
        }

        $mail = new Mail();
        $mail->setSubject($title);
        $mail->setBody($content);
        $mail->addTo($member->email_address, $member->nick_name ?? '구매자');
        return $mail->send();
    }

    /** 회원 정보에 있는 전화번호로 SMS를 보낸다. 해외 전화번호는 지원하지 않는다. */
    public function sendSMS($memberSrl, $content)
    {
        $member = MemberModel::getMemberInfoByMemberSrl($memberSrl);
        if (empty($member->phone_number) || ($member->phone_country ?? '') !== 'KOR' || !Korea::isValidPhoneNumber($member->phone_number))
        {
            return false;
        }

        $sms = new SMS();
        $sms->addTo($member->phone_number);
        $sms->setContent($content);
        return $sms->send();
    }
}
