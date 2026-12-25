<?php

namespace App\CustomerStats;

use App\Billing\QuotaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * W3 客户统计（product/22 §1 W3、admin-plan/A2 §3.5 ai-service 行）新增文件。只读。
 *
 *  GET /api/v1/ai/internal/customer-stats?company_ids=1,2        批量指标（≤200）
 *  GET /api/v1/ai/internal/customer-stats/{cid}/inventory        小工具 / 生成会话 / 问数 / 报告 / 专家 / 需求书页面 元数据清单
 *  GET /api/v1/ai/internal/customer-stats/{cid}/tools/{id}        小工具定义结构（入参 / 出参 / 处理方式），不含提示词正文
 *
 * 口令 X-Ai-Internal-Token（AI_INTERNAL_TOKEN），强制验。
 * 隐私取舍：会话标题（取自用户需求原话）、提示词（system / template / 示例 / 知识）、对话、报告正文、运行入参出参
 * 都算客户数据正文，一律不返回；只给计数、状态、耗时、时间、模型与场景。「本月」= ai_usage_ledger.period（与套餐 AI 额度同口径）。
 */
class CustomerStatsController
{
    private const SERVICE = 'ai';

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
     * 批量条目（C0 §3.12 的键 + 本服务多给的键）。
     *
     * @param  list<int>  $ids
     * @return array<int, array<string, mixed>>
     */
    private function entries(array $ids): array
    {
        $now = Carbon::now();
        $period = QuotaService::period($now);
        $monthStart = $now->copy()->startOfMonth();
        $since30 = $now->copy()->subDays(30);
        $inPeriod = fn ($q) => $q->where('period', $period);
        $live = fn ($q) => $q->whereNull('deleted_at');
        $failedMonth = fn ($q) => $q->where('status', 'failed')->where('created_at', '>=', $monthStart);

        $points = $this->db->sumBy('ai_usage_ledger', 'points', $ids, $inPeriod);
        $calls = $this->db->countBy('ai_usage_ledger', $ids, $inPeriod);
        $tokens = $this->db->sumBy('ai_usage_ledger', 'total_tokens', $ids, $inPeriod);
        $lastUsed = $this->db->maxTimeBy('ai_usage_ledger', 'created_at', $ids);
        $failedRuns = $this->db->countBy('ai_tool_runs', $ids, $failedMonth);
        $failedReports = $this->db->countBy('ai_reports', $ids, $failedMonth);

        $sessByStatus = $this->db->countByKey('ai_gen_sessions', 'status', $ids, $live);
        $sess30 = $this->db->countBy('ai_gen_sessions', $ids, fn ($q) => $q->whereNull('deleted_at')->where('created_at', '>=', $since30));
        $insight = $this->db->countBy('ai_insight_sessions', $ids);
        $insight30 = $this->db->countBy('ai_insight_sessions', $ids, fn ($q) => $q->where('last_active_at', '>=', $since30));
        $reports = $this->db->countBy('ai_reports', $ids);
        $toolsByStatus = $this->db->countByKey('ai_tools', 'status', $ids);
        $runs30 = $this->db->countBy('ai_tool_runs', $ids, fn ($q) => $q->where('created_at', '>=', $since30));
        $runsFailed30 = $this->db->countBy('ai_tool_runs', $ids, fn ($q) => $q->where('created_at', '>=', $since30)->where('status', 'failed'));
        $experts = $this->db->countBy('ai_experts', $ids, $live);
        $customPages = $this->db->countBy('ai_custom_pages', $ids);

        $out = [];
        foreach ($ids as $cid) {
            $out[$cid] = [
                'company_id' => $cid,
                'period' => $period,
                'points_month' => (int) round($points[$cid]),
                'points_month_exact' => round($points[$cid], 4),
                'calls_month' => $calls[$cid],
                'failed_month' => $failedRuns[$cid] + $failedReports[$cid],
                'tokens_month' => (int) $tokens[$cid],
                'last_used_at' => $lastUsed[$cid],
                'gen_sessions' => array_sum($sessByStatus[$cid]),
                'gen_sessions_by_status' => (object) $sessByStatus[$cid],
                'gen_sessions_30d' => $sess30[$cid],
                'insight_sessions' => $insight[$cid],
                'insight_sessions_active_30d' => $insight30[$cid],
                'insight_reports' => $reports[$cid],
                'tools' => array_sum($toolsByStatus[$cid]),
                'tools_published' => (int) ($toolsByStatus[$cid]['published'] ?? 0),
                'tool_runs_30d' => $runs30[$cid],
                'tool_runs_failed_30d' => $runsFailed30[$cid],
                'experts' => $experts[$cid],
                'custom_page_specs' => $customPages[$cid],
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
        $limit = StatsDb::inventoryLimit();
        $now = Carbon::now();
        $since30 = $now->copy()->subDays(30);
        $period = QuotaService::period($now);
        $monthStart = $now->copy()->startOfMonth();
        $data = ['company_id' => $cid, 'summary' => (object) $this->entries([$cid])[$cid]];

        // 本月按场景 / 模型 / 成员（C0 §3.12）。失败次数：小工具运行归 tool，问数报告归 report（用量台账只记成功调用）
        $byScene = [];
        $byModel = [];
        $topUsers = [];
        if ($this->db->has('ai_usage_ledger')) {
            $base = fn () => DB::table('ai_usage_ledger')->where('company_id', $cid)->where('period', $period);
            foreach ($base()->groupBy('scene')->selectRaw('scene, COUNT(*) AS c, COALESCE(SUM(points),0) AS p')->orderBy('scene')->get() as $r) {
                $byScene[(string) $r->scene] = ['scene' => (string) $r->scene, 'calls' => (int) $r->c, 'points' => round((float) $r->p, 4), 'failed' => 0];
            }
            foreach ($base()->groupBy('model')->selectRaw('model, COUNT(*) AS c, COALESCE(SUM(points),0) AS p, COALESCE(SUM(total_tokens),0) AS t')->orderBy('model')->get() as $r) {
                $byModel[] = ['model' => (string) $r->model, 'calls' => (int) $r->c, 'points' => round((float) $r->p, 4), 'tokens' => (int) $r->t];
            }
            foreach ($base()->whereNotNull('user_id')->groupBy('user_id')->selectRaw('user_id, COALESCE(SUM(points),0) AS p')->orderByDesc('p')->limit(10)->get() as $r) {
                $topUsers[] = ['user_id' => (int) $r->user_id, 'points' => round((float) $r->p, 4)];
            }
        }
        foreach (['tool' => 'ai_tool_runs', 'report' => 'ai_reports'] as $scene => $table) {
            if (! $this->db->has($table)) {
                continue;
            }
            $n = (int) DB::table($table)->where('company_id', $cid)->where('status', 'failed')->where('created_at', '>=', $monthStart)->count();
            if ($n > 0) {
                $byScene[$scene] ??= ['scene' => $scene, 'calls' => 0, 'points' => 0.0, 'failed' => 0];
                $byScene[$scene]['failed'] += $n;
            }
        }
        ksort($byScene);
        $data['period'] = $period;
        $data['by_scene'] = array_values($byScene);
        $data['by_model'] = $byModel;
        $data['top_users'] = $topUsers;
        $anyTruncated = false;

        // 小工具：不读 draft / listing（含提示词）
        $tools = [];
        $truncated = false;
        if ($this->db->has('ai_tools')) {
            [$rows, $truncated] = StatsDb::limited(DB::table('ai_tools')->where('company_id', $cid)
                ->select(['id', 'key', 'name', 'category', 'visibility', 'status', 'version', 'source', 'source_key', 'created_by', 'updated_by', 'created_at', 'updated_at'])
                ->orderBy('id'), $limit);
            $toolIds = array_map(fn ($r) => (int) $r->id, $rows);
            $runs = $this->runsByTool($cid, $toolIds, null);
            $runs30 = $this->runsByTool($cid, $toolIds, $since30);
            foreach ($rows as $r) {
                $tools[] = [
                    'id' => (int) $r->id, 'key' => $r->key, 'name' => $r->name, 'category' => $r->category,
                    'visibility' => $r->visibility, 'status' => $r->status, 'version' => (int) $r->version,
                    'source' => $r->source, 'source_key' => $r->source_key,
                    'created_by' => (int) $r->created_by, 'updated_by' => $r->updated_by === null ? null : (int) $r->updated_by,
                    'runs' => $runs[(int) $r->id] ?? 0, 'runs_30d' => $runs30[(int) $r->id] ?? 0,
                    'created_at' => StatsApi::iso($r->created_at), 'updated_at' => StatsApi::iso($r->updated_at),
                ];
            }
        }
        $data['tools'] = $tools;
        $data['tools_truncated'] = $truncated;
        $anyTruncated = $anyTruncated || $truncated;

        // AI 生成会话：不给标题（取自需求原话）、意图、对话、错误原文
        $sessions = [];
        $truncated = false;
        if ($this->db->has('ai_gen_sessions')) {
            [$rows, $truncated] = StatsDb::limited(DB::table('ai_gen_sessions')->where('company_id', $cid)->whereNull('deleted_at')
                ->select(['id', 'user_id', 'stage', 'status', 'domain', 'model', 'created_at', 'updated_at'])
                ->selectRaw('CASE WHEN last_error IS NULL THEN 0 ELSE 1 END AS has_error')
                ->orderByDesc('id'), 20);
            foreach ($rows as $r) {
                $sessions[] = [
                    'id' => (int) $r->id, 'user_id' => (int) $r->user_id, 'stage' => $r->stage, 'status' => $r->status,
                    'domain' => $r->domain, 'model' => $r->model, 'has_error' => (bool) $r->has_error,
                    'duration_s' => $this->seconds($r->created_at, $r->updated_at),
                    'created_at' => StatsApi::iso($r->created_at), 'updated_at' => StatsApi::iso($r->updated_at),
                ];
            }
        }
        $data['gen_sessions'] = $sessions;
        $data['gen_sessions_truncated'] = $truncated; // 只列最近 20 个（C0 §3.12），这里的截断不算进总 truncated

        // 问数会话：不给标题、轮次内容
        $insight = [];
        $truncated = false;
        if ($this->db->has('ai_insight_sessions')) {
            [$rows, $truncated] = StatsDb::limited(DB::table('ai_insight_sessions')->where('company_id', $cid)
                ->select(['id', 'user_id', 'system_app_id', 'turn_count', 'last_active_at', 'created_at'])->orderByDesc('id'), $limit);
            foreach ($rows as $r) {
                $insight[] = [
                    'id' => (int) $r->id, 'user_id' => (int) $r->user_id, 'system_app_id' => (int) $r->system_app_id,
                    'turn_count' => (int) $r->turn_count, 'last_active_at' => StatsApi::iso($r->last_active_at), 'created_at' => StatsApi::iso($r->created_at),
                ];
            }
        }
        $data['insight_sessions'] = $insight;
        $data['insight_sessions_truncated'] = $truncated;
        $anyTruncated = $anyTruncated || $truncated;

        // 问数报告：不给标题、提问、正文、文件路径
        $reports = [];
        $truncated = false;
        if ($this->db->has('ai_reports')) {
            [$rows, $truncated] = StatsDb::limited(DB::table('ai_reports')->where('company_id', $cid)
                ->select(['id', 'user_id', 'system_app_id', 'session_id', 'status', 'duration_ms', 'started_at', 'finished_at', 'created_at'])->orderByDesc('id'), $limit);
            foreach ($rows as $r) {
                $reports[] = [
                    'id' => (int) $r->id, 'user_id' => (int) $r->user_id, 'system_app_id' => (int) $r->system_app_id,
                    'session_id' => $r->session_id === null ? null : (int) $r->session_id, 'status' => $r->status,
                    'duration_ms' => (int) $r->duration_ms, 'started_at' => StatsApi::iso($r->started_at),
                    'finished_at' => StatsApi::iso($r->finished_at), 'created_at' => StatsApi::iso($r->created_at),
                ];
            }
        }
        $data['insight_reports'] = $reports;
        $data['insight_reports_truncated'] = $truncated;
        $anyTruncated = $anyTruncated || $truncated;

        // 企业私有专家：不给人设 / 路由提示 / 知识
        $experts = [];
        $truncated = false;
        if ($this->db->has('ai_experts')) {
            [$rows, $truncated] = StatsDb::limited(DB::table('ai_experts')->where('company_id', $cid)->whereNull('deleted_at')
                ->select(['id', 'code', 'name', 'domain', 'status', 'created_at', 'updated_at'])->orderBy('id'), $limit);
            foreach ($rows as $r) {
                $experts[] = [
                    'id' => (int) $r->id, 'code' => $r->code, 'name' => $r->name, 'domain' => $r->domain, 'status' => $r->status,
                    'created_at' => StatsApi::iso($r->created_at), 'updated_at' => StatsApi::iso($r->updated_at),
                ];
            }
        }
        $data['experts'] = $experts;
        $data['experts_truncated'] = $truncated;
        $anyTruncated = $anyTruncated || $truncated;

        // AI 建系统时判定的自定义页面需求（旧 ai_custom_pages）：不给需求书正文
        $pages = [];
        $truncated = false;
        if ($this->db->has('ai_custom_pages')) {
            [$rows, $truncated] = StatsDb::limited(DB::table('ai_custom_pages')->where('company_id', $cid)
                ->select(['id', 'session_id', 'point_key', 'name', 'status', 'system_app_id', 'column_id', 'page_id', 'attempts', 'created_at', 'updated_at'])
                ->selectRaw('CASE WHEN error IS NULL THEN 0 ELSE 1 END AS has_error')
                ->orderBy('id'), $limit);
            foreach ($rows as $r) {
                $pages[] = [
                    'id' => (int) $r->id, 'session_id' => (int) $r->session_id, 'point_key' => $r->point_key, 'name' => $r->name,
                    'status' => $r->status, 'system_app_id' => $r->system_app_id === null ? null : (int) $r->system_app_id,
                    'column_id' => $r->column_id === null ? null : (int) $r->column_id, 'page_id' => $r->page_id === null ? null : (int) $r->page_id,
                    'attempts' => (int) $r->attempts, 'has_error' => (bool) $r->has_error,
                    'created_at' => StatsApi::iso($r->created_at), 'updated_at' => StatsApi::iso($r->updated_at),
                ];
            }
        }
        $data['custom_page_specs'] = $pages;
        $data['custom_page_specs_truncated'] = $truncated;
        $anyTruncated = $anyTruncated || $truncated;
        $data['truncated'] = $anyTruncated;

        return StatsApi::ok(self::SERVICE, $data);
    }

    /**
     * 小工具定义结构：已发布取当前发布版快照，没发布过取草稿。
     * 只给入参 / 出参的 key、名称、类型、必填、选项数，处理方式只给模式、模型档位、温度、示例 / 知识条数、提示词字数；
     * 工作流只给节点 id / 类型与连线数。提示词、示例、知识正文不给（客户数据正文）。最后再整体按键名打码一遍。
     */
    public function tool(int $cid, int $id): JsonResponse
    {
        return StatsApi::guard(self::SERVICE, fn () => $this->buildTool($cid, $id));
    }

    private function buildTool(int $cid, int $id): JsonResponse
    {
        if (! $this->db->has('ai_tools')) {
            return StatsApi::error('NOT_FOUND', \App\Extensions\Wording::of('小工具不存在'), 404);
        }
        $tool = DB::table('ai_tools')->where('company_id', $cid)->where('id', $id)->first();
        if ($tool === null) {
            return StatsApi::error('NOT_FOUND', \App\Extensions\Wording::of('小工具不存在'), 404);
        }
        $raw = null;
        $from = 'draft';
        if ((int) $tool->version > 0 && $this->db->has('ai_tool_versions')) {
            $def = DB::table('ai_tool_versions')->where('tool_id', $id)->where('version', (int) $tool->version)->value('definition');
            if ($def !== null) {
                $raw = json_decode((string) $def, true);
                $from = 'published';
            }
        }
        if (! is_array($raw)) {
            $raw = json_decode((string) $tool->draft, true);
            $from = 'draft';
        }
        $raw = is_array($raw) ? $raw : [];

        $data = [
            'company_id' => $cid,
            'kind' => 'ai_tool',
            'id' => (string) $tool->id,
            'name' => $tool->name,
            'updated_at' => StatsApi::iso($tool->updated_at),
            'tool' => [
                'id' => (int) $tool->id, 'key' => $tool->key, 'name' => $tool->name, 'category' => $tool->category,
                'visibility' => $tool->visibility, 'status' => $tool->status, 'version' => (int) $tool->version,
                'source' => $tool->source, 'created_at' => StatsApi::iso($tool->created_at), 'updated_at' => StatsApi::iso($tool->updated_at),
            ],
            'definition_from' => $from,
            'definition' => StatsApi::maskSecrets($this->structure($raw)),
        ];

        return StatsApi::ok(self::SERVICE, $data);
    }

    /** @param array<string, mixed> $raw */
    private function structure(array $raw): array
    {
        $params = function ($list): array {
            $out = [];
            foreach (is_array($list) ? $list : [] as $p) {
                if (! is_array($p)) {
                    continue;
                }
                $opts = $p['enum'] ?? $p['options'] ?? null;
                $cols = $p['item'] ?? $p['columns'] ?? null;
                $out[] = [
                    'key' => isset($p['key']) ? (string) $p['key'] : null,
                    'label' => isset($p['label']) ? (string) $p['label'] : null,
                    'type' => isset($p['type']) ? (string) $p['type'] : null,
                    'required' => (bool) ($p['required'] ?? false),
                    'options_count' => is_array($opts) ? count($opts) : 0,
                    'columns_count' => is_array($cols) ? count($cols) : 0,
                ];
            }

            return $out;
        };
        $logic = is_array($raw['logic'] ?? null) ? $raw['logic'] : [];
        $mode = (string) ($logic['mode'] ?? 'prompt');
        $outLogic = [
            'mode' => $mode,
            'model_tier' => isset($logic['model_tier']) ? (string) $logic['model_tier'] : null,
            'temperature' => isset($logic['temperature']) && is_numeric($logic['temperature']) ? (float) $logic['temperature'] : null,
            'ocr_template' => isset($logic['ocr_template']) ? (string) $logic['ocr_template'] : null,
            'examples_count' => is_array($logic['examples'] ?? null) ? count($logic['examples']) : 0,
            'knowledge_count' => is_array($logic['knowledge'] ?? null) ? count($logic['knowledge']) : 0,
            'knowledge_refs_count' => is_array($logic['knowledge_refs'] ?? null) ? count($logic['knowledge_refs']) : 0,
            'system_prompt_chars' => mb_strlen((string) (is_string($logic['system'] ?? null) ? $logic['system'] : '')),
            'template_prompt_chars' => mb_strlen((string) (is_string($logic['template'] ?? null) ? $logic['template'] : '')),
        ];
        if ($mode === 'workflow') {
            $wf = is_array($logic['workflow'] ?? null) ? $logic['workflow'] : [];
            $nodes = [];
            foreach (is_array($wf['nodes'] ?? null) ? $wf['nodes'] : [] as $n) {
                if (is_array($n)) {
                    $nodes[] = ['id' => isset($n['id']) ? (string) $n['id'] : null, 'type' => isset($n['type']) ? (string) $n['type'] : null];
                }
            }
            $outLogic['workflow'] = ['nodes' => $nodes, 'edges_count' => is_array($wf['edges'] ?? null) ? count($wf['edges']) : 0];
        }

        return [
            'inputs' => $params($raw['inputs'] ?? []),
            'outputs' => $params($raw['outputs'] ?? []),
            'dynamic_outputs' => (bool) ($raw['dynamic_outputs'] ?? false),
            'personal_data' => (bool) ($raw['personal_data'] ?? false),
            'logic' => $outLogic,
        ];
    }

    /**
     * @param  list<int>  $toolIds
     * @return array<int, int>
     */
    private function runsByTool(int $cid, array $toolIds, ?Carbon $since): array
    {
        if ($toolIds === [] || ! $this->db->has('ai_tool_runs')) {
            return [];
        }
        $q = DB::table('ai_tool_runs')->where('company_id', $cid)->whereIn('tool_id', $toolIds);
        if ($since !== null) {
            $q->where('created_at', '>=', $since);
        }

        return $q->groupBy('tool_id')->selectRaw('tool_id, COUNT(*) AS c')->pluck('c', 'tool_id')
            ->mapWithKeys(fn ($c, $k) => [(int) $k => (int) $c])->all();
    }

    private function seconds(mixed $from, mixed $to): ?int
    {
        if ($from === null || $to === null) {
            return null;
        }
        try {
            return max(0, (int) Carbon::parse((string) $from)->diffInSeconds(Carbon::parse((string) $to), true));
        } catch (\Throwable) {
            return null;
        }
    }
}
