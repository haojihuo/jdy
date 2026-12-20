<?php

namespace App\Modules\Flow\Runtime;

use App\Modules\Flow\Ports\BillingClient;
use App\Modules\Flow\Support\J;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * 出站调用外发箱（P2 §4.10）：推进事务里写一行，事务提交后立即尝试一次，失败由 partner:flow-outbox 每分钟重试，
 * 指数退避，最多 10 次后标 DEAD 并告警。对方按 idempotency_key 幂等（billing 契约 §8）。
 */
class Outbox
{
    public const MAX_ATTEMPTS = 10;

    /** @var array<string, callable(array, object):void> 成功回调（按 ref_type） */
    private array $handlers = [];

    public function __construct(private readonly BillingClient $billing) {}

    public function onSuccess(string $refType, callable $fn): void
    {
        $this->handlers[$refType] = $fn;
    }

    public function push(string $method, string $path, array $payload, string $idemKey, ?string $refType = null, ?int $refId = null, string $target = 'billing'): int
    {
        $exists = DB::table('pf_outbox')->where('idempotency_key', $idemKey)->value('id');
        if ($exists !== null) {
            return (int) $exists;
        }

        return (int) DB::table('pf_outbox')->insertGetId([
            'target' => $target, 'method' => $method, 'path' => $path, 'payload' => J::enc($payload), 'idempotency_key' => $idemKey,
            'status' => 'PENDING', 'attempts' => 0, 'next_at' => now(), 'ref_type' => $refType, 'ref_id' => $refId,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** 业务已撤销：没发成的不再发。正在发的那次拦不住，应答回来由成功回调善后 */
    public function cancel(string $idemKey): void
    {
        DB::table('pf_outbox')->where('idempotency_key', $idemKey)->whereIn('status', ['PENDING', 'FAILED', 'DEAD'])->update(['status' => 'CANCELLED', 'updated_at' => now()]);
    }

    /** 发送到期的行；$ids 非空时只发这些（推进后立即尝试） @return array{done:int, failed:int} */
    public function dispatch(?array $ids = null, int $limit = 100): array
    {
        $q = DB::table('pf_outbox')->whereIn('status', ['PENDING', 'FAILED'])->where('next_at', '<=', now());
        if ($ids !== null) {
            $q = DB::table('pf_outbox')->whereIn('id', $ids)->whereIn('status', ['PENDING', 'FAILED']);
        }
        $done = 0;
        $failed = 0;
        foreach ($q->orderBy('id')->limit($limit)->get() as $row) {
            // 抢占：防止两个进程发同一行
            $claimed = DB::table('pf_outbox')->where('id', $row->id)->where('attempts', $row->attempts)->whereIn('status', ['PENDING', 'FAILED'])
                ->update(['attempts' => $row->attempts + 1, 'next_at' => now()->addMinutes(2), 'updated_at' => now()]);
            if ($claimed === 0) {
                continue;
            }
            try {
                $payload = J::dec($row->payload);
                $r = $this->billing->call($row->method, $row->path, $payload, (int) ($payload['company_id'] ?? 0), (int) ($payload['operator_id'] ?? 0));
                $okCode = ($r['body']['code'] ?? 'OK') === 'OK' || ($r['body']['code'] ?? '') === 'DUPLICATE';
                if ($r['status'] < 300 && $okCode || ($r['status'] === 409 && ($r['body']['code'] ?? '') === 'DUPLICATE')) {
                    DB::table('pf_outbox')->where('id', $row->id)->update(['status' => 'DONE', 'response' => J::enc($r['body']), 'last_error' => null, 'updated_at' => now()]);
                    if ($row->ref_type !== null && isset($this->handlers[$row->ref_type])) {
                        ($this->handlers[$row->ref_type])(is_array($r['body']['data'] ?? null) ? $r['body']['data'] : [], $row);
                    }
                    $done++;

                    continue;
                }
                // 4xx（除 409/429）是业务拒绝，重试也没用，直接 DEAD
                $dead = $r['status'] >= 400 && $r['status'] < 500 && ! in_array($r['status'], [409, 429], true);
                $this->fail($row, 'HTTP '.$r['status'].' '.($r['body']['code'] ?? '').' '.($r['body']['message'] ?? ''), $dead);
                $failed++;
            } catch (\Throwable $e) {
                $this->fail($row, $e->getMessage(), false);
                $failed++;
            }
        }

        return ['done' => $done, 'failed' => $failed];
    }

    private function fail(object $row, string $err, bool $dead): void
    {
        $attempts = (int) $row->attempts + 1;
        $dead = $dead || $attempts >= self::MAX_ATTEMPTS;
        // 发送途中被撤销的（CANCELLED）不改回待重试
        DB::table('pf_outbox')->where('id', $row->id)->whereIn('status', ['PENDING', 'FAILED'])->update([
            'status' => $dead ? 'DEAD' : 'FAILED', 'last_error' => mb_substr($err, 0, 500),
            'next_at' => now()->addSeconds(min(3600, 30 * (2 ** min(10, $attempts)))), 'updated_at' => now(),
        ]);
        if ($dead) {
            Log::error('partner.flow.outbox.dead', ['id' => $row->id, 'path' => $row->path, 'error' => $err]);
        }
    }
}
