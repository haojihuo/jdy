<?php

namespace App\Modules\Eligibility\Services;

use App\Modules\Eligibility\Sources\ActivityStats;
use App\Modules\Flow\Support\Audit;
use App\Modules\Flow\Support\FlowException;
use App\Modules\Flow\Support\J;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 门槛集与挂载（P2 §2.1）。查找顺序：角色+套餐+用途 → 角色+用途（plan_code=''）→ 没有门槛（直接满足）。
 * 升级 / 降级时套餐取目标套餐。
 */
class ThresholdService
{
    public const REFRESH_LIMIT_MINUTES = 10;

    public function __construct(private readonly RuleEvaluator $evaluator, private readonly MetricService $metrics) {}

    public function setFor(string $roleTypeCode, ?string $planCode, string $purpose): ?object
    {
        // A 的套餐 / 角色上直接配了门槛编码（pt_plans.threshold_code / pt_role_types.default_threshold_code）时优先，
        // 与 A 在 membership.applied 里带的 threshold_code 一致；没配再看本模块的挂载表
        $code = in_array($purpose, ['onboard', 'add_role', 'upgrade'], true) ? $this->coreThresholdCode($roleTypeCode, $planCode) : null;
        if ($code !== null) {
            $set = DB::table('pe_threshold_sets')->where('code', $code)->where('status', 'ACTIVE')->first();
            if ($set !== null) {
                return $set;
            }
        }
        $b = null;
        if ($planCode !== null && $planCode !== '') {
            $b = DB::table('pe_threshold_bindings')->where(['role_type_code' => $roleTypeCode, 'plan_code' => $planCode, 'purpose' => $purpose])->first();
        }
        $b ??= DB::table('pe_threshold_bindings')->where(['role_type_code' => $roleTypeCode, 'plan_code' => '', 'purpose' => $purpose])->first();
        if ($b === null) {
            return null;
        }

        return DB::table('pe_threshold_sets')->where('code', $b->set_code)->where('status', 'ACTIVE')->first();
    }

