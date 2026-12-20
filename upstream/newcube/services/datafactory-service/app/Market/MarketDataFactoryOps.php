<?php

namespace App\Market;

use App\Services\Audit\DataFactoryAuditLogger;
use App\Services\DataFactory\FlowScheduleService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * jdy2-market: MG —— 应用市场（installer-service）对数据工厂的三件事（overlay 新增文件，M3 §3.5 E4、§5.2「数据工厂：定时运行」）：
 *
 *   1. deleteSources：卸载 / 安装回滚时删掉市场安装登记的数据源。只删 installer 给的 id，不按名字、编码去猜；
 *      还有数据流的输入节点在用就整批拒绝（409，列出引用方），一个都不删——先删流、再删源是 installer 的顺序。
 *      删法和上游删文件数据源一样是软删（status=0，连同对象、字段）：上游按 (企业, 应用, 编码) 重新登记数据源时
 *      会把 status 置回 1，重装同一个包不会撞唯一索引；数据也还在，误删能找回。
 *   2. suspendFlows / resumeFlows：授权到期停掉数据流定时、续费还原。只动 df_flow_schedules.is_enabled / next_run_at，
 *      不动流本身（看板照常能看停在那一刻的数据，M3 §5.2）。被停的流登记在 df_market_suspensions：
 *        - 原来就关着定时的流不登记、不返回，resume 也不会打开它（「只恢复被市场停掉的」）；
 *        - 重复 suspend 从登记表原样返回同一份清单（installer 丢了第一次的回包也能拿到）；
 *        - resume 以登记表为准，没登记的跳过；重复 resume 什么都不做。
 *   3. listApps：按 app_id（可多个）列出本企业的流和数据源（含字段），installer 导出 / 卸载核对用；
 *   4. flowOutput：数据流输出字段与结果表名；deleteFlows：删数据流（卸载、回滚）。
 *
 * 企业一律来自可信头（MarketInternalToken 中间件写进 request attributes），这里所有查询都带 company_id 条件：
 * 别家企业的 id 传进来等同于不存在（归到 missing，不区分「不存在」和「不是你的」，免得被拿来探测）。
 */
class MarketDataFactoryOps
{
    public const MAX_IDS = 500;

    public const DELETE_FLOW_BINDING = 'jdy2.market.df.delete_flow';

    public function __construct(private readonly FlowScheduleService $schedules) {}

    /**
     * @param  list<int>  $sourceIds
     * @return array{ok: bool, deleted?: list<int>, already_deleted?: list<int>, missing?: list<int>, references?: list<array<string, mixed>>}
     */
    public function deleteSources(int $companyId, int $operatorId, array $sourceIds): array
    {
        $sourceIds = array_values(array_unique(array_map('intval', $sourceIds)));
        $rows = DB::table('df_data_sources')->where('company_id', $companyId)->whereIn('id', $sourceIds)->get(['id', 'app_id', 'source_code', 'source_type', 'status']);
        $found = $rows->pluck('id')->map(fn ($v) => (int) $v)->all();
        $missing = array_values(array_diff($sourceIds, $found));
        $already = $rows->filter(fn ($r) => (int) $r->status !== 1)->pluck('id')->map(fn ($v) => (int) $v)->values()->all();
        $active = $rows->filter(fn ($r) => (int) $r->status === 1)->values();
        $activeIds = $active->pluck('id')->map(fn ($v) => (int) $v)->all();

        if ($activeIds !== []) {
            // 上游删数据流是硬删输入节点配置（FlowDeleteService），所以这里查到的每一行都是还活着的流在用
            $refs = DB::table('df_node_input_config as c')
                ->join('df_flows as f', 'f.id', '=', 'c.flow_id')
                ->whereIn('c.data_source_id', $activeIds)
                ->select(['c.data_source_id', 'f.id as flow_id', 'f.flow_name', 'f.app_id'])
                ->distinct()->orderBy('c.data_source_id')->orderBy('f.id')->get();
            if ($refs->isNotEmpty()) {
                return ['ok' => false, 'references' => $refs->map(fn ($r) => [
                    'source_id' => (int) $r->data_source_id,
                    'flow_id' => (int) $r->flow_id,
                    'flow_name' => (string) $r->flow_name,
                    'app_id' => (int) $r->app_id,
                ])->all()];
            }

            DB::transaction(function () use ($activeIds, $operatorId): void {
                $now = Carbon::now();
                DB::table('df_data_source_fields')->whereIn('data_source_id', $activeIds)->update(['status' => 0, 'updated_at' => $now]);
                DB::table('df_data_source_objects')->whereIn('data_source_id', $activeIds)->update(['status' => 0, 'updated_at' => $now]);
                DB::table('df_data_sources')->whereIn('id', $activeIds)->update(['status' => 0, 'updated_by' => $operatorId ?: null, 'updated_at' => $now]);
            });
            foreach ($active as $r) {
                $this->audit((int) $r->app_id, 'market.datasource.delete', 'data_source', (int) $r->id, $operatorId, [
                    'company_id' => $companyId, 'source_code' => (string) $r->source_code, 'source_type' => (string) $r->source_type,
                ]);
            }
        }

        sort($activeIds);
        sort($already);
        sort($missing);

        return ['ok' => true, 'deleted' => $activeIds, 'already_deleted' => $already, 'missing' => $missing];
    }

