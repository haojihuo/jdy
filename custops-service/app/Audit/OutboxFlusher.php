<?php

namespace App\Audit;

use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * 补交本地 cs_audit_outbox 里还没交给 jdy-log-client 的行（X3 / 契约 23 E1：投递 log-service 由 jdy-log-client 负责，
 * 本命令不再自己发 HTTP）。没交出去的原因只有：日志中心开关关着、jdy_log_outbox 写失败，或第一波遗留的未投递行。
 * source_id = 本地行号，与第一波直投时相同，log-service 按 (source, source_id) 去重，不会重复入库。
 * 已交出的行保留 keep_days 天（「平台操作记录」页签读它），之后删掉。
 */
final class OutboxFlusher
{
    /** @return array{sent: int, failed: int, purged: int, skipped: bool} */
    public function flush(int $maxBatches = 10): array
    {
        $purged = $this->purge();
        if (! (bool) config('jdy_log.enabled', true)) {
            return ['sent' => 0, 'failed' => 0, 'purged' => $purged, 'skipped' => true];
        }
        $size = (int) config('custops.log.batch', 200);
        $sent = 0;
        $failed = 0;
        for ($i = 0; $i < $maxBatches; $i++) {
            $now = now();
            $rows = DB::table('cs_audit_outbox')->whereNull('sent_at')
                ->where(fn ($q) => $q->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', $now->format('Y-m-d H:i:s')))
                ->orderBy('id')->limit($size)->get();
            if ($rows->isEmpty()) {
                break;
            }
            $ok = [];
            foreach ($rows as $r) {
                if (AuditLogger::handOff((array) $r)) {
                    $ok[] = $r->id;
                } else {
                    $attempts = (int) $r->attempts + 1;
                    DB::table('cs_audit_outbox')->where('id', $r->id)->update([
                        'attempts' => $attempts, 'next_attempt_at' => $now->copy()->addMinutes(min(60, 2 ** min(6, $attempts - 1)))->format('Y-m-d H:i:s'),
                        'updated_at' => $now->format('Y-m-d H:i:s'),
                    ]);
                    $failed++;
                }
            }
            if ($ok !== []) {
                DB::table('cs_audit_outbox')->whereIn('id', $ok)->update(['sent_at' => $now->format('Y-m-d H:i:s'), 'updated_at' => $now->format('Y-m-d H:i:s')]);
                $sent += count($ok);
            }
            if ($ok === []) {
                break;
            }
        }

        return ['sent' => $sent, 'failed' => $failed, 'purged' => $purged, 'skipped' => false];
    }

    private function purge(): int
    {
        try {
            $before = now()->subDays((int) config('custops.log.keep_days', 90))->format('Y-m-d H:i:s');

            return DB::table('cs_audit_outbox')->whereNotNull('sent_at')->where('sent_at', '<', $before)->delete();
        } catch (Throwable) {
            return 0;
        }
    }
}
