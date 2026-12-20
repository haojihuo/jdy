<?php

namespace App\Modules\CustomerStats\Services;

use App\Modules\Delegation\Support\Status as DlgStatus;
use App\Modules\Score\Services\Complaints;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * W3 客户统计（partner 侧）：推荐归属、活跃、投诉、委托、沙箱。
 *
 * 只做 COUNT / MAX / 分组计数，按 company_ids 批量 whereIn；不读正文列（投诉 content/evidence/snapshot、
 * 委托 requirement_md/scope_json、改绑 reason、绑定 reg_ip_hash/mobile_prefix 等一律不出）。
 * 表不存在（迁移没跑到）当 0；某一段查询异常时该段整批给 null，并在每项 ok=false、error=<段名>_failed。
 * 活跃按北京日期（pt_activity_days.day，网关每人每天一条）：DAU=今天、WAU=近 7 天、MAU=近 30 天去重人数；active_days_30d=近 30 天有活跃的天数。
 */
class PartnerCustomerStats
{
    private const LIST_LIMIT = 50;

    /** @var array<string, bool> */
    private array $tables = [];

    /**
     * C0 §3.9 的键全给（取不到 null）；另多给几项明细（多给不报错）。
     *
     * @param  list<int>  $ids
     * @return array{companies: array<int, array<string, mixed>>, errors: array<int, string>}
     */
    public function batch(array $ids): array
    {
        $failed = [];
        $binding = $this->section('referral', $failed, fn () => $this->bindings($ids));
        $activity = $this->section('activity', $failed, fn () => $this->activity($ids));
        $complaints = $this->section('complaints', $failed, fn () => $this->complaints($ids));
        $delegations = $this->section('delegations', $failed, fn () => $this->delegations($ids));
        $sandboxes = $this->section('sandboxes', $failed, fn () => $this->sandboxes($ids));

        $companies = [];
        $errors = [];
        foreach ($ids as $cid) {
            $b = $binding === null ? null : ($binding[$cid] ?? null);
            $active = $b !== null && $b['status'] === 'ACTIVE';
            $a = $activity === null ? null : ($activity[$cid] ?? self::EMPTY_ACTIVITY);
            $c = $complaints === null ? null : ($complaints[$cid] ?? ['total' => 0, 'open' => 0, 'open_by_severity' => ['MINOR' => 0, 'GENERAL' => 0, 'SEVERE' => 0]]);
            $d = $delegations === null ? null : ($delegations[$cid] ?? ['total' => 0, 'open' => 0, 'by_status' => []]);
            $s = $sandboxes === null ? null : ($sandboxes[$cid] ?? ['total' => 0, 'active' => 0]);

            $companies[$cid] = [
                // ---- C0 §3.9 ----
                'source' => $binding === null ? null : ($active ? 'partner' : 'natural'),
                'subject_id' => $active ? $b['subject_id'] : null,
                'subject_name' => $active ? $b['subject_name'] : null,
                'bound_at' => $active ? $b['bound_at'] : null,
                'active_days_30d' => $a['active_days_30d'] ?? null,
                'active_days_prev_30d' => $a['active_days_prev_30d'] ?? null,
                'dau' => $a['dau'] ?? null,
                'wau' => $a['wau'] ?? null,
                'mau' => $a['mau'] ?? null,
                'last_active_day' => $a['last_active_day'] ?? null,
                'complaints_open' => $c['open'] ?? null,
                'complaints_open_high' => $c === null ? null : $c['open_by_severity']['SEVERE'],
                'delegations_active' => $d['open'] ?? null,
                'sandboxes' => $s['total'] ?? null,
                // ---- 多给（W3 补充）----
                'binding_status' => $b['status'] ?? null,          // ACTIVE / ORPHAN / UNBOUND；无绑定 null
                'binding_source' => $b['source'] ?? null,          // notify / reconcile / platform
                'effective_at' => $active ? $b['effective_at'] : null,
                'dau_today' => $a['dau_today'] ?? null,
                'complaints_total' => $c['total'] ?? null,
                'complaints_open_by_severity' => $c['open_by_severity'] ?? null,
                'delegations_total' => $d['total'] ?? null,
                'delegations_by_status' => $d === null ? null : (object) $d['by_status'],
                'sandboxes_active' => $s['active'] ?? null,
            ];
            if ($failed !== []) {
                $errors[$cid] = 'PARTNER_DB_ERROR';
            }
        }

        return ['companies' => $companies, 'errors' => $errors];
    }

