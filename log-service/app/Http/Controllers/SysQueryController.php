<?php

namespace App\Http\Controllers;

use App\Log\LogException;
use App\Log\Sanitizer;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * 平台端「系统运行」只读查询（X1 LG5 / LG4；给 X2 的日志中心页面）。和 AdminQueryController 同一组中间件（网关口令 + 平台管理员）。
 *
 *   GET /api/v1/log/admin/sys/top        错误 Top / 慢接口 Top：按 服务 + 级别 + 指纹 汇总（level=error,critical… 或 slow,http5xx）
 *   GET /api/v1/log/admin/sys/digest     摘要明细（分页）
 *   GET /api/v1/log/admin/sys/trend      按小时的计数（画趋势图）
 *   GET /api/v1/log/admin/sys/jobs       定时任务看板：每个任务的次数 / 失败 / 最近一次
 *   GET /api/v1/log/admin/sys/job-runs   任务运行明细（分页；failed=1 只看失败）
 *   GET /api/v1/log/admin/sys/health     各探测目标的最新结果（target=… 时给这个目标的历史，分页）
 *   GET /api/v1/log/admin/sys/sync       汇聚器各来源的游标、累计行数、最近成功 / 错误
 *   GET /api/v1/log/admin/sys/tail       可看的「最近 N 行」快照清单
 *   GET /api/v1/log/admin/sys/tail/{key} 某个快照的内容（root 每分钟写的脱敏快照；本服务绝不读原始日志）
 *
 * 时间参数与返回同 AdminQueryController（from / to 默认 7 天、最多 90 天；返回 +08:00 的 at 和 at_utc）。
 * 每次查询都写 log_access_audit（endpoint = sys.<名字>）。
 */
class SysQueryController extends Controller
{
    private const ERROR_LEVELS = ['emergency', 'alert', 'critical', 'error'];

    private const KEY_RE = '/^[a-z0-9][a-z0-9._-]{1,63}$/';

    public function top(Request $r): JsonResponse
    {
        [$from, $to, $tz] = $this->range($r);
        $levels = $this->levels($r, self::ERROR_LEVELS);
        $limit = $this->perPage($r, 50);
        $q = DB::table('sys_digest')->whereBetween('at', [$this->fmt($from), $this->fmt($to)])->whereIn('level', $levels);
        $this->eq($r, $q, 'service', 'service', '/^[a-z0-9_.-]{1,48}$/');
        $groups = $q->groupBy('service', 'level', 'signature')
            ->selectRaw('service, level, signature, SUM(count) AS total, MIN(at) AS first_at, MAX(at) AS last_at, MAX(id) AS last_id')
            ->orderByDesc('total')->limit($limit)->get();
        $samples = DB::table('sys_digest')->whereIn('id', $groups->pluck('last_id')->all())->pluck('sample', 'id');
        $items = [];
        foreach ($groups as $g) {
            $items[] = [
                'service' => $g->service, 'level' => $g->level, 'signature' => $g->signature, 'count' => (int) $g->total,
                'first_at' => $this->show($g->first_at, $tz), 'last_at' => $this->show($g->last_at, $tz), 'sample' => $samples[$g->last_id] ?? null,
            ];
        }

        return $this->ok($r, 'sys.top', ['levels' => $levels, 'service' => $r->query('service')], $from, $to, $tz, ['items' => $items]);
    }

    public function digest(Request $r): JsonResponse
    {
        [$from, $to, $tz] = $this->range($r);
        $q = DB::table('sys_digest')->whereBetween('at', [$this->fmt($from), $this->fmt($to)]);
        $this->eq($r, $q, 'service', 'service', '/^[a-z0-9_.-]{1,48}$/');
        $this->eq($r, $q, 'signature', 'signature', '/^[a-f0-9]{40}$/');
        if ($r->query('level') !== null) {
            $q->whereIn('level', $this->levels($r, []));
        }

        return $this->paged($r, 'sys.digest', $q, ['id', 'at', 'service', 'file_key', 'level', 'signature', 'count', 'sample'], $from, $to, $tz);
    }

