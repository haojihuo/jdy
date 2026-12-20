<?php

namespace App\Modules\Core\Services;

use App\Support\Clock;
use App\Support\PartnerException;
use Illuminate\Support\Facades\DB;

/**
 * 契约 §4：查询服务（其他模块按此编程，单测里可 mock）。
 *
 * 判断「这个身份能不能做 X」统一用 can()：角色类型（按身份锁定的能力集版本）勾了 X
 *   且 身份状态允许（Rules::STATUS_CAPS） 且 没被限制标记拦住（Rules::flagBlocks） 且 不违反自然人硬约束（Z3）。
 */
class PartnerDirectory
{
    public function __construct(private readonly CompanyDirectory $companies) {}

    /** @return array{id:int, subject_type:string, company_id:?int, user_id:?int, name:string, status_summary:string, status:string, credit_code:?string}|null */
    public function subjectByCompany(int $companyId): ?array
    {
        $row = DB::table('pt_subjects')->where('company_id', $companyId)->first();

        return $row ? $this->shapeSubject($row) : null;
    }

    /** 自然人主体（Z3：挂 user_id、company_id 为空） */
    public function subjectByUser(int $userId): ?array
    {
        $row = DB::table('pt_subjects')->where('user_id', $userId)->whereNull('company_id')->first();

        return $row ? $this->shapeSubject($row) : null;
    }

    public function subject(int $subjectId): ?array
    {
        $row = DB::table('pt_subjects')->where('id', $subjectId)->first();

        return $row ? $this->shapeSubject($row) : null;
    }

    /**
     * 主体的全部身份（含已终结的，按 id 排序）。
     *
     * @return list<array{id:int, role_type_code:string, plan_code:string, status:string, flags:list<string>, expires_at:?string, capabilities:list<string>}>
     *   另带：subject_id、company_id、role_type_id、role_type_name、plan_id、plan_name、tier_rank、live、effective_capabilities、
     *   auto_renew、activated_at、grace_ends_at、suspend_ends_at、period_start
     */
    public function memberships(int $subjectId): array
    {
        $rows = DB::table('pt_memberships as m')
            ->join('pt_role_types as r', 'r.id', '=', 'm.role_type_id')
            ->join('pt_plans as p', 'p.id', '=', 'm.plan_id')
            ->where('m.subject_id', $subjectId)
            ->orderBy('m.id')
            ->get(['m.*', 'r.name as role_type_name', 'p.name as plan_name', 'p.tier_rank']);
        $subjectType = (string) DB::table('pt_subjects')->where('id', $subjectId)->value('subject_type');

        return $rows->map(fn ($m) => $this->shapeMembership($m, $subjectType))->all();
    }

    public function membership(int $membershipId): ?array
    {
        $m = DB::table('pt_memberships as m')
            ->join('pt_role_types as r', 'r.id', '=', 'm.role_type_id')
            ->join('pt_plans as p', 'p.id', '=', 'm.plan_id')
            ->where('m.id', $membershipId)
            ->first(['m.*', 'r.name as role_type_name', 'p.name as plan_name', 'p.tier_rank']);
        if ($m === null) {
            return null;
        }

        return $this->shapeMembership($m, (string) DB::table('pt_subjects')->where('id', $m->subject_id)->value('subject_type'));
    }

    /** 能力 + 状态 + 限制标记 + 自然人硬约束 */
    public function can(int $membershipId, string $capability): bool
    {
        $m = $this->membership($membershipId);

        return $m !== null && in_array($capability, $m['effective_capabilities'], true);
    }

    /** can() 的抛错版：CAPABILITY_DENIED {capability, membership_id, flags} */
    public function assertCan(int $membershipId, string $capability): void
    {
        $m = $this->membership($membershipId);
        if ($m === null) {
            throw PartnerException::notFound();
        }
        if (! in_array($capability, $m['effective_capabilities'], true)) {
            $blocking = array_values(array_filter($m['flags'], fn (string $f) => $this->flagBlocksCap($f, $capability)));
            throw PartnerException::capabilityDenied($capability, $membershipId, $blocking);
        }
    }

    /** 只有一个身份具备这项能力时自动选它；没有或有多个都返回 null（多个时由用户选） */
    public function pickMembership(int $subjectId, string $capability): ?int
    {
        $ids = [];
        foreach ($this->memberships($subjectId) as $m) {
            if (in_array($capability, $m['effective_capabilities'], true)) {
                $ids[] = $m['id'];
            }
        }

        return count($ids) === 1 ? $ids[0] : null;
    }

