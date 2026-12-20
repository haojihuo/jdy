<?php

namespace App\Support\Jdy2;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * 平台后台 X2（overlay 新增文件）：日志中心异步导出（A3 §2.5「CSV 异步导出，L2，要填原因，写审计，文件 24 小时过期，带水印字段」）。
 *
 * log-service 现在没有导出接口（log_export_jobs 表第二波才建），所以导出在网关做：
 *   - 任务元数据与文件放网关本地 <dir>/<id>.json、<id>.csv（目录 0750、文件 0640，只给网关运行用户）；
 *   - 建任务的请求返回后，在同一个 php-fpm 进程的 terminating 回调里跑（响应已经发出去，不拖慢请求）；
 *     查状态时发现任务卡住（pending / running 超过 stale_seconds 且没有锁）会再拉起一次；也可手工 `php artisan jdy2:log-export-run`。
 *   - 跑的时候按页（每页 100）调 log-service 查询 API，条件与建任务时一致（时间窗在建任务时就定死），每页照常记 log_access_audit；
 *     遇 429 按 Retry-After 等一会儿再试。行数到 max_rows 截断（truncated=true）。
 *   - 每行末尾加两列水印：导出人（用户 ID）、导出时间。单元格以 = + - @ 开头的加 ' 防公式注入。
 * 只有建任务的人能看到 / 下载自己的任务（企业端还要同一企业）。
 */
final class LogCenterExport
{
    public const ID_PATTERN = '/^lx[0-9a-z]{26}$/';

    /** 列（按 log-service AdminQueryController::COLUMNS + at_utc），表头中文 */
    public const COLUMNS = [
        'login' => ['at' => '时间', 'user_id' => '用户ID', 'company_id' => '企业ID', 'account_masked' => '账号', 'event' => '事件', 'method' => '方式',
            'client' => '客户端', 'result' => '结果', 'fail_reason' => '失败原因', 'ip' => 'IP', 'ip_region' => '地区', 'ua' => 'UA', 'device' => '设备',
            'request_id' => '请求号', 'source' => '来源', 'at_utc' => 'UTC时间'],
        'audit' => ['at' => '时间', 'side' => '侧', 'company_id' => '企业ID', 'actor_user_id' => '操作人ID', 'actor_name' => '操作人', 'actor_company_id' => '操作人企业ID',
            'module' => '模块', 'action' => '动作', 'target_type' => '对象类型', 'target_id' => '对象ID', 'target_name' => '对象名称', 'method' => '方法', 'route' => '路径',
            'status' => '状态码', 'result' => '结果', 'error_code' => '错误码', 'level' => '级别', 'reason' => '原因', 'approval_id' => '审批单', 'diff' => '变更摘要',
            'ip' => 'IP', 'ua' => 'UA', 'duration_ms' => '耗时ms', 'request_id' => '请求号', 'source' => '来源', 'at_utc' => 'UTC时间'],
        'events' => ['at' => '时间', 'company_id' => '企业ID', 'user_id' => '用户ID', 'type' => '类型', 'ref_service' => '来源服务', 'ref_table' => '来源表', 'ref_id' => '来源ID',
            'summary' => '摘要', 'amount' => '金额(分)', 'qty' => '数量', 'request_id' => '请求号', 'source' => '来源', 'at_utc' => 'UTC时间'],
        'security' => ['at' => '时间', 'type' => '类型', 'severity' => '级别', 'company_id' => '企业ID', 'user_id' => '用户ID', 'ip' => 'IP', 'detail' => '详情',
            'handled_by' => '处理人', 'handled_at' => '处理时间', 'request_id' => '请求号', 'source' => '来源', 'at_utc' => 'UTC时间'],
        'access' => ['at' => '时间', 'user_id' => '查看人ID', 'company_id' => '查看人企业ID', 'endpoint' => '查询类别', 'filters' => '条件', 'rows' => '返回行数', 'total' => '命中总数',
            'ip' => 'IP', 'request_id' => '请求号', 'at_utc' => 'UTC时间'],
        // 企业端
        'tenant:login' => ['at' => '时间', 'user_id' => '用户ID', 'account_masked' => '账号', 'event' => '事件', 'method' => '方式', 'client' => '客户端',
            'result' => '结果', 'fail_reason' => '失败原因', 'ip' => 'IP', 'ip_region' => '地区', 'device' => '设备', 'ua' => 'UA'],
        'tenant:audit' => ['at' => '时间', 'actor_user_id' => '操作人ID', 'actor_name' => '操作人', 'module' => '模块', 'action' => '动作', 'target_type' => '对象类型',
            'target_id' => '对象ID', 'target_name' => '对象名称', 'method' => '方法', 'route' => '路径', 'status' => '状态码', 'result' => '结果', 'ip' => 'IP', 'request_id' => '请求号'],
        'tenant:platform-ops' => ['at' => '时间', 'actor_display' => '操作人', 'module' => '模块', 'action' => '动作', 'target_type' => '对象类型', 'target_id' => '对象ID',
            'target_name' => '对象名称', 'result' => '结果', 'level' => '级别', 'reason' => '原因', 'request_id' => '请求号'],
    ];

