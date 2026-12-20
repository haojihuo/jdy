<?php

namespace App\Modules\Coop\Services;

use App\Modules\Coop\Ports\BillingPort;
use App\Modules\Coop\Ports\NotifyPort;
use App\Modules\Coop\Ports\PartnerPort;
use App\Modules\Coop\Ports\ScorePort;
use App\Modules\Coop\Support\Bus;
use App\Modules\Coop\Support\Cfg;
use App\Modules\Coop\Support\Clock;
use App\Modules\Coop\Support\CoopException;
use App\Modules\Coop\Support\Ctx;
use App\Modules\Coop\Support\Rate;
use App\Modules\Coop\Support\Sensitive;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * 伙伴发起：意向邀约 → 企业点「有意向」→ 伙伴才能提交合作申请 → 企业确认（P3 §3.3，Q2 只认按钮）。
 *
 * 发邀约前的闸门（任一不过就拒绝）：
 *  - 来源能力：search 需 CAP_OUTREACH_SEARCH 且评分 ≥ 70（保护期按 70），pool 需本伙伴有效领取，lead 需分给本伙伴的新客线索；
 *  - 企业：允许服务商主动联系（search）、没拉黑、90 天冷却（暂不需要 / 过期未回应）、同一对只能有 1 条未决邀约、没有进行中的合作；
 *  - 企业每周收邀约上限 = 企业套餐 partner_outreach_weekly（Z7；0 = 不接受，-1 不限）；
 *  - 伙伴每日发邀约 ≤ p_outreach_daily；平台限制主动联系（pd_holds NO_OUTREACH）。
 */
final class OutreachService
{
    public function __construct(private PartnerPort $partners, private ScorePort $scores, private BillingPort $billing)
    {
    }

    public static function companyRef(int $companyId): string
    {
        return Crypt::encryptString('c:'.$companyId);
    }

    public static function decodeRef(string $ref): int
    {
        try {
            $v = Crypt::decryptString($ref);
        } catch (\Throwable) {
            throw CoopException::invalid(['company_ref' => ['企业标识无效']]);
        }
        if (! str_starts_with($v, 'c:')) {
            throw CoopException::invalid(['company_ref' => ['企业标识无效']]);
        }

        return (int) substr($v, 2);
    }

    /** 主动联系闸门：评分 ≥ 阈值（保护期内按 70 算）且没被平台限制 */
    public function assertOutreachAllowed(int $sid, bool $needSearchScore): void
    {
        $hold = DB::table('pd_holds')->where('subject_id', $sid)->where('kind', 'NO_OUTREACH')->where('until', '>', now())->orderByDesc('until')->first();
        if ($hold) {
            throw CoopException::rule('OUTREACH_HOLD', '平台已限制你的主动联系能力至 '.Clock::fmt(Clock::parse((string) $hold->until)), ['until' => $hold->until]);
        }
        if ($needSearchScore) {
            $s = $this->scores->scoreOf($sid);
            $total = $s['in_protection'] ? max(70.0, $s['total']) : $s['total'];
            if ($total < (float) Cfg::get('search_min_score')) {
                throw CoopException::rule('SCORE_TOO_LOW', '评分达到 '.Cfg::get('search_min_score').' 分才能主动搜索和联系企业', ['score' => $s['total']]);
            }
        }
    }

