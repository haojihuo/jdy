<?php

namespace App\Jdy2Rules;

use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * jdy2 overlay（第四波 Z2）：规则存租户 MySQL `jdy2_form_rules`（按 system_id + column_id），懒建表（沿用上游写法）。
 * 不进表单 schema，所以不跟着定义版本走。
 */
final class RuleRepository
{
    public const TABLE = 'jdy2_form_rules';

    public const TYPES = ['unique', 'range', 'pattern', 'required_if', 'ref_precondition', 'lock'];

    public const APPLY_ON = ['create', 'update', 'import'];

    public function __construct(private readonly TenantConnectionManager $connections) {}

    private function conn(int $companyId): string
    {
        $conn = self::tenantConn($this->connections, $companyId);
        $this->ensureTable($conn);

        return $conn;
    }

    /**
     * 租户连接已经指向这家企业的库时不再重配（重配会 purge 连接，调用方——比如 Z1 导入——可能正开着事务）。
     */
    public static function tenantConn(TenantConnectionManager $connections, int $companyId): string
    {
        if ($companyId <= 0) {
            throw new \InvalidArgumentException('company_id is required');
        }
        $conn = TenantConnectionManager::MYSQL_CONNECTION;
        if ((string) config('database.connections.'.$conn.'.database') !== $connections->tenantMysqlDatabaseName($companyId)) {
            $connections->configureMysql($companyId);
        }

        return $conn;
    }

    private function ensureTable(string $conn): void
    {
        static $ready = [];
        $key = (string) config('database.connections.'.$conn.'.database');
        if (isset($ready[$key])) {
            return;
        }
        if (! Schema::connection($conn)->hasTable(self::TABLE)) {
            try {
                Schema::connection($conn)->create(self::TABLE, function (Blueprint $t): void {
                    $t->string('id', 32)->primary();
                    $t->unsignedBigInteger('system_id');
                    $t->unsignedBigInteger('column_id');
                    $t->string('type', 32);
                    $t->string('name', 100)->default('');
                    $t->text('config');
                    $t->string('message', 200)->default('');
                    $t->boolean('enabled')->default(true);
                    $t->string('apply_on', 64)->default('create,update,import');
                    $t->integer('sort')->default(0);
                    $t->unsignedBigInteger('created_by')->default(0);
                    $t->unsignedBigInteger('updated_by')->default(0);
                    $t->timestamps();
                    $t->index(['system_id', 'column_id', 'sort'], 'jdy2_form_rules_scope_idx');
                });
            } catch (\Throwable $e) {
                // 并发建表：另一个请求已经建好
                if (! Schema::connection($conn)->hasTable(self::TABLE)) {
                    throw $e;
                }
            }
        }
        $ready[$key] = true;
    }

    /** @return list<array<string, mixed>> 按 sort 排好的规则 */
    public function list(int $companyId, int $systemId, int $columnId): array
    {
        $conn = $this->conn($companyId);
        $rows = DB::connection($conn)->table(self::TABLE)
            ->where('system_id', $systemId)->where('column_id', $columnId)
            ->orderBy('sort')->orderBy('created_at')->orderBy('id')
            ->get();

        return array_values(array_map(self::hydrate(...), $rows->all()));
    }

    public function find(int $companyId, int $systemId, int $columnId, string $id): ?array
    {
        $conn = $this->conn($companyId);
        $row = DB::connection($conn)->table(self::TABLE)
            ->where('system_id', $systemId)->where('column_id', $columnId)->where('id', $id)->first();

        return $row === null ? null : self::hydrate($row);
    }

    public function count(int $companyId, int $systemId, int $columnId): int
    {
        $conn = $this->conn($companyId);

        return (int) DB::connection($conn)->table(self::TABLE)
            ->where('system_id', $systemId)->where('column_id', $columnId)->count();
    }

