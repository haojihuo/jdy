<?php

namespace App\Support\Jdy2\Delegation;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * jdy2 overlay 新增文件（合作伙伴 F 包）：委托会话进出时告诉 partner-service（会话列表、首次进入时间）。
 * 上报失败不影响进出本身。
 *
 * W3（F §5 第 21 条）：报不上的事件进重试队列 jdy2_delegate_session_outbox，不再只记日志：
 *  - 同一人同一张委托单（delegation_id + user_id）的事件严格按发生顺序送达：队列里还有这一组没送出去的，
 *    新事件直接排到后面，不抢先发——否则补报的旧 issued 会把 partner 那边更新的会话当成「被替换」关掉；
 *  - jdy2:delegation-session-flush 每分钟补报（按 id 顺序，指数退避，最长 1 小时一次），上报成功时也顺手补几条；
 *  - 超过保留期（默认 7 天）还没送出去的删除并记 error。网关审计日志里每个请求都有记录，会话可以从那里核对。
 * partner 地址或口令没配：整个上报关闭（与以前一致），也不入队。
 *
 * XB2（RB2 P2-9）：flush() 整段持有一把进程间文件锁（storage/framework/jdy2-delegate-session-flush.lock，非阻塞）。
 * cron 的补报和请求里顺带的补报以前各跑各的（cron 外层的 flock 只挡 cron 自己），同一行可能被两边同时读到、各发一次，
 * 同组的先后也可能被打乱。现在同一时刻只有一个 flush 在发；拿不到锁的（请求里顺带的）直接跳过，由持锁的那个或下一分钟的 cron 发。
 */
final class DelegateSessionReporter
{
    public const OUTBOX = 'jdy2_delegate_session_outbox';

    /** 上报成功后顺手补报的条数上限（别让一次换取 token 的请求被补报拖慢） */
    private const PIGGYBACK = 5;

    /** @param array<string, mixed> $payload */
    public static function report(array $payload): void
    {
        if (! self::configured()) {
            return;
        }
        $dlg = (int) ($payload['delegation_id'] ?? 0);
        $uid = (int) ($payload['user_id'] ?? 0);
        try {
            if (self::hasPending($dlg, $uid)) {
                // 这一组前面还有没送出去的：排队，保持顺序
                self::enqueue($payload, 'queued_behind_pending');
                self::flush(self::PIGGYBACK);

                return;
            }
        } catch (Throwable $e) {
            Log::warning('jdy2.delegation.session_outbox_unavailable', ['error' => $e->getMessage()]);
        }

        $error = self::send($payload);
        if ($error !== null) {
            Log::warning('jdy2.delegation.session_report_failed', ['error' => $error, 'event' => $payload['event'] ?? null]);
            self::enqueue($payload, $error);

            return;
        }
        // partner 在线：顺手把积压的补几条
        self::flush(self::PIGGYBACK);
    }