    private const EMPTY_ACTIVITY = ['active_days_30d' => 0, 'active_days_prev_30d' => 0, 'dau' => 0, 'dau_today' => 0, 'wau' => 0, 'mau' => 0, 'last_active_day' => null];

    /** @return array<string, mixed> 单企业清单（C0 §1.2、§3.9；元数据，单段 ≤50 条） */
    public function inventory(int $cid): array
    {
        $res = $this->batch([$cid]);
        $out = ['summary' => $res['companies'][$cid], 'truncated' => false];

        // 归属（当前，含孤儿 / 已解绑）
        $b = $this->has('pr_bindings') ? ($this->bindings([$cid])[$cid] ?? null) : null;
        $out['binding'] = $b === null ? null : [
            'subject_id' => $b['subject_id'], 'subject_name' => $b['subject_name'], 'source' => $b['source'], 'status' => $b['status'],
            'bound_at' => $b['bound_at'], 'effective_at' => $b['effective_at'],
        ];

        // 改绑 / 解绑记录：只给动作、前后主体、来源、状态、时间；不给理由正文与审核备注
        $out['binding_changes'] = $this->listOf('pr_binding_changes', fn () => DB::table('pr_binding_changes')->where('company_id', $cid)->orderByDesc('id')
            ->select('id', 'action', 'from_subject_id', 'to_subject_id', 'source', 'status', 'created_at', 'second_reviewed_at'), $out);

        // 委托：编号、伙伴、状态、范围（委托类型）、起止；不给需求正文 / 范围明细 / 附件
        $out['delegations'] = $this->listOf('dlg_delegations', fn () => DB::table('dlg_delegations')->where('customer_company_id', $cid)->orderByDesc('id')
            ->select('id', 'no', 'partner_subject_id', 'partner_name', 'types', 'status', 'sandbox_company_id', 'sent_at', 'accepted_at', 'completed_at', 'closed_at', 'terminated_at', 'created_at'),
            $out, function (array $r) {
                $types = json_decode((string) ($r['types'] ?? '[]'), true);

                return [
                    'id' => $r['id'], 'no' => $r['no'], 'partner_subject_id' => $r['partner_subject_id'], 'partner_name' => $r['partner_name'], 'status' => $r['status'],
                    'scope' => is_array($types) ? array_values(array_filter($types, 'is_string')) : [],
                    'sandbox_company_id' => $r['sandbox_company_id'],
                    'started_at' => $r['accepted_at'] ?? $r['sent_at'],
                    'ended_at' => $r['completed_at'] ?? $r['closed_at'] ?? $r['terminated_at'],
                    'created_at' => $r['created_at'],
                ];
            });

        // 沙箱
        $out['sandboxes'] = $this->listOf('sbx_sandboxes', fn () => DB::table('sbx_sandboxes')->where('customer_company_id', $cid)->orderByDesc('id')
            ->select('id', 'delegation_id', 'sandbox_company_id', 'state', 'ready_at', 'destroyed_at', 'created_at'), $out);

        // 投诉：只元数据；不给内容 / 证据 / 快照 / 投诉人
        $out['complaints'] = $this->listOf('ps_complaints', fn () => DB::table('ps_complaints')->where('client_company_id', $cid)->orderByDesc('id')
            ->select('id', 'complaint_no', 'subject_id', 'relation_type', 'type', 'severity', 'status', 'created_at', 'closed_at'), $out);

        // 近 30 天每日活跃人数（30 个点，没有活跃给 0）
        $days = [];
        for ($i = 29; $i >= 0; $i--) {
            $days[Carbon::now()->subDays($i)->toDateString()] = 0;
        }
        if ($this->has('pt_activity_days')) {
            foreach (DB::table('pt_activity_days')->where('company_id', $cid)->where('day', '>=', array_key_first($days))
                ->groupBy('day')->selectRaw('day, COUNT(DISTINCT user_id) AS users')->get() as $r) {
                $d = substr((string) $r->day, 0, 10);
                if (isset($days[$d])) {
                    $days[$d] = (int) $r->users;
                }
            }
        }
        $out['active_trend_30d'] = array_map(fn ($d, $n) => ['day' => $d, 'users' => $n], array_keys($days), array_values($days));

        return $out;
    }

