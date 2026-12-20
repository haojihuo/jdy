<?php

namespace App\Modules\Coop\Services;

use App\Modules\Coop\Ports\CompanyPort;
use App\Modules\Coop\Ports\PartnerPort;
use App\Modules\Coop\Ports\ScorePort;
use App\Modules\Coop\Support\Bus;
use App\Modules\Coop\Support\Cfg;
use App\Modules\Coop\Support\Clock;
use App\Modules\Coop\Support\CoopException;
use App\Modules\Coop\Support\Ctx;
use App\Modules\Coop\Support\Mask;
use App\Modules\Coop\Support\Rate;
use Illuminate\Support\Facades\DB;

/**
 * 公海池（P3 §3.3，Z12）。只收自愿进来的企业：公开发布的需求单、打开「接受服务商推荐」的企业。
 *  - 单条线索最多 3 家领取（领满隐藏）；
 *  - 每月领取上限 = min(p_pool_monthly_claims, 评分档上限)，与新客线索共用（计数器 pool_claim）；
 *  - 领取后 72 小时内必须发意向邀约，否则释放并发 lead.claim_unfollowed；
 *  - 企业点「有意向」后 14 天保护期，期满未提交合作申请释放。
 * 搜索企业（P3 来源②）也在这里：权益 + 分数 ≥ 70，只给脱敏信息。
 */
final class PoolService
{
    public const ACTIVE_CLAIM = ['claimed', 'followed', 'intent', 'converted'];

    public function __construct(private PartnerPort $partners, private ScorePort $scores, private CompanyPort $companies)
    {
    }

