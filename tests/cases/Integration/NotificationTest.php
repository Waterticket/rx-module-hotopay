<?php

namespace Rhymix\Modules\Hotopay\Tests\Cases\Integration;

use Rhymix\Modules\Hotopay\Services\NotificationService;
use Rhymix\Modules\Hotopay\Tests\Lib\Fixture;
use Rhymix\Modules\Hotopay\Tests\Lib\TestCase;

/**
 * 관리자와 구매자에게 보내는 알림의 보낸 사람과 받는 사람
 *
 * Copyright (c) Waterticket
 */
class NotificationTest extends TestCase
{
    public function testAdminMemberSrl(): void
    {
        self::assertSame(Fixture::adminSrl(), NotificationService::getAdminMemberSrl(), '실제 최고관리자');
        self::assertSame(123, NotificationService::getAdminMemberSrl((object)['admin_member_srl' => 123]));
        self::assertSame(123, NotificationService::getAdminMemberSrl((object)['admin_member_srl' => '123']));
        foreach ([null, '', 0, -1, 'abc', '4abc', [4]] as $value)
        {
            self::assertSame(Fixture::adminSrl(), NotificationService::getAdminMemberSrl((object)['admin_member_srl' => $value]), json_encode($value));
        }
    }

    /** 실제 회원을 건드리지 않도록 접두사만 다른 빈 테이블에서 확인한다. */
    public function testAdminMemberSrlFollowsDatabase(): void
    {
        $previous = Fixture::useTablePrefix(Fixture::tempTable('member'));
        try
        {
            self::assertSame(4, NotificationService::getAdminMemberSrl(), '사용할 수 있는 최고관리자가 없으면 기존 번호를 사용한다');
            foreach ([[3, 'N', 'N', 4], [2, 'Y', 'Y', 4], [9, 'Y', 'N', 9], [7, 'Y', 'N', 7], [5, 'Y', 'Y', 7]] as [$memberSrl, $isAdmin, $denied, $expected])
            {
                Fixture::insert('member', [
                    'member_srl' => $memberSrl, 'user_id' => 'm' . $memberSrl, 'password' => 'x', 'email_address' => "m{$memberSrl}@test.invalid", 'email_id' => 'm' . $memberSrl,
                    'email_host' => 'test.invalid', 'user_name' => 'm' . $memberSrl, 'nick_name' => 'm' . $memberSrl, 'is_admin' => $isAdmin, 'denied' => $denied, 'list_order' => -$memberSrl,
                ]);
                self::assertSame($expected, NotificationService::getAdminMemberSrl(), '회원을 추가하면 바로 반영하고, 차단된 관리자는 제외한다');
            }
        }
        finally
        {
            Fixture::useTablePrefix($previous);
        }
    }

    /** @return array[] 해당 회원이 받은 쪽지의 [보낸 회원, 제목] */
    private static function _messages(int $memberSrl, string $title): array
    {
        return array_map(fn($row) => [(int)$row->sender_srl, $row->title], Fixture::query("SELECT sender_srl, title FROM `member_message` WHERE receiver_srl = ? AND message_type = 'R' AND title = ?", [$memberSrl, $title]));
    }

    public function testManualReviewRecipient(): void
    {
        $title = '[HotoPay] 확인이 필요한 결제가 있습니다.';
        $purchase = Fixture::purchase(Fixture::member());
        (new NotificationService())->alertManualReview((int)$purchase->purchase_srl, '테스트 사유');
        $alerts = Fixture::adminAlerts((int)$purchase->purchase_srl);
        self::assertSame(1, count($alerts), '최고관리자에게 보낸다');
        self::assertContains('테스트 사유', $alerts[0] ?? '');

        $receiver = Fixture::member();
        Fixture::setConfig(['admin_member_srl' => $receiver]);
        (new NotificationService())->alertManualReview((int)$purchase->purchase_srl, '다른 사유');
        self::assertSame([[$receiver, $title]], self::_messages($receiver, $title), '설정한 회원에게 보낸다');
        self::assertSame(1, count(Fixture::adminAlerts((int)$purchase->purchase_srl)));
    }

    public function testAdminMailAndSms(): void
    {
        $purchase = Fixture::purchase(Fixture::member(), ['pay_status' => 'DONE']);
        $sent = (object)['mail' => [], 'sms' => []];
        // 핸들러가 값을 반환하면 전송이 중단될 수 있으므로 아무것도 반환하지 않는다.
        Fixture::onTrigger('mail.send', 'before', function ($mail) use ($sent) { $sent->mail = [...$sent->mail, ...$mail->getRecipients()]; });
        Fixture::onTrigger('sms.send', 'before', function ($sms) use ($sent) { $sent->sms = [...$sent->sms, ...$sms->getRecipients()]; });

        (new NotificationService())->adminMailer('DONE', $purchase);
        self::assertSame(1, count($sent->mail));
        self::assertContains(\MemberModel::getMemberInfoByMemberSrl(Fixture::adminSrl())->email_address, $sent->mail[0] ?? '', '최고관리자의 메일 주소');

        $sent->mail = $sent->sms = [];
        $receiver = Fixture::member(0, ['phone_number' => '01023456789', 'phone_country' => 'KOR']);
        Fixture::setConfig(['admin_member_srl' => $receiver]);
        (new NotificationService())->adminMailer('DONE', $purchase);
        self::assertSame([1, ['01023456789']], [count($sent->mail), $sent->sms]);
        self::assertContains(Fixture::PREFIX . '_' . $receiver . '@test.invalid', $sent->mail[0] ?? '', '설정한 회원의 메일 주소');
    }

    public function testBuyerMessageSender(): void
    {
        $member = Fixture::member();
        $purchase = Fixture::purchase($member, ['pay_status' => 'REFUNDED']);
        $title = Fixture::config()->purchase_refund_notification_message_note_title;
        (new NotificationService())->messageMailer('REFUNDED', $purchase);
        self::assertSame([[Fixture::adminSrl(), $title]], self::_messages($member, $title), '최고관리자가 보낸 쪽지');
    }
}