    public function trend(Request $r): JsonResponse
    {
        [$from, $to, $tz] = $this->range($r);
        $levels = $this->levels($r, self::ERROR_LEVELS);
        $q = DB::table('sys_digest')->whereBetween('at', [$this->fmt($from), $this->fmt($to)])->whereIn('level', $levels);
        $this->eq($r, $q, 'service', 'service', '/^[a-z0-9_.-]{1,48}$/');
        // 库无关的写法：按行取（at, level, count）在这里按小时累加；最多 90 天 × 288 桶 × 级别，量可控
        $buckets = [];
        foreach ($q->orderBy('at')->limit(200000)->get(['at', 'level', 'count']) as $row) {
            $h = CarbonImmutable::parse((string) $row->at, 'UTC')->setTimezone($tz)->format('Y-m-d\TH:00:00P');
            $buckets[$h][$row->level] = ($buckets[$h][$row->level] ?? 0) + (int) $row->count;
        }
        $items = [];
        foreach ($buckets as $hour => $byLevel) {
            $items[] = ['hour' => $hour, 'total' => array_sum($byLevel), 'by_level' => $byLevel];
        }

        return $this->ok($r, 'sys.trend', ['levels' => $levels, 'service' => $r->query('service')], $from, $to, $tz, ['items' => $items]);
    }

    public function jobs(Request $r): JsonResponse
    {
        [$from, $to, $tz] = $this->range($r);
        $q = DB::table('job_runs')->whereBetween('at', [$this->fmt($from), $this->fmt($to)]);
        $this->eq($r, $q, 'job', 'job', '/^[a-z0-9][a-z0-9._-]{0,63}$/');
        $groups = (clone $q)->groupBy('job')
            ->selectRaw('job, SUM(runs) AS runs, SUM(fails) AS fails, MAX(duration_ms) AS max_ms, MAX(id) AS last_id')
            ->orderBy('job')->limit(500)->get();
        $lastIds = $groups->pluck('last_id')->all();
        $lastFail = (clone $q)->where('exit_code', '<>', 0)->groupBy('job')->selectRaw('job, MAX(id) AS id')->pluck('id', 'job')->all();
        $rows = DB::table('job_runs')->whereIn('id', array_merge($lastIds, array_values($lastFail)))->get()->keyBy('id');
        $items = [];
        foreach ($groups as $g) {
            $last = $rows[$g->last_id] ?? null;
            $fail = isset($lastFail[$g->job]) ? ($rows[$lastFail[$g->job]] ?? null) : null;
            $items[] = [
                'job' => $g->job, 'runs' => (int) $g->runs, 'fails' => (int) $g->fails, 'max_duration_ms' => $g->max_ms !== null ? (int) $g->max_ms : null,
                'last_at' => $last ? $this->show($last->ended_at ?? $last->started_at, $tz) : null,
                'last_exit_code' => $last ? (int) $last->exit_code : null,
                'last_fail_at' => $fail ? $this->show($fail->ended_at ?? $fail->started_at, $tz) : null,
                'last_fail_exit_code' => $fail ? (int) $fail->exit_code : null,
                'last_fail_sample' => $fail->error_sample ?? null,
            ];
        }

        return $this->ok($r, 'sys.jobs', ['job' => $r->query('job')], $from, $to, $tz, ['items' => $items]);
    }

    public function jobRuns(Request $r): JsonResponse
    {
        [$from, $to, $tz] = $this->range($r);
        $q = DB::table('job_runs')->whereBetween('at', [$this->fmt($from), $this->fmt($to)]);
        $this->eq($r, $q, 'job', 'job', '/^[a-z0-9][a-z0-9._-]{0,63}$/');
        if ((string) $r->query('failed', '') === '1') {
            $q->where('exit_code', '<>', 0);
        }

        return $this->paged($r, 'sys.job-runs', $q, ['id', 'at', 'job', 'run_user', 'started_at', 'ended_at', 'exit_code', 'duration_ms', 'runs', 'fails', 'error_sample'], $from, $to, $tz);
    }