    public function publishDemand(int $demandId): void
    {
        $d = DB::table('pd_demands')->find($demandId);
        if (! $d || $d->visibility !== 'public' || $d->status !== 'open') {
            return;
        }
        $pref = DB::table('pd_prefs')->where('company_id', $d->company_id)->first();
        DB::table('pd_leads')->updateOrInsert(['demand_id' => $demandId], [
            'type' => 'public_demand', 'company_id' => $d->company_id, 'industry_code' => $pref->industry_code ?? null, 'region_code' => $pref->region_code ?? null,
            'size_band' => $pref->size_band ?? null, 'status' => 'open', 'expire_at' => $d->pool_expire_at, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** 企业偏好变化：打开「接受推荐」→ 画像线索（90 天）；关闭 → 线索关闭、已领取的作废（R8） */
    public function syncProfileLead(int $companyId): void
    {
        $pref = DB::table('pd_prefs')->where('company_id', $companyId)->first();
        $lead = DB::table('pd_leads')->where('company_id', $companyId)->where('type', 'profile')->whereIn('status', ['open', 'full'])->first();
        if ($pref && $pref->in_pool) {
            if (! $lead) {
                DB::table('pd_leads')->insert(['type' => 'profile', 'company_id' => $companyId, 'industry_code' => $pref->industry_code, 'region_code' => $pref->region_code,
                    'size_band' => $pref->size_band, 'status' => 'open', 'expire_at' => Clock::now()->addDays(Cfg::int('profile_lead_days')), 'created_at' => now(), 'updated_at' => now()]);
            } else {
                DB::table('pd_leads')->where('id', $lead->id)->update(['industry_code' => $pref->industry_code, 'region_code' => $pref->region_code, 'size_band' => $pref->size_band, 'updated_at' => now()]);
            }
        } elseif ($lead) {
            $this->closeLead((int) $lead->id, 'company_opt_out');
        }
    }

    public function closeLead(int $leadId, string $reason): void
    {
        DB::table('pd_leads')->where('id', $leadId)->update(['status' => 'closed', 'updated_at' => now()]);
        DB::table('pd_lead_claims')->where('lead_id', $leadId)->whereIn('status', ['claimed', 'followed', 'intent'])
            ->update(['status' => 'released', 'release_reason' => $reason, 'released_at' => now(), 'updated_at' => now()]);
    }

    /** 本月领取额度：min(套餐权益, 评分档上限)；评分 D 档为 0；保护期内只看套餐 */
    public function quota(int $sid): array
    {
        $ent = $this->partners->entitlement($sid, 'p_pool_monthly_claims');
        $limit = $ent === null ? 0 : (int) $ent;
        $score = $this->scores->scoreOf($sid);
        $tierCaps = (array) Cfg::get('tier_monthly_claim_caps');
        $tierCap = null;
        if (! $score['in_protection'] && $score['tier'] !== null && array_key_exists($score['tier'], $tierCaps)) {
            $tierCap = (int) $tierCaps[$score['tier']];
        }
        if ($tierCap !== null) {
            $limit = $limit < 0 ? $tierCap : min($limit, $tierCap);
        }
        $used = Rate::count('subject:'.$sid, 'pool_claim', Clock::monthStart()->format('Ym'));

        return ['limit' => $limit, 'used' => $used, 'plan_limit' => $ent === null ? 0 : (int) $ent, 'tier' => $score['tier'], 'tier_cap' => $tierCap];
    }

    /** 公海列表（伙伴看到的都是脱敏信息；企业拉黑了我 / 我拉黑了企业的不出现） */
    public function listFor(Ctx $ctx, array $q): array
    {
        $sid = $ctx->requirePartnerCoop();
        $ctx->membershipFor('CAP_OUTREACH_POOL');
        $blocked = DB::table('pd_blocks')->where('subject_id', $sid)->pluck('company_id')->all();
        $mine = DB::table('pd_lead_claims')->where('subject_id', $sid)->whereIn('status', self::ACTIVE_CLAIM)->pluck('lead_id')->all();
        $qb = DB::table('pd_leads')->where('status', 'open')->where(fn ($w) => $w->whereNull('expire_at')->orWhere('expire_at', '>', now()))
            ->whereNotIn('company_id', array_merge($blocked, [$ctx->companyId]))->whereNotIn('id', $mine ?: [0]);
        foreach (['industry' => 'industry_code', 'region' => 'region_code', 'size' => 'size_band'] as $k => $col) {
            if (! empty($q[$k])) {
                $qb->where($col, (string) $q[$k]);
            }
        }
        if (! empty($q['type'])) {
            $qb->where('type', (string) $q['type']);
        }
        $rows = $qb->orderByDesc('id')->limit(200)->get();

        return ['items' => $rows->map(fn ($l) => $this->leadOut($l, false))->all(), 'quota' => $this->quota($sid)];
    }

    public function myClaims(Ctx $ctx): array
    {
        $sid = $ctx->requirePartnerCoop();
        $rows = DB::table('pd_lead_claims')->where('subject_id', $sid)->orderByDesc('id')->limit(200)->get();

        return ['items' => $rows->map(function ($c) {
            $l = DB::table('pd_leads')->find($c->lead_id);

            return ['claim_id' => (int) $c->id, 'status' => $c->status, 'claimed_at' => $c->claimed_at, 'followup_due_at' => $c->followup_due_at,
                'protect_until' => $c->protect_until, 'release_reason' => $c->release_reason, 'outreach_id' => $c->outreach_id ? (int) $c->outreach_id : null,
                'lead' => $l ? $this->leadOut($l, false) : null];
        })->all(), 'quota' => $this->quota($sid)];
    }

    private function leadOut(object $l, bool $admin): array
    {
        $name = app(CoopService::class)->companyName((int) $l->company_id);
        $demand = $l->demand_id ? DB::table('pd_demands')->find($l->demand_id) : null;
        $reg = null;
        try {
            $reg = $this->companies->companies([(int) $l->company_id])[(int) $l->company_id]['registered_at'] ?? null;
        } catch (\Throwable) {
        }

        return [
            'id' => (int) $l->id, 'type' => $l->type, 'status' => $l->status,
            'company_name' => $admin ? $name : Mask::companyName($name),
            'company_id' => $admin ? (int) $l->company_id : null,
            'industry_code' => $l->industry_code, 'region_code' => $l->region_code, 'size_band' => $l->size_band,
            'age_band' => Mask::ageBand($reg),
            // 公开需求单只给内容，附件不公开
            'demand' => $demand ? ['type_code' => $demand->type_code, 'title' => $demand->title, 'budget_band' => $demand->budget_band,
                // 领取方在建立合作前不应拿到联系方式：描述里的电话 / 微信打码（平台看原文）
                'description' => $admin ? $demand->description : \App\Modules\Coop\Support\Sensitive::mask((string) $demand->description)[0],
                'expect_start' => $demand->expect_start, 'expect_end' => $demand->expect_end] : null,
            'claim_count' => (int) $l->claim_count, 'max_claims' => Cfg::int('pool_claim_max_per_lead'),
            'expire_at' => $l->expire_at, 'created_at' => $l->created_at,
        ];
    }

    /**
     * 领取。锁线索行 → 判 ≤3 家 → 锁本伙伴月计数行判额度 → 写领取。两把锁顺序固定（线索 → 计数），不会死锁。
     */
    public function claim(Ctx $ctx, int $leadId): array
    {
        $sid = $ctx->requirePartnerCoop();
        $mid = $ctx->membershipFor('CAP_OUTREACH_POOL');
        app(OutreachService::class)->assertOutreachAllowed($sid, false);
        $listing = DB::table('pd_listings')->where('subject_id', $sid)->first();
        if (! $listing || ! $listing->listed) {
            throw CoopException::rule('NOT_LISTED', '在名录中的伙伴才能领取公海线索');
        }
        $q = $this->quota($sid);

        return DB::transaction(function () use ($ctx, $sid, $mid, $leadId, $q) {
            $l = DB::table('pd_leads')->where('id', $leadId)->lockForUpdate()->first();
            if (! $l || $l->status === 'closed' || ($l->expire_at && Clock::parse((string) $l->expire_at) <= Clock::now())) {
                throw CoopException::notFound('线索不存在或已失效');
            }
            if ((int) $l->company_id === $ctx->companyId || DB::table('pd_blocks')->where('company_id', $l->company_id)->where('subject_id', $sid)->exists()) {
                throw CoopException::notFound('线索不存在或已失效');
            }
            if (DB::table('pd_lead_claims')->where('lead_id', $leadId)->where('subject_id', $sid)->whereIn('status', self::ACTIVE_CLAIM)->exists()) {
                throw CoopException::duplicate('你已领取过这条线索');
            }
            $max = Cfg::int('pool_claim_max_per_lead');
            $active = DB::table('pd_lead_claims')->where('lead_id', $leadId)->whereIn('status', self::ACTIVE_CLAIM)->count();
            if ($active >= $max) {
                throw CoopException::rule('LEAD_FULL', '这条线索已被领满');
            }
            Rate::hit('subject:'.$sid, 'pool_claim', Clock::monthStart()->format('Ym'), $q['limit'], '每月公海 / 新客线索领取');
            $now = Clock::now();
            $id = DB::table('pd_lead_claims')->insertGetId([
                'lead_id' => $leadId, 'subject_id' => $sid, 'membership_id' => $mid, 'status' => 'claimed', 'claimed_at' => $now,
                'followup_due_at' => $now->addHours(Cfg::int('pool_followup_hours')), 'claimed_by' => $ctx->userId, 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('pd_leads')->where('id', $leadId)->update(['claim_count' => $active + 1, 'status' => $active + 1 >= $max ? 'full' : 'open', 'updated_at' => now()]);

            return ['claim_id' => $id, 'followup_due_at' => Clock::fmt($now->addHours(Cfg::int('pool_followup_hours')))];
        });
    }

    public function release(Ctx $ctx, int $claimId): array
    {
        $sid = $ctx->requirePartnerCoop();
        $c = DB::table('pd_lead_claims')->where('id', $claimId)->where('subject_id', $sid)->first();
        if (! $c) {
            throw CoopException::notFound();
        }
        if (! in_array($c->status, ['claimed', 'followed', 'intent'], true)) {
            throw CoopException::state($c->status, ['claimed', 'followed', 'intent']);
        }
        $this->releaseClaim((int) $c->id, 'manual');

        return ['claim_id' => $claimId, 'status' => 'released'];
    }

    public function releaseClaim(int $claimId, string $reason): bool
    {
        return DB::transaction(function () use ($claimId, $reason) {
            $c = DB::table('pd_lead_claims')->where('id', $claimId)->lockForUpdate()->first();
            if (! $c || ! in_array($c->status, ['claimed', 'followed', 'intent'], true)) {
                return false;
            }
            $l = DB::table('pd_leads')->where('id', $c->lead_id)->lockForUpdate()->first();
            DB::table('pd_lead_claims')->where('id', $claimId)->update(['status' => 'released', 'release_reason' => $reason, 'released_at' => now(), 'updated_at' => now()]);
            if ($l) {
                $active = DB::table('pd_lead_claims')->where('lead_id', $l->id)->whereIn('status', self::ACTIVE_CLAIM)->count();
                $open = $l->status !== 'closed' && (! $l->expire_at || Clock::parse((string) $l->expire_at) > Clock::now());
                DB::table('pd_leads')->where('id', $l->id)->update(['claim_count' => $active,
                    'status' => $open ? ($active >= Cfg::int('pool_claim_max_per_lead') ? 'full' : 'open') : 'closed', 'updated_at' => now()]);
            }

            return true;
        });
    }

    public function releaseClaimOf(object $outreach, string $reason): void
    {
        if ($outreach->claim_id) {
            $this->releaseClaim((int) $outreach->claim_id, $reason);
        }
    }

    public function onCooperationAccepted(object $coop): void
    {
        if ($coop->outreach_id) {
            $o = DB::table('pd_outreaches')->find($coop->outreach_id);
            if ($o && $o->claim_id) {
                DB::table('pd_lead_claims')->where('id', $o->claim_id)->update(['status' => 'converted', 'updated_at' => now()]);
            }
        }
    }

    /** 伙伴发起的申请被拒 / 撤回 / 过期：保护期内的名额释放 */
    public function onCooperationClosed(object $coop): void
    {
        if ($coop->outreach_id && $coop->initiator_side === 'partner') {
            $o = DB::table('pd_outreaches')->find($coop->outreach_id);
            if ($o) {
                $this->releaseClaimOf($o, 'application_closed');
            }
        }
    }

    /** 每分钟：72 小时未跟进释放（发 lead.claim_unfollowed）、线索到期关闭 */
    public function tick(): array
    {
        $n = ['unfollowed' => 0, 'lead_expired' => 0];
        $now = Clock::now();
        foreach (DB::table('pd_lead_claims')->where('status', 'claimed')->where('followup_due_at', '<=', $now)->limit(500)->get() as $c) {
            if ($this->releaseClaim((int) $c->id, 'unfollowed')) {
                Bus::emit('lead.claim_unfollowed', 'lead.claim_unfollowed:'.$c->id, (int) $c->subject_id, null, null, 'lead_claim', (int) $c->id, ['lead_id' => (int) $c->lead_id]);
                Bus::toPartner((int) $c->subject_id, null, 'coop.claim_released', ['lead_id' => (int) $c->lead_id, 'reason' => 'unfollowed'], ['inbox'], config('coop.links.partner_pool'));
                $n['unfollowed']++;
            }
        }
        foreach (DB::table('pd_leads')->whereIn('status', ['open', 'full'])->whereNotNull('expire_at')->where('expire_at', '<=', $now)->limit(500)->pluck('id') as $id) {
            DB::table('pd_leads')->where('id', $id)->update(['status' => 'closed', 'updated_at' => now()]);
            DB::table('pd_lead_claims')->where('lead_id', $id)->where('status', 'claimed')->update(['status' => 'released', 'release_reason' => 'lead_expired', 'released_at' => now(), 'updated_at' => now()]);
            $n['lead_expired']++;
        }

        return $n;
    }

    /**
     * 伙伴搜索企业：CAP_OUTREACH_SEARCH + 评分 ≥ 70；每天次数 ≤ p_search_daily（默认 50）。
     * 只搜「允许服务商主动联系」开着的企业（没设置过偏好的按默认开）；结果只有脱敏名、行业、地区、规模、注册时长区间，
     * 企业 id 换成加密引用 company_ref（发邀约时回传）。
     */
    public function searchCompanies(Ctx $ctx, array $q): array
    {
        $sid = $ctx->requirePartnerCoop();
        $ctx->membershipFor('CAP_OUTREACH_SEARCH');
        app(OutreachService::class)->assertOutreachAllowed($sid, true);
        $daily = $this->partners->entitlement($sid, 'p_search_daily');
        Rate::hit('subject:'.$sid, 'company_search', Rate::day(), $daily === null ? Cfg::int('search_daily_default') : (int) $daily, '每日搜索企业');

        $kw = trim((string) ($q['keyword'] ?? ''));
        try {
            $ids = $kw !== '' ? $this->companies->searchIds($kw) : $this->companies->recentActiveIds();
        } catch (\Throwable $e) {
            report($e);
            throw CoopException::upstream('central-db');
        }
        $exclude = array_merge(config('coop.platform_company_ids'), [$ctx->companyId],
            DB::table('pd_blocks')->where('subject_id', $sid)->pluck('company_id')->all(),
            DB::table('pd_cooperations')->where('subject_id', $sid)->whereNotNull('active_key')->pluck('company_id')->all());
        $ids = array_values(array_diff($ids, array_map('intval', $exclude)));
        $prefs = DB::table('pd_prefs')->whereIn('company_id', $ids ?: [0])->get()->keyBy('company_id');
        $ids = array_values(array_filter($ids, function ($id) use ($prefs, $q) {
            $p = $prefs[$id] ?? null;
            if ($p && ! $p->allow_outreach) {
                return false;
            }
            foreach (['industry' => 'industry_code', 'region' => 'region_code', 'size' => 'size_band'] as $k => $col) {
                if (! empty($q[$k]) && (! $p || (string) $p->{$col} !== (string) $q[$k])) {
                    return false;
                }
            }

            return true;
        }));
        $ids = array_slice($ids, 0, 50);
        $info = $ids ? $this->companies->companies($ids) : [];

        return ['items' => array_values(array_map(function ($id) use ($info, $prefs) {
            $c = $info[$id] ?? ['name' => '', 'registered_at' => null, 'address' => null];
            $p = $prefs[$id] ?? null;

            return ['company_ref' => OutreachService::companyRef($id), 'name' => Mask::companyName($c['name']),
                'industry_code' => $p->industry_code ?? null, 'region_code' => $p->region_code ?? null, 'city' => $p && $p->region_code ? null : Mask::city($c['address'] ?? null),
                'size_band' => $p->size_band ?? null, 'age_band' => Mask::ageBand($c['registered_at'] ?? null)];
        }, $ids))];
    }

    /** 平台：公海池总览 */
    public function adminList(array $q): array
    {
        $qb = DB::table('pd_leads');
        if (! empty($q['status'])) {
            $qb->where('status', (string) $q['status']);
        }
        $rows = $qb->orderByDesc('id')->limit(300)->get();

        return ['items' => $rows->map(fn ($l) => $this->leadOut($l, true) + [
            'claims' => DB::table('pd_lead_claims')->where('lead_id', $l->id)->orderBy('id')->get(['id', 'subject_id', 'status', 'claimed_at', 'release_reason'])
                ->map(fn ($c) => (array) $c + ['partner_name' => app(CoopService::class)->partnerName((int) $c->subject_id)])->all(),
        ])->all()];
    }

    /** 平台人工指派：替伙伴领取（不受 3 家以外的规则限制，但仍计伙伴月额度） */
    public function adminAssign(int $leadId, int $sid, int $adminId): array
    {
        return DB::transaction(function () use ($leadId, $sid, $adminId) {
            $l = DB::table('pd_leads')->where('id', $leadId)->lockForUpdate()->first();
            if (! $l || $l->status === 'closed') {
                throw CoopException::notFound();
            }
            if (DB::table('pd_lead_claims')->where('lead_id', $leadId)->where('subject_id', $sid)->whereIn('status', self::ACTIVE_CLAIM)->exists()) {
                throw CoopException::duplicate('该伙伴已领取');
            }
            $active = DB::table('pd_lead_claims')->where('lead_id', $leadId)->whereIn('status', self::ACTIVE_CLAIM)->count();
            if ($active >= Cfg::int('pool_claim_max_per_lead')) {
                throw CoopException::rule('LEAD_FULL', '这条线索已被领满');
            }
            Rate::hit('subject:'.$sid, 'pool_claim', Clock::monthStart()->format('Ym'), $this->quota($sid)['limit'], '每月公海 / 新客线索领取');
            $now = Clock::now();
            $id = DB::table('pd_lead_claims')->insertGetId(['lead_id' => $leadId, 'subject_id' => $sid, 'membership_id' => $this->partners->pickMembership($sid, 'CAP_OUTREACH_POOL'),
                'status' => 'claimed', 'claimed_at' => $now, 'followup_due_at' => $now->addHours(Cfg::int('pool_followup_hours')), 'claimed_by' => $adminId,
                'created_at' => now(), 'updated_at' => now()]);
            DB::table('pd_leads')->where('id', $leadId)->update(['claim_count' => $active + 1, 'status' => $active + 1 >= Cfg::int('pool_claim_max_per_lead') ? 'full' : 'open', 'updated_at' => now()]);
            Bus::toPartner($sid, null, 'coop.lead_assigned', ['lead_id' => $leadId], ['inbox'], config('coop.links.partner_pool'));

            return ['claim_id' => $id];
        });
    }
}
