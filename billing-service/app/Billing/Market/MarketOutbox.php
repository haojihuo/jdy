<?php

namespace App\Billing\Market;

use App\Billing\AlertService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 应用市场相关的外发箱（照 PartnerCallbackService 的做法，product/15 MH2 / MH6 / MH8）。
 *
 * 三种外发，都在业务事务里写一行 market_outbox（event_key 唯一，同一件事只排一次），事务提交后顺手发一次，
 * 没发成的由 billing:market-outbox（billing:settle 里也会顺带跑一轮）按退避重试，用完次数标 DEAD + CRITICAL 告警：
 *   MARKET_CALLBACK  订单付款 / 关单 / 取消 / 退款结果 → market POST BILLING_MARKET_CALLBACK_URL，
 *                    头 X-Market-Internal-Token（回调专用口令 BILLING_MARKET_CALLBACK_TOKEN）。market 收到后还要反查订单（MZ6）。
 *   EDITION_GIFT     套餐版本开通 → market POST {service}/api/v1/internal/market/edition-gifts（公共口令 BILLING_MARKET_INTERNAL_TOKEN）
 *   PARTNER_EVENT    伙伴欠款逾期 / 结清 → partner-service POST {service}/api/v1/internal/partner/events（X-Partner-Internal-Token）
 * 对方回 2xx 即算送达（对方按 event_key / event_uid 幂等）。
 */
class MarketOutbox
{
    public const MARKET_CALLBACK = 'MARKET_CALLBACK';

    public const EDITION_GIFT = 'EDITION_GIFT';

    public const PARTNER_EVENT = 'PARTNER_EVENT';

    public function __construct(private readonly AlertService $alerts) {}