    public function health(Request $r): JsonResponse
    {
        [$from, $to, $tz] = $this->range($r);
        $cols = ['id', 'at', 'target', 'check_kind', 'ok', 'latency_ms', 'value', 'detail'];
        $target = $r->query('target');
        if (is_string($target) && $target !== '') {
            if (! preg_match('/^[A-Za-z0-9_.:\/-]{1,96}$/', $target)) {
                throw new LogException('LOG_FILTER_INVALID', '筛选条件 target 格式不对', 422);
            }
            $q = DB::table('health_checks')->where('target', $target)->whereBetween('at', [$this->fmt($from), $this->fmt($to)]);

            return $this->paged($r, 'sys.health', $q, $cols, $from, $to, $tz);
        }
        // 每个目标的最新一条（范围内）
        $q = DB::table('health_checks')->whereBetween('at', [$this->fmt($from), $this->fmt($to)]);
        if (is_string($r->query('check_kind')) && $r->query('check_kind') !== '') {
            if (! in_array($r->query('check_kind'), \App\Log\RecordNormalizer::HEALTH_KINDS, true)) {
                throw new LogException('LOG_FILTER_INVALID', '筛选条件 check_kind 取值不对', 422);
            }
            $q->where('check_kind', (string) $r->query('check_kind'));
        }
        $ids = (clone $q)->groupBy('target')->selectRaw('MAX(id) AS id')->limit(1000)->pluck('id')->all();
        $items = [];
        foreach (DB::table('health_checks')->whereIn('id', $ids)->orderBy('target')->get($cols) as $row) {
            $items[] = $this->present((array) $row, $tz);
        }

        return $this->ok($r, 'sys.health', ['check_kind' => $r->query('check_kind')], $from, $to, $tz, ['items' => $items]);
    }

    public function sync(Request $r): JsonResponse
    {
        $tz = (string) config('logcenter.display_timezone', 'Asia/Shanghai');
        $items = [];
        foreach (DB::table('sync_cursors')->orderBy('source_key')->limit(2000)->get() as $c) {
            $items[] = [
                'source_key' => $c->source_key, 'source' => $c->source, 'last_id' => (int) $c->last_id, 'rows_total' => (int) $c->rows_total,
                'last_run_at' => $this->show($c->last_run_at, $tz), 'last_ok_at' => $this->show($c->last_ok_at, $tz),
                'last_error' => $c->last_error, 'error_at' => $this->show($c->error_at, $tz),
            ];
        }
        $this->audit($r, 'sys.sync', [], count($items), count($items));

        return $this->json(['items' => $items]);
    }

    public function tailIndex(Request $r): JsonResponse
    {
        $items = [];
        $dir = (string) config('logcenter.logtail_dir');
        $index = $this->readSafe($dir.'/index.json', 1024 * 1024);
        $decoded = $index !== null ? json_decode($index, true) : null;
        foreach ((array) ($decoded['items'] ?? []) as $it) {
            if (is_array($it) && is_string($it['key'] ?? null) && preg_match(self::KEY_RE, $it['key'])) {
                $items[] = [
                    'key' => $it['key'], 'group' => is_string($it['group'] ?? null) ? $it['group'] : null,
                    'lines' => (int) ($it['lines'] ?? 0), 'source_mtime' => $it['source_mtime'] ?? null, 'updated_at' => $it['updated_at'] ?? null,
                ];
            }
        }
        $this->audit($r, 'sys.tail', [], count($items), count($items));

        return $this->json(['items' => $items, 'updated_at' => $decoded['updated_at'] ?? null]);
    }