    /**
     * @param  list<int>|null  $flowIds
     * @return array{suspended: list<array<string, mixed>>, skipped: list<array<string, mixed>>, missing: list<int>}
     */
    public function suspendFlows(int $companyId, int $operatorId, ?int $appId, ?array $flowIds): array
    {
        $q = DB::table('df_flows')->where('company_id', $companyId);
        if ($appId !== null) {
            $q->where('app_id', $appId);
        }
        if ($flowIds !== null) {
            $flowIds = array_values(array_unique(array_map('intval', $flowIds)));
            $q->whereIn('id', $flowIds);
        }
        $flows = $q->orderBy('id')->get(['id', 'app_id']);
        $ids = $flows->pluck('id')->map(fn ($v) => (int) $v)->all();
        $missing = $flowIds === null ? [] : array_values(array_diff($flowIds, $ids));

        $suspended = [];
        $skipped = [];
        DB::transaction(function () use ($companyId, $operatorId, $flows, $ids, &$suspended, &$skipped): void {
            $schedules = DB::table('df_flow_schedules')->whereIn('flow_id', $ids ?: [0])->lockForUpdate()->get()->keyBy(fn ($r) => (int) $r->flow_id);
            $marks = DB::table('df_market_suspensions')->where('company_id', $companyId)->whereIn('flow_id', $ids ?: [0])->get()->keyBy(fn ($r) => (int) $r->flow_id);
            $now = Carbon::now();
            foreach ($flows as $f) {
                $fid = (int) $f->id;
                $sch = $schedules->get($fid);
                $mark = $marks->get($fid);
                if ($mark !== null) {
                    // 重放：已经被市场停过。万一有人又把定时打开了（理论上网关在只读期拦着设计入口），再关一次。
                    if ($sch !== null && (int) $sch->is_enabled === 1) {
                        DB::table('df_flow_schedules')->where('id', $sch->id)->update(['is_enabled' => 0, 'next_run_at' => null, 'updated_at' => $now]);
                    }
                    $suspended[] = ['id' => $fid, 'flow_id' => $fid, 'app_id' => (int) $f->app_id, 'prev_state' => (string) $mark->prev_state];

                    continue;
                }
                if ($sch === null || (int) $sch->is_enabled !== 1) {
                    // 原来就没开定时：不登记、不返回到 suspended，resume 时自然不会打开它
                    $skipped[] = ['flow_id' => $fid, 'state' => $sch === null ? 'no_schedule' : 'disabled'];

                    continue;
                }
                DB::table('df_flow_schedules')->where('id', $sch->id)->update([
                    'is_enabled' => 0, 'next_run_at' => null, 'updated_by' => $operatorId ?: null, 'updated_at' => $now,
                ]);
                DB::table('df_market_suspensions')->insert([
                    'company_id' => $companyId, 'app_id' => (int) $f->app_id, 'flow_id' => $fid, 'prev_state' => 'enabled',
                    'operator_id' => $operatorId, 'created_at' => $now, 'updated_at' => $now,
                ]);
                $suspended[] = ['id' => $fid, 'flow_id' => $fid, 'app_id' => (int) $f->app_id, 'prev_state' => 'enabled'];
            }
        });
        foreach ($suspended as $s) {
            $this->audit($s['app_id'], 'market.flow.schedule.suspend', 'flow', $s['flow_id'], $operatorId, ['company_id' => $companyId]);
        }

        return ['suspended' => $suspended, 'skipped' => $skipped, 'missing' => $missing];
    }

