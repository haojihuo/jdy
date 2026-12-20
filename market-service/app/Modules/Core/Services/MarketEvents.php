<?php

namespace App\Modules\Core\Services;

use App\Support\Clock;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 进程内事件（契约 §4.2）：先写 mkt_events（event_uid 唯一 = 幂等），再同步派发给监听器。
 * installer、partner 投进来的事件（/internal/market/installer-events、/partner-events）也走这里。
 *
 *   MarketEvents::on('installation.*', fn (string $type, array $payload, string $uid) => ...);
 *   MarketEvents::emit('market.order.paid', [...], 'order.paid:MO...');   // 重复 uid 返回 false，不再派发
 *
 * 监听器抛异常不影响其他监听器；事件标 FAILED，market:outbox 每分钟重派（监听器必须幂等）。
 */
final class MarketEvents
{
    /** @var array<string, list<callable|array|string>> */
    private static array $listeners = [];

    public static function on(string $pattern, callable|array|string $listener): void
    {
        self::$listeners[$pattern][] = $listener;
    }

    public static function forget(): void
    {
        self::$listeners = [];
    }

    public static function emit(string $type, array $payload, ?string $uid = null, string $source = 'market-service'): bool
    {
        $uid = $uid !== null && $uid !== '' ? mb_substr($uid, 0, 128) : $type.':'.bin2hex(random_bytes(8));
        try {
            $id = DB::table('mkt_events')->insertGetId([
                'event_uid' => $uid, 'type' => mb_substr($type, 0, 64), 'source' => mb_substr($source, 0, 48),
                'payload' => json_encode($payload, JSON_UNESCAPED_UNICODE), 'status' => 'DONE', 'occurred_at' => Clock::ts(),
                'created_at' => now(), 'updated_at' => now(),
            ]);
        } catch (QueryException) {
            return false; // 重复 uid
        }
        self::dispatch((int) $id, $type, $payload, $uid);

        return true;
    }

    /** 重派失败的事件（market:outbox 调） */
    public static function retryFailed(int $limit = 50): int
    {
        $n = 0;
        foreach (DB::table('mkt_events')->where('status', 'FAILED')->where('tries', '<', 20)->orderBy('id')->limit($limit)->get() as $e) {
            self::dispatch((int) $e->id, (string) $e->type, Clock::decode($e->payload), (string) $e->event_uid);
            $n++;
        }

        return $n;
    }

    private static function dispatch(int $id, string $type, array $payload, string $uid): void
    {
        $errors = [];
        foreach (self::$listeners as $pattern => $list) {
            if (! self::matches($pattern, $type)) {
                continue;
            }
            foreach ($list as $l) {
                try {
                    if (is_string($l) && class_exists($l)) {
                        $l = [app($l), 'handle'];
                    } elseif (is_array($l) && is_string($l[0] ?? null)) {
                        $l = [app($l[0]), $l[1]];
                    }
                    $l($type, $payload, $uid);
                } catch (Throwable $e) {
                    $errors[] = $e->getMessage();
                    Log::warning('market.event_listener_failed', ['type' => $type, 'uid' => $uid, 'error' => $e->getMessage()]);
                }
            }
        }
        if ($errors !== []) {
            DB::table('mkt_events')->where('id', $id)->update(['status' => 'FAILED', 'error' => mb_substr(implode(' | ', $errors), 0, 2000), 'tries' => DB::raw('tries + 1'), 'updated_at' => now()]);
        } elseif (DB::table('mkt_events')->where('id', $id)->where('status', 'FAILED')->exists()) {
            DB::table('mkt_events')->where('id', $id)->update(['status' => 'DONE', 'error' => null, 'updated_at' => now()]);
        }
    }

    public static function matches(string $pattern, string $type): bool
    {
        if ($pattern === '*' || $pattern === $type) {
            return true;
        }

        return str_ends_with($pattern, '*') && str_starts_with($type, substr($pattern, 0, -1));
    }
}
