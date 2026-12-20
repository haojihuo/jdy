<?php

namespace App\Modules\Coop\Services;

use App\Modules\Coop\Ports\CompanyPort;
use App\Modules\Coop\Ports\NotifyPort;
use App\Modules\Coop\Ports\PartnerPort;
use App\Modules\Coop\Ports\ScorePort;
use App\Modules\Coop\Support\Bus;
use App\Modules\Coop\Support\Cfg;
use App\Modules\Coop\Support\Clock;
use App\Modules\Coop\Support\CoopException;
use App\Modules\Coop\Support\Ctx;
use App\Modules\Coop\Support\Rate;
use Illuminate\Support\Facades\DB;

/**
 * 新客线索（12 §7.1，Z8）。
 *
 * 不改注册流程：定时扫中心库新企业（只读账号）→ 生成线索 → 按平台规则分配：
 *  - platform：平台客服（平台企业成员，名单在线索页设置）轮询，或按地区；
 *  - partner：有「接新客线索」能力、评分 ≥ 阈值、地区匹配、本月额度未满的伙伴，按评分加权轮询（与公海共用月度领取额度 Z12，只分 1 家）；
 *  - platform_then_partner：平台先跟 N 天，没转化再分伙伴。
 * 领到的一方须在规定时间（默认 24h）内首次联系（记跟进），超时收回重分，伙伴记 lead.first_contact_overdue 扣分事件。
 * 企业在合作偏好里关闭「允许被联系」后线索立即关闭。
 */
final class NewLeadService
{
    public function __construct(private PartnerPort $partners, private ScorePort $scores, private CompanyPort $companies)
    {
    }

