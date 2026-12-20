<?php

namespace App\Services\Dashboard;

use App\Models\DfFlow;
use App\Models\DfResultTable;
use App\Models\DfResultTableField;
use App\Services\Flow\FieldTypeToMysql;
use App\Services\Flow\FlowOutputDataUnavailableException;
use App\Services\Tenant\TenantDataPlane;
use App\Support\CompanyScope;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 仪表盘可用的数据工厂输出表解析：只认「已启用 + 已发布 + 最近一次成功物化 + 有字段登记」的扁平结果表。
 *
 * 物理表名与列名一律由服务端从 df_result_tables / df_result_table_fields 解析，
 * 调用方（网关 / 前端）只传 flow_id 与 field_code。
 */
final class DashboardOutputTableResolver
{
    /** 物化表内部列，不作为仪表盘字段暴露。 */
    public const INTERNAL_COLUMNS = ['id', 'df_row', 'df_created_at'];

    /** 取最新 N 条时的排序列：先 df_created_at，再 id。 */
    public const ORDER_CREATED_AT = 'df_created_at';

    public const ORDER_ID = 'id';

    public function __construct(
        private readonly TenantDataPlane $dataPlane,
    ) {}

    /**
     * 当前企业 + 当前 app 下、仪表盘可直接接入的数据流。
     *
     * @return list<array{
     *   flow_id: int,
     *   flow_name: string,
     *   dataset_name: string,
     *   table_name: string,
     *   last_update_time: string|null,
     *   status: string,
     *   last_run_status: string|null,
     *   field_count: int
     * }>
     */
    public function listAvailableFlows(int $appId, ?int $companyId, string $keyword = '', int $limit = 200): array
    {
        $flowQuery = DfFlow::query()
            ->where('app_id', $appId)
            ->where('status', 1)
            ->where('publish_status', 1);
        CompanyScope::applyCompany($flowQuery, $companyId);
        $keyword = trim($keyword);
        if ($keyword !== '') {
            $flowQuery->where('flow_name', 'like', '%'.$this->escapeLike($keyword).'%');
        }

        /** @var array<int, DfFlow> $flows */
        $flows = $flowQuery->orderByDesc('id')->limit(max(1, $limit))->get()->all();
        if ($flows === []) {
            return [];
        }

        $flowIds = array_map(static fn (DfFlow $f) => (int) $f->id, $flows);
        $resultTables = $this->latestResultTablesByFlow($appId, $companyId, $flowIds);
        if ($resultTables === []) {
            return [];
        }

        $fieldCounts = $this->fieldCountsByResultTable(array_map(
            static fn (DfResultTable $rt) => (int) $rt->id,
            $resultTables
        ));
        $lastSuccessByFlow = $this->lastSuccessRunByFlow($appId, $companyId, $flowIds);

        $this->dataPlane->configureForCompany($companyId);
        $conn = $this->dataPlane->dataConnection($companyId);

        $out = [];
        foreach ($flows as $flow) {
            $flowId = (int) $flow->id;
            $rt = $resultTables[$flowId] ?? null;
            if ($rt === null) {
                continue;
            }
            $table = trim((string) $rt->table_name);
            if (! $this->isSafeTableName($table)) {
                continue;
            }
            // 「已有最近一次成功物化结果」：登记了物化时间，且物理表仍在。
            $lastUpdate = $this->formatTime($rt->last_update_time);
            if ($lastUpdate === null || ! Schema::connection($conn)->hasTable($table)) {
                continue;
            }
            $fieldCount = $fieldCounts[(int) $rt->id] ?? 0;
            if ($fieldCount <= 0) {
                continue;
            }

            $out[] = [
                'flow_id' => $flowId,
                'flow_name' => trim((string) $flow->flow_name),
                'dataset_name' => trim((string) $rt->dataset_name),
                'table_name' => $table,
                'last_update_time' => $lastSuccessByFlow[$flowId] ?? $lastUpdate,
                'status' => 'ready',
                'last_run_status' => $flow->last_run_status !== null ? (string) $flow->last_run_status : null,
                'field_count' => $fieldCount,
            ];
        }

        return $out;
    }

