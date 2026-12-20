<?php

namespace App\Services\Flow;

use App\Models\DfResultTable;
use App\Models\DfResultTableField;
use App\Services\Tenant\TenantDataPlane;
use App\Support\CompanyScope;
use Illuminate\Support\Facades\Schema;

/**
 * Paginated read of a flow's materialized result table (tenant data plane).
 * Table name is resolved from df_result_tables; clients never pass it.
 */
final class FlowOutputDataService
{
    public const UNAVAILABLE_MESSAGE = "\u{6682}\u{65E0}\u{8F93}\u{51FA}\u{6570}\u{636E}\u{FF0C}\u{8BF7}\u{5148}\u{4FDD}\u{5B58}\u{5E76}\u{66F4}\u{65B0}\u{6570}\u{636E}";

    /** @var list<string> */
    private const SKIP_CODES = ['df_row', 'df_created_at', 'id'];

    public function __construct(
        private readonly TenantDataPlane $dataPlane,
    ) {}

    /**
     * @return array{
     *     dataset_name: string,
     *     table_name: string,
     *     last_update_time: string|null,
     *     columns: list<array{code: string, name: string, type: string}>,
     *     rows: list<array<string, mixed>>,
     *     pagination: array{current_page: int, per_page: int, total: int, last_page: int}
     * }
     */
    public function page(int $appId, int $flowId, ?int $companyId, int $page, int $perPage): array
    {
        CompanyScope::findFlowOrFail($appId, $flowId, $companyId);

        $q = DfResultTable::query()
            ->where('app_id', $appId)
            ->where('flow_id', $flowId)
            ->where('status', 1);
        CompanyScope::applyCompany($q, $companyId);
        /** @var DfResultTable|null $rt */
        $rt = $q->orderByDesc('id')->first();
        if ($rt === null) {
            throw new FlowOutputDataUnavailableException(self::UNAVAILABLE_MESSAGE);
        }

        $table = trim((string) $rt->table_name);
        $this->assertSafeTableName($table);

        $this->dataPlane->configureForCompany($companyId);
        $conn = $this->dataPlane->dataConnection($companyId);
        if (! Schema::connection($conn)->hasTable($table)) {
            throw new FlowOutputDataUnavailableException(self::UNAVAILABLE_MESSAGE);
        }

        $registryCols = $this->loadRegistryColumns((int) $rt->id, $conn, $table);
        $db = $this->dataPlane->db($companyId);
        $total = (int) $db->table($table)->count();
        $lastPage = max(1, (int) ceil($total / max(1, $perPage)));
        $page = max(1, min($page, $lastPage));

        $query = $db->table($table);
        if (Schema::connection($conn)->hasColumn($table, 'id')) {
            $query->orderBy('id');
        } elseif (Schema::connection($conn)->hasColumn($table, 'df_created_at')) {
            $query->orderBy('df_created_at');
        }

        $rawRows = $query
            ->offset(($page - 1) * $perPage)
            ->limit($perPage)
            ->get();

        if ($registryCols !== []) {
            $columns = $registryCols;
            $rows = $this->mapStructuredRows($rawRows, $columns);
        } else {
            [$columns, $rows] = $this->mapJsonRows($rawRows, $conn, $table);
        }

        $last = $rt->last_update_time;
        $lastStr = $last instanceof \DateTimeInterface
            ? $last->format('Y-m-d H:i:s')
            : (is_string($last) && $last !== '' ? $last : null);

        return [
            'dataset_name' => trim((string) $rt->dataset_name),
            'table_name' => $table,
            'last_update_time' => $lastStr,
            'columns' => $columns,
            'rows' => $rows,
            'pagination' => [
                'current_page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'last_page' => $lastPage,
            ],
        ];
    }

    /**
     * @return list<array{code: string, name: string, type: string}>
     */
    private function loadRegistryColumns(int $resultTableId, string $conn, string $table): array
    {
        $fields = DfResultTableField::query()
            ->where('result_table_id', $resultTableId)
            ->orderBy('sort_no')
            ->orderBy('id')
            ->get(['field_code', 'field_name', 'field_type']);

        $usedNames = [];
        $out = [];
        foreach ($fields as $f) {
            $code = trim((string) $f->field_code);
            if ($code === '' || in_array($code, self::SKIP_CODES, true)) {
                continue;
            }
            if (! $this->isSafeColumn($code)) {
                continue;
            }
            if (! Schema::connection($conn)->hasColumn($table, $code)) {
                continue;
            }
            $name = trim((string) $f->field_name);
            if ($name === '') {
                $name = $code;
            }
            if (isset($usedNames[$name])) {
                $name = $name.' ('.$code.')';
            }
            $usedNames[$name] = true;
            $out[] = [
                'code' => $code,
                'name' => $name,
                'type' => FieldTypeToMysql::normalize((string) $f->field_type),
            ];
        }

        return $out;
    }

    /**
     * @param  \Illuminate\Support\Collection<int, stdClass|object>  $rawRows
     * @param  list<array{code: string, name: string, type: string}>  $columns
     * @return list<array<string, mixed>>
     */
    private function mapStructuredRows($rawRows, array $columns): array
    {
        $rows = [];
        foreach ($rawRows as $raw) {
            $arr = (array) $raw;
            $line = [];
            foreach ($columns as $col) {
                $line[$col['name']] = $arr[$col['code']] ?? null;
            }
            $rows[] = $line;
        }

        return $rows;
    }

    /**
     * @param  \Illuminate\Support\Collection<int, stdClass|object>  $rawRows
     * @return array{0: list<array{code: string, name: string, type: string}>, 1: list<array<string, mixed>>}
     */
    private function mapJsonRows($rawRows, string $conn, string $table): array
    {
        if (! Schema::connection($conn)->hasColumn($table, 'df_row')) {
            return [[], []];
        }

        $decoded = [];
        $keyOrder = [];
        foreach ($rawRows as $raw) {
            $arr = (array) $raw;
            $json = json_decode((string) ($arr['df_row'] ?? ''), true);
            if (! is_array($json)) {
                $json = [];
            }
            $decoded[] = $json;
            foreach (array_keys($json) as $k) {
                $label = trim((string) $k);
                if ($label === '' || isset($keyOrder[$label])) {
                    continue;
                }
                $keyOrder[$label] = true;
            }
        }

        // 整行 JSON 的旧结果表没有列登记，拿不到类型，统一按字符串给
        $columns = [];
        foreach (array_keys($keyOrder) as $label) {
            $columns[] = [
                'code' => $label,
                'name' => $label,
                'type' => FieldTypeToMysql::TYPE_STRING,
            ];
        }

        $rows = [];
        foreach ($decoded as $json) {
            $line = [];
            foreach ($columns as $col) {
                $line[$col['name']] = $json[$col['name']] ?? $json[$col['code']] ?? null;
            }
            $rows[] = $line;
        }

        return [$columns, $rows];
    }

    private function assertSafeTableName(string $table): void
    {
        if ($table === '' || preg_match('/^df_rt_[A-Za-z0-9_]+$/', $table) !== 1) {
            throw new FlowOutputDataUnavailableException(self::UNAVAILABLE_MESSAGE);
        }
    }

    private function isSafeColumn(string $col): bool
    {
        return preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $col) === 1;
    }
}