    /**
     * @param  list<int>  $flowIds  installer 存下的 suspended 清单里的 flow_id；还原到的状态以登记表为准
     * @return array{resumed: list<array<string, mixed>>, skipped: list<array<string, mixed>>}
     */
    public function resumeFlows(int $companyId, int $operatorId, array $flowIds): array
    {
        $flowIds = array_values(array_unique(array_map('intval', $flowIds)));
        $resumed = [];
        $skipped = [];
        DB::transaction(function () use ($companyId, $operatorId, $flowIds, &$resumed, &$skipped): void {
            $marks = DB::table('df_market_suspensions')->where('company_id', $companyId)->whereIn('flow_id', $flowIds ?: [0])->lockForUpdate()->get()->keyBy(fn ($r) => (int) $r->flow_id);
            $now = Carbon::now();
            foreach ($flowIds as $fid) {
                $mark = $marks->get($fid);
                if ($mark === null) {
                    // 没被市场停过（或者已经还原过）：不动，重复 resume 落在这里
                    $skipped[] = ['flow_id' => $fid, 'reason' => 'not_suspended_by_market'];

                    continue;
                }
                $flowOk = DB::table('df_flows')->where('id', $fid)->where('company_id', $companyId)->exists();
                $sch = $flowOk ? DB::table('df_flow_schedules')->where('flow_id', $fid)->first() : null;
                if ($sch === null) {
                    // 流或定时规则在停用期间被删了：没什么可还原的，登记也清掉
                    DB::table('df_market_suspensions')->where('id', $mark->id)->delete();
                    $skipped[] = ['flow_id' => $fid, 'reason' => 'schedule_gone'];

                    continue;
                }
                if ((string) $mark->prev_state === 'enabled' && (int) $sch->is_enabled !== 1) {
                    DB::table('df_flow_schedules')->where('id', $sch->id)->update([
                        'is_enabled' => 1,
                        'next_run_at' => $this->nextRunAt($sch),
                        'updated_by' => $operatorId ?: null,
                        'updated_at' => $now,
                    ]);
                }
                DB::table('df_market_suspensions')->where('id', $mark->id)->delete();
                $resumed[] = ['id' => $fid, 'flow_id' => $fid, 'app_id' => (int) $mark->app_id, 'state' => (string) $mark->prev_state];
            }
        });
        foreach ($resumed as $r) {
            $this->audit($r['app_id'], 'market.flow.schedule.resume', 'flow', $r['flow_id'], $operatorId, ['company_id' => $companyId]);
        }

        return ['resumed' => $resumed, 'skipped' => $skipped];
    }