    /** 扫描中心库新企业。游标存 pd_config.nc_scan_cursor；首次只回看 nc_backfill_days 天，防止把历史企业全塞进来 */
    public function scan(): int
    {
        if (! Cfg::get('nc_enabled')) {
            return 0;
        }
        $cursor = (int) json_decode((string) (DB::table('pd_config')->where('key', 'nc_scan_cursor')->value('value_json') ?? '0'), true);
        $since = Clock::now()->subDays(max(1, Cfg::int('nc_backfill_days')))->format('Y-m-d H:i:s');
        $rows = $this->companies->newCompaniesAfter($cursor, $since, 200);
        $n = 0;
        $platform = array_map('intval', config('coop.platform_company_ids'));
        foreach ($rows as $r) {
            $cursor = max($cursor, (int) $r['id']);
            if ($r['status'] !== 'active' || in_array((int) $r['id'], $platform, true)) {
                continue;
            }
            if ($this->partners->subjectByCompany((int) $r['id'])) {
                continue; // 伙伴企业自己不当线索
            }
            if (DB::table('pr_bindings')->where('company_id', $r['id'])->where('status', 'ACTIVE')->exists()) {
                continue; // PR：已有推荐归属（扫码注册绑定到服务商），不再派给别的服务商；归属转孤儿时由推广模块放回线索池
            }
            $pref = DB::table('pd_prefs')->where('company_id', $r['id'])->first();
            if ($pref && ! $pref->allow_new_lead) {
                continue;
            }
            $ok = DB::table('pd_nc_leads')->insertOrIgnore([
                'company_id' => $r['id'], 'company_name' => mb_substr((string) $r['name'], 0, 128),
                'contact_name' => $r['contact_name'] ? mb_substr((string) $r['contact_name'], 0, 64) : null,
                'contact_mobile' => $r['contact_mobile'] ? mb_substr((string) $r['contact_mobile'], 0, 32) : null,
                'industry_code' => $pref->industry_code ?? null,
                'region' => $pref->region_code ?? \App\Modules\Coop\Support\Mask::city($r['address'] ?? null),
                'registered_at' => $r['registered_at'], 'stage' => Cfg::get('nc_mode') === 'partner' ? 'partner' : 'platform', 'status' => 'unassigned',
                'stage_started_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
            if ($ok) {
                $n++;
                $this->assign((int) DB::table('pd_nc_leads')->where('company_id', $r['id'])->value('id'));
            }
        }
        DB::table('pd_config')->updateOrInsert(['key' => 'nc_scan_cursor'], ['value_json' => json_encode($cursor), 'updated_at' => now()]);

        return $n;
    }

    /** 按当前阶段分配；返回分配记录 id，没有可分配对象返回 null */
    public function assign(int $leadId, ?int $forceUserId = null, ?int $forceSubjectId = null, ?int $by = null): ?int
    {
        return DB::transaction(function () use ($leadId, $forceUserId, $forceSubjectId, $by) {
            $l = DB::table('pd_nc_leads')->where('id', $leadId)->lockForUpdate()->first();
            if (! $l || in_array($l->status, ['converted', 'closed'], true)) {
                return null;
            }
            if ($l->current_assignment_id) {
                $cur = DB::table('pd_nc_assignments')->find($l->current_assignment_id);
                if ($cur && in_array($cur->status, ['assigned', 'contacted'], true)) {
                    if (! $forceUserId && ! $forceSubjectId) {
                        return (int) $cur->id;
                    }
                    DB::table('pd_nc_assignments')->where('id', $cur->id)->update(['status' => 'recalled', 'ended_at' => now(), 'end_reason' => 'manual_reassign', 'updated_at' => now()]);
                }
            }
            $prior = DB::table('pd_nc_assignments')->where('lead_id', $leadId)->get();
            $stage = $forceUserId ? 'platform' : ($forceSubjectId ? 'partner' : $l->stage);
            $now = Clock::now();
            $row = ['lead_id' => $leadId, 'status' => 'assigned', 'assigned_at' => $now, 'first_contact_due_at' => $now->addHours(Cfg::int('nc_first_contact_hours')),
                'assigned_by' => $by, 'created_at' => now(), 'updated_at' => now()];
            if ($stage === 'platform') {
                $uid = $forceUserId ?? $this->pickStaff($l, $prior->where('assignee_type', 'platform')->pluck('assignee_user_id')->filter()->all());
                if (! $uid) {
                    if (Cfg::get('nc_mode') === 'platform_then_partner') {
                        DB::table('pd_nc_leads')->where('id', $leadId)->update(['stage' => 'partner', 'stage_started_at' => now(), 'updated_at' => now()]);
                        $stage = 'partner';
                    } else {
                        DB::table('pd_nc_leads')->where('id', $leadId)->update(['status' => 'unassigned', 'current_assignment_id' => null, 'updated_at' => now()]);

                        return null;
                    }
                } else {
                    $row += ['assignee_type' => 'platform', 'assignee_user_id' => $uid];
                    DB::table('pd_platform_staff')->where('user_id', $uid)->update(['last_assigned_at' => now()]);
                }
            }
            if ($stage === 'partner') {
                $sid = $forceSubjectId ?? $this->pickPartner($l, $prior->pluck('subject_id')->filter()->map(fn ($v) => (int) $v)->all());
                if (! $sid) {
                    DB::table('pd_nc_leads')->where('id', $leadId)->update(['status' => 'unassigned', 'current_assignment_id' => null, 'updated_at' => now()]);

                    return null;
                }
                // 与公海共用月度领取额度（Z12）；人工指派也计数
                Rate::hit('subject:'.$sid, 'pool_claim', Clock::monthStart()->format('Ym'), app(PoolService::class)->quota($sid)['limit'], '每月公海 / 新客线索领取');
                $row += ['assignee_type' => 'partner', 'subject_id' => $sid, 'membership_id' => $this->partners->pickMembership($sid, (string) Cfg::get('nc_capability')),
                    'protect_until' => $now->addDays(Cfg::int('nc_protect_days'))];
            }
            $aid = DB::table('pd_nc_assignments')->insertGetId($row);
            DB::table('pd_nc_leads')->where('id', $leadId)->update(['status' => 'assigned', 'current_assignment_id' => $aid, 'assign_count' => (int) $l->assign_count + 1, 'updated_at' => now()]);
            $due = $row['first_contact_due_at']->format('Y-m-d H:i:s');
            if ($row['assignee_type'] === 'platform') {
                foreach (config('coop.platform_company_ids') as $pc) {
                    app(NotifyPort::class)->notify('coop.new_lead_assigned', [['company_id' => (int) $pc, 'user_id' => $row['assignee_user_id']]],
                        ['lead_id' => $leadId, 'company_name' => $l->company_name, 'due_at' => $due, 'link' => config('coop.links.admin_leads').'?tab=mine&id='.$leadId], ['inbox']);
                    app(NotifyPort::class)->todo('coop.new_lead', (int) $pc, $row['assignee_user_id'], '新客线索待首次联系：'.$l->company_name,
                        config('coop.links.admin_leads').'?tab=mine&id='.$leadId, $due, 'coop:nc:'.$aid);
                    break;
                }
            } else {
                Bus::toPartner((int) $row['subject_id'], null, 'coop.new_lead_assigned', ['lead_id' => $leadId, 'company_name' => $l->company_name, 'due_at' => $due],
                    ['inbox', 'sms'], config('coop.links.partner_pool').'?tab=new');
                $s = $this->partners->subject((int) $row['subject_id']);
                if (! empty($s['company_id'])) {
                    app(NotifyPort::class)->todo('coop.new_lead', (int) $s['company_id'], null, '新客线索待首次联系', config('coop.links.partner_pool').'?tab=new&id='.$leadId, $due, 'coop:nc:'.$aid);
                }
            }

            return $aid;
        });
    }

    /** 平台客服：按地区（名单里配了地区的优先）或轮询（最久没分到的先分） */
    private function pickStaff(object $l, array $exclude): ?int
    {
        $staff = DB::table('pd_platform_staff')->where('enabled', 1)->orderByRaw('last_assigned_at is null desc')->orderBy('last_assigned_at')->orderBy('id')->get();
        if ($staff->isEmpty()) {
            return null;
        }
        $fresh = $staff->reject(fn ($s) => in_array((int) $s->user_id, array_map('intval', $exclude), true));
        $pool = $fresh->isEmpty() ? $staff : $fresh;   // 只有一个客服时允许重分给同一人
        if (Cfg::get('nc_platform_strategy') === 'region' && $l->region) {
            $hit = $pool->first(function ($s) use ($l) {
                foreach (Bus::arr($s->regions_json) as $r) {
                    if ($r !== '' && (str_contains((string) $l->region, (string) $r) || str_starts_with((string) $l->region, (string) $r))) {
                        return true;
                    }
                }

                return false;
            });
            if ($hit) {
                return (int) $hit->user_id;
            }
        }

        return (int) $pool->first()->user_id;
    }

    /**
     * 伙伴：有能力、未被限制、评分 ≥ 阈值（保护期按 70）、地区匹配（伙伴填了服务地区时）、本月额度有余、没拉黑、之前没分过。
     * 按评分加权轮询：选「本月已分到的新客数 / 评分」最小的，分数高的分得多但不会全给头部。
     */
    private function pickPartner(object $l, array $exclude): ?int
    {
        $cap = (string) Cfg::get('nc_capability');
        $min = (float) Cfg::get('nc_partner_min_score');
        $month = Clock::monthStart();
        $best = null;
        $bestKey = INF;
        $blocked = DB::table('pd_blocks')->where('company_id', $l->company_id)->pluck('subject_id')->map(fn ($v) => (int) $v)->all();
        foreach ($this->partners->allSubjectIds() as $sid) {
            if (in_array($sid, $exclude, true) || in_array($sid, $blocked, true)) {
                continue;
            }
            $mid = $this->partners->pickMembership($sid, $cap);
            if (! $mid || ! $this->partners->can($mid, $cap)) {
                continue;
            }
            if (DB::table('pd_holds')->where('subject_id', $sid)->where('kind', 'NO_OUTREACH')->where('until', '>', now())->exists()) {
                continue;
            }
            $s = $this->scores->scoreOf($sid);
            $score = $s['in_protection'] ? max(70.0, $s['total']) : $s['total'];
            if ($score < $min) {
                continue;
            }
            $p = DB::table('pd_profiles')->where('subject_id', $sid)->first(['regions_json', 'remote_ok', 'company_id']);
            if ($p && (int) $p->company_id === (int) $l->company_id) {
                continue;
            }
            $regions = $p ? Bus::arr($p->regions_json) : [];
            if ($l->region && $regions && ! $p->remote_ok) {
                $match = false;
                foreach ($regions as $r) {
                    $name = DB::table('pd_dicts')->where('kind', 'region')->where('code', $r)->value('name') ?? $r;
                    if (str_contains((string) $l->region, (string) $name) || $r === $l->region || $r === '000000') {
                        $match = true;
                        break;
                    }
                }
                if (! $match) {
                    continue;
                }
            }
            $q = app(PoolService::class)->quota($sid);
            if ($q['limit'] >= 0 && $q['used'] >= $q['limit']) {
                continue;
            }
            $got = DB::table('pd_nc_assignments')->where('subject_id', $sid)->where('assigned_at', '>=', $month)->count();
            $key = ($got + 1) / max(1.0, $score);
            if ($key < $bestKey) {
                $bestKey = $key;
                $best = $sid;
            }
        }

        return $best;
    }

    /** 记跟进。第一条跟进 = 首次联系，消掉超时待办 */
    public function followup(int $leadId, string $side, int $actorUserId, ?int $sid, string $kind, string $content): array
    {
        if (! in_array($kind, ['phone', 'chat', 'visit', 'note'], true) || trim($content) === '') {
            throw CoopException::invalid(['content' => ['请选择方式并填写跟进内容']]);
        }
        $l = DB::table('pd_nc_leads')->find($leadId);
        $a = $l && $l->current_assignment_id ? DB::table('pd_nc_assignments')->find($l->current_assignment_id) : null;
        if (! $a || ! in_array($a->status, ['assigned', 'contacted'], true)
            || ($side === 'partner' && (int) $a->subject_id !== $sid) || ($side === 'platform' && (int) $a->assignee_user_id !== $actorUserId)) {
            throw CoopException::notFound('这条线索不在你名下');
        }
        $this->markContacted($leadId, $sid, $kind, $content, $actorUserId, $side, (int) $a->id);

        return ['lead_id' => $leadId, 'status' => 'contacted'];
    }

    public function markContacted(int $leadId, ?int $sid, string $kind, string $content, int $userId, string $side = 'partner', ?int $assignmentId = null): void
    {
        $l = DB::table('pd_nc_leads')->find($leadId);
        $aid = $assignmentId ?? (int) $l->current_assignment_id;
        DB::table('pd_nc_followups')->insert(['lead_id' => $leadId, 'assignment_id' => $aid, 'kind' => $kind, 'content' => mb_substr($content, 0, 1000),
            'user_id' => $userId, 'actor_side' => $side, 'created_at' => now()]);
        $n = DB::table('pd_nc_assignments')->where('id', $aid)->where('status', 'assigned')->update(['status' => 'contacted', 'contacted_at' => now(), 'updated_at' => now()]);
        if ($n) {
            DB::table('pd_nc_leads')->where('id', $leadId)->where('status', 'assigned')->update(['status' => 'contacted', 'updated_at' => now()]);
            app(NotifyPort::class)->resolveTodo('coop:nc:'.$aid);
        }
    }

    /** 平台客服手动标记转化（例如企业已付费 / 已签约） */
    public function markConverted(int $leadId, string $side, int $userId, ?int $sid): array
    {
        $l = DB::table('pd_nc_leads')->find($leadId);
        $a = $l && $l->current_assignment_id ? DB::table('pd_nc_assignments')->find($l->current_assignment_id) : null;
        if (! $a || ($side === 'platform' && (int) $a->assignee_user_id !== $userId && $userId > 0) || ($side === 'partner' && (int) $a->subject_id !== $sid)) {
            throw CoopException::notFound('这条线索不在你名下');
        }
        $this->convert($l, $a, $side);

        return ['lead_id' => $leadId, 'status' => 'converted'];
    }

    private function convert(object $l, object $a, string $by): void
    {
        DB::table('pd_nc_assignments')->where('id', $a->id)->update(['status' => 'converted', 'ended_at' => now(), 'updated_at' => now()]);
        DB::table('pd_nc_leads')->where('id', $l->id)->update(['status' => 'converted', 'stage' => 'done', 'converted_at' => now(), 'converted_by_type' => $a->assignee_type, 'updated_at' => now()]);
        app(NotifyPort::class)->resolveTodo('coop:nc:'.$a->id);
        if ($a->assignee_type === 'partner') {
            Bus::emit('lead.converted', 'lead.converted:'.$l->id, (int) $a->subject_id, null, (int) $l->company_id, 'nc_lead', (int) $l->id, ['by' => $by]);
        }
    }

    /** 合作成立：如果企业的新客线索正分给这个伙伴，记转化 */
    public function onCooperationAccepted(int $companyId, int $sid): void
    {
        $l = DB::table('pd_nc_leads')->where('company_id', $companyId)->whereIn('status', ['assigned', 'contacted'])->first();
        if (! $l || ! $l->current_assignment_id) {
            return;
        }
        $a = DB::table('pd_nc_assignments')->find($l->current_assignment_id);
        if ($a && $a->assignee_type === 'partner' && (int) $a->subject_id === $sid) {
            $this->convert($l, $a, 'cooperation');
        }
    }

    /** 企业关闭「允许被联系」：线索关闭，伙伴不再看到联系方式 */
    public function closeForCompany(int $companyId, string $reason): void
    {
        $l = DB::table('pd_nc_leads')->where('company_id', $companyId)->whereNotIn('status', ['converted', 'closed'])->first();
        if (! $l) {
            return;
        }
        DB::table('pd_nc_assignments')->where('lead_id', $l->id)->whereIn('status', ['assigned', 'contacted'])
            ->update(['status' => 'closed', 'ended_at' => now(), 'end_reason' => $reason, 'updated_at' => now()]);
        DB::table('pd_nc_leads')->where('id', $l->id)->update(['status' => 'closed', 'stage' => 'done', 'close_reason' => $reason, 'updated_at' => now()]);
        if ($l->current_assignment_id) {
            app(NotifyPort::class)->resolveTodo('coop:nc:'.$l->current_assignment_id);
        }
    }

    /**
     * 每分钟：首次联系超时收回重分（伙伴发 lead.first_contact_overdue）；平台阶段满 N 天转伙伴；伙伴保护期满未转化重分。
     */
    public function tick(): array
    {
        $n = ['overdue' => 0, 'handover' => 0, 'protect' => 0];
        $now = Clock::now();
        foreach (DB::table('pd_nc_assignments')->where('status', 'assigned')->where('first_contact_due_at', '<=', $now)->limit(200)->get() as $a) {
            $ok = DB::table('pd_nc_assignments')->where('id', $a->id)->where('status', 'assigned')
                ->update(['status' => 'recalled', 'ended_at' => now(), 'end_reason' => 'first_contact_overdue', 'updated_at' => now()]);
            if (! $ok) {
                continue;
            }
            app(NotifyPort::class)->resolveTodo('coop:nc:'.$a->id);
            if ($a->assignee_type === 'partner') {
                Bus::emit('lead.first_contact_overdue', 'lead.first_contact_overdue:'.$a->id, (int) $a->subject_id, null,
                    (int) DB::table('pd_nc_leads')->where('id', $a->lead_id)->value('company_id'), 'nc_lead', (int) $a->lead_id,
                    ['assignment_id' => (int) $a->id, 'due_at' => Clock::parse((string) $a->first_contact_due_at)->toIso8601String()]);
                Bus::toPartner((int) $a->subject_id, null, 'coop.new_lead_recalled', ['lead_id' => (int) $a->lead_id], ['inbox'], config('coop.links.partner_pool'));
            }
            $this->reassignOrGiveUp((int) $a->lead_id);
            $n['overdue']++;
        }
        if (Cfg::get('nc_mode') === 'platform_then_partner') {
            $cut = $now->subDays(Cfg::int('nc_platform_days'));
            foreach (DB::table('pd_nc_leads')->where('stage', 'platform')->whereIn('status', ['assigned', 'contacted', 'unassigned'])->where('stage_started_at', '<=', $cut)->limit(200)->get() as $l) {
                DB::table('pd_nc_assignments')->where('lead_id', $l->id)->where('assignee_type', 'platform')->whereIn('status', ['assigned', 'contacted'])
                    ->update(['status' => 'handed_over', 'ended_at' => now(), 'end_reason' => 'platform_window_over', 'updated_at' => now()]);
                DB::table('pd_nc_leads')->where('id', $l->id)->update(['stage' => 'partner', 'stage_started_at' => now(), 'current_assignment_id' => null, 'status' => 'unassigned', 'updated_at' => now()]);
                $this->assign((int) $l->id);
                $n['handover']++;
            }
        }
        foreach (DB::table('pd_nc_assignments')->where('assignee_type', 'partner')->where('status', 'contacted')->where('protect_until', '<=', $now)->limit(200)->get() as $a) {
            $ok = DB::table('pd_nc_assignments')->where('id', $a->id)->where('status', 'contacted')
                ->update(['status' => 'recalled', 'ended_at' => now(), 'end_reason' => 'protect_expired', 'updated_at' => now()]);
            if ($ok) {
                $this->reassignOrGiveUp((int) $a->lead_id);
                $n['protect']++;
            }
        }
        // 没分出去的线索（当时没有客服 / 伙伴）每轮重试一次
        foreach (DB::table('pd_nc_leads')->where('status', 'unassigned')->where('assign_count', '<', Cfg::int('nc_max_reassign'))->limit(50)->pluck('id') as $id) {
            $this->assign((int) $id);
        }

        return $n;
    }

    private function reassignOrGiveUp(int $leadId): void
    {
        $l = DB::table('pd_nc_leads')->find($leadId);
        DB::table('pd_nc_leads')->where('id', $leadId)->update(['current_assignment_id' => null, 'status' => 'unassigned', 'updated_at' => now()]);
        if ((int) $l->assign_count >= Cfg::int('nc_max_reassign')) {
            DB::table('pd_nc_leads')->where('id', $leadId)->update(['status' => 'closed', 'stage' => 'done', 'close_reason' => 'max_reassign', 'updated_at' => now()]);

            return;
        }
        $this->assign($leadId);
    }

    // ───────────── 查询 ─────────────

    /** 伙伴：分给我的新客（联系人与手机给领到的一方看，便于电话联系） */
    public function listForPartner(Ctx $ctx): array
    {
        $sid = $ctx->requirePartnerCoop();
        $rows = DB::table('pd_nc_assignments')->where('subject_id', $sid)->orderByDesc('id')->limit(200)->get();

        return ['items' => $rows->map(fn ($a) => $this->assignmentOut($a, true))->all(), 'quota' => app(PoolService::class)->quota($sid)];
    }

    /** 平台客服：分给我的 */
    public function listForStaff(Ctx $ctx): array
    {
        $this->assertStaff($ctx);
        $rows = DB::table('pd_nc_assignments')->where('assignee_type', 'platform')->where('assignee_user_id', $ctx->userId)->orderByDesc('id')->limit(200)->get();

        return ['items' => $rows->map(fn ($a) => $this->assignmentOut($a, true))->all()];
    }

    public function assertStaff(Ctx $ctx): void
    {
        if (! in_array($ctx->companyId, array_map('intval', config('coop.platform_company_ids')), true)
            || ! DB::table('pd_platform_staff')->where('user_id', $ctx->userId)->where('enabled', 1)->exists()) {
            throw CoopException::staff('你不在平台客服名单里');
        }
    }

    private function assignmentOut(object $a, bool $active): array
    {
        $l = DB::table('pd_nc_leads')->find($a->lead_id);
        $live = in_array($a->status, ['assigned', 'contacted', 'converted'], true) && $l && $l->status !== 'closed';

        return [
            'assignment_id' => (int) $a->id, 'lead_id' => (int) $a->lead_id, 'status' => $a->status, 'lead_status' => $l->status ?? null,
            'company_name' => $l->company_name ?? null,
            'contact_name' => $live ? $l->contact_name : null,
            'contact_mobile' => $live ? $l->contact_mobile : \App\Modules\Coop\Support\Mask::mobile($l->contact_mobile ?? null),
            'industry_code' => $l->industry_code ?? null, 'region' => $l->region ?? null, 'registered_at' => $l->registered_at ?? null,
            'assigned_at' => $a->assigned_at, 'first_contact_due_at' => $a->first_contact_due_at, 'contacted_at' => $a->contacted_at,
            'protect_until' => $a->protect_until, 'end_reason' => $a->end_reason,
            'followups' => DB::table('pd_nc_followups')->where('assignment_id', $a->id)->orderBy('id')->get(['kind', 'content', 'created_at'])->map(fn ($f) => (array) $f)->all(),
        ];
    }

    public function adminList(array $q): array
    {
        $qb = DB::table('pd_nc_leads');
        foreach (['status', 'stage'] as $k) {
            if (! empty($q[$k])) {
                $qb->where($k, (string) $q[$k]);
            }
        }
        if (! empty($q['keyword'])) {
            $qb->where('company_name', 'like', '%'.str_replace(['%', '_'], ['\\%', '\\_'], (string) $q['keyword']).'%');
        }
        $total = (clone $qb)->count();
        $page = max(1, (int) ($q['page'] ?? 1));
        $rows = $qb->orderByDesc('id')->offset(($page - 1) * 50)->limit(50)->get();
        $coop = app(CoopService::class);

        return ['total' => $total, 'page' => $page, 'items' => $rows->map(function ($l) use ($coop) {
            $as = DB::table('pd_nc_assignments')->where('lead_id', $l->id)->orderBy('id')->get();

            return (array) $l + ['assignments' => $as->map(fn ($a) => [
                'id' => (int) $a->id, 'assignee_type' => $a->assignee_type, 'assignee_user_id' => $a->assignee_user_id ? (int) $a->assignee_user_id : null,
                'staff_name' => $a->assignee_user_id ? DB::table('pd_platform_staff')->where('user_id', $a->assignee_user_id)->value('name') : null,
                'subject_id' => $a->subject_id ? (int) $a->subject_id : null, 'partner_name' => $a->subject_id ? $coop->partnerName((int) $a->subject_id) : null,
                'status' => $a->status, 'assigned_at' => $a->assigned_at, 'first_contact_due_at' => $a->first_contact_due_at, 'contacted_at' => $a->contacted_at, 'end_reason' => $a->end_reason,
                'followups' => DB::table('pd_nc_followups')->where('assignment_id', $a->id)->orderBy('id')->get(['kind', 'content', 'actor_side', 'created_at'])->map(fn ($f) => (array) $f)->all(),
            ])->all()];
        })->all()];
    }

    /** 转化率：按分配对象类型、客服、伙伴；按时首次联系率 */
    public function stats(int $days = 90): array
    {
        $since = Clock::now()->subDays($days);
        $leads = DB::table('pd_nc_leads')->where('created_at', '>=', $since)->get(['status', 'converted_by_type']);
        $as = DB::table('pd_nc_assignments')->where('assigned_at', '>=', $since)->get();
        $group = function ($rows, $key) {
            return $rows->groupBy($key)->map(function ($g, $k) {
                $total = $g->count();
                $contacted = $g->filter(fn ($a) => $a->contacted_at !== null)->count();
                $onTime = $g->filter(fn ($a) => $a->contacted_at !== null && $a->contacted_at <= $a->first_contact_due_at)->count();
                $conv = $g->where('status', 'converted')->count();

                return ['key' => $k, 'assigned' => $total, 'contacted' => $contacted, 'on_time_rate' => $total ? round($onTime / $total, 4) : 0,
                    'converted' => $conv, 'conversion_rate' => $total ? round($conv / $total, 4) : 0];
            })->values()->all();
        };
        $coop = app(CoopService::class);
        $byStaff = $group($as->where('assignee_type', 'platform'), 'assignee_user_id');
        foreach ($byStaff as &$r) {
            $r['name'] = DB::table('pd_platform_staff')->where('user_id', $r['key'])->value('name');
        }
        unset($r);
        $byPartner = $group($as->where('assignee_type', 'partner'), 'subject_id');
        foreach ($byPartner as &$r) {
            $r['name'] = $coop->partnerName((int) $r['key']);
        }
        unset($r);
        $total = $leads->count();
        $conv = $leads->where('status', 'converted')->count();

        return [
            'days' => $days, 'total' => $total, 'converted' => $conv, 'conversion_rate' => $total ? round($conv / $total, 4) : 0,
            'by_status' => $leads->groupBy('status')->map->count()->all(),
            'by_type' => $group($as, 'assignee_type'), 'by_staff' => $byStaff, 'by_partner' => $byPartner,
        ];
    }
}