    /** 写外发箱（调用方在事务里）。payload 必须带 event_key。 */
    public function enqueue(string $kind, string $refNo, array $payload): void
    {
        $key = mb_substr((string) $payload['event_key'], 0, 120);
        DB::table('market_outbox')->insertOrIgnore([
            'event_key' => $key,
            'kind' => $kind,
            'ref_no' => mb_substr($refNo, 0, 64),
            'payload' => json_encode($payload, JSON_UNESCAPED_UNICODE),
            'status' => 'PENDING',
            'attempts' => 0,
            'next_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** 事务提交后顺手发这一单号的（失败不抛，留给重试） */
    public function flush(string $refNo): void
    {
        try {
            $this->dispatch(20, $refNo);
        } catch (Throwable $e) {
            Log::warning('billing.market_outbox.flush_failed', ['ref_no' => $refNo, 'error' => $e->getMessage()]);
        }
    }

    /** market-service 根地址：配了就用，没配就从回调地址推（协议 + 主机 + 端口） */
    public static function marketBase(): string
    {
        $base = (string) config('billing.market.service_url');
        if ($base !== '') {
            return $base;
        }

        return self::originOf((string) config('billing.market.callback_url'));
    }

    public static function partnerBase(): string
    {
        $base = (string) config('billing.partner.service_url');
        if ($base !== '') {
            return $base;
        }

        return self::originOf((string) config('billing.partner.callback_url'));
    }

    private static function originOf(string $url): string
    {
        $p = parse_url($url);
        if (! is_array($p) || empty($p['host'])) {
            return '';
        }

        return ($p['scheme'] ?? 'http').'://'.$p['host'].(isset($p['port']) ? ':'.$p['port'] : '');
    }

    /**
     * 这一类外发发到哪、带什么头。没配好返回 null（只排队不计次数，配好后自动补发）。
     *
     * @return array{0:string, 1:array<string,string>}|null
     */
    private function target(string $kind): ?array
    {
        switch ($kind) {
            case self::MARKET_CALLBACK:
                $url = (string) config('billing.market.callback_url');
                $token = (string) config('billing.market.callback_token');

                return $url !== '' && $token !== '' ? [$url, ['X-Market-Internal-Token' => $token]] : null;
            case self::EDITION_GIFT:
                $base = self::marketBase();
                // MD 安全复核（P1）：赠品发放会给企业开授权，只认 billing → market 专用口令（同支付回调），公共市场内部口令发不了
                $token = (string) config('billing.market.callback_token');

                return $base !== '' && $token !== '' ? [$base.'/api/v1/internal/market/edition-gifts', ['X-Market-Internal-Token' => $token]] : null;
            case self::PARTNER_EVENT:
                $base = self::partnerBase();
                $token = (string) config('billing.partner.internal_token');

                return $base !== '' && $token !== '' ? [$base.'/api/v1/internal/partner/events', ['X-Partner-Internal-Token' => $token]] : null;
        }

        return null;
    }

    /** 发一批到期的。返回 [sent, failed, dead]。 */
    public function dispatch(int $limit = 50, ?string $refNo = null): array
    {
        $stats = ['sent' => 0, 'failed' => 0, 'dead' => 0];
        $q = DB::table('market_outbox')->where('status', 'PENDING')
            ->where(fn ($w) => $w->whereNull('next_at')->orWhere('next_at', '<=', now()));
        if ($refNo !== null) {
            $q->where('ref_no', $refNo);
        }
        $rows = $q->orderBy('id')->limit($limit)->get();
        $backoff = (array) config('billing.market.callback_backoff_minutes', [1, 5, 30]);
        foreach ($rows as $row) {
            $target = $this->target((string) $row->kind);
            if ($target === null) {
                continue;
            }
            // 抢占：先把 next_at 往后推，别的进程同时跑也不会重复发同一条
            $claimed = DB::table('market_outbox')->where('id', $row->id)->where('status', 'PENDING')->where('attempts', $row->attempts)
                ->update(['next_at' => now()->addMinutes(5), 'updated_at' => now()]);
            if ($claimed === 0) {
                continue;
            }
            [$url, $headers] = $target;
            $error = null;
            try {
                $resp = Http::timeout((int) config('billing.market.timeout', 5))
                    ->withHeaders($headers + ['X-Service-Name' => 'billing-service'])
                    ->acceptJson()
                    ->post($url, json_decode((string) $row->payload, true));
                if ($resp->successful()) {
                    DB::table('market_outbox')->where('id', $row->id)->update([
                        'status' => 'DONE', 'attempts' => (int) $row->attempts + 1, 'done_at' => now(), 'last_error' => null, 'updated_at' => now(),
                    ]);
                    $stats['sent']++;

                    continue;
                }
                $error = 'HTTP '.$resp->status().' '.mb_substr((string) $resp->body(), 0, 300);
            } catch (Throwable $e) {
                $error = mb_substr($e->getMessage(), 0, 400);
            }
            $attempts = (int) $row->attempts + 1;
            if ($attempts >= count($backoff)) {
                DB::table('market_outbox')->where('id', $row->id)->update([
                    'status' => 'DEAD', 'attempts' => $attempts, 'last_error' => $error, 'updated_at' => now(),
                ]);
                $this->alerts->raise(null, 'CRITICAL', 'MARKET_OUTBOX_DEAD', '外发多次失败（'.$row->kind.'）：'.$row->ref_no,
                    $error, ['kind' => $row->kind, 'ref_no' => $row->ref_no, 'event_key' => $row->event_key], 'market-outbox-dead:'.$row->event_key);
                $stats['dead']++;
            } else {
                DB::table('market_outbox')->where('id', $row->id)->update([
                    'attempts' => $attempts, 'next_at' => now()->addMinutes((int) $backoff[$attempts - 1]), 'last_error' => $error, 'updated_at' => now(),
                ]);
                $stats['failed']++;
            }
        }

        return $stats;
    }

    /** 命令入口：带进程锁，免得 billing:settle 和 billing:market-outbox 叠着跑 */
    public function dispatchLocked(int $limit = 100): ?array
    {
        $lock = Cache::lock('billing:market-outbox', 300);
        if (! $lock->get()) {
            return null;
        }
        try {
            return $this->dispatch($limit);
        } finally {
            $lock->release();
        }
    }
}