    /**
     * 企业内伙伴团队角色。超管 = 全部（SUPER_ADMIN + 四个角色）；FINANCE 另可由超管在团队分工里指派。
     * 超管的判定：当前请求就是这个人时用网关盖的 X-Company-Role；否则查只读库（查不到按不是超管）。
     *
     * @return list<string>
     */
    public function staffRoles(int $companyId, int $userId): array
    {
        $super = null;
        $req = app()->bound('request') ? request() : null;
        if ($req !== null && (int) $req->attributes->get('company_id', 0) === $companyId && (int) $req->attributes->get('user_id', 0) === $userId && $req->attributes->has('role')) {
            $super = $req->attributes->get('role') === 'super_admin';
        }
        $super ??= (bool) $this->companies->isSuperAdmin($companyId, $userId);
        if ($super) {
            return ['SUPER_ADMIN', ...Rules::STAFF_ROLES];
        }

        return DB::table('pt_company_staff')->where('company_id', $companyId)->where('user_id', $userId)
            ->orderBy('role')->pluck('role')->map(fn ($r) => (string) $r)->values()->all();
    }

    // ---------------------------------------------------------------- 内部

    /** @return list<string> 角色类型在某版本勾选的能力（含参数时只取编码） */
    public function roleTypeCapabilities(int $roleTypeId, int $version): array
    {
        return DB::table('pt_role_type_capabilities')->where('role_type_id', $roleTypeId)->where('version', $version)
            ->orderBy('capability_code')->pluck('capability_code')->map(fn ($c) => (string) $c)->all();
    }

    /** @return list<string> 计算有效能力 */
    public function effectiveCapabilities(object $m, string $subjectType, array $configured): array
    {
        $status = (string) $m->status;
        $allowed = Rules::STATUS_CAPS[$status] ?? [];
        if ($allowed === []) {
            return [];
        }
        $enabled = DB::table('pt_capabilities')->where('enabled', true)->pluck('code')->all();
        $caps = array_values(array_intersect($configured, $enabled));
        if (! in_array('*', $allowed, true)) {
            $caps = array_values(array_intersect($caps, $allowed));
        }
        if ($subjectType === 'NATURAL_PERSON') {
            $caps = array_values(array_intersect($caps, Rules::NATURAL_PERSON_CAPS));
        }
        foreach (Clock::decode($m->hold_flags) as $flag) {
            $caps = array_values(array_filter($caps, fn (string $c) => ! $this->flagBlocksCap((string) $flag, $c)));
        }

        return $caps;
    }

    private function flagBlocksCap(string $flag, string $cap): bool
    {
        $blocks = Rules::flagBlocks($flag);

        return (in_array('*', $blocks, true) && $cap !== 'CAP_CONSOLE') || in_array($cap, $blocks, true);
    }

