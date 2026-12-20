<?php

namespace App\Support\Billing;

use Closure;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Queue as BaseQueue;
use Illuminate\Support\Facades\Event;

/**
 * 委托计费归属（委托第二批 W3，F §5 第 19 条）：委托会话里发起的 AI 用量，扣费时要带上委托单号和付款方。
 *
 * 网关只在委托 token 的请求上写 X-Delegate-Id / X-Delegate-Payer-Company-Id（浏览器带来的同名头会被剥掉）。
 * 以前 BillingClient 只读「当前入站请求」的头：生成、对话、洞察等都是入队后由 worker 跑、在 worker 里记账，
 * 那时已经没有入站请求，委托归属就丢了，生产里的数据维护委托这部分点数会记到客户头上。
 *
 * 现在：
 *  - 入队时（Queue::createPayloadUsing）把当前的委托归属写进任务 payload 的 jdy2_delegate 段；
 *    worker 里再派生的任务（澄清 → 目录 → 流水线）沿用正在跑的任务的归属；
 *  - worker 开跑一个任务前（JobProcessing）从 payload 恢复归属，跑完 / 失败清空，常驻进程里不串到下一个任务；
 *  - billing 不可用时进待补账表的 commit 也把归属存进去，补交时照样带上（BillingClient::queue / flushPending）。
 * billing 只在带 X-Delegate-Id 时才认 payer_company_id，并向 partner-service 核对委托单（契约 H7），这里不做判断。
 */
final class DelegateAttribution
{
    public const PAYLOAD_KEY = 'jdy2_delegate';

    /** worker 里正在跑的任务带来的归属；null = 没有（此时退回读入站请求头） */
    private static ?array $current = null;

    /** @return array{delegate_id: int, payer_company_id: int}|null */
    public static function current(): ?array
    {
        return self::$current ?? self::fromRequest();
    }

    /** @param array<string, mixed>|null $ctx */
    public static function set(?array $ctx): void
    {
        self::$current = self::normalize($ctx);
    }

    /**
     * 临时以某个归属执行（补交待补账时用），执行完恢复原值。
     *
     * @template T
     *
     * @param  array<string, mixed>|null  $ctx
     * @param  Closure(): T  $fn
     * @return T
     */
    public static function with(?array $ctx, Closure $fn): mixed
    {
        $prev = self::$current;
        self::$current = self::normalize($ctx);
        try {
            return $fn();
        } finally {
            self::$current = $prev;
        }
    }

    /** 由服务提供者在 boot 时调用 */
    public static function register(): void
    {
        // 每次 boot 都挂（框架在测试收尾时会清空这组静态回调）；重复挂只是同一个键写两遍，结果一样
        BaseQueue::createPayloadUsing(static function ($connection, $queue, $payload): array {
            $ctx = self::current();

            return $ctx === null ? [] : [self::PAYLOAD_KEY => $ctx];
        });
        Event::listen(JobProcessing::class, static function (JobProcessing $e): void {
            $payload = $e->job->payload();
            self::set(is_array($payload[self::PAYLOAD_KEY] ?? null) ? $payload[self::PAYLOAD_KEY] : null);
        });
        $clear = static function (): void {
            self::$current = null;
        };
        Event::listen(JobProcessed::class, $clear);
        Event::listen(JobFailed::class, $clear);
        Event::listen(JobExceptionOccurred::class, $clear);
    }

    /** @return array{delegate_id: int, payer_company_id: int}|null */
    private static function fromRequest(): ?array
    {
        if (! app()->bound('request') || app()->runningInConsole()) {
            return null;
        }
        $in = app('request');

        return self::normalize([
            'delegate_id' => $in->headers->get('X-Delegate-Id', 0),
            'payer_company_id' => $in->headers->get('X-Delegate-Payer-Company-Id', 0),
        ]);
    }

    /**
     * @param  array<string, mixed>|null  $ctx
     * @return array{delegate_id: int, payer_company_id: int}|null
     */
    private static function normalize(?array $ctx): ?array
    {
        if ($ctx === null) {
            return null;
        }
        $id = is_numeric($ctx['delegate_id'] ?? null) ? (int) $ctx['delegate_id'] : 0;
        if ($id <= 0) {
            return null;
        }
        $payer = is_numeric($ctx['payer_company_id'] ?? null) ? (int) $ctx['payer_company_id'] : 0;

        return ['delegate_id' => $id, 'payer_company_id' => max(0, $payer)];
    }
}