    /**
     * 按应用列出本企业的流和数据源（kit DataFactoryPort::listDataSources / listFlows 的原始数据）。
     * 可以一次给多个 app_id：数据工厂有两种 app_id 约定（系统 id、ai-service 固定的 data_factory_app_id，04 §2.2），installer 两个都传。
     *
     * @param  list<int>  $appIds
     * @return array{flows: list<array<string, mixed>>, data_sources: list<array<string, mixed>>}
     */
    public function listApps(int $companyId, array $appIds): array
    {
        $appIds = array_values(array_unique(array_map('intval', $appIds)));
        $flows = DB::table('df_flows as f')
            ->leftJoin('df_flow_schedules as s', 's.flow_id', '=', 'f.id')
            ->leftJoin('df_market_suspensions as m', function ($j) use ($companyId) {
                $j->on('m.flow_id', '=', 'f.id')->where('m.company_id', '=', $companyId);
            })
            ->where('f.company_id', $companyId)->whereIn('f.app_id', $appIds)
            ->orderBy('f.id')
            ->get(['f.id', 'f.app_id', 'f.flow_code', 'f.flow_name', 'f.status', 's.is_enabled', 'm.id as mark_id']);
        $sources = DB::table('df_data_sources')->where('company_id', $companyId)->whereIn('app_id', $appIds)->orderBy('id')
            ->get(['id', 'app_id', 'source_code', 'source_name', 'source_type', 'status', 'config_json']);
        $fieldsBySource = [];
        if ($sources->isNotEmpty()) {
            $rows = DB::table('df_data_source_fields')->whereIn('data_source_id', $sources->pluck('id')->all())->where('status', 1)
                ->orderBy('data_source_id')->orderBy('sort_no')->orderBy('id')->get(['data_source_id', 'field_code', 'field_name', 'field_type']);
            foreach ($rows as $r) {
                $fieldsBySource[(int) $r->data_source_id][] = [
                    'field_code' => (string) $r->field_code, 'field_name' => (string) ($r->field_name ?? ''), 'field_type' => (string) ($r->field_type ?? ''),
                ];
            }
        }

        return [
            'flows' => $flows->map(fn ($r) => [
                'id' => (int) $r->id,
                'app_id' => (int) $r->app_id,
                'flow_code' => (string) $r->flow_code,
                'flow_name' => (string) $r->flow_name,
                'status' => (int) $r->status,
                'schedule_enabled' => (int) ($r->is_enabled ?? 0) === 1,
                'market_suspended' => $r->mark_id !== null,
            ])->all(),
            'data_sources' => $sources->map(function ($r) use ($fieldsBySource) {
                $cfg = json_decode((string) ($r->config_json ?? ''), true);
                $cfg = is_array($cfg) ? $cfg : [];

                return [
                    'id' => (int) $r->id,
                    'app_id' => (int) $r->app_id,
                    'source_code' => (string) $r->source_code,
                    'source_name' => (string) $r->source_name,
                    'dataset_name' => (string) $r->source_name,
                    'menu_name' => (string) ($cfg['menu_name'] ?? ''),
                    'system_id' => isset($cfg['system_id']) ? (int) $cfg['system_id'] : null,
                    'column_id' => isset($cfg['column_id']) ? (int) $cfg['column_id'] : null,
                    'source_type' => (string) $r->source_type,
                    'status' => (int) $r->status,
                    'fields' => $fieldsBySource[(int) $r->id] ?? [],
                ];
            })->all(),
        ];
    }

    /** 兼容旧名：单个应用 */
    public function listApp(int $companyId, int $appId): array
    {
        return $this->listApps($companyId, [$appId]);
    }

    /**
     * source_code（cube_<sys>_<col>）→ 本企业、这个应用下的数据源 id。找不到的原样放进第二个返回值。
     *
     * @param  list<string>  $codes
     * @return array{0: list<int>, 1: list<string>}
     */
    public function sourceIdsByCode(int $companyId, int $appId, array $codes): array
    {
        $codes = array_values(array_unique(array_map('strval', $codes)));
        $map = DB::table('df_data_sources')->where('company_id', $companyId)->where('app_id', $appId)->whereIn('source_code', $codes)
            ->pluck('id', 'source_code')->all();

        return [array_values(array_map('intval', $map)), array_values(array_diff($codes, array_keys($map)))];
    }