    // ---------------------------------------------------------------------------------------------

    /** @param list<string> $failed */
    private function section(string $name, array &$failed, callable $fn): ?array
    {
        try {
            return $fn();
        } catch (Throwable $e) {
            Log::warning('partner.customer_stats.section_failed', ['section' => $name, 'error' => class_basename($e)]);
            $failed[] = $name;

            return null;
        }
    }

    private function has(string $table): bool
    {
        return $this->tables[$table] ??= Schema::hasTable($table);
    }

    /**
     * 最近 LIST_LIMIT 条；超出时 $out['truncated'] = true。时间列转 ISO 8601。
     *
     * @param  array<string, mixed>  $out
     * @return list<array<string, mixed>>
     */
    private function listOf(string $table, callable $query, array &$out, ?callable $map = null): array
    {
        if (! $this->has($table)) {
            return [];
        }
        $rows = $query()->limit(self::LIST_LIMIT + 1)->get()->map(fn ($r) => (array) $r)->all();
        if (count($rows) > self::LIST_LIMIT) {
            $rows = array_slice($rows, 0, self::LIST_LIMIT);
            $out['truncated'] = true;
        }
        $res = [];
        foreach ($rows as $r) {
            foreach ($r as $k => $v) {
                if (is_string($v) && str_ends_with($k, '_at')) {
                    $r[$k] = self::iso($v);
                }
            }
            $res[] = $map ? $map($r) : $r;
        }

        return $res;
    }

    public static function iso(mixed $v): ?string
    {
        if ($v === null || $v === '') {
            return null;
        }
        try {
            return Carbon::parse((string) $v)->toIso8601String();
        } catch (Throwable) {
            return null;
        }
    }

    /** @param list<int> $ids @return array<int, array<string, mixed>> */
    private function bindings(array $ids): array
    {
        if (! $this->has('pr_bindings')) {
            return [];
        }
        $q = DB::table('pr_bindings as b')->whereIn('b.company_id', $ids);
        if ($this->has('pt_subjects')) {
            $q->leftJoin('pt_subjects as s', 's.id', '=', 'b.subject_id')->addSelect('s.display_name as subject_name', 's.status as subject_status');
        }
        $rows = $q->addSelect('b.company_id', 'b.subject_id', 'b.status', 'b.source', 'b.bound_at', 'b.effective_at', 'b.effective_basis')->get();
        $out = [];
        foreach ($rows as $r) {
            $out[(int) $r->company_id] = [
                'subject_id' => (int) $r->subject_id,
                'subject_name' => isset($r->subject_name) ? (string) $r->subject_name : null,
                'subject_status' => isset($r->subject_status) ? (string) $r->subject_status : null,
                'status' => (string) $r->status,
                'source' => (string) $r->source,
                'bound_at' => self::iso($r->bound_at),
                'effective_at' => self::iso($r->effective_at),
                'effective_basis' => $r->effective_basis,
            ];
        }

        return $out;
    }

