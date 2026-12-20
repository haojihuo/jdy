<?php

namespace App\Modules\Core\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 对外调用补偿队列（pt_outbox，P1 §10.14：billing 不可用时状态先迁、资金 / 权益动作后补）。
 * 同一 dedupe_key 只保留一条待办，处理器每次按当前状态重算要做的事（所以合并是安全的）。
 * 处理器：Core 注册 GRANTS_SYNC、GIFT_GRANT；其他模块可在 ModuleServiceProvider 里 Outbox::handler('KIND', fn(array $payload) => ...)。
 */
class Outbox
{
    /** @var array<string, callable> */
    private static array $handlers = [];

    public static function handler(string $kind, callable $fn): void
    {
        self::$handlers[$kind] = $fn;
    }

    public function enqueue(string $kind, string $dedupeKey, array $payload, int $delaySeconds = 60): void
    {
        $exists = DB::table('pt_outbox')->where('dedupe_key', $dedupeKey)->first();
        if ($exists !== null) {
            DB::table('pt_outbox')->where('id', $exists->id)->update(['kind' => $kind, 'payload' => json_encode($payload, JSON_UNESCAPED_UNICODE), 'status' => 'PENDING', 'next_at' => now()->addSeconds($delaySeconds), 'updated_at' => now()]);

            return;
        }
        DB::table('pt_outbox')->insert(['kind' => $kind, 'dedupe_key' => mb_substr($dedupeKey, 0, 128), 'payload' => json_encode($payload, JSON_UNESCAPED_UNICODE), 'status' => 'PENDING', 'tries' => 0, 'next_at' => now()->addSeconds($delaySeconds), 'created_at' => now(), 'updated_at' => now()]);
    }

    /** 补偿成功后把同键的待办清掉 */
    public function done(string $dedupeKey): void
    {
        DB::table('pt_outbox')->where('dedupe_key', $dedupeKey)->where('status', 'PENDING')->update(['status' => 'DONE', 'updated_at' => now()]);
    }

    /** @return array{done:int, failed:int} */
    public function run(int $limit = 100): array
    {
        $stats = ['done' => 0, 'failed' => 0];
        $rows = DB::table('pt_outbox')->where('status', 'PENDING')->where('next_at', '<=', now())->orderBy('id')->limit($limit)->get();
        foreach ($rows as $row) {
            $fn = self::$handlers[$row->kind] ?? null;
            if ($fn === null) {
                continue;
            }
            try {
                $fn(json_decode((string) $row->payload, true) ?: []);
                DB::table('pt_outbox')->where('id', $row->id)->update(['status' => 'DONE', 'error' => null, 'tries' => $row->tries + 1, 'updated_at' => now()]);
                $stats['done']++;
            } catch (Throwable $e) {
                $tries = (int) $row->tries + 1;
                // 一直重试（间隔逐步拉长到 1 小时），超过 48 次标 FAILED 并告警，平台可手工处理
                DB::table('pt_outbox')->where('id', $row->id)->update([
                    'status' => $tries >= 48 ? 'FAILED' : 'PENDING',
                    'tries' => $tries,
                    'error' => mb_substr($e->getMessage(), 0, 500),
                    'next_at' => now()->addMinutes(min(60, $tries * 5)),
                    'updated_at' => now(),
                ]);
                if ($tries >= 48) {
                    Log::error('partner.outbox_failed', ['id' => $row->id, 'kind' => $row->kind, 'error' => $e->getMessage()]);
                }
                $stats['failed']++;
            }
        }

        return $stats;
    }
}
