<?php

namespace App\Billing\Invoice;

use App\Billing\Jdy2Notify;

/**
 * 开票通知（站内信，走 G7 的统一通知接口 crontab jdy2_notify）。平台还没有邮件通道：电子发票只发站内信，
 * 企业在「费用中心 → 发票」下载；收票邮箱先记在申请上，接上邮件通道后补发（交接单「需要用户提供」）。
 * 永不抛错，发不出去只记日志（Jdy2Notify 的规矩）。
 */
final class InvoiceNotifier
{
    public const LINK = '/plan-center?tab=invoice';

    public const EMAIL_NOTE = '平台还没有邮件通道，未发邮件，请在费用中心下载';

    public static function toApplicant(object $app, string $event, string $title, string $content): bool
    {
        $users = (int) $app->applicant_user_id > 0 ? [(int) $app->applicant_user_id] : [];

        return Jdy2Notify::send((int) $app->company_id, $users, $users === [], $title, $content, self::LINK, 'invoice:'.$app->application_no.':'.$event, '发票');
    }

    /** 新申请提醒平台开票审核人（配置里的 reviewer_user_ids，平台企业的账号）；没配人就不发 */
    public static function toReviewers(object $app, array $settings, int $platformCompanyId): void
    {
        $ids = array_values(array_filter(array_map('intval', (array) ($settings['reviewer_user_ids'] ?? []))));
        if ($ids === [] || $platformCompanyId <= 0) {
            return;
        }
        Jdy2Notify::send($platformCompanyId, $ids, false, '有新的开票申请待处理', '企业 '.$app->company_id.' 申请开票 '.number_format($app->amount_cents / 100, 2).' 元（'.$app->application_no.'）。',
            '/platform-manage/billing-finance?tab=invoices', 'invoice:'.$app->application_no.':new', '发票');
    }
}
