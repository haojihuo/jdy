<?php

namespace App\Jobs\Concerns;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 会话级互斥：同一个生成会话同一时刻只允许一个后台任务在改它的蓝图（审计 Z-120）。
 *
 * 接口层已经保证「一个会话一次只开一个回合」，所以正常情况下撞不上；这里兜的是：
 *   - 重复派发（两次并发点击穿过了接口层的判断）；
 *   - 队列把一个还在跑的任务又发给了第二个 worker（retry_after 配小了的后果，见 Z-068）。
 * 只有一个 worker 时它们串行、第二个基本空转；worker 加到多个之后就会并行改同一份蓝图，必须互斥。
 *
 * 拿不到锁先等一小会儿：对话任务收尾时会顺手派流水线任务，流水线任务可能在对话任务放锁前就被别的 worker 领走。
 * 等过了还拿不到 = 确实有另一个任务在跑这个会话，本任务直接跳过，不碰回合状态（那是正在跑的任务的）。
 * 同一进程里嵌套（sync 队列下任务里派任务）直接放行，否则会自己等自己。
 * 锁带过期时间（任务超时 + 余量），worker 被强杀也会自己释放；failed() 里另外主动释放一次。
 */
trait SessionMutex
{
    /**
     * @param  callable(): void  $work
     */
    protected function withSessionLock(int $sessionId, callable $work): void
    {
        if (isset(SessionMutexState::$held[$sessionId])) {
            SessionMutexState::$held[$sessionId]++;
            try {
                $work();
            } finally {
                SessionMutexState::$held[$sessionId]--;
            }

            return;
        }

        $ttl = max(60, (int) ($this->timeout ?? 900)) + 60;
        $lock = Cache::lock(self::sessionLockKey($sessionId), $ttl);

        try {
            $lock->block((int) config('deepseek.session_lock_wait', 30));
        } catch (LockTimeoutException) {
            Log::warning('ai.job.session_busy_skipped', ['job' => static::class, 'session_id' => $sessionId]);

            return;
        } catch (Throwable $e) {
            // 缓存出问题不能让生成整体停摆：记日志后不加锁直接跑（退回到修复前的行为）
            Log::warning('ai.job.session_lock_failed', ['job' => static::class, 'session_id' => $sessionId, 'error' => $e->getMessage()]);
            $work();

            return;
        }

        SessionMutexState::$held[$sessionId] = 1;
        try {
            $work();
        } finally {
            unset(SessionMutexState::$held[$sessionId]);
            try {
                $lock->release();
            } catch (Throwable) {
                // 过期后被别人拿走了，无所谓
            }
        }
    }

    /** 任务被判失败（超时 / 被强杀后由队列判失败）时调用：把可能残留的锁放掉，让用户的重试不用等锁过期 */
    protected function releaseSessionLock(int $sessionId): void
    {
        unset(SessionMutexState::$held[$sessionId]);
        try {
            Cache::lock(self::sessionLockKey($sessionId))->forceRelease();
        } catch (Throwable) {
        }
    }

    protected static function sessionLockKey(int $sessionId): string
    {
        return 'ai_gen:job:'.$sessionId;
    }
}

/**
 * 本进程持有的会话锁（会话 id → 嵌套层数）。
 * 单独放一个类：trait 里的静态属性是「每个使用它的类各一份」，对话任务里嵌套派流水线任务时就互相看不见了。
 */
final class SessionMutexState
{
    /** @var array<int, int> */
    public static array $held = [];
}
