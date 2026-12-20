<?php

namespace App\Billing\Partner;

use App\Billing\AlertService;
use App\Billing\Catalog;
use App\Billing\Support\BillingException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 计费归属（product/13 H7、H8）：/reserve、/commit 的用量记到谁名下。
 *
 *  1. 请求带 X-Delegate-Id（网关只在委托会话里盖这个头）：才看 payer_company_id。billing 调 partner-service
 *     GET /api/v1/internal/partner/delegate-context?company_id&user_id&delegation_id → {valid, payer_company_id, ai_payer, ai_cap_points, used_points}，
 *     缓存 30 秒。付款企业以 partner-service 说的为准（请求里给的不一致时记日志、按 partner-service 的记）。
 *     ai_payer = CUSTOMER 且有上限：ai_points 预留 / strict 记账超过上限时 402 QUOTA_EXCEEDED（data.reason = DELEGATION_AI_CAP）。
 *     partner-service 不可用 / 委托无效：按 CUSTOMER 记到当前企业，并记平台告警（按小时去重）。
 *  2. 没有委托头、但当前企业是登记过的沙箱企业：记到沙箱别名的付款企业（ai-service 不用改，照常用沙箱 company_id 记账）。
 *  3. 都不是：记当前企业（和原来一样）。请求里的 payer_company_id 一概忽略。
 */
class AttributionService
{
    public function __construct(
        private readonly AlertService $alerts,
        private readonly Catalog $catalog,
    ) {}

    /**
     * @return array{company_id:int, origin_company_id:?int, delegation_id:?string, source:string, ai_payer?:string, cap?:int}
     */
    public function resolve(int $companyId, int $userId, ?string $delegationId, ?int $requestedPayer): array
    {
        $delegationId = $delegationId !== null ? trim($delegationId) : '';
        if ($delegationId !== '') {
            $ctx = $this->delegateContext($companyId, $userId, $delegationId);
            if ($ctx === null) {
                $this->alerts->raise(null, 'WARN', 'DELEGATE_CONTEXT_UNAVAILABLE', '查不到委托上下文，用量按企业自己承担记账',
                    'partner-service 不可用或委托无效；委托 '.$delegationId.' 的用量记到企业 '.$companyId.'。',
                    ['company_id' => $companyId, 'delegation_id' => $delegationId], 'delegate-ctx:'.$delegationId.':'.now()->format('YmdH'));

                return ['company_id' => $companyId, 'origin_company_id' => null, 'delegation_id' => mb_substr($delegationId, 0, 64), 'source' => 'DELEGATE_FALLBACK'];
            }
            $payer = (int) ($ctx['payer_company_id'] ?? 0) ?: $companyId;
            if ($requestedPayer !== null && $requestedPayer > 0 && $requestedPayer !== $payer) {
                Log::warning('billing.payer_mismatch', ['company_id' => $companyId, 'requested' => $requestedPayer, 'context' => $payer, 'delegation_id' => $delegationId]);
            }

            return [
                'company_id' => $payer,
                'origin_company_id' => $payer !== $companyId ? $companyId : null,
                'delegation_id' => mb_substr($delegationId, 0, 64),
                'source' => 'DELEGATE',
                'ai_payer' => strtoupper((string) ($ctx['ai_payer'] ?? 'PARTNER')),
                'cap' => (int) ($ctx['ai_cap_points'] ?? 0),
                'used_points' => (int) ($ctx['used_points'] ?? 0),
            ];
        }
        $alias = DB::table('sandbox_companies')->where('sandbox_company_id', $companyId)->where('status', 'ACTIVE')->first();
        if ($alias !== null && (int) $alias->payer_company_id > 0 && (int) $alias->payer_company_id !== $companyId) {
            return [
                'company_id' => (int) $alias->payer_company_id, 'origin_company_id' => $companyId,
                'delegation_id' => $alias->delegation_id, 'source' => 'SANDBOX',
            ];
        }

        return ['company_id' => $companyId, 'origin_company_id' => null, 'delegation_id' => null, 'source' => 'SELF'];
    }

    /**
     * 客户出 AI 点数且设了上限：超过上限就拒（只管 ai_points）。已用量取 partner-service 报的和 billing 自己记的较大者。
     *
     * @param  array<string, mixed>  $attr
     */
    public function enforceCap(array $attr, string $meterKey, int $qty): void
    {
        if (($attr['source'] ?? '') !== 'DELEGATE' || ($attr['ai_payer'] ?? '') !== 'CUSTOMER' || (int) ($attr['cap'] ?? 0) <= 0 || $meterKey !== 'ai_points') {
            return;
        }
        $cap = (int) $attr['cap'];
        $local = (int) DB::table('usage_ledger')->where('delegation_id', $attr['delegation_id'])->where('meter_key', 'ai_points')->sum('qty')
            + (int) DB::table('reservations')->where('delegation_id', $attr['delegation_id'])->where('meter_key', 'ai_points')->where('status', 'ACTIVE')->sum('qty');
        $used = max($local, (int) ($attr['used_points'] ?? 0));
        if ($used + $qty > $cap) {
            $m = $this->catalog->meter('ai_points');
            throw BillingException::quotaExceeded([
                'meter' => 'ai_points', 'name' => $m->name ?? '算力点', 'limit' => $cap, 'used' => $used, 'need' => $used + $qty,
                'unit' => $m->unit ?? '点', 'can_overage' => false, 'upgrade_to' => null,
                'reason' => 'DELEGATION_AI_CAP', 'delegation_id' => $attr['delegation_id'],
            ]);
        }
    }

    /** @return array<string, mixed>|null 不可用 / 无效时 null */
    public function delegateContext(int $companyId, int $userId, string $delegationId): ?array
    {
        $key = 'billing:delegate-ctx:'.$companyId.':'.$userId.':'.sha1($delegationId);
        $cached = Cache::get($key);
        if (is_array($cached)) {
            return $cached['ok'] ? $cached['data'] : null;
        }
        $base = $this->partnerBase();
        $data = null;
        if ($base !== '') {
            try {
                $resp = Http::timeout((int) config('billing.partner.timeout', 5))
                    ->withHeaders(['X-Partner-Internal-Token' => (string) config('billing.partner.internal_token'), 'X-Service-Name' => 'billing-service'])
                    ->acceptJson()
                    ->get($base.'/api/v1/internal/partner/delegate-context', ['company_id' => $companyId, 'user_id' => $userId, 'delegation_id' => $delegationId]);
                if ($resp->successful()) {
                    $j = $resp->json();
                    $d = is_array($j) && isset($j['data']) && is_array($j['data']) ? $j['data'] : $j;
                    if (is_array($d) && ! empty($d['valid'])) {
                        $data = $d;
                    }
                }
            } catch (Throwable $e) {
                Log::warning('billing.delegate_context_failed', ['error' => $e->getMessage()]);
            }
        }
        // 成功缓存 30 秒；失败只缓存 5 秒，别让每次请求都同步等超时
        Cache::put($key, ['ok' => $data !== null, 'data' => $data], $data !== null ? (int) config('billing.partner.delegate_cache_ttl', 30) : 5);

        return $data;
    }

    public function partnerBase(): string
    {
        $base = (string) config('billing.partner.service_url');
        if ($base !== '') {
            return $base;
        }
        $cb = (string) config('billing.partner.callback_url');
        $p = $cb !== '' ? parse_url($cb) : false;
        if (! is_array($p) || empty($p['host'])) {
            return '';
        }

        return ($p['scheme'] ?? 'http').'://'.$p['host'].(isset($p['port']) ? ':'.$p['port'] : '');
    }
}