    /** @param array{type: string, name: string, config: array, message: string, enabled: bool, apply_on: list<string>} $rule */
    public function create(int $companyId, int $systemId, int $columnId, array $rule, int $userId): array
    {
        $conn = $this->conn($companyId);
        $maxSort = (int) DB::connection($conn)->table(self::TABLE)
            ->where('system_id', $systemId)->where('column_id', $columnId)->max('sort');
        $id = strtolower((string) Str::ulid());
        $now = now();
        DB::connection($conn)->table(self::TABLE)->insert([
            'id' => $id,
            'system_id' => $systemId,
            'column_id' => $columnId,
            'type' => $rule['type'],
            'name' => $rule['name'],
            'config' => json_encode($rule['config'], JSON_UNESCAPED_UNICODE),
            'message' => $rule['message'],
            'enabled' => $rule['enabled'] ? 1 : 0,
            'apply_on' => implode(',', $rule['apply_on']),
            'sort' => $maxSort + 10,
            'created_by' => $userId,
            'updated_by' => $userId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return (array) $this->find($companyId, $systemId, $columnId, $id);
    }

    public function update(int $companyId, int $systemId, int $columnId, string $id, array $rule, int $userId): ?array
    {
        $conn = $this->conn($companyId);
        $set = ['updated_by' => $userId, 'updated_at' => now()];
        foreach (['type', 'name', 'message'] as $k) {
            if (array_key_exists($k, $rule)) {
                $set[$k] = $rule[$k];
            }
        }
        if (array_key_exists('config', $rule)) {
            $set['config'] = json_encode($rule['config'], JSON_UNESCAPED_UNICODE);
        }
        if (array_key_exists('enabled', $rule)) {
            $set['enabled'] = $rule['enabled'] ? 1 : 0;
        }
        if (array_key_exists('apply_on', $rule)) {
            $set['apply_on'] = implode(',', $rule['apply_on']);
        }
        DB::connection($conn)->table(self::TABLE)
            ->where('system_id', $systemId)->where('column_id', $columnId)->where('id', $id)
            ->update($set);

        return $this->find($companyId, $systemId, $columnId, $id);
    }

    public function delete(int $companyId, int $systemId, int $columnId, string $id): bool
    {
        $conn = $this->conn($companyId);

        return DB::connection($conn)->table(self::TABLE)
            ->where('system_id', $systemId)->where('column_id', $columnId)->where('id', $id)
            ->delete() > 0;
    }

    /** 按给定顺序重排；没列出的排在后面，保持原相对顺序 */
    public function reorder(int $companyId, int $systemId, int $columnId, array $ids, int $userId): array
    {
        $conn = $this->conn($companyId);
        $current = array_map(static fn ($r) => $r['id'], $this->list($companyId, $systemId, $columnId));
        $ordered = array_values(array_unique(array_merge(
            array_values(array_filter($ids, static fn ($id) => in_array($id, $current, true))),
            $current
        )));
        DB::connection($conn)->transaction(function () use ($conn, $systemId, $columnId, $ordered, $userId): void {
            foreach ($ordered as $i => $id) {
                DB::connection($conn)->table(self::TABLE)
                    ->where('system_id', $systemId)->where('column_id', $columnId)->where('id', $id)
                    ->update(['sort' => ($i + 1) * 10, 'updated_by' => $userId]);
            }
        });

        return $this->list($companyId, $systemId, $columnId);
    }

    private static function hydrate(object $row): array
    {
        $config = json_decode((string) ($row->config ?? '{}'), true);
        $applyOn = array_values(array_filter(explode(',', (string) ($row->apply_on ?? '')), static fn ($s) => $s !== ''));

        return [
            'id' => (string) $row->id,
            'system_id' => (int) $row->system_id,
            'column_id' => (int) $row->column_id,
            'type' => (string) $row->type,
            'name' => (string) ($row->name ?? ''),
            'config' => is_array($config) ? $config : [],
            'message' => (string) ($row->message ?? ''),
            'enabled' => (bool) $row->enabled,
            'apply_on' => $applyOn,
            'sort' => (int) $row->sort,
            'created_by' => (int) ($row->created_by ?? 0),
            'updated_by' => (int) ($row->updated_by ?? 0),
            'created_at' => $row->created_at !== null ? (string) $row->created_at : null,
            'updated_at' => $row->updated_at !== null ? (string) $row->updated_at : null,
        ];
    }
}