    /** @param array<string, mixed> $d */
    public function send(Ctx $ctx, array $d): array
    {
        $sid = $ctx->requirePartnerCoop();
        $source = (string) ($d['source'] ?? 'search');
        $msg = trim((string) ($d['message'] ?? ''));
        if ($msg === '' || mb_strlen($msg) > 300) {
            throw CoopException::invalid(['message' => ['邀约内容 1–300 字']]);
        }
        Sensitive::assertClean(['message' => $msg]);
        $claimId = null;
        $ncLeadId = null;
        $leadId = null;
        if ($source === 'search') {
            $mid = $ctx->membershipFor('CAP_OUTREACH_SEARCH');
            $companyId = self::decodeRef((string) ($d['company_ref'] ?? ''));
            $this->assertOutreachAllowed($sid, true);
        } elseif ($source === 'pool') {
            $mid = $ctx->membershipFor('CAP_OUTREACH_POOL');
            $claim = DB::table('pd_lead_claims')->where('id', (int) ($d['claim_id'] ?? 0))->where('subject_id', $sid)->first();
            if (! $claim || $claim->status !== 'claimed') {
                throw CoopException::rule('CLAIM_INVALID', '这条线索不在你的有效领取里，或已发过邀约');
            }
            $claimId = (int) $claim->id;
            $leadId = (int) $claim->lead_id;
            $companyId = (int) DB::table('pd_leads')->where('id', $claim->lead_id)->value('company_id');
            $this->assertOutreachAllowed($sid, false);
        } elseif ($source === 'lead') {
            $mid = $ctx->membershipFor((string) Cfg::get('nc_capability'));
            $as = DB::table('pd_nc_assignments')->where('id', (int) ($d['assignment_id'] ?? 0))->where('subject_id', $sid)->whereIn('status', ['assigned', 'contacted'])->first();
            if (! $as) {
                throw CoopException::rule('LEAD_INVALID', '这条新客线索不在你名下');
            }
            $ncLeadId = (int) $as->lead_id;
            $companyId = (int) DB::table('pd_nc_leads')->where('id', $as->lead_id)->value('company_id');
            $this->assertOutreachAllowed($sid, false);
        } else {
            throw CoopException::invalid(['source' => ['来源不对']]);
        }
        if (! $mid || ! $companyId) {
            throw CoopException::notFound();
        }
        $partnerCompany = $ctx->companyId;
        if ($companyId === $partnerCompany) {
            throw CoopException::rule('SELF', '不能联系自己的企业');
        }
        $daily = $this->partners->entitlement($sid, 'p_outreach_daily');
        $dailyLimit = $daily === null ? Cfg::int('outreach_daily_default') : (int) $daily;

        return DB::transaction(function () use ($ctx, $sid, $mid, $companyId, $source, $msg, $d, $claimId, $leadId, $ncLeadId, $dailyLimit) {
            // 锁企业偏好行：同一企业被多个伙伴并发邀约时，按周上限串行计数
            app(CoopService::class)->lockCompany($companyId);
            $pref = DB::table('pd_prefs')->where('company_id', $companyId)->first();
            if ($source === 'search' && ! $pref->allow_outreach) {
                throw CoopException::rule('COMPANY_CLOSED', '该企业已关闭「允许服务商主动联系」');
            }
            if ($source === 'lead' && ! $pref->allow_new_lead) {
                throw CoopException::rule('COMPANY_CLOSED', '该企业已关闭被联系');
            }
            if (DB::table('pd_blocks')->where('company_id', $companyId)->where('subject_id', $sid)->exists()) {
                throw CoopException::rule('BLOCKED', '该企业不接收你的邀约');
            }
            if (DB::table('pd_cooperations')->where('company_id', $companyId)->where('subject_id', $sid)->whereNotNull('active_key')->exists()) {
                throw CoopException::rule('HAS_COOPERATION', '你与该企业已有进行中的合作或申请');
            }
            if (DB::table('pd_outreaches')->where('company_id', $companyId)->where('subject_id', $sid)->whereIn('status', ['pending', 'intent'])->exists()) {
                throw CoopException::rule('OUTREACH_PENDING', '你对该企业已有一条未结束的邀约');
            }
            $cool = Cfg::int('outreach_decline_cooldown_days');
            $last = DB::table('pd_outreaches')->where('company_id', $companyId)->where('subject_id', $sid)->whereIn('status', ['declined', 'expired'])
                ->where('decided_at', '>=', Clock::now()->subDays($cool))->orderByDesc('decided_at')->first();
            if ($last) {
                $until = Clock::parse((string) $last->decided_at)->addDays($cool);
                throw CoopException::rule('COOLDOWN', '该企业表示暂不需要，'.$until->format('Y-m-d').' 后才能再次邀约', ['until' => $until->format('Y-m-d H:i:s')]);
            }
            $limit = $this->billing->outreachWeeklyLimit($companyId) ?? Cfg::int('outreach_weekly_fallback');
            $got = DB::table('pd_outreaches')->where('company_id', $companyId)->where('created_at', '>=', Clock::weekStart())->count();
            if ($limit === 0 || ($limit > 0 && $got >= $limit)) {
                throw CoopException::rule('COMPANY_WEEKLY_FULL', '该企业本周不再接收新的邀约', ['limit' => $limit]);
            }
            Rate::hit('subject:'.$sid, 'outreach_daily', Rate::day(), $dailyLimit, '每日主动邀约');

            $now = Clock::now();
            $id = DB::table('pd_outreaches')->insertGetId([
                'subject_id' => $sid, 'membership_id' => $mid, 'company_id' => $companyId, 'source' => $source, 'lead_id' => $leadId, 'claim_id' => $claimId, 'nc_lead_id' => $ncLeadId,
                'direction' => isset($d['direction']) ? mb_substr((string) $d['direction'], 0, 64) : null, 'message' => $msg, 'status' => 'pending',
                'expire_at' => $now->addDays(Cfg::int('outreach_expire_days')), 'created_by' => $ctx->userId, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $conv = app(ChatService::class)->openFor('outreach', $id, $companyId, $sid, null, $ctx->userId, 'restricted');
            app(ChatService::class)->systemPost($conv, 'partner', $ctx->userId, $msg);
            DB::table('pd_outreaches')->where('id', $id)->update(['conversation_id' => $conv]);
            if ($claimId) {
                DB::table('pd_lead_claims')->where('id', $claimId)->update(['status' => 'followed', 'outreach_id' => $id, 'updated_at' => now()]);
            }
            if ($ncLeadId) {
                app(NewLeadService::class)->markContacted($ncLeadId, $sid, 'chat', '已发意向邀约', $ctx->userId);
            }
            $role = collect($this->partners->memberships($sid))->firstWhere('id', $mid)['role_type_code'] ?? null;
            Bus::emit('outreach.sent', 'outreach.sent:'.$id, $sid, $role, $companyId, 'outreach', $id, ['company_id' => $companyId, 'source' => strtoupper($source)]);
            $channels = ['inbox', 'email'];
            if ($pref->sms_notify) {
                $channels[] = 'sms';   // 企业开了短信通知才发；伙伴主动发起，计伙伴企业 sms（裁定 3.9）
            }
            $email = $pref->contact_email_verified_at ? $pref->contact_email : null;
            Bus::toCompany($companyId, null, 'coop.outreach_received', ['outreach_id' => $id, 'partner_name' => app(CoopService::class)->partnerName($sid),
                'bill_company_id' => $ctx->companyId], $channels, $email);

            return $this->outForPartner(DB::table('pd_outreaches')->find($id));
        });
    }

    /** 企业表态：intent（有意向）/ decline（暂不需要）/ block（拉黑） */
    public function companyDecide(Ctx $ctx, int $id, string $action): array
    {
        $ctx->requireCompanyManage();
        if (! in_array($action, ['intent', 'decline', 'block'], true)) {
            throw CoopException::invalid(['action' => ['不支持的操作']]);
        }

        return DB::transaction(function () use ($ctx, $id, $action) {
            $o = DB::table('pd_outreaches')->where('id', $id)->lockForUpdate()->first();
            if (! $o || (int) $o->company_id !== $ctx->companyId) {
                throw CoopException::notFound();
            }
            $allowed = $action === 'block' ? ['pending', 'intent'] : ['pending'];
            if (! in_array($o->status, $allowed, true)) {
                throw CoopException::state($o->status, $allowed);
            }
            $now = Clock::now();
            $chat = app(ChatService::class);
            if ($action === 'intent') {
                $protect = $now->addDays(Cfg::int('outreach_protect_days'));
                DB::table('pd_outreaches')->where('id', $id)->update(['status' => 'intent', 'intent_at' => $now, 'protect_until' => $protect, 'decided_at' => $now, 'updated_at' => now()]);
                if ($o->claim_id) {
                    DB::table('pd_lead_claims')->where('id', $o->claim_id)->update(['status' => 'intent', 'protect_until' => $protect, 'updated_at' => now()]);
                }
                $chat->setStatus((int) $o->conversation_id, 'open');
                Bus::emit('outreach.intent', 'outreach.intent:'.$id, (int) $o->subject_id, null, (int) $o->company_id, 'outreach', $id, ['company_id' => (int) $o->company_id]);
                Bus::toPartner((int) $o->subject_id, null, 'coop.outreach_intent', ['outreach_id' => $id, 'company_name' => app(CoopService::class)->companyName((int) $o->company_id),
                    'protect_until' => Clock::fmt($protect)], ['inbox', 'email'], config('coop.links.partner_customers').'?tab=outreach');
            } else {
                DB::table('pd_outreaches')->where('id', $id)->update(['status' => $action === 'block' ? 'blocked' : 'declined', 'decided_at' => $now, 'updated_at' => now()]);
                $chat->setStatus((int) $o->conversation_id, 'readonly');
                app(PoolService::class)->releaseClaimOf($o, $action === 'block' ? 'blocked' : 'declined');
                if ($action === 'block') {
                    app(ReportService::class)->block($ctx, 'company', (int) $o->company_id, (int) $o->subject_id);
                }
                Bus::emit($action === 'block' ? 'outreach.blocked' : 'outreach.declined', 'outreach.'.$action.':'.$id, (int) $o->subject_id, null, (int) $o->company_id, 'outreach', $id,
                    ['company_id' => (int) $o->company_id]);
                Bus::toPartner((int) $o->subject_id, null, 'coop.outreach_declined', ['outreach_id' => $id], ['inbox'], config('coop.links.partner_customers').'?tab=outreach');
            }

            return $this->outForCompany(DB::table('pd_outreaches')->find($id));
        });
    }

    /** 企业点了「有意向」后，伙伴在保护期内提交正式合作申请（意向前不可申请） */
    public function apply(Ctx $ctx, int $id, array $d): array
    {
        $sid = $ctx->requirePartnerCoop();
        $summary = trim((string) ($d['summary'] ?? ''));
        if ($summary === '' || mb_strlen($summary) > 2000) {
            throw CoopException::invalid(['summary' => ['方案摘要 1–2000 字']]);
        }
        Sensitive::assertClean(['summary' => $summary]);

        return DB::transaction(function () use ($ctx, $sid, $id, $d, $summary) {
            $o = DB::table('pd_outreaches')->where('id', $id)->lockForUpdate()->first();
            if (! $o || (int) $o->subject_id !== $sid) {
                throw CoopException::notFound();
            }
            if ($o->status !== 'intent') {
                throw CoopException::state($o->status, ['intent'], '企业点了「有意向」之后才能提交合作申请');
            }
            if ($o->protect_until && Clock::parse((string) $o->protect_until) < Clock::now()) {
                throw CoopException::state('expired', ['intent'], '意向保护期已过，请重新邀约');
            }
            $mid = $this->partners->pickMembership($sid, 'CAP_RECEIVE_COLLAB') ?? (int) $o->membership_id;
            if (! $this->partners->can($mid, 'CAP_RECEIVE_COLLAB') && ! $this->partners->can((int) $o->membership_id, 'CAP_OUTREACH_SEARCH') && ! $this->partners->can((int) $o->membership_id, 'CAP_OUTREACH_POOL')) {
                throw CoopException::capability('CAP_RECEIVE_COLLAB', $mid);
            }
            if (DB::table('pd_blocks')->where('company_id', $o->company_id)->where('subject_id', $sid)->exists()) {
                throw CoopException::rule('BLOCKED', '该企业不接收你的申请');
            }
            $role = collect($this->partners->memberships($sid))->firstWhere('id', $mid)['role_type_code'] ?? null;
            $origin = ['pool' => 'pool', 'lead' => 'lead'][$o->source] ?? 'outreach';
            try {
                $coopId = DB::table('pd_cooperations')->insertGetId([
                    'company_id' => $o->company_id, 'subject_id' => $sid, 'membership_id' => $mid, 'role_code' => $role, 'origin' => $origin, 'initiator_side' => 'partner',
                    'outreach_id' => $id, 'status' => 'pending', 'active_key' => $o->company_id.':'.$sid,
                    'proposal_json' => Bus::json(['direction' => $d['direction'] ?? $o->direction, 'summary' => $summary, 'price_band' => $d['price_band'] ?? null,
                        'file_ids' => array_slice(array_values(array_map('strval', (array) ($d['file_ids'] ?? []))), 0, 5)]),
                    'expire_at' => Clock::now()->addDays(Cfg::int('confirm_days')), 'created_by' => $ctx->userId, 'created_at' => now(), 'updated_at' => now(),
                ]);
            } catch (\Illuminate\Database\UniqueConstraintViolationException) {
                throw CoopException::rule('HAS_COOPERATION', '你与该企业已有进行中的合作或申请');
            }
            $coop = app(CoopService::class);
            $coop->log($coopId, 'submitted', 'draft', 'pending', 'partner', $ctx->userId, ['outreach_id' => $id]);
            \App\Modules\Coop\Support\CoopFiles::share(array_slice((array) ($d['file_ids'] ?? []), 0, 5), $ctx->companyId, (int) $o->company_id, 'cooperation', $coopId, $sid, $ctx->userId);
            DB::table('pd_outreaches')->where('id', $id)->update(['status' => 'applied', 'cooperation_id' => $coopId, 'updated_at' => now()]);
            app(ChatService::class)->relinkToCooperation((int) $o->conversation_id, $coopId);
            Bus::emit('coop.requested', 'coop.requested:'.$coopId, $sid, $role, (int) $o->company_id, 'cooperation', $coopId,
                ['request_id' => $coopId, 'initiator' => 'PARTNER', 'source' => strtoupper($o->source === 'search' ? 'SEARCH' : ($o->source === 'pool' ? 'POOL' : 'LEAD')), 'sla_due_at' => null]);
            $pref = DB::table('pd_prefs')->where('company_id', $o->company_id)->first();
            Bus::toCompany((int) $o->company_id, null, 'coop.partner_applied', ['cooperation_id' => $coopId, 'partner_name' => $coop->partnerName($sid), 'bill_company_id' => $ctx->companyId],
                ['inbox', 'email', 'sms'], $pref && $pref->contact_email_verified_at ? $pref->contact_email : null);
            app(NotifyPort::class)->todo('coop.confirm', (int) $o->company_id, null, '服务商提交了合作申请，请确认', config('coop.links.company_coop').'?id='.$coopId,
                Clock::now()->addDays(Cfg::int('confirm_days'))->format('Y-m-d H:i:s'), 'coop:confirm:'.$coopId);

            return ['cooperation_id' => $coopId];
        });
    }

    public function listForCompany(Ctx $ctx, array $q): array
    {
        $qb = DB::table('pd_outreaches')->where('company_id', $ctx->companyId);
        if (! empty($q['status'])) {
            $qb->whereIn('status', explode(',', (string) $q['status']));
        }

        return ['items' => $qb->orderByDesc('id')->limit(200)->get()->map(fn ($o) => $this->outForCompany($o))->all()];
    }

    public function listForPartner(Ctx $ctx, array $q): array
    {
        $sid = $ctx->requirePartnerCoop();
        $qb = DB::table('pd_outreaches')->where('subject_id', $sid);
        if (! empty($q['status'])) {
            $qb->whereIn('status', explode(',', (string) $q['status']));
        }

        return ['items' => $qb->orderByDesc('id')->limit(200)->get()->map(fn ($o) => $this->outForPartner($o))->all()];
    }

    public function outForCompany(object $o): array
    {
        $l = DB::table('pd_listings')->where('subject_id', $o->subject_id)->first();

        return [
            'id' => (int) $o->id, 'status' => $o->status, 'message' => $o->message, 'direction' => $o->direction, 'source' => $o->source,
            'partner' => $l ? app(DirectoryService::class)->card($l) : ['subject_id' => (int) $o->subject_id, 'name' => app(CoopService::class)->partnerName((int) $o->subject_id)],
            'expire_at' => $o->expire_at, 'intent_at' => $o->intent_at, 'protect_until' => $o->protect_until, 'created_at' => $o->created_at,
            'conversation_id' => $o->conversation_id ? (int) $o->conversation_id : null, 'cooperation_id' => $o->cooperation_id ? (int) $o->cooperation_id : null,
        ];
    }

    /** 伙伴看邀约：企业名在有意向之前脱敏 */
    public function outForPartner(object $o): array
    {
        $name = app(CoopService::class)->companyName((int) $o->company_id);

        return [
            'id' => (int) $o->id, 'status' => $o->status, 'message' => $o->message, 'direction' => $o->direction, 'source' => $o->source,
            'company_name' => in_array($o->status, ['intent', 'applied'], true) || $o->source === 'lead' ? $name : \App\Modules\Coop\Support\Mask::companyName($name),
            'expire_at' => $o->expire_at, 'intent_at' => $o->intent_at, 'protect_until' => $o->protect_until, 'created_at' => $o->created_at,
            'conversation_id' => $o->conversation_id ? (int) $o->conversation_id : null, 'cooperation_id' => $o->cooperation_id ? (int) $o->cooperation_id : null,
            'can_apply' => $o->status === 'intent' && (! $o->protect_until || Clock::parse((string) $o->protect_until) > Clock::now()),
        ];
    }

    /** 每分钟：邀约 7 天未回应 = 自动「暂不需要」（不扣分）；有意向后 14 天未提交申请 → 关闭并释放名额 */
    public function tick(): array
    {
        $n = ['expired' => 0, 'protect_closed' => 0];
        $now = Clock::now();
        foreach (DB::table('pd_outreaches')->where('status', 'pending')->where('expire_at', '<=', $now)->limit(500)->get() as $o) {
            $ok = DB::table('pd_outreaches')->where('id', $o->id)->where('status', 'pending')->update(['status' => 'expired', 'decided_at' => $now, 'updated_at' => now()]);
            if ($ok) {
                app(ChatService::class)->setStatus((int) $o->conversation_id, 'readonly');
                app(PoolService::class)->releaseClaimOf($o, 'outreach_expired');
                $n['expired']++;
            }
        }
        foreach (DB::table('pd_outreaches')->where('status', 'intent')->where('protect_until', '<=', $now)->limit(500)->get() as $o) {
            $ok = DB::table('pd_outreaches')->where('id', $o->id)->where('status', 'intent')->update(['status' => 'closed', 'updated_at' => now()]);
            if ($ok) {
                app(ChatService::class)->setStatus((int) $o->conversation_id, 'readonly');
                app(PoolService::class)->releaseClaimOf($o, 'protect_expired');
                $n['protect_closed']++;
            }
        }

        return $n;
    }
}
