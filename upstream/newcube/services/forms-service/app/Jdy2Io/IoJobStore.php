<?php

namespace App\Jdy2Io;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * jdy2 overlay（第四波 Z1）：租户库里的两张表（第一次用到时建，和上游「懒建」一个写法，G4）。
 *   jdy2_form_io_jobs      导入导出记录：类型、表单、文件名、行数、各计数、操作人、时间、状态（契约 Z1 第 7 条）
 *   jdy2_form_io_settings  每张表单「允许导出的人」：admins（缺省）/ readers
 * 不存任何单元格内容；审计另发 log-service（网关做）。
 */
final class IoJobStore
{
    public const JOBS = 'jdy2_form_io_jobs';

    public const SETTINGS = 'jdy2_form_io_settings';

    public function __construct(private readonly string $conn) {}

    public function ensureTables(): void
    {
        $schema = Schema::connection($this->conn);
        try {
            if (! $schema->hasTable(self::JOBS)) {
                $schema->create(self::JOBS, function (Blueprint $t): void {
                    $t->id();
                    $t->string('type', 16);
                    $t->unsignedInteger('system_id');
                    $t->unsignedInteger('column_id');
                    $t->unsignedBigInteger('definition_id');
                    $t->string('file_name', 200)->default('');
                    $t->unsignedInteger('total_rows')->default(0);
                    $t->unsignedInteger('created_count')->default(0);
                    $t->unsignedInteger('updated_count')->default(0);
                    $t->unsignedInteger('skipped_count')->default(0);
                    $t->unsignedInteger('failed_count')->default(0);
                    $t->string('status', 16)->default('running');
                    $t->text('options')->nullable();
                    $t->string('filter_summary', 500)->default('');
                    $t->text('committed_batches')->nullable();
                    $t->unsignedBigInteger('operator_id');
                    $t->timestamp('finished_at')->nullable();
                    $t->timestamps();
                    $t->index(['system_id', 'column_id', 'id'], 'idx_jdy2_fio_col');
                });
            }
            if (! $schema->hasTable(self::SETTINGS)) {
                $schema->create(self::SETTINGS, function (Blueprint $t): void {
                    $t->id();
                    $t->unsignedInteger('system_id');
                    $t->unsignedInteger('column_id');
                    $t->string('export_scope', 16)->default('admins');
                    $t->unsignedBigInteger('updated_by')->default(0);
                    $t->timestamps();
                    $t->unique(['system_id', 'column_id'], 'uk_jdy2_fios_col');
                });
            }
        } catch (\Illuminate\Database\QueryException $e) {
            // 两个请求同时建表：后一个报「已存在」，再看一眼在了就行
            if (! $schema->hasTable(self::JOBS) || ! $schema->hasTable(self::SETTINGS)) {
                throw $e;
            }
        }
    }

    public function exportScope(int $systemId, int $columnId): string
    {
        $v = DB::connection($this->conn)->table(self::SETTINGS)
            ->where('system_id', $systemId)->where('column_id', $columnId)->value('export_scope');

        return $v === 'readers' ? 'readers' : 'admins';
    }

    public function setExportScope(int $systemId, int $columnId, string $scope, int $userId): void
    {
        $now = now();
        DB::connection($this->conn)->table(self::SETTINGS)->upsert(
            [['system_id' => $systemId, 'column_id' => $columnId, 'export_scope' => $scope, 'updated_by' => $userId, 'created_at' => $now, 'updated_at' => $now]],
            ['system_id', 'column_id'],
            ['export_scope', 'updated_by', 'updated_at']
        );
    }

    /** @param array<string, mixed> $fields */
    public function create(array $fields): int
    {
        $now = now();

        return (int) DB::connection($this->conn)->table(self::JOBS)->insertGetId($fields + ['created_at' => $now, 'updated_at' => $now]);
    }

    public function find(int $id): ?object
    {
        return DB::connection($this->conn)->table(self::JOBS)->where('id', $id)->first();
    }

    /** @param array<string, int> $delta */
    public function addCounts(int $id, array $delta, ?int $batchNo = null): void
    {
        $q = DB::connection($this->conn)->table(self::JOBS)->where('id', $id);
        $set = ['updated_at' => now()];
        foreach (['created_count', 'updated_count', 'skipped_count', 'failed_count'] as $k) {
            if (($delta[$k] ?? 0) > 0) {
                $set[$k] = DB::raw($k.' + '.(int) $delta[$k]);
            }
        }
        if ($batchNo !== null) {
            $job = $this->find($id);
            $done = json_decode((string) ($job->committed_batches ?? '[]'), true);
            $done = is_array($done) ? $done : [];
            $done[] = $batchNo;
            $set['committed_batches'] = json_encode(array_values(array_unique(array_map('intval', $done))));
        }
        $q->update($set);
    }

    /** @param array<string, mixed> $set */
    public function update(int $id, array $set): void
    {
        DB::connection($this->conn)->table(self::JOBS)->where('id', $id)->update($set + ['updated_at' => now()]);
    }

    /** @return array{items: list<array<string, mixed>>, total: int} */
    public function page(int $systemId, int $columnId, int $page, int $perPage, ?int $operatorId = null): array
    {
        $q = DB::connection($this->conn)->table(self::JOBS)->where('system_id', $systemId)->where('column_id', $columnId)
            ->when($operatorId !== null, static fn ($w) => $w->where('operator_id', $operatorId));
        $total = (clone $q)->count();
        $rows = $q->orderByDesc('id')->offset(($page - 1) * $perPage)->limit($perPage)->get();
        $names = OrgDirectory::namesByUserIds($this->conn, $rows->pluck('operator_id')->all());
        $items = [];
        foreach ($rows as $r) {
            $items[] = self::present($r, $names[(int) $r->operator_id] ?? '');
        }

        return ['items' => $items, 'total' => $total];
    }

    /** @return array<string, mixed> */
    public static function present(object $r, string $operatorName = ''): array
    {
        return [
            'id' => (int) $r->id,
            'type' => (string) $r->type,
            'file_name' => (string) $r->file_name,
            'total_rows' => (int) $r->total_rows,
            'created_count' => (int) $r->created_count,
            'updated_count' => (int) $r->updated_count,
            'skipped_count' => (int) $r->skipped_count,
            'failed_count' => (int) $r->failed_count,
            'status' => (string) $r->status,
            'filter_summary' => (string) $r->filter_summary,
            'operator_id' => (int) $r->operator_id,
            'operator_name' => $operatorName,
            'created_at' => self::displayTime($r->created_at),
            'finished_at' => self::displayTime($r->finished_at),
        ];
    }

    /**
     * 库里的时间是服务时区（APP_TIMEZONE=UTC）的无时区字符串，页面直接显示就比北京时间少 8 小时（FD8 E04 P-02）。
     * 按 config('jdy2_forms_io.display_timezone')（缺省 Asia/Shanghai）换算后输出；解析不了原样。
     */
    public static function displayTime(mixed $v): ?string
    {
        if ($v === null || $v === '') {
            return null;
        }
        $tz = trim((string) config('jdy2_forms_io.display_timezone', ''));
        if ($tz === '') {
            return (string) $v;
        }
        try {
            return \Carbon\Carbon::parse((string) $v, (string) config('app.timezone', 'UTC'))->setTimezone($tz)->format('Y-m-d H:i:s');
        } catch (\Throwable) {
            return (string) $v;
        }
    }
}