    public static function dir(): string
    {
        $dir = (string) config('jdy2_log_center.export.dir', '');

        return $dir !== '' ? rtrim($dir, '/') : storage_path('app/jdy2-log-export');
    }

    public static function validId(string $id): bool
    {
        return preg_match(self::ID_PATTERN, $id) === 1;
    }

    /**
     * 建任务（只写元数据，不跑）。
     *
     * @param  array<string, mixed>  $job  scope / kind / endpoint / query / owner_user_id / company_id / actor / reason
     * @return array<string, mixed>
     */
    public static function create(array $job): array
    {
        self::ensureDir();
        $id = 'lx'.strtolower((string) Str::ulid());
        $now = time();
        $job = array_merge($job, [
            'id' => $id,
            'status' => 'pending',
            'rows' => 0,
            'total' => null,
            'truncated' => false,
            'max_rows' => (int) config('jdy2_log_center.export.max_rows', 10000),
            'created_at' => $now,
            'expires_at' => $now + 3600 * (int) config('jdy2_log_center.export.ttl_hours', 24),
            'started_at' => null,
            'finished_at' => null,
            'size' => 0,
            'error' => null,
        ]);
        self::save($job);

        return $job;
    }

    /** @return array<string, mixed>|null */
    public static function find(string $id): ?array
    {
        if (! self::validId($id)) {
            return null;
        }
        $f = self::dir().'/'.$id.'.json';
        if (! is_file($f)) {
            return null;
        }
        $data = json_decode((string) @file_get_contents($f), true);
        if (! is_array($data) || ($data['id'] ?? null) !== $id) {
            return null;
        }
        if (in_array($data['status'] ?? '', ['done', 'failed'], true) && (int) ($data['expires_at'] ?? 0) < time()) {
            @unlink(self::dir().'/'.$id.'.csv');
            $data['status'] = 'expired';
            self::save($data);
        }

        return $data;
    }

    /**
     * 某人（某企业）的任务，新的在前，最多 50 条。
     *
     * @return list<array<string, mixed>>
     */
    public static function listFor(string $scope, int $userId, int $companyId): array
    {
        self::cleanup();
        $out = [];
        foreach (glob(self::dir().'/lx*.json') ?: [] as $f) {
            $job = self::find(basename($f, '.json'));
            if ($job !== null && self::owns($job, $scope, $userId, $companyId)) {
                $out[] = $job;
            }
        }
        usort($out, static fn ($a, $b) => ($b['created_at'] ?? 0) <=> ($a['created_at'] ?? 0));

        return array_slice($out, 0, 50);
    }

    /** @param  array<string, mixed>  $job */
    public static function owns(array $job, string $scope, int $userId, int $companyId): bool
    {
        if (($job['scope'] ?? '') !== $scope || (int) ($job['owner_user_id'] ?? 0) !== $userId || $userId <= 0) {
            return false;
        }

        return $scope !== 'tenant' || (int) ($job['company_id'] ?? 0) === $companyId;
    }

    public static function activeCount(string $scope, int $userId, int $companyId): int
    {
        $n = 0;
        foreach (self::listFor($scope, $userId, $companyId) as $job) {
            if (in_array($job['status'] ?? '', ['pending', 'running'], true)) {
                $n++;
            }
        }

        return $n;
    }

