<?php

namespace App\CustomerStats;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * W3 客户统计（installer 侧）：安装实例（ins_installations）、近 90 天任务（installer_tasks）、残留（ins_residuals）。
 *
 * 只做 COUNT / MAX 分组；不读 payload / result / journal_json / bindings_json / field_map_json / error / message / entry_json 等正文列。
 * 口径：installations_active = status ∈ ACTIVE / PARTIAL；tasks_failed_90d = 近 90 天 status ∈ FAILED / COMPENSATED / COMPENSATE_INCOMPLETE；
 *       residuals = ins_residuals.status = OPEN（未处理）。表不存在当 0；某段异常时该段的键 null、data.errors["<cid>"] = INSTALLER_DB_ERROR。
 */
class InstallerCustomerStats
{
    private const LIST_LIMIT = 500;

    private const RECENT_TASKS = 20;

    private const ACTIVE = ['ACTIVE', 'PARTIAL'];

    private const FAILED = ['FAILED', 'COMPENSATED', 'COMPENSATE_INCOMPLETE'];

    /** @var array<string, bool> */
    private array $tables = [];

    /**
     * C0 §3.11 的键全给（取不到 null）；另多给明细。
     *
     * @param  list<int>  $ids
     * @return array{companies: array<int, array<string, mixed>>, errors: array<int, string>}
     */
    public function batch(array $ids): array
    {
        $failed = [];
        $ins = $this->section('installations', $failed, fn () => $this->installations($ids));
        $tasks = $this->section('tasks', $failed, fn () => $this->tasks($ids));
        $res = $this->section('residuals', $failed, fn () => $this->residuals($ids));

        $companies = [];
        $errors = [];
        foreach ($ids as $cid) {
            $i = $ins === null ? null : ($ins[$cid] ?? ['total' => 0, 'active' => 0, 'sandbox' => 0, 'demo' => 0, 'readonly' => 0, 'by_status' => [], 'by_mode' => [], 'last_at' => null]);
            $t = $tasks === null ? null : ($tasks[$cid] ?? ['total' => 0, 'failed' => 0, 'running' => 0, 'last_at' => null]);
            $r = $res === null ? null : ($res[$cid] ?? ['total' => 0, 'open' => 0]);
            $companies[$cid] = [
                // ---- C0 §3.11 ----
                'installations' => $i['total'] ?? null,
                'installations_active' => $i['active'] ?? null,
                'tasks_failed_90d' => $t['failed'] ?? null,
                'residuals' => $r['open'] ?? null,               // 未处理（OPEN）的残留
                // ---- 多给（W3 补充）----
                'installations_sandbox' => $i['sandbox'] ?? null,
                'installations_demo' => $i['demo'] ?? null,
                'installations_readonly' => $i['readonly'] ?? null,
                'installations_by_status' => $i === null ? null : (object) $i['by_status'],
                'installations_by_mode' => $i === null ? null : (object) $i['by_mode'],
                'last_installation_at' => $i['last_at'] ?? null,
                'tasks_90d' => $t['total'] ?? null,
                'tasks_running' => $t['running'] ?? null,
                'last_task_at' => $t['last_at'] ?? null,
                'residuals_total' => $r['total'] ?? null,
            ];
            if ($failed !== []) {
                $errors[$cid] = 'INSTALLER_DB_ERROR';
            }
        }

        return ['companies' => $companies, 'errors' => $errors];
    }

    /** @return array<string, mixed> C0 §1.2、§3.11 */
    public function inventory(int $cid): array
    {
        $out = ['summary' => $this->batch([$cid])['companies'][$cid], 'truncated' => false];
        $out['installations'] = $this->listOf('ins_installations', fn () => DB::table('ins_installations')->where('company_id', $cid)->orderByDesc('id')
            ->select('id', 'product_code', 'version', 'license_id', 'target_kind', 'system_id', 'mode', 'status', 'sandbox', 'demo', 'readonly',
                'trial_no', 'created_at', 'updated_at', 'uninstalled_at'), $out, function (array $r) {
                    foreach (['sandbox', 'demo', 'readonly'] as $k) {
                        $r[$k] = (bool) $r[$k];
                    }

                    return $r;
                });
        // 最近 20 个任务：type = installer_tasks.kind；不给 payload / result / journal / error
        $out['tasks'] = $this->has('installer_tasks')
            ? $this->rows(DB::table('installer_tasks')->where('company_id', $cid)->orderByDesc('id')->limit(self::RECENT_TASKS)
                ->select('id', 'kind as type', 'status', 'progress', 'sandbox_company_id', 'delegation_id', 'attempts', 'created_at', 'started_at', 'finished_at')->get())
            : [];
        // 未处理残留：不给 message / entry_json / last_error
        $out['residuals'] = $this->listOf('ins_residuals', fn () => DB::table('ins_residuals')->where('company_id', $cid)->where('status', 'OPEN')->orderByDesc('id')
            ->select('id', 'installation_id', 'task_id', 'label', 'status', 'attempts', 'created_at', 'updated_at'), $out);

        return $out;
    }

    // ---------------------------------------------------------------------------------------------