    /**
     * 补报到期的事件。某一组（delegation_id + user_id）有一条没送出去，本轮这一组后面的都不发（保序）。
     *
     * @return array{sent: int, waiting: int, dropped: int}
     */
    public static function flush(int $limit = 200): array
    {
        $out = ['sent' => 0, 'waiting' => 0, 'dropped' => 0];
        if (! self::configured() || ! self::outboxReady()) {
            return $out;
        }
        $lock = self::lock();
        if ($lock === false) {
            return $out; // 别的进程正在补报
        }
        try {
            return self::flushLocked($limit, $out);
        } finally {
            if (is_resource($lock)) {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }
    }

    /**
     * @return resource|false|null 拿到的锁；false = 被别人拿着；null = 锁文件打不开（记 warning，照常补报，不因为锁把补报整个停掉）
     */
    private static function lock(): mixed
    {
        $path = storage_path('framework/jdy2-delegate-session-flush.lock');
        $fh = @fopen($path, 'c');
        if ($fh === false) {
            Log::warning('jdy2.delegation.session_flush_lock_unavailable', ['path' => $path]);

            return null;
        }
        if (! flock($fh, LOCK_EX | LOCK_NB)) {
            fclose($fh);

            return false;
        }

        return $fh;
    }

    /**
     * @param  array{sent: int, waiting: int, dropped: int}  $out
     * @return array{sent: int, waiting: int, dropped: int}
     */
    private static function flushLocked(int $limit, array $out): array
    {
        $keepDays = max(1, (int) config('jdy2_delegation.session_outbox_keep_days', 7));
        $expired = DB::table(self::OUTBOX)->where('created_at', '<', now()->subDays($keepDays))->get(['id', 'delegation_id', 'user_id', 'event', 'attempts']);
        foreach ($expired as $row) {
            Log::error('jdy2.delegation.session_report_dropped', ['delegation_id' => $row->delegation_id, 'user_id' => $row->user_id, 'event' => $row->event, 'attempts' => $row->attempts]);
            DB::table(self::OUTBOX)->where('id', $row->id)->delete();
            $out['dropped']++;
        }

        $blocked = [];
        // 按 id 顺序看所有积压行（不只看到期的）：同组里排在前面的还没到重试时间，后面的也得等
        $rows = DB::table(self::OUTBOX)->orderBy('id')->limit(max(1, $limit) * 4)->get();
        $tried = 0;
        foreach ($rows as $row) {
            $key = $row->delegation_id.':'.$row->user_id;
            if (isset($blocked[$key])) {
                continue;
            }
            if ($row->next_attempt_at !== null && now()->lt($row->next_attempt_at)) {
                $blocked[$key] = true;
                $out['waiting']++;

                continue;
            }
            if ($tried >= $limit) {
                break;
            }
            $tried++;
            $payload = json_decode((string) $row->payload, true);
            if (! is_array($payload)) {
                DB::table(self::OUTBOX)->where('id', $row->id)->delete();

                continue;
            }
            $error = self::send($payload + ['replayed' => true]);
            if ($error === null) {
                DB::table(self::OUTBOX)->where('id', $row->id)->delete();
                $out['sent']++;

                continue;
            }
            $attempts = (int) $row->attempts + 1;
            DB::table(self::OUTBOX)->where('id', $row->id)->update([
                'attempts' => $attempts,
                'last_error' => mb_substr($error, 0, 250),
                'next_attempt_at' => now()->addSeconds(min(3600, 30 * (2 ** min(7, $attempts)))),
                'updated_at' => now(),
            ]);
            $blocked[$key] = true;
            $out['waiting']++;
        }

        return $out;
    }

    /** @return string|null 失败原因；null = 送达 */
    private static function send(array $payload): ?string
    {
        try {
            $r = Http::connectTimeout(1)->timeout(2)->acceptJson()
                ->withHeaders(['X-Partner-Internal-Token' => (string) config('jdy2_delegation.partner_internal_token'), 'X-Service-Name' => 'users-service'])
                ->post(rtrim((string) config('jdy2_delegation.partner_url'), '/').'/api/v1/internal/partner/delegation-sessions', $payload);
        } catch (Throwable $e) {
            return mb_substr($e->getMessage(), 0, 200);
        }
        if ($r->successful()) {
            return null;
        }
        // 4xx（口令错、参数错）重试也不会好，但仍入队：口令配错修好之后能补上；保留期满自然清掉
        return 'HTTP '.$r->status();
    }

    /** @param array<string, mixed> $payload */
    private static function enqueue(array $payload, string $error): void
    {
        try {
            if (! self::outboxReady()) {
                Log::warning('jdy2.delegation.session_outbox_missing', ['event' => $payload['event'] ?? null]);

                return;
            }
            DB::table(self::OUTBOX)->insert([
                'delegation_id' => (int) ($payload['delegation_id'] ?? 0),
                'user_id' => (int) ($payload['user_id'] ?? 0),
                'event' => mb_substr((string) ($payload['event'] ?? ''), 0, 16),
                'payload' => json_encode($payload, JSON_UNESCAPED_UNICODE),
                'attempts' => 0,
                'last_error' => mb_substr($error, 0, 250),
                'next_attempt_at' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } catch (Throwable $e) {
            // 连队列都写不进：只能靠日志和网关审计对账
            Log::error('jdy2.delegation.session_outbox_failed', ['error' => $e->getMessage(), 'event' => $payload['event'] ?? null]);
        }
    }

    private static function hasPending(int $delegationId, int $userId): bool
    {
        return self::outboxReady()
            && DB::table(self::OUTBOX)->where('delegation_id', $delegationId)->where('user_id', $userId)->exists();
    }

    private static function configured(): bool
    {
        return (string) config('jdy2_delegation.partner_url', '') !== '' && (string) config('jdy2_delegation.partner_internal_token', '') !== '';
    }

    private static function outboxReady(): bool
    {
        static $ready = null;
        if ($ready === true) {
            return true;
        }

        return $ready = Schema::hasTable(self::OUTBOX);
    }
}