    /** @param  array<string, mixed>  $job */
    public static function isStale(array $job): bool
    {
        if (! in_array($job['status'] ?? '', ['pending', 'running'], true)) {
            return false;
        }
        $since = (int) ($job['started_at'] ?? 0) ?: (int) ($job['created_at'] ?? 0);

        return time() - $since >= (int) config('jdy2_log_center.export.stale_seconds', 120);
    }

    /** 给前端看的任务（不含查询条件里的内部字段、actor） */
    public static function present(array $job): array
    {
        return [
            'id' => $job['id'],
            'kind' => $job['kind'] ?? null,
            'status' => $job['status'] ?? null,
            'rows' => (int) ($job['rows'] ?? 0),
            'total' => $job['total'] ?? null,
            'truncated' => (bool) ($job['truncated'] ?? false),
            'max_rows' => (int) ($job['max_rows'] ?? 0),
            'size' => (int) ($job['size'] ?? 0),
            'reason' => $job['reason'] ?? null,
            'filters' => $job['filters'] ?? null,
            'error' => $job['error'] ?? null,
            'created_at' => self::iso($job['created_at'] ?? null),
            'finished_at' => self::iso($job['finished_at'] ?? null),
            'expires_at' => self::iso($job['expires_at'] ?? null),
        ];
    }

    public static function csvPath(string $id): string
    {
        return self::dir().'/'.$id.'.csv';
    }

    /** 跑一个任务（拿不到锁 = 别人在跑，直接返回）。永不抛异常。 */
    public static function run(string $id): void
    {
        if (! self::validId($id)) {
            return;
        }
        try {
            $lock = Cache::lock('jdy2:log-export:'.$id, 900);
            if (! $lock->get()) {
                return;
            }
        } catch (Throwable) {
            $lock = null;
        }
        try {
            self::runLocked($id);
        } catch (Throwable $e) {
            Log::error('jdy2_log_center.export_crashed', ['id' => $id, 'error' => mb_substr($e->getMessage(), 0, 300)]);
            $job = self::find($id);
            if ($job !== null) {
                $job['status'] = 'failed';
                $job['error'] = 'EXPORT_FAILED';
                $job['finished_at'] = time();
                self::save($job);
            }
        } finally {
            try {
                $lock?->release();
            } catch (Throwable) {
            }
        }
    }

