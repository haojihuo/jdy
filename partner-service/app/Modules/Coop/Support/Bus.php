<?php

namespace App\Modules\Coop\Support;

use App\Modules\Coop\Ports\EventPort;
use App\Modules\Coop\Ports\NotifyPort;

/**
 * 发事件与通知的薄封装。
 * 事件载荷按 P4 §9 的公共字段：event_uid、event_name、occurred_at、partner_id（= 主体 id）、role_code、client_company_id、ref_type、ref_id。
 * event_uid 由业务键拼出（同一业务动作重试不会重复发分）。
 */
final class Bus
{
    public static function emit(string $name, string $uid, int $subjectId, ?string $roleCode, ?int $companyId, string $refType, int|string $refId, array $extra = []): void
    {
        $payload = [
            'event_uid' => $uid,
            'event_name' => $name,
            'occurred_at' => Clock::now()->toIso8601String(),
            'partner_id' => $subjectId,
            'subject_id' => $subjectId,
            'role_code' => $roleCode,
            'client_company_id' => $companyId,
            'ref_type' => $refType,
            'ref_id' => $refId,
        ] + $extra;
        try {
            app(EventPort::class)->emit($name, $payload, $uid);
        } catch (\Throwable $e) {
            // 事件写失败不回滚业务；A 的 pt_events 以 event_uid 去重，补发安全
            report($e);
        }
    }

    /** 通知企业侧：对接人 + 超管 */
    public static function toCompany(int $companyId, ?int $userId, string $event, array $vars, array $channels = ['inbox'], ?string $email = null): void
    {
        $to = [];
        if ($userId) {
            $to[] = ['company_id' => $companyId, 'user_id' => $userId] + ($email ? ['email' => $email] : []);
        }
        $to[] = ['company_id' => $companyId, 'role' => 'super_admin'];
        app(NotifyPort::class)->notify($event, $to, $vars + ['link' => config('coop.links.company_coop')], $channels);
    }

    /** 通知伙伴侧：合作管理角色（A 按团队角色展开）；邮件发到主页「合作联系邮箱」（已验证才给） */
    public static function toPartner(int $subjectId, ?int $partnerCompanyId, string $event, array $vars, array $channels = ['inbox'], ?string $link = null): void
    {
        if (! $partnerCompanyId) {
            $s = app(\App\Modules\Coop\Ports\PartnerPort::class)->subject($subjectId);
            $partnerCompanyId = $s['company_id'] ?? null;
            if (! $partnerCompanyId && ! empty($s['user_id'])) {
                // 自然人主体：直接发给本人
                app(NotifyPort::class)->notify($event, [['company_id' => 0, 'user_id' => (int) $s['user_id']]], $vars + ['link' => $link ?? config('coop.links.partner_customers')], $channels);

                return;
            }
        }
        if (! $partnerCompanyId) {
            return;
        }
        $email = null;
        $p = \Illuminate\Support\Facades\DB::table('pd_profiles')->where('subject_id', $subjectId)->first(['contact_email', 'contact_email_verified_at']);
        if ($p && $p->contact_email && $p->contact_email_verified_at) {
            $email = $p->contact_email;
        }
        $to = [['company_id' => $partnerCompanyId, 'role' => 'COOP_MANAGER'] + ($email ? ['email' => $email] : []), ['company_id' => $partnerCompanyId, 'role' => 'PARTNER_ADMIN']];
        app(NotifyPort::class)->notify($event, $to, $vars + ['link' => $link ?? config('coop.links.partner_customers'), 'subject_id' => $subjectId], $channels);
    }

    public static function json(mixed $v): ?string
    {
        return $v === null ? null : json_encode($v, JSON_UNESCAPED_UNICODE);
    }

    public static function arr(?string $json): array
    {
        if ($json === null || $json === '') {
            return [];
        }
        $v = json_decode($json, true);

        return is_array($v) ? $v : [];
    }
}
