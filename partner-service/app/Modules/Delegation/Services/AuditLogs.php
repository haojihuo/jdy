<?php

namespace App\Modules\Delegation\Services;

use App\Support\Clock;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * 委托操作日志（P5 §7）：网关 spool 每分钟批量投 POST /internal/partner/audit/ingest，request_id 幂等。
 * 只接受「确实存在的委托单」的记录，company_id 必须是该委托的客户企业或沙箱企业（防止伪造的日志串到别的委托单下）。
 */
class AuditLogs
{
    /** @param list<array<string, mixed>> $items @return array{accepted:int, duplicates:int, rejected:int} */
    public function ingest(array $items): array
    {
        $accepted = 0;
        $dup = 0;
        $rejected = 0;
        $cache = [];
        foreach (array_slice($items, 0, 1000) as $it) {
            if (! is_array($it)) {
                $rejected++;

                continue;
            }
            $rid = mb_substr((string) ($it['request_id'] ?? ''), 0, 64);
            $did = (int) ($it['delegation_id'] ?? 0);
            if ($rid === '' || $did <= 0) {
                $rejected++;

                continue;
            }
            $d = $cache[$did] ??= DB::table('dlg_delegations')->where('id', $did)->first(['id', 'customer_company_id', 'sandbox_company_id']);
            $cid = (int) ($it['company_id'] ?? 0);
            if ($d === null || ! in_array($cid, array_filter([(int) $d->customer_company_id, (int) $d->sandbox_company_id]), true)) {
                $rejected++;

                continue;
            }
            try {
                $at = CarbonImmutable::parse((string) ($it['at'] ?? 'now'), Clock::TZ);
            } catch (Throwable) {
                $at = Clock::now();
            }
            $n = DB::table('dlg_audit_logs')->insertOrIgnore([
                'request_id' => $rid,
                'delegation_id' => $did,
                'real_user_id' => (int) ($it['real_user_id'] ?? 0),
                'company_id' => $cid,
                'mode' => ($it['mode'] ?? '') === 'sandbox' ? 'sandbox' : 'production',
                'method' => mb_substr(strtoupper((string) ($it['method'] ?? '')), 0, 8),
                'path' => mb_substr((string) ($it['path'] ?? ''), 0, 255),
                'route' => self::s($it['route'] ?? null, 128),
                'object_type' => self::s($it['object_type'] ?? null, 32),
                'object_id' => self::s($it['object_id'] ?? null, 64),
                'system_id' => (int) ($it['system_id'] ?? 0) ?: null,
                'column_id' => (int) ($it['column_id'] ?? 0) ?: null,
                'status' => max(0, min(999, (int) ($it['status'] ?? 0))),
                'duration_ms' => isset($it['duration_ms']) ? max(0, (int) $it['duration_ms']) : null,
                'ip' => self::s($it['ip'] ?? null, 64),
                'ua' => self::s($it['ua'] ?? null, 255),
                'body_digest' => self::s(is_string($it['body_digest'] ?? null) ? $it['body_digest'] : (isset($it['body_digest']) ? json_encode($it['body_digest'], JSON_UNESCAPED_UNICODE) : null), 1024),
                'query' => self::s(is_string($it['query'] ?? null) ? $it['query'] : (isset($it['query']) ? json_encode($it['query'], JSON_UNESCAPED_UNICODE) : null), 512),
                'month' => $at->format('Ym'),
                'at' => $at->format('Y-m-d H:i:s'),
                'created_at' => now(),
            ]);
            $n > 0 ? $accepted++ : $dup++;
        }

        return ['accepted' => $accepted, 'duplicates' => $dup, 'rejected' => $rejected];
    }

    /** @param array<string, mixed> $f @return array{items: list<array<string, mixed>>, total:int} */
    public function list(int $delegationId, array $f, int $page, int $size): array
    {
        $q = $this->query($delegationId, $f);
        $total = (clone $q)->count();
        $rows = $q->orderByDesc('at')->orderByDesc('id')->forPage($page, $size)->get();

        return ['items' => $rows->map(fn ($r) => $this->shape($r))->all(), 'total' => $total];
    }

    /** CSV（企业自己的日志，允许导出；P5 §7） */
    public function csv(int $delegationId, array $f): string
    {
        $out = fopen('php://temp', 'r+');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, ['时间', '人员', '模式', '方法', '路径', '对象类型', '对象', '状态码', '耗时(ms)', 'IP']);
        $this->query($delegationId, $f)->orderBy('at')->limit(50000)->get()->each(function ($r) use ($out) {
            fputcsv($out, [$r->at, $r->real_user_id, $r->mode, $r->method, self::csvSafe($r->path), $r->object_type, self::csvSafe((string) $r->object_id), $r->status, $r->duration_ms, $r->ip]);
        });
        rewind($out);
        $csv = (string) stream_get_contents($out);
        fclose($out);

        return $csv;
    }

    public function prune(int $years): int
    {
        return DB::table('dlg_audit_logs')->where('at', '<', Clock::now()->subYears(max(1, $years))->format('Y-m-d H:i:s'))->limit(5000)->delete();
    }

    private function query(int $delegationId, array $f)
    {
        $q = DB::table('dlg_audit_logs')->where('delegation_id', $delegationId);
        if (! empty($f['user_id'])) {
            $q->where('real_user_id', (int) $f['user_id']);
        }
        if (! empty($f['from'])) {
            $q->where('at', '>=', (string) $f['from']);
        }
        if (! empty($f['to'])) {
            $q->where('at', '<=', strlen((string) $f['to']) === 10 ? $f['to'].' 23:59:59' : (string) $f['to']);
        }
        if (! empty($f['writes_only'])) {
            $q->whereNotIn('method', ['GET', 'HEAD']);
        }

        return $q;
    }

    private function shape(object $r): array
    {
        return [
            'id' => (int) $r->id, 'request_id' => $r->request_id, 'real_user_id' => (int) $r->real_user_id, 'mode' => $r->mode,
            'method' => $r->method, 'path' => $r->path, 'object_type' => $r->object_type, 'object_id' => $r->object_id,
            'status' => (int) $r->status, 'duration_ms' => $r->duration_ms !== null ? (int) $r->duration_ms : null, 'ip' => $r->ip, 'at' => $r->at,
        ];
    }

    private static function s(mixed $v, int $max): ?string
    {
        return is_string($v) && $v !== '' ? mb_substr($v, 0, $max) : null;
    }

    /** 防 CSV 公式注入（打开时被当成公式执行） */
    private static function csvSafe(string $v): string
    {
        return $v !== '' && in_array($v[0], ['=', '+', '-', '@'], true) ? "'".$v : $v;
    }
}