    private static function runLocked(string $id): void
    {
        $job = self::find($id);
        if ($job === null || ! in_array($job['status'], ['pending', 'running'], true)) {
            return;
        }
        @set_time_limit(900);
        $job['status'] = 'running';
        $job['started_at'] = time();
        self::save($job);

        $colKey = $job['scope'] === 'tenant'
            ? 'tenant:'.($job['kind'] === 'my-login' ? 'login' : $job['kind'])
            : (string) $job['endpoint'];
        $cols = self::COLUMNS[$colKey] ?? null;
        if ($cols === null) {
            self::finish($job, 'failed', 'EXPORT_KIND_UNSUPPORTED');

            return;
        }
        $part = self::csvPath($id).'.part';
        $fh = @fopen($part, 'wb');
        if ($fh === false) {
            self::finish($job, 'failed', 'EXPORT_STORAGE_UNAVAILABLE');

            return;
        }
        @chmod($part, 0640);
        $by = (string) ($job['owner_user_id'] ?? '');
        $at = date_create('@'.(int) $job['created_at'])->setTimezone(new \DateTimeZone('Asia/Shanghai'))->format('Y-m-d H:i:s').' +08:00';
        fwrite($fh, "\xEF\xBB\xBF");
        fputcsv($fh, array_merge(array_values($cols), ['导出人ID', '导出时间']));

        $per = (int) config('jdy2_log_center.export.page_size', 100);
        $max = (int) $job['max_rows'];
        $rows = 0;
        $error = null;
        for ($page = 1; $page <= 10000; $page++) {
            $q = (array) $job['query'];
            $q['page'] = $page;
            $q['per_page'] = $per;
            $res = null;
            for ($try = 0; $try < 5; $try++) {
                $res = LogCenterGateway::fetch((string) $job['endpoint'], $q, (array) $job['actor'] + ['export_job' => $id]);
                if ($res['status'] !== 429) {
                    break;
                }
                $wait = (int) ($res['headers']['Retry-After'] ?? 10);
                sleep(max(1, min(30, $wait)));
            }
            if ($res === null || ! $res['ok'] || ! is_array($res['body']) || ! is_array($res['body']['data']['items'] ?? null)) {
                $error = 'LOG_QUERY_FAILED_'.(int) ($res['status'] ?? 0);
                break;
            }
            $data = $res['body']['data'];
            $job['total'] = isset($data['total']) ? (int) $data['total'] : null;
            $items = $data['items'];
            if ($job['scope'] === 'tenant') {
                $items = LogCenterGateway::tenantItems((string) $job['kind'], $items);
            }
            foreach ($items as $item) {
                if ($rows >= $max) {
                    break;
                }
                $line = [];
                foreach (array_keys($cols) as $k) {
                    $line[] = self::cell($item[$k] ?? null);
                }
                $line[] = $by;
                $line[] = $at;
                fputcsv($fh, $line);
                $rows++;
            }
            if ($rows >= $max) {
                $job['truncated'] = $job['total'] !== null ? $job['total'] > $rows : true;
                break;
            }
            if (count($items) < $per || ($job['total'] !== null && $page * $per >= $job['total'])) {
                break;
            }
            if ($page % 10 === 0) {
                $job['rows'] = $rows;
                self::save($job);
            }
        }
        fclose($fh);
        $job['rows'] = $rows;
        if ($error !== null) {
            @unlink($part);
            self::finish($job, 'failed', $error);

            return;
        }
        if (! @rename($part, self::csvPath($id))) {
            @unlink($part);
            self::finish($job, 'failed', 'EXPORT_STORAGE_UNAVAILABLE');

            return;
        }
        $job['size'] = (int) @filesize(self::csvPath($id));
        self::finish($job, 'done', null);
    }

    /** @param  array<string, mixed>  $job */
    private static function finish(array $job, string $status, ?string $error): void
    {
        $job['status'] = $status;
        $job['error'] = $error;
        $job['finished_at'] = time();
        self::save($job);
    }

    /** 单元格：数组转 JSON；以 = + - @ 制表符 回车开头的前面加 '（防 Excel 公式注入） */
    public static function cell(mixed $v): string
    {
        if ($v === null) {
            return '';
        }
        if (is_bool($v)) {
            return $v ? 'true' : 'false';
        }
        if (is_array($v) || is_object($v)) {
            $v = (string) json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        $s = (string) $v;
        if ($s !== '' && in_array($s[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            $s = "'".$s;
        }

        return $s;
    }

    /** 删过期文件（元数据留着到过期后 7 天，好让列表里看到「已过期」） */
    public static function cleanup(): void
    {
        $now = time();
        foreach (glob(self::dir().'/lx*.json') ?: [] as $f) {
            $data = json_decode((string) @file_get_contents($f), true);
            $exp = is_array($data) ? (int) ($data['expires_at'] ?? 0) : 0;
            if ($exp > 0 && $exp < $now) {
                $id = basename($f, '.json');
                @unlink(self::dir().'/'.$id.'.csv');
                @unlink(self::dir().'/'.$id.'.csv.part');
                if ($exp + 7 * 86400 < $now) {
                    @unlink($f);
                }
            }
        }
    }

    /** @param  array<string, mixed>  $job */
    private static function save(array $job): void
    {
        self::ensureDir();
        $f = self::dir().'/'.$job['id'].'.json';
        $tmp = $f.'.'.getmypid().'.tmp';
        if (@file_put_contents($tmp, (string) json_encode($job, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX) !== false) {
            @chmod($tmp, 0640);
            @rename($tmp, $f);
        }
    }

    private static function ensureDir(): void
    {
        $dir = self::dir();
        if (! is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }
    }

    private static function iso(mixed $ts): ?string
    {
        if (! is_int($ts) && ! (is_string($ts) && ctype_digit($ts))) {
            return null;
        }

        return date_create('@'.(int) $ts)->setTimezone(new \DateTimeZone('Asia/Shanghai'))->format('Y-m-d\TH:i:sP');
    }
}