    /**
     * 数据流的输出字段与结果表名（kit DataFactoryPort::flowFields / flowTable）。
     * 字段取发布时登记的最新一张结果表（df_result_tables + df_result_table_fields），fieldId = field_code（看板绑定用的就是它）；
     * 不要求已经物化——看板绑定在安装时做，那时数据流可能还没跑过。materialized 表示最近一次物化有没有成功写过。
     *
     * @return array{flow_id: int, app_id: int, fields: list<array{fieldId: string, fieldName: string, fieldType: string}>, table: ?string, materialized: bool}|null
     */
    public function flowOutput(int $companyId, int $flowId): ?array
    {
        $flow = DB::table('df_flows')->where('id', $flowId)->where('company_id', $companyId)->first(['id', 'app_id']);
        if ($flow === null) {
            return null;
        }
        $rt = DB::table('df_result_tables')->where('flow_id', $flowId)->where('company_id', $companyId)->where('status', 1)
            ->orderByDesc('id')->first();
        $fields = [];
        if ($rt !== null) {
            $seen = [];
            $rows = DB::table('df_result_table_fields')->where('result_table_id', $rt->id)->orderBy('sort_no')->orderBy('id')
                ->get(['field_code', 'field_name', 'field_type']);
            foreach ($rows as $r) {
                $code = trim((string) $r->field_code);
                // 和看板取数一样排除内部列（DashboardOutputTableResolver::INTERNAL_COLUMNS）
                if ($code === '' || isset($seen[$code]) || in_array($code, ['id', 'df_row', 'df_created_at'], true)) {
                    continue;
                }
                $seen[$code] = true;
                $name = trim((string) ($r->field_name ?? ''));
                $fields[] = ['fieldId' => $code, 'fieldName' => $name !== '' ? $name : $code, 'fieldType' => (string) ($r->field_type ?? '')];
            }
        }

        return [
            'flow_id' => (int) $flow->id,
            'app_id' => (int) $flow->app_id,
            'fields' => $fields,
            'table' => $rt !== null && trim((string) $rt->table_name) !== '' ? (string) $rt->table_name : null,
            'materialized' => $rt !== null && ($rt->last_update_time ?? null) !== null,
        ];
    }

    /**
     * 删数据流（卸载、安装回滚；kit DataFactoryPort::deleteFlow）。只删本企业、这个应用下给定 id 的流，
     * 走上游 FlowDeleteService（画布、节点配置、运行记录、定时、结果表登记一起删，按参数删物理结果表），市场停用登记一并清掉。
     *
     * @param  list<int>  $flowIds
     * @return array{deleted: list<int>, missing: list<int>}
     */
    public function deleteFlows(int $companyId, int $operatorId, int $appId, array $flowIds, bool $dropTables): array
    {
        $flowIds = array_values(array_unique(array_map('intval', $flowIds)));
        $own = DB::table('df_flows')->where('company_id', $companyId)->where('app_id', $appId)->whereIn('id', $flowIds)
            ->pluck('id')->map(fn ($v) => (int) $v)->all();
        // 上游 FlowDeleteService 是 final 类：经容器键取一个可替换的删除函数（测试里换成桩），缺省就是调上游
        $delete = app()->bound(self::DELETE_FLOW_BINDING)
            ? app(self::DELETE_FLOW_BINDING)
            : static fn (int $app, int $fid, int $cid, ?int $op, bool $drop) => app(\App\Services\Flow\FlowDeleteService::class)->delete($app, $fid, $cid, $op, $drop, null);
        $deleted = [];
        foreach ($own as $fid) {
            $delete($appId, $fid, $companyId, $operatorId ?: null, $dropTables);
            DB::table('df_market_suspensions')->where('company_id', $companyId)->where('flow_id', $fid)->delete();
            $deleted[] = $fid;
        }
        sort($deleted);

        return ['deleted' => $deleted, 'missing' => array_values(array_diff($flowIds, $own))];
    }

    /** 还原时按原来的频率从「现在」重新算下次时间（停用期间错过的不补跑） */
    private function nextRunAt(object $sch): Carbon
    {
        try {
            $next = $this->schedules->computeNextRunAt(true, $sch->preset_key ?? null, $sch->cron_expression ?? null, Carbon::now());
            if ($next !== null) {
                return $next;
            }
        } catch (\Throwable $e) {
            Log::warning('jdy2.market.df.next_run_at_failed', ['schedule_id' => (int) $sch->id, 'error' => $e->getMessage()]);
        }

        return Carbon::now()->addMinutes(5);
    }

    /** 审计写不进去不影响主流程（上游审计表 / Mongo 不可用时照样完成停用、还原） */
    private function audit(int $appId, string $action, string $type, int $id, int $operatorId, array $detail): void
    {
        try {
            app(DataFactoryAuditLogger::class)->log($appId, $action, $type, $id, null, $operatorId ?: null, null, $detail);
        } catch (\Throwable $e) {
            Log::info('jdy2.market.df.audit_skipped', ['action' => $action, 'id' => $id, 'error' => $e->getMessage()]);
        }
    }
}