    public function tail(Request $r, string $key): JsonResponse
    {
        if (! preg_match(self::KEY_RE, $key)) {
            throw new LogException('LOG_TAIL_KEY_INVALID', '没有这个日志快照', 404);
        }
        $dir = (string) config('logcenter.logtail_dir');
        $raw = $this->readSafe($dir.'/'.$key.'.txt', 2 * 1024 * 1024);
        if ($raw === null) {
            throw new LogException('LOG_TAIL_NOT_FOUND', '没有这个日志快照（或还没生成）', 404);
        }
        $lines = [];
        foreach (explode("\n", rtrim($raw, "\n")) as $line) {
            // 快照写入时已脱敏；这里再过一遍（双保险）
            $lines[] = Sanitizer::text($line, 4000) ?? '';
        }
        $this->audit($r, 'sys.tail', ['key' => $key], count($lines), count($lines));

        return $this->json(['key' => $key, 'lines' => $lines, 'mtime' => $this->mtime($dir.'/'.$key.'.txt', (string) config('logcenter.display_timezone', 'Asia/Shanghai'))]);
    }

    // ---------------- 公共 ----------------

    /** 只读普通文件（不跟符号链接），超长截尾 */
    private function readSafe(string $path, int $max): ?string
    {
        if (! is_file($path) || is_link($path) || ! is_readable($path)) {
            return null;
        }
        $size = (int) @filesize($path);
        $fh = @fopen($path, 'rb');
        if ($fh === false) {
            return null;
        }
        if ($size > $max) {
            fseek($fh, $size - $max);
        }
        $s = stream_get_contents($fh, $max);
        fclose($fh);

        return is_string($s) ? $s : null;
    }

    private function mtime(string $path, string $tz): ?string
    {
        $m = @filemtime($path);

        return $m ? CarbonImmutable::createFromTimestamp($m, 'UTC')->setTimezone($tz)->format('Y-m-d\TH:i:sP') : null;
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable, 2: string} */
    private function range(Request $r): array
    {
        $tz = (string) config('logcenter.display_timezone', 'Asia/Shanghai');
        $now = CarbonImmutable::now('UTC');
        $to = $this->time($r->query('to'), $tz) ?? $now;
        $from = $this->time($r->query('from'), $tz) ?? $to->subDays((int) config('logcenter.query.default_days', 7));
        if ($from->greaterThan($to)) {
            throw new LogException('LOG_RANGE_INVALID', '开始时间晚于结束时间', 422);
        }
        $maxDays = (int) config('logcenter.query.max_days', 90);
        if ($from->diffInSeconds($to) > $maxDays * 86400) {
            throw new LogException('LOG_RANGE_TOO_WIDE', "单次最多查 {$maxDays} 天", 422);
        }

        return [$from, $to, $tz];
    }

    private function time(mixed $v, string $tz): ?CarbonImmutable
    {
        if (! is_string($v) || trim($v) === '') {
            return null;
        }
        if (strlen($v) > 40) {
            throw new LogException('LOG_TIME_INVALID', '时间格式不对', 422);
        }
        try {
            return CarbonImmutable::parse(trim($v), $tz)->setTimezone('UTC');
        } catch (Throwable) {
            throw new LogException('LOG_TIME_INVALID', '时间格式不对', 422);
        }
    }

    /** @return list<string> */
    private function levels(Request $r, array $default): array
    {
        $v = $r->query('level');
        if (! is_string($v) || trim($v) === '') {
            return $default;
        }
        $out = [];
        foreach (explode(',', $v) as $l) {
            $l = strtolower(trim($l));
            if (! preg_match('/^[a-z0-9_]{1,16}$/', $l)) {
                throw new LogException('LOG_FILTER_INVALID', '筛选条件 level 取值不对', 422);
            }
            $out[] = $l;
        }

        return array_values(array_unique(array_slice($out, 0, 12)));
    }

    private function eq(Request $r, $q, string $param, string $col, string $re): void
    {
        $v = $r->query($param);
        if (! is_string($v) || trim($v) === '') {
            return;
        }
        if (! preg_match($re, trim($v))) {
            throw new LogException('LOG_FILTER_INVALID', "筛选条件 {$param} 格式不对", 422);
        }
        $q->where($col, trim($v));
    }

