<?php

namespace App\CustomerStats;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * W3 客户统计（product/22 §1 W3、admin-plan/A2 §3.5 docgen 行）新增文件。只读。
 *
 *  GET /api/v1/internal/docgen/customer-stats?company_ids=1,2     批量指标（≤200）
 *  GET /api/v1/internal/docgen/customer-stats/{cid}/inventory     单据转换规则清单（元数据 + 每条规则的计数）
 *
 * 口令 X-Docgen-Internal-Token = DOCGEN_INTERNAL_TOKEN，强制验。
 * 不给规则 config（字段对应里有业务口径）、任务快照 / 明细 payload（单据内容）、记录标题与失败原因原文。
 */
class CustomerStatsController
{
    private const SERVICE = 'docgen';

    public function __construct(private readonly StatsDb $db) {}

    public function stats(Request $request): JsonResponse
    {
        $ids = StatsApi::companyIds($request);
        if ($ids instanceof JsonResponse) {
            return $ids;
        }

        return StatsApi::guard(self::SERVICE, fn () => StatsApi::batch(self::SERVICE, $this->entries($ids)));
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, array<string, mixed>>
     */
    private function entries(array $ids): array
    {
        $since30 = Carbon::now()->subDays(30);
        $recent = fn ($q) => $q->where('created_at', '>=', $since30);

        $rules = $this->db->countByKey('dg_rules', 'status', $ids, fn ($q) => $q->whereNull('deleted_at'));
        $triggers = $this->db->countBy('dg_triggers', $ids);
        $triggers30 = $this->db->countBy('dg_triggers', $ids, $recent);
        $jobs30 = $this->db->countByKey('dg_jobs', 'status', $ids, $recent);
        $lastJob = $this->db->maxTimeBy('dg_jobs', 'created_at', $ids);
        $links = $this->db->countByKey('dg_links', 'status', $ids);
        $writebacks = $this->db->countByKey('dg_writebacks', 'status', $ids);
        $follows = $this->db->countBy('dg_follows', $ids);

        $out = [];
        foreach ($ids as $cid) {
            $out[$cid] = [
                'company_id' => $cid,
                'rules' => array_sum($rules[$cid]),
                'rules_enabled' => (int) ($rules[$cid]['enabled'] ?? 0),
                'rules_by_status' => (object) $rules[$cid],
                'triggers' => $triggers[$cid],
                'triggers_30d' => $triggers30[$cid],
                'jobs_30d' => array_sum($jobs30[$cid]),
                'jobs_failed_30d' => (int) ($jobs30[$cid]['failed'] ?? 0),
                'jobs_partial_30d' => (int) ($jobs30[$cid]['partial'] ?? 0),
                'last_job_at' => $lastJob[$cid],
                'links' => array_sum($links[$cid]),
                'links_active' => (int) ($links[$cid]['active'] ?? 0),
                'writebacks' => array_sum($writebacks[$cid]),
                'writebacks_failed' => (int) ($writebacks[$cid]['failed'] ?? 0),
                'follows' => $follows[$cid],
            ];
        }

        return $out;
    }

    public function inventory(int $cid): JsonResponse
    {
        return StatsApi::guard(self::SERVICE, fn () => $this->buildInventory($cid));
    }

    private function buildInventory(int $cid): JsonResponse
    {
        $rules = [];
        $truncated = false;
        if ($this->db->has('dg_rules')) {
            $cols = ['id', 'name', 'status', 'version', 'source_system_id', 'source_column_id', 'target_system_id', 'target_column_id', 'split_mode', 'created_by', 'updated_by', 'created_at', 'updated_at'];
            $hasAuto = $this->db->hasColumn('dg_rules', 'auto_since');
            $q = DB::table('dg_rules')->where('company_id', $cid)->whereNull('deleted_at')->select($cols)->orderBy('id');
            if ($hasAuto) {
                $q->addSelect('auto_since');
            }
            [$rows, $truncated] = StatsDb::limited($q, StatsDb::inventoryLimit());
            $ruleIds = array_map(fn ($r) => (int) $r->id, $rows);
            $since30 = Carbon::now()->subDays(30);
            $jobs = $this->perRule('dg_jobs', $cid, $ruleIds);
            $jobs30 = $this->perRule('dg_jobs', $cid, $ruleIds, fn ($q) => $q->where('created_at', '>=', $since30));
            $failed30 = $this->perRule('dg_jobs', $cid, $ruleIds, fn ($q) => $q->where('created_at', '>=', $since30)->where('status', 'failed'));
            $links = $this->perRule('dg_links', $cid, $ruleIds, fn ($q) => $q->where('status', 'active'));
            $triggers = $this->perRule('dg_triggers', $cid, $ruleIds);
            $writebacks = $this->perRule('dg_writebacks', $cid, $ruleIds);
            foreach ($rows as $r) {
                $id = (int) $r->id;
                $rules[] = [
                    'id' => $id, 'name' => $r->name, 'status' => $r->status, 'enabled' => $r->status === 'enabled', 'version' => (int) $r->version,
                    'source_system_id' => (int) $r->source_system_id, 'source_column_id' => (int) $r->source_column_id,
                    'target_system_id' => (int) $r->target_system_id, 'target_column_id' => (int) $r->target_column_id,
                    'split_mode' => $r->split_mode, 'auto' => $hasAuto ? $r->auto_since !== null : false,
                    'jobs' => $jobs[$id] ?? 0, 'jobs_30d' => $jobs30[$id] ?? 0, 'jobs_failed_30d' => $failed30[$id] ?? 0,
                    'links_active' => $links[$id] ?? 0, 'triggers' => $triggers[$id] ?? 0, 'writebacks' => $writebacks[$id] ?? 0,
                    'created_by' => (int) $r->created_by, 'updated_by' => (int) $r->updated_by,
                    'created_at' => StatsApi::iso($r->created_at), 'updated_at' => StatsApi::iso($r->updated_at),
                ];
            }
        }

        return StatsApi::ok(self::SERVICE, [
            'company_id' => $cid, 'summary' => (object) $this->entries([$cid])[$cid],
            'rules' => $rules, 'rules_truncated' => $truncated, 'truncated' => $truncated,
        ]);
    }

    /**
     * @param  list<int>  $ruleIds
     * @return array<int, int>
     */
    private function perRule(string $table, int $cid, array $ruleIds, ?callable $where = null): array
    {
        if ($ruleIds === [] || ! $this->db->has($table)) {
            return [];
        }
        $q = DB::table($table)->where('company_id', $cid)->whereIn('rule_id', $ruleIds);
        if ($where !== null) {
            $where($q);
        }

        return $q->groupBy('rule_id')->selectRaw('rule_id, COUNT(*) AS c')->pluck('c', 'rule_id')
            ->mapWithKeys(fn ($c, $k) => [(int) $k => (int) $c])->all();
    }
}