    /**
     * K 包（J.md「需要 A」）：给身份列表补两个前端直接用的字段——
     *   pending_order_no：该身份待付的 billing 单（自动续费扣款失败时系统建的续费单、未付的入驻 / 升级单），卡片直接开收银台；
     *   current_flow_instance_no：该身份进行中的 B 流程实例号（draft / running / suspended），卡片直接跳 partner-join?instance=。
     * 不放进 shapeMembership：partner.context 每个请求都会取身份，这里多两次批量查询只在 /me、身份列表 / 详情时做。
     *
     * @param list<array<string, mixed>> $list
     * @return list<array<string, mixed>>
     */
    public function withOpenRefs(array $list): array
    {
        $ids = array_values(array_filter(array_map(fn ($m) => (int) ($m['id'] ?? 0), $list)));
        if ($ids === []) {
            return $list;
        }
        $orders = [];
        $changeOf = DB::table('pt_plan_changes')->whereIn('membership_id', $ids)->whereNotNull('open_key')->pluck('membership_id', 'id')->all();
        $rows = DB::table('pt_billing_orders')->where('status', 'PENDING')->whereNotNull('order_no')
            ->where(function ($q) use ($ids, $changeOf) {
                $q->where(fn ($q1) => $q1->where('ref_type', PartnerOrders::REF_MEMBERSHIP)->whereIn('ref_id', array_map('strval', $ids)));
                if ($changeOf !== []) {
                    $q->orWhere(fn ($q2) => $q2->where('ref_type', PartnerOrders::REF_PLAN_CHANGE)->whereIn('ref_id', array_map('strval', array_keys($changeOf))));
                }
            })->orderBy('id')->get(['ref_type', 'ref_id', 'order_no']);
        foreach ($rows as $o) {
            $mid = $o->ref_type === PartnerOrders::REF_MEMBERSHIP ? (int) $o->ref_id : (int) ($changeOf[(int) $o->ref_id] ?? 0);
            if ($mid > 0) {
                $orders[$mid] = (string) $o->order_no; // 按 id 升序，留最新一张
            }
        }
        $flows = [];
        if (DB::getSchemaBuilder()->hasTable('pf_instances')) {
            foreach (DB::table('pf_instances')->whereIn('membership_id', $ids)->whereIn('status', ['draft', 'running', 'suspended'])->orderBy('id')->get(['membership_id', 'instance_no']) as $f) {
                $flows[(int) $f->membership_id] = (string) $f->instance_no;
            }
        }

        return array_map(function ($m) use ($orders, $flows) {
            $id = (int) ($m['id'] ?? 0);
            $m['pending_order_no'] = $orders[$id] ?? null;
            $m['current_flow_instance_no'] = $flows[$id] ?? null;

            return $m;
        }, $list);
    }

    private function shapeMembership(object $m, string $subjectType): array
    {
        $configured = $this->roleTypeCapabilities((int) $m->role_type_id, (int) $m->role_type_version);

        return [
            'id' => (int) $m->id,
            'subject_id' => (int) $m->subject_id,
            'company_id' => $m->company_id !== null ? (int) $m->company_id : null,
            'role_type_id' => (int) $m->role_type_id,
            'role_type_code' => (string) $m->role_type_code,
            'role_type_name' => (string) ($m->role_type_name ?? ''),
            'role_type_version' => (int) $m->role_type_version,
            'plan_id' => (int) $m->plan_id,
            'plan_code' => (string) $m->plan_code,
            'plan_name' => (string) ($m->plan_name ?? ''),
            'tier_rank' => (int) ($m->tier_rank ?? 0),
            'status' => (string) $m->status,
            'status_reason' => $m->status_reason,
            'live' => $m->live_key !== null,
            'flags' => array_values(array_map('strval', Clock::decode($m->hold_flags))),
            'applied_at' => $this->ts($m->applied_at),
            'activated_at' => $this->ts($m->activated_at),
            'period_start' => $this->ts($m->period_start),
            'expires_at' => $this->ts($m->expires_at),
            'grace_ends_at' => $this->ts($m->grace_ends_at),
            'suspend_ends_at' => $this->ts($m->suspend_ends_at),
            'deactivated_at' => $this->ts($m->deactivated_at),
            'exit_started_at' => $this->ts($m->exit_started_at),
            'exited_at' => $this->ts($m->exited_at),
            'auto_renew' => (bool) $m->auto_renew,
            'revision' => (int) $m->revision,
            'capabilities' => $configured,
            'effective_capabilities' => $this->effectiveCapabilities($m, $subjectType, $configured),
        ];
    }

    private function shapeSubject(object $row): array
    {
        $statuses = DB::table('pt_memberships')->where('subject_id', $row->id)->pluck('status')->map(fn ($s) => (string) $s)->all();
        $summary = 'NONE';
        foreach (Rules::SUMMARY_ORDER as $s) {
            if (in_array($s, $statuses, true)) {
                $summary = $s;
                break;
            }
        }

        return [
            'id' => (int) $row->id,
            'subject_type' => (string) $row->subject_type,
            'company_id' => $row->company_id !== null ? (int) $row->company_id : null,
            'user_id' => $row->user_id !== null ? (int) $row->user_id : null,
            'name' => (string) $row->display_name,
            'status' => (string) $row->status,
            'status_summary' => $summary,
            'credit_code' => $row->credit_code,
            'first_joined_at' => $this->ts($row->first_joined_at),
        ];
    }

    private function ts(mixed $v): ?string
    {
        return $v === null ? null : \Carbon\CarbonImmutable::parse((string) $v, Clock::TZ)->toIso8601String();
    }
}
