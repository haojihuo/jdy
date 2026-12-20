<?php

namespace App\Modules\Core\Events;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * 契约 §4 事件入口：emit() 先写 pt_events（event_uid 唯一，重复忽略），再 event() 派发 PartnerEvent。
 * 外部服务 POST /api/v1/internal/partner/events 也走这里。
 *
 * 订阅：在模块的 ModuleServiceProvider::boot() 里
 *     PartnerEvents::on('membership.exit_requested', [MyListener::class, 'handle']);   // 或闭包；支持 'membership.*'
 * 监听器拿到的参数是 PartnerEvent。监听器必须幂等（失败的事件会被 partner:events-retry 整体重派，最多 5 次）。
 * 单个监听器抛异常只记日志并把事件标成 FAILED，不影响别的监听器，也不回滚 emit 方的事务。
 */
final class PartnerEvents
{
    /** 本次进程里各监听器的失败（按事件 uid），派发完成后落库 */
    private static array $failures = [];

    /**
     * @param array<string, mixed> $payload
     * @return bool 是否新事件（false = event_uid 已存在，被忽略）
     */
    public static function emit(string $type, array $payload, ?string $uid = null, string $source = 'partner-service', ?string $occurredAt = null): bool
    {
        $uid = $uid !== null && $uid !== '' ? mb_substr($uid, 0, 128) : $type.':'.Str::uuid()->toString();
        $inserted = DB::table('pt_events')->insertOrIgnore([
            'event_uid' => $uid,
            'type' => mb_substr($type, 0, 64),
            'payload' => json_encode($payload, JSON_UNESCAPED_UNICODE),
            'source' => mb_substr($source, 0, 48),
            'status' => 'PENDING',
            'occurred_at' => $occurredAt ?? now(),
            'created_at' => now(),
        ]);
        if ($inserted === 0) {
            return false;
        }
        event(new PartnerEvent($type, $payload, $uid, $source, $occurredAt));
        // ShouldDispatchAfterCommit：不在事务里时上面已同步派发完；在事务里时提交后派发，再由 afterCommit 记录结果
        DB::afterCommit(static fn () => self::markDispatched($uid));

        return true;
    }

    /**
     * 订阅事件。$pattern 支持精确名或通配（'membership.*'、'*'）。
     *
     * @param callable|array{0: class-string, 1: string}|class-string $listener 可调用、[类, 方法] 或带 handle() 的类名
     */
    public static function on(string $pattern, callable|array|string $listener): void
    {
        Event::listen(PartnerEvent::class, static function (PartnerEvent $e) use ($pattern, $listener): void {
            if (! Str::is($pattern, $e->type)) {
                return;
            }
            try {
                if (is_string($listener) && ! is_callable($listener)) {
                    app($listener)->handle($e);
                } elseif (is_array($listener) && is_string($listener[0])) {
                    app($listener[0])->{$listener[1]}($e);
                } else {
                    $listener($e);
                }
            } catch (Throwable $ex) {
                $name = is_string($listener) ? $listener : (is_array($listener) ? (is_string($listener[0]) ? $listener[0] : get_class($listener[0])).'@'.$listener[1] : 'closure');
                self::$failures[$e->uid][] = $name.': '.mb_substr($ex->getMessage(), 0, 200);
                Log::error('partner.event_listener_failed', ['uid' => $e->uid, 'type' => $e->type, 'listener' => $name, 'error' => $ex->getMessage()]);
                if (app()->runningUnitTests() && config('partner.rethrow_listener_errors', false)) {
                    throw $ex;
                }
            }
        });
    }

    /** 派发完成后记录状态（有监听器失败就标 FAILED，等重试命令重派） */
    public static function markDispatched(string $uid): void
    {
        $errors = self::$failures[$uid] ?? [];
        unset(self::$failures[$uid]);
        DB::table('pt_events')->where('event_uid', $uid)->update([
            'status' => $errors === [] ? 'DISPATCHED' : 'FAILED',
            'error' => $errors === [] ? null : mb_substr(implode(' | ', $errors), 0, 500),
            'tries' => DB::raw('tries + 1'),
            'dispatched_at' => now(),
        ]);
        if ($errors === []) {
            self::settled($uid);
        }
    }

    /**
     * 所有监听器都成功执行完之后的钩子（K 包）：PartnerEvents::afterAll('membership.exit_requested', fn (PartnerEvent $e) => ...)。
     * 为什么需要：有的判断必须等「所有模块都处理过这条事件」才能做——典型是退出：D/E/F/G 在各自的 exit_requested 监听器里
     * 登记义务，A 如果在某个监听器（或 emit 方事务提交前）就判断「没有义务 → EXITED」，后面的模块再登记就晚了。
     * 用 Laravel 事件挂在容器上（不是静态数组），测试里每个用例重建应用时不会累积。钩子抛错只记日志。
     */
    public static function afterAll(string $pattern, callable $fn): void
    {
        Event::listen(PartnerEventSettled::class, static function (PartnerEventSettled $s) use ($pattern, $fn): void {
            if (! Str::is($pattern, $s->event->type)) {
                return;
            }
            try {
                $fn($s->event);
            } catch (Throwable $ex) {
                Log::error('partner.event_after_all_failed', ['uid' => $s->event->uid, 'type' => $s->event->type, 'error' => $ex->getMessage()]);
                if (app()->runningUnitTests() && config('partner.rethrow_listener_errors', false)) {
                    throw $ex;
                }
            }
        });
    }

    private static function settled(string $uid): void
    {
        $row = DB::table('pt_events')->where('event_uid', $uid)->first(['type', 'payload', 'source', 'occurred_at']);
        if ($row === null) {
            return;
        }
        event(new PartnerEventSettled(new PartnerEvent((string) $row->type, json_decode((string) $row->payload, true) ?: [], $uid, (string) ($row->source ?? 'partner-service'), $row->occurred_at ? (string) $row->occurred_at : null)));
    }

    /** 重新派发一条已落库的事件（重试命令用）。监听器须幂等 */
    public static function redispatch(object $row): void
    {
        $payload = json_decode((string) $row->payload, true) ?: [];
        event(new PartnerEvent((string) $row->type, $payload, (string) $row->event_uid, (string) ($row->source ?? 'partner-service'), $row->occurred_at ? (string) $row->occurred_at : null));
        self::markDispatched((string) $row->event_uid);
    }
}
