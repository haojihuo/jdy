<?php

namespace App\Modules\Core\Services;

use App\Support\Clock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 外发箱（契约 §4.2）：投 partner 评分事件、通知、billing 结算明细、网关 cache-bust、installer license_enforce…
 * 调用方在自己的事务里 enqueue（和业务写入一起提交），market:outbox 每分钟跑；失败指数退避（1,2,4…分钟，封顶 60 分钟），
 * 48 次后 FAILED 并告警。同一 uid（dedupe_key）只保留一条：已 DONE 的不再重发（幂等），PENDING 的用新 payload 覆盖。
 *
 *   Outbox::handler('PARTNER_EVENT', fn (array $payload) => ...);   // 在模块 ServiceProvider::boot 里注册，处理函数必须幂等
 *   app(Outbox::class)->enqueue('PARTNER_EVENT', [...], 'pe:market.order.completed:MO..:1');
 */
final class Outbox
{
    /** @var array<string, callable> */
    private static array $handlers = [];

    public static function handler(string $kind, callable $fn): void
    {
        self::$handlers[$kind] = $fn;
    }

    public static function hasHandler(string $kind): bool
    {
        return isset(self::$handlers[$kind]);
    }

    public function enqueue(string $kind, array $payload, string $uid, int $delaySeconds = 0): void
    {
        $key = mb_substr($uid, 0, 160);
        $row = DB::table('mkt_outbox')->where('dedupe_key', $key)->first();
        if ($row !== null) {
            if ($row->status === 'PENDING') {
                DB::table('mkt_outbox')->where('id', $row->id)->update(['kind' => $kind, 'payload' => json_encode($payload, JSON_UNESCAPED_UNICODE), 'updated_at' => now()]);
            }

            return;
        }
        DB::table('mkt_outbox')->insertOrIgnore([
            'kind' => $kind, 'dedupe_key' => $key, 'payload' => json_encode($payload, JSON_UNESCAPED_UNICODE), 'status' => 'PENDING', 'tries' => 0,
            'next_at' => Clock::now()->addSeconds($delaySeconds)->format('Y-m-d H:i:s'), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** @return array{done:int, failed:int, skipped:int} */
    public function run(int $limit = 200): array
    {
        $stats = ['done' => 0, 'failed' => 0, 'skipped' => 0];
        $rows = DB::table('mkt_outbox')->where('status', 'PENDING')->where('next_at', '<=', Clock::ts())->orderBy('id')->limit($limit)->get();
        foreach ($rows as $row) {
            $fn = self::$handlers[$row->kind] ?? null;
            if ($fn === null) {
                $stats['skipped']++;

                continue;
            }
            try {
                $fn(Clock::decode($row->payload));
                DB::table('mkt_outbox')->where('id', $row->id)->update(['status' => 'DONE', 'error' => null, 'tries' => $row->tries + 1, 'updated_at' => now()]);
                $stats['done']++;
            } catch (Throwable $e) {
                $tries = (int) $row->tries + 1;
                DB::table('mkt_outbox')->where('id', $row->id)->update([
                    'status' => $tries >= 48 ? 'FAILED' : 'PENDING', 'tries' => $tries, 'error' => mb_substr($e->getMessage(), 0, 1000),
                    'next_at' => Clock::now()->addMinutes(min(60, 2 ** min(6, $tries - 1)))->format('Y-m-d H:i:s'), 'updated_at' => now(),
                ]);
                if ($tries >= 48) {
                    Log::error('market.outbox_failed', ['id' => $row->id, 'kind' => $row->kind, 'error' => $e->getMessage()]);
                }
                $stats['failed']++;
            }
        }

        return $stats;
    }
}