    /**
     * 北京日期：dau = 昨天去重人数（C0）、dau_today = 今天、wau = 近 7 天（含今天）、mau = 近 30 天（含今天）；
     * active_days_30d / active_days_prev_30d = 近 30 天 / 再往前 30 天有活跃的天数。
     *
     * @param  list<int>  $ids
     */
    private function activity(array $ids): array
    {
        if (! $this->has('pt_activity_days')) {
            return [];
        }
        $today = Carbon::now()->toDateString();
        $yesterday = Carbon::now()->subDay()->toDateString();
        $d7 = Carbon::now()->subDays(6)->toDateString();
        $d30 = Carbon::now()->subDays(29)->toDateString();
        $d60 = Carbon::now()->subDays(59)->toDateString();

        $out = [];
        $rows = DB::table('pt_activity_days')->whereIn('company_id', $ids)->where('day', '>=', $d60)
            ->groupBy('company_id')
            ->selectRaw('company_id,
                COUNT(DISTINCT CASE WHEN day >= ? THEN day END) AS days30,
                COUNT(DISTINCT CASE WHEN day < ? THEN day END) AS days_prev,
                COUNT(DISTINCT CASE WHEN day >= ? THEN user_id END) AS mau,
                COUNT(DISTINCT CASE WHEN day >= ? THEN user_id END) AS wau,
                COUNT(DISTINCT CASE WHEN day = ? THEN user_id END) AS dau,
                COUNT(DISTINCT CASE WHEN day = ? THEN user_id END) AS dau_today', [$d30, $d30, $d30, $d7, $yesterday, $today])
            ->get();
        foreach ($rows as $r) {
            $out[(int) $r->company_id] = [
                'active_days_30d' => (int) $r->days30, 'active_days_prev_30d' => (int) $r->days_prev,
                'dau' => (int) $r->dau, 'dau_today' => (int) $r->dau_today, 'wau' => (int) $r->wau, 'mau' => (int) $r->mau, 'last_active_day' => null,
            ];
        }
        foreach (DB::table('pt_activity_days')->whereIn('company_id', $ids)->groupBy('company_id')->selectRaw('company_id, MAX(day) AS last_day')->get() as $r) {
            $cid = (int) $r->company_id;
            $out[$cid] ??= self::EMPTY_ACTIVITY;
            $out[$cid]['last_active_day'] = $r->last_day === null ? null : substr((string) $r->last_day, 0, 10);
        }

        return $out;
    }

    /** @param list<int> $ids */
    private function complaints(array $ids): array
    {
        if (! $this->has('ps_complaints')) {
            return [];
        }
        $out = [];
        foreach (DB::table('ps_complaints')->whereIn('client_company_id', $ids)->groupBy('client_company_id', 'status', 'severity')
            ->selectRaw('client_company_id AS cid, status, severity, COUNT(*) AS n')->get() as $r) {
            $cid = (int) $r->cid;
            $out[$cid] ??= ['total' => 0, 'open' => 0, 'open_by_severity' => ['MINOR' => 0, 'GENERAL' => 0, 'SEVERE' => 0]];
            $n = (int) $r->n;
            $out[$cid]['total'] += $n;
            if (in_array((string) $r->status, Complaints::OPEN, true)) {
                $out[$cid]['open'] += $n;
                $sev = (string) $r->severity;
                $out[$cid]['open_by_severity'][$sev] = ($out[$cid]['open_by_severity'][$sev] ?? 0) + $n;
            }
        }

        return $out;
    }

    /** @param list<int> $ids */
    private function delegations(array $ids): array
    {
        if (! $this->has('dlg_delegations')) {
            return [];
        }
        $out = [];
        foreach (DB::table('dlg_delegations')->whereIn('customer_company_id', $ids)->groupBy('customer_company_id', 'status')
            ->selectRaw('customer_company_id AS cid, status, COUNT(*) AS n')->get() as $r) {
            $cid = (int) $r->cid;
            $out[$cid] ??= ['total' => 0, 'open' => 0, 'by_status' => []];
            $n = (int) $r->n;
            $out[$cid]['total'] += $n;
            $out[$cid]['by_status'][(string) $r->status] = $n;
            if (! in_array((string) $r->status, DlgStatus::FINAL, true)) {
                $out[$cid]['open'] += $n;
            }
        }

        return $out;
    }

    /** @param list<int> $ids */
    private function sandboxes(array $ids): array
    {
        if (! $this->has('sbx_sandboxes')) {
            return [];
        }
        $out = [];
        foreach (DB::table('sbx_sandboxes')->whereIn('customer_company_id', $ids)->groupBy('customer_company_id', 'state')
            ->selectRaw('customer_company_id AS cid, state, COUNT(*) AS n')->get() as $r) {
            $cid = (int) $r->cid;
            $out[$cid] ??= ['total' => 0, 'active' => 0];
            $out[$cid]['total'] += (int) $r->n;
            if (! in_array((string) $r->state, ['DESTROYED', 'FAILED'], true)) {
                $out[$cid]['active'] += (int) $r->n;
            }
        }

        return $out;
    }
}