    /** @param list<string> $failed */
    private function section(string $name, array &$failed, callable $fn): ?array
    {
        try {
            return $fn();
        } catch (Throwable $e) {
            Log::warning('installer.customer_stats.section_failed', ['section' => $name, 'error' => class_basename($e)]);
            $failed[] = $name;

            return null;
        }
    }

    private function has(string $table): bool
    {
        return $this->tables[$table] ??= Schema::hasTable($table);
    }

    /** @return list<array<string, mixed>> */
    private function listOf(string $table, callable $query, array &$out, ?callable $map = null): array
    {
        if (! $this->has($table)) {
            return [];
        }
        $rows = $query()->limit(self::LIST_LIMIT + 1)->get();
        if ($rows->count() > self::LIST_LIMIT) {
            $rows = $rows->slice(0, self::LIST_LIMIT);
            $out['truncated'] = true;
        }
        $res = $this->rows($rows);

        return $map ? array_map($map, $res) : $res;
    }

    /** @return list<array<string, mixed>> */
    private function rows(iterable $rows): array
    {
        $res = [];
        foreach ($rows as $r) {
            $r = (array) $r;
            foreach ($r as $k => $v) {
                if (is_string($v) && str_ends_with($k, '_at')) {
                    $r[$k] = self::iso($v);
                }
            }
            $res[] = $r;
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

    /** @param list<int> $ids */
    private function installations(array $ids): array
    {
        if (! $this->has('ins_installations')) {
            return [];
        }
        $out = [];
        foreach (DB::table('ins_installations')->whereIn('company_id', $ids)->groupBy('company_id', 'status', 'mode')
            ->selectRaw('company_id AS cid, status, mode, COUNT(*) AS n,
                SUM(CASE WHEN sandbox THEN 1 ELSE 0 END) AS sandbox_n, SUM(CASE WHEN demo THEN 1 ELSE 0 END) AS demo_n,
                SUM(CASE WHEN readonly THEN 1 ELSE 0 END) AS readonly_n, MAX(created_at) AS last_at')->get() as $r) {
            $cid = (int) $r->cid;
            $n = (int) $r->n;
            $out[$cid] ??= ['total' => 0, 'active' => 0, 'sandbox' => 0, 'demo' => 0, 'readonly' => 0, 'by_status' => [], 'by_mode' => [], 'last_at' => null];
            $o = &$out[$cid];
            $o['total'] += $n;
            $o['sandbox'] += (int) $r->sandbox_n;
            $o['demo'] += (int) $r->demo_n;
            $o['readonly'] += (int) $r->readonly_n;
            $o['by_status'][(string) $r->status] = ($o['by_status'][(string) $r->status] ?? 0) + $n;
            $o['by_mode'][(string) $r->mode] = ($o['by_mode'][(string) $r->mode] ?? 0) + $n;
            if (in_array((string) $r->status, self::ACTIVE, true)) {
                $o['active'] += $n;
            }
            $last = self::iso($r->last_at);
            if ($last !== null && ($o['last_at'] === null || $last > $o['last_at'])) {
                $o['last_at'] = $last;
            }
            unset($o);
        }

        return $out;
    }

    /** @param list<int> $ids */
    private function tasks(array $ids): array
    {
        if (! $this->has('installer_tasks')) {
            return [];
        }
        $since = Carbon::now()->subDays(90)->format('Y-m-d H:i:s');
        $out = [];
        foreach (DB::table('installer_tasks')->whereIn('company_id', $ids)->where('created_at', '>=', $since)->groupBy('company_id', 'status')
            ->selectRaw('company_id AS cid, status, COUNT(*) AS n')->get() as $r) {
            $cid = (int) $r->cid;
            $out[$cid] ??= ['total' => 0, 'failed' => 0, 'running' => 0, 'last_at' => null];
            $out[$cid]['total'] += (int) $r->n;
            if (in_array((string) $r->status, self::FAILED, true)) {
                $out[$cid]['failed'] += (int) $r->n;
            }
            if (in_array((string) $r->status, ['PENDING', 'RUNNING'], true)) {
                $out[$cid]['running'] += (int) $r->n;
            }
        }
        foreach (DB::table('installer_tasks')->whereIn('company_id', $ids)->groupBy('company_id')->selectRaw('company_id AS cid, MAX(created_at) AS last_at')->get() as $r) {
            $cid = (int) $r->cid;
            $out[$cid] ??= ['total' => 0, 'failed' => 0, 'running' => 0, 'last_at' => null];
            $out[$cid]['last_at'] = self::iso($r->last_at);
        }

        return $out;
    }

    /** @param list<int> $ids */
    private function residuals(array $ids): array
    {
        if (! $this->has('ins_residuals')) {
            return [];
        }
        $out = [];
        foreach (DB::table('ins_residuals')->whereIn('company_id', $ids)->groupBy('company_id', 'status')
            ->selectRaw('company_id AS cid, status, COUNT(*) AS n')->get() as $r) {
            $cid = (int) $r->cid;
            $out[$cid] ??= ['total' => 0, 'open' => 0];
            $out[$cid]['total'] += (int) $r->n;
            if ((string) $r->status === 'OPEN') {
                $out[$cid]['open'] += (int) $r->n;
            }
        }

        return $out;
    }
}
