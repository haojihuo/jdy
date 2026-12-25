<?php

namespace App\TryRun;

use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/** 数据流在公共库里的表。写死的名单；审计记录（df_data_factory_audit_logs）留着不删。以后加表要在这里补上。 */
final class Tables
{
    /** 先停定时，再从明细删到主表 */
    public const BY_COMPANY = [
        'df_flow_schedules', 'df_market_suspensions', 'df_flow_runs', 'df_flow_edges', 'df_node_aggregate_config', 'df_node_filter_config', 'df_node_input_config',
        'df_node_join_config', 'df_node_output_config', 'df_flow_nodes', 'df_result_table_fields', 'df_result_tables', 'df_flows', 'df_datasets',
        'df_external_connections', 'df_file_import_columns', 'df_file_import_jobs', 'df_data_source_fields', 'df_data_source_objects', 'df_data_sources',
    ];

    /** 平台存节点设置时不填企业号（线上一直是空的），只按企业号删会漏，还会被外键挡住主表。所以这几张再按「流程是这一家的、企业号是空的」删一遍 */
    private const BY_FLOW = [
        'df_flow_schedules', 'df_flow_runs', 'df_flow_edges', 'df_node_aggregate_config', 'df_node_filter_config', 'df_node_input_config',
        'df_node_join_config', 'df_node_output_config', 'df_flow_nodes', 'df_result_tables',
    ];

    /** @return array<string, int> */
    public static function delete(int $companyId): array
    {
        try {
            return self::each($companyId, static fn (Builder $q): int => $q->delete());
        } catch (QueryException $e) {
            throw Blocked::from($e, static fn (string $t): ?Builder => self::own($t, $companyId)) ?? $e;   // 要赶在整批退回之前数：这时自己的明细已经删掉，还指着的就是别处的
        }
    }

    /** 这张表里属于这一间的行，和 each() 删的是同一批；不归这里删的表回 null */
    private static function own(string $t, int $companyId): ?Builder
    {
        $flows = static fn (): Builder => DB::table('df_flows')->where('company_id', $companyId)->select('id');

        return match (true) {
            $t === 'df_flow_run_logs' => DB::table($t)->whereIn('flow_id', $flows()),
            $t === 'df_dataset_fields' => DB::table($t)->whereIn('dataset_id', DB::table('df_datasets')->where('company_id', $companyId)->select('id')),
            in_array($t, self::BY_FLOW, true) => DB::table($t)->where(static fn (Builder $q) => $q->where('company_id', $companyId)
                ->orWhere(static fn (Builder $w) => $w->whereNull('company_id')->whereIn('flow_id', $flows()))),
            in_array($t, self::BY_COMPANY, true) => DB::table($t)->where('company_id', $companyId),
            default => null,
        };
    }

    /** @return array<string, int> 只列还有剩的 */
    public static function count(int $companyId): array
    {
        return array_filter(self::each($companyId, static fn (Builder $q): int => $q->count()));
    }

    /** @param Closure(Builder): int $do @return array<string, int> */
    private static function each(int $companyId, Closure $do): array
    {
        $flows = DB::table('df_flows')->where('company_id', $companyId)->pluck('id')->all();
        // 这两张没有企业号，靠主表认，所以要在主表之前
        $out = [
            'df_flow_run_logs' => $do(DB::table('df_flow_run_logs')->whereIn('flow_id', $flows)),
            'df_dataset_fields' => $do(DB::table('df_dataset_fields')->whereIn('dataset_id', DB::table('df_datasets')->where('company_id', $companyId)->select('id'))),
        ];
        foreach (self::BY_COMPANY as $t) {
            $out[$t] = $do(DB::table($t)->where('company_id', $companyId));
            if ($flows !== [] && in_array($t, self::BY_FLOW, true)) {
                $out[$t] += $do(DB::table($t)->whereIn('flow_id', $flows)->whereNull('company_id'));
            }
        }

        return $out;
    }
}