    /** 只读 A 的目录表（列不存在时降级为 null） */
    private function coreThresholdCode(string $role, ?string $planCode): ?string
    {
        try {
            if (! Schema::hasTable('pt_role_types') || ! Schema::hasColumn('pt_role_types', 'default_threshold_code')) {
                return null;
            }
            $rt = DB::table('pt_role_types')->where('code', $role)->first();
            if ($rt === null) {
                return null;
            }
            if ($planCode !== null && $planCode !== '' && Schema::hasColumn('pt_plans', 'threshold_code')) {
                $q = DB::table('pt_plans')->where('role_type_id', $rt->id)->where('code', $planCode);
                if (Schema::hasColumn('pt_plans', 'version')) {
                    $q->orderByDesc('version');
                }
                $c = $q->value('threshold_code');
                if (! empty($c)) {
                    return (string) $c;
                }
            }

            return ! empty($rt->default_threshold_code) ? (string) $rt->default_threshold_code : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * 求值某企业在某挂载点上的门槛。
     *
     * @return array{set_code:?string, set_name:?string, block_apply:bool, reapply_cooldown_days:int, passed:bool, evaluated_at:string, progress:float, items:list<array<string, mixed>>}
     */
    public function evaluateFor(int $companyId, string $roleTypeCode, ?string $planCode, string $purpose, bool $force = false): array
    {
        $set = $this->setFor($roleTypeCode, $planCode, $purpose);
        if ($set === null) {
            return ['set_code' => null, 'set_name' => null, 'block_apply' => false, 'reapply_cooldown_days' => 30] + $this->evaluator->evaluate([], $companyId);
        }
        if ($force) {
            $this->metrics->fresh();
        }
        $r = $this->evaluator->evaluate(J::dec($set->rule_tree), $companyId, $force, null, J::dec($set->guide_overrides));

        return ['set_code' => $set->code, 'set_name' => $set->name, 'block_apply' => (bool) $set->block_apply, 'reapply_cooldown_days' => (int) $set->reapply_cooldown_days] + $r;
    }

    /** 记录企业打开了伙伴中心（02:30 预计算会扫它） */
    public function markViewed(int $companyId): void
    {
        DB::table('pe_refresh_marks')->updateOrInsert(['company_id' => $companyId], ['last_viewed_at' => now()]);
    }

    /**
     * 企业点「刷新数据」：补算本企业所有门槛里的 D 类指标，限频 10 分钟。
     *
     * @return array{refreshed:int, next_allowed_at:string}
     */
    public function refresh(int $companyId): array
    {
        $mark = DB::table('pe_refresh_marks')->where('company_id', $companyId)->first();
        if ($mark !== null && $mark->last_refresh_at !== null && strtotime((string) $mark->last_refresh_at) > now()->subMinutes(self::REFRESH_LIMIT_MINUTES)->getTimestamp()) {
            $next = date('Y-m-d H:i:s', strtotime((string) $mark->last_refresh_at) + self::REFRESH_LIMIT_MINUTES * 60);
            throw new FlowException('STATE_CONFLICT', '刷新太频繁，请 '.$next.' 之后再试', 409, ['state' => 'RATE_LIMITED', 'allowed' => [], 'next_allowed_at' => $next]);
        }
        DB::table('pe_refresh_marks')->updateOrInsert(['company_id' => $companyId], ['last_refresh_at' => now(), 'last_viewed_at' => now()]);
        $n = 0;
        foreach ($this->dailyLeaves() as $leaf) {
            $this->metrics->computeDaily($companyId, $leaf['metric'], $leaf['params']);
            $n++;
        }

        return ['refreshed' => $n, 'next_allowed_at' => now()->addMinutes(self::REFRESH_LIMIT_MINUTES)->toDateTimeString()];
    }

    /** 所有启用门槛集里引用到的 D 类指标（去重） @return list<array{metric:string, params:array}> */
    public function dailyLeaves(): array
    {
        $seen = [];
        $out = [];
        foreach (DB::table('pe_threshold_sets')->where('status', 'ACTIVE')->pluck('rule_tree') as $tree) {
            foreach (RuleEvaluator::metricLeaves(J::dec($tree)) as $leaf) {
                $def = \App\Modules\Eligibility\Metrics\MetricCatalog::get($leaf['metric']);
                if (($def['mode'] ?? '') !== 'D') {
                    continue;
                }
                $k = $leaf['metric'].':'.MetricService::paramsHash($leaf['params']);
                if (! isset($seen[$k])) {
                    $seen[$k] = true;
                    $out[] = $leaf;
                }
            }
        }

        return $out;
    }

    /**
     * 每日 02:30 预计算：近 30 天活跃的企业 + 近 30 天打开过伙伴中心的企业。
     *
     * @return array{companies:int, metrics:int, failed:int}
     */
    public function precomputeAll(ActivityStats $activity, int $limit = 5000): array
    {
        $ids = $activity->activeCompanies(30);
        $ids = array_merge($ids, DB::table('pe_refresh_marks')->where('last_viewed_at', '>=', now()->subDays(30))->pluck('company_id')->map(static fn ($v) => (int) $v)->all());
        $ids = array_slice(array_values(array_unique($ids)), 0, $limit);
        $platform = (array) config('partner.platform_company_ids', []);
        $leaves = $this->dailyLeaves();
        $failed = 0;
        foreach ($ids as $cid) {
            if (in_array($cid, $platform, true)) {
                continue;
            }
            $this->metrics->fresh();
            foreach ($leaves as $leaf) {
                try {
                    $this->metrics->computeDaily($cid, $leaf['metric'], $leaf['params']);
                } catch (\Throwable) {
                    $failed++;
                }
            }
        }

        return ['companies' => count($ids), 'metrics' => count($leaves), 'failed' => $failed];
    }

    // ---------------- 平台端配置 ----------------

    public function saveSet(array $in, int $actorId, ?string $ip): object
    {
        if (isset($in['rule_tree']) && is_array($in['rule_tree'])) {
            $in['rule_tree'] = RuleEvaluator::repairTree($in['rule_tree']);
        }
        $errs = RuleEvaluator::validateTree((array) ($in['rule_tree'] ?? []));
        if ($errs !== []) {
            throw FlowException::invalid(['rule_tree' => $errs]);
        }
        $before = DB::table('pe_threshold_sets')->where('code', $in['code'])->first();
        $row = [
            'name' => (string) $in['name'],
            'rule_tree' => J::enc((array) ($in['rule_tree'] ?? [])),
            'block_apply' => (bool) ($in['block_apply'] ?? true),
            'reapply_cooldown_days' => (int) ($in['reapply_cooldown_days'] ?? 30),
            'guide_overrides' => J::enc((array) ($in['guide_overrides'] ?? [])),
            'status' => (string) ($in['status'] ?? 'ACTIVE'),
            'remark' => $in['remark'] ?? null,
            'updated_by' => $actorId,
            'updated_at' => now(),
        ];
        if ($before === null) {
            DB::table('pe_threshold_sets')->insert($row + ['code' => (string) $in['code'], 'created_at' => now()]);
        } else {
            DB::table('pe_threshold_sets')->where('id', $before->id)->update($row);
        }
        $after = DB::table('pe_threshold_sets')->where('code', $in['code'])->first();
        Audit::log($actorId, $before === null ? 'threshold.create' : 'threshold.update', 'threshold_set', (string) $in['code'], $before, $after, $ip);

        return $after;
    }

    public function bind(string $role, string $plan, string $purpose, ?string $setCode, int $actorId, ?string $ip): void
    {
        $where = ['role_type_code' => $role, 'plan_code' => $plan, 'purpose' => $purpose];
        $before = DB::table('pe_threshold_bindings')->where($where)->first();
        if ($setCode === null || $setCode === '') {
            DB::table('pe_threshold_bindings')->where($where)->delete();
        } else {
            if (! DB::table('pe_threshold_sets')->where('code', $setCode)->exists()) {
                throw FlowException::invalid(['set_code' => ['门槛集不存在']]);
            }
            DB::table('pe_threshold_bindings')->updateOrInsert($where, ['set_code' => $setCode, 'updated_by' => $actorId, 'updated_at' => now(), 'created_at' => $before->created_at ?? now()]);
        }
        Audit::log($actorId, 'threshold.bind', 'threshold_binding', implode(':', $where), $before, $setCode, $ip);
    }

    public static function present(object $s): array
    {
        return [
            'code' => $s->code, 'name' => $s->name, 'rule_tree' => J::dec($s->rule_tree), 'block_apply' => (bool) $s->block_apply,
            'reapply_cooldown_days' => (int) $s->reapply_cooldown_days, 'guide_overrides' => (object) J::dec($s->guide_overrides),
            'status' => $s->status, 'remark' => $s->remark, 'updated_at' => (string) $s->updated_at,
        ];
    }
}