    /**
     * 解析单个数据流的输出表上下文；已禁用/未发布/无物化/缺表/无字段时抛 FlowOutputDataUnavailableException。
     *
     * @return array{
     *   flow_id: int,
     *   flow_name: string,
     *   dataset_name: string,
     *   connection: string,
     *   table: string,
     *   last_update_time: string|null,
     *   fields: list<array{field_code: string, field_name: string, field_type: string}>,
     *   types: array<string, string>,
     *   has_created_at: bool,
     *   has_id: bool
     * }
     */
    public function resolve(int $appId, int $flowId, ?int $companyId): array
    {
        try {
            $flow = CompanyScope::findFlowOrFail($appId, $flowId, $companyId);
        } catch (ModelNotFoundException) {
            throw new FlowOutputDataUnavailableException('数据流不存在或不属于当前应用');
        }

        if ((int) ($flow->status ?? 0) !== 1) {
            throw new FlowOutputDataUnavailableException('数据流已禁用，仪表盘暂不能读取');
        }
        if ((int) ($flow->publish_status ?? 0) !== 1) {
            throw new FlowOutputDataUnavailableException('数据流尚未发布，仪表盘暂不能接入');
        }

        $rt = $this->latestResultTablesByFlow($appId, $companyId, [$flowId])[$flowId] ?? null;
        if ($rt === null) {
            throw new FlowOutputDataUnavailableException('数据流暂无输出数据，请先更新数据后再接入仪表盘');
        }

        $table = trim((string) $rt->table_name);
        if (! $this->isSafeTableName($table)) {
            throw new FlowOutputDataUnavailableException('数据流输出表名非法');
        }

        $lastUpdate = $this->formatTime($rt->last_update_time);
        if ($lastUpdate === null) {
            throw new FlowOutputDataUnavailableException('数据流还没有成功的物化结果，请先更新数据');
        }

        $this->dataPlane->configureForCompany($companyId);
        $conn = $this->dataPlane->dataConnection($companyId);
        if (! Schema::connection($conn)->hasTable($table)) {
            throw new FlowOutputDataUnavailableException('数据流输出表不存在，请先更新数据');
        }

        $fields = $this->loadFields((int) $rt->id, $conn, $table);
        if ($fields === []) {
            // 老版本整行 JSON（df_row）结果表没有列登记，无法服务端筛选/排序，一期不接。
            throw new FlowOutputDataUnavailableException('数据流输出表缺少字段登记，请重新发布数据流后再接入仪表盘');
        }

        $types = [];
        foreach ($fields as $field) {
            $types[$field['field_code']] = $field['field_type'];
        }

        $lastSuccess = $this->lastSuccessRunByFlow($appId, $companyId, [$flowId])[$flowId] ?? null;

        return [
            'flow_id' => $flowId,
            'flow_name' => trim((string) $flow->flow_name),
            'dataset_name' => trim((string) $rt->dataset_name),
            'connection' => $conn,
            'table' => $table,
            'last_update_time' => $lastSuccess ?? $lastUpdate,
            'fields' => $fields,
            'types' => $types,
            'has_created_at' => Schema::connection($conn)->hasColumn($table, self::ORDER_CREATED_AT),
            'has_id' => Schema::connection($conn)->hasColumn($table, self::ORDER_ID),
        ];
    }

    /**
     * @param  list<int>  $flowIds
     * @return array<int, DfResultTable> flow_id => 最新一条启用的结果表登记
     */
    private function latestResultTablesByFlow(int $appId, ?int $companyId, array $flowIds): array
    {
        if ($flowIds === []) {
            return [];
        }
        $q = DfResultTable::query()
            ->where('app_id', $appId)
            ->whereIn('flow_id', $flowIds)
            ->where('status', 1);
        CompanyScope::applyCompany($q, $companyId);

        $byFlow = [];
        foreach ($q->orderBy('id')->get() as $rt) {
            // 同一 flow 多条登记时以 id 最大（最新）的为准
            $byFlow[(int) $rt->flow_id] = $rt;
        }

        return $byFlow;
    }

    /**
     * @param  list<int>  $resultTableIds
     * @return array<int, int>
     */
    private function fieldCountsByResultTable(array $resultTableIds): array
    {
        if ($resultTableIds === []) {
            return [];
        }

        return DfResultTableField::query()
            ->whereIn('result_table_id', $resultTableIds)
            ->whereNotIn('field_code', self::INTERNAL_COLUMNS)
            ->selectRaw('result_table_id, COUNT(*) as c')
            ->groupBy('result_table_id')
            ->pluck('c', 'result_table_id')
            ->map(static fn ($v) => (int) $v)
            ->all();
    }

    /**
     * @param  list<int>  $flowIds
     * @return array<int, string>
     */
    private function lastSuccessRunByFlow(int $appId, ?int $companyId, array $flowIds): array
    {
        if ($flowIds === []) {
            return [];
        }
        $q = DB::table('df_flow_runs')
            ->selectRaw('flow_id, MAX(end_time) as last_success_end')
            ->where('app_id', $appId)
            ->whereIn('flow_id', $flowIds)
            ->where('status', 'success')
            ->whereNotNull('end_time')
            ->groupBy('flow_id');
        if ($companyId !== null && $companyId > 0) {
            $q->where('company_id', $companyId);
        }

        $out = [];
        foreach ($q->get() as $row) {
            $formatted = $this->formatTime($row->last_success_end ?? null);
            if ($formatted !== null) {
                $out[(int) $row->flow_id] = $formatted;
            }
        }

        return $out;
    }

    /**
     * 字段白名单：登记表里存在、物理列也存在、且不是内部列。
     *
     * @return list<array{field_code: string, field_name: string, field_type: string}>
     */
    private function loadFields(int $resultTableId, string $conn, string $table): array
    {
        $rows = DfResultTableField::query()
            ->where('result_table_id', $resultTableId)
            ->orderBy('sort_no')
            ->orderBy('id')
            ->get(['field_code', 'field_name', 'field_type']);

        $out = [];
        $seen = [];
        foreach ($rows as $row) {
            $code = trim((string) $row->field_code);
            if ($code === '' || isset($seen[$code]) || in_array($code, self::INTERNAL_COLUMNS, true)) {
                continue;
            }
            if (! $this->isSafeColumn($code) || ! Schema::connection($conn)->hasColumn($table, $code)) {
                continue;
            }
            $seen[$code] = true;
            $name = trim((string) $row->field_name);
            $out[] = [
                'field_code' => $code,
                'field_name' => $name !== '' ? $name : $code,
                'field_type' => FieldTypeToMysql::normalize((string) $row->field_type),
            ];
        }

        return $out;
    }

    public function isSafeTableName(string $table): bool
    {
        return preg_match('/^df_rt_[A-Za-z0-9_]+$/', $table) === 1;
    }

    public function isSafeColumn(string $column): bool
    {
        return preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $column) === 1;
    }

    private function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }

    private function formatTime(mixed $raw): ?string
    {
        if ($raw instanceof \DateTimeInterface) {
            return $raw->format('Y-m-d H:i:s');
        }
        if (is_string($raw) && trim($raw) !== '') {
            return trim($raw);
        }

        return null;
    }
}