    private function perPage(Request $r, int $default): int
    {
        return max(1, min((int) config('logcenter.query.max_per_page', 100), (int) ($r->query('per_page', $default) ?: $default)));
    }

    private function paged(Request $r, string $endpoint, $q, array $cols, CarbonImmutable $from, CarbonImmutable $to, string $tz): JsonResponse
    {
        $perPage = $this->perPage($r, 20);
        $page = max(1, min(1000, (int) ($r->query('page', 1) ?: 1)));
        $total = (clone $q)->count();
        $items = [];
        foreach ($q->orderByDesc('at')->orderByDesc('id')->offset(($page - 1) * $perPage)->limit($perPage)->get($cols) as $row) {
            $items[] = $this->present((array) $row, $tz);
        }
        $filters = array_filter(array_intersect_key($r->query(), array_flip(['service', 'level', 'signature', 'job', 'failed', 'target'])), 'is_string');

        return $this->ok($r, $endpoint, $filters + ['page' => $page, 'per_page' => $perPage], $from, $to, $tz, [
            'items' => $items, 'page' => $page, 'per_page' => $perPage, 'total' => $total,
        ], $total);
    }

    private function ok(Request $r, string $endpoint, array $filters, CarbonImmutable $from, CarbonImmutable $to, string $tz, array $data, ?int $total = null): JsonResponse
    {
        $filters = array_filter($filters, static fn ($v) => $v !== null && $v !== '');
        $this->audit($r, $endpoint, $filters + ['from' => $from->toIso8601String(), 'to' => $to->toIso8601String()], count($data['items'] ?? []), $total);

        return $this->json($data + [
            'from' => $from->setTimezone($tz)->format('Y-m-d\TH:i:sP'),
            'to' => $to->setTimezone($tz)->format('Y-m-d\TH:i:sP'),
        ]);
    }

    private function json(array $data): JsonResponse
    {
        return response()->json(['code' => 'OK', 'message' => '', 'data' => $data], 200, [], JSON_UNESCAPED_UNICODE);
    }

    /** @param array<string, mixed> $row */
    private function present(array $row, string $tz): array
    {
        foreach (['at', 'started_at', 'ended_at'] as $k) {
            if (isset($row[$k])) {
                $utc = CarbonImmutable::parse((string) $row[$k], 'UTC');
                if ($k === 'at') {
                    $row['at_utc'] = $utc->format('Y-m-d\TH:i:s.v\Z');
                }
                $row[$k] = $utc->setTimezone($tz)->format('Y-m-d\TH:i:s.vP');
            }
        }
        if (array_key_exists('ok', $row)) {
            $row['ok'] = (bool) $row['ok'];
        }

        return $row;
    }

    private function show(mixed $v, string $tz): ?string
    {
        if (! is_string($v) || $v === '') {
            return null;
        }

        return CarbonImmutable::parse($v, 'UTC')->setTimezone($tz)->format('Y-m-d\TH:i:sP');
    }

    private function fmt(CarbonImmutable $t): string
    {
        return $t->format('Y-m-d H:i:s.v');
    }

    private function audit(Request $r, string $endpoint, array $filters, int $rows, ?int $total): void
    {
        DB::table('log_access_audit')->insert([
            'at' => CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.v'),
            'user_id' => (int) $r->attributes->get('user_id'),
            'company_id' => ((int) $r->attributes->get('company_id', 0)) ?: null,
            'endpoint' => substr($endpoint, 0, 32),
            'filters_json' => Sanitizer::json($filters, 4096),
            'rows' => $rows,
            'total' => $total,
            'ip' => filter_var((string) $r->headers->get('X-Real-Ip', ''), FILTER_VALIDATE_IP) !== false ? (string) $r->headers->get('X-Real-Ip') : null,
            'request_id' => preg_match('/^[A-Za-z0-9._:-]{1,64}$/', (string) $r->headers->get('X-Request-Id', '')) ? (string) $r->headers->get('X-Request-Id') : null,
        ]);
    }
}
