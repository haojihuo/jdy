<?php

namespace App\Modules\Delegation\Support;

use DateTimeInterface;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 委托第二批 W2：partner-service → 网关的委托状态推送客户端（F §5 第 14、15 条）。
 * 网关一侧是 POST /api/v1/internal/jdy2/delegation/notify（overlay Jdy2DelegationNotifyController）。
 *
 * 为什么要推：网关第一批只靠本地缓存——委托上下文缓存 30 秒（改范围最多 30 秒后才生效），「企业有生效委托」的标记
 * 只在缓存里（缓存一清、partner 又恰好宕机，设计锁就对正被委托的企业放行）。现在由这里在状态变化时主动告诉网关：
 *   active(company, delegation, until)   委托开始占用这家企业（进入干活 / 设计锁定的状态，或定时续期）→ 网关落盘标记
 *   inactive(company, delegation, users) 委托不再占用这家企业（终态、暂停收回授权后）→ 网关删标记、作废上下文和这些人的鉴权缓存
 *   scopeChanged(company, delegation)    范围 / 付款方 / 敏感字段改了 → 网关立即作废上下文缓存（30 秒兜底仍在）
 *   locksChanged(company, delegation)    设计锁加了 / 解了 → 网关作废该企业的锁清单缓存
 *   batch(items)                         定时任务批量续期用，items 每条形如 ['event' => 'active', 'company_id' => …, 'delegation_id' => …, 'until' => …]
 * company_id 一律写「客户企业」（设计锁、生效标记都按客户企业算）；沙箱企业的上下文按 delegation 作废，不需要另推。
 *
 * 调用约定（W4 在 Delegation 状态机里调用，本类不改状态、不读库）：
 *   - 一律在本地事务提交之后调；返回 bool，**从不抛异常**，推送失败只记 warning —— 网关侧有 30 秒缓存过期和 24 小时
 *     observed 标记兜底，不能因为网关暂时不可用就让委托状态机失败；
 *   - active 建议在 delegation:tick 里对所有在途委托定时再推一次（幂等续期），这样某次推送丢了也会被补上。
 *
 * 配置（不新增 .env 键也能用）：
 *   config('delegation.gateway_url')   网关地址；没配置（null）= http://127.0.0.1:8081；配置成空串 = 关闭推送（单测可用）
 *   config('delegation.internal_service_token')（INTERNAL_SERVICE_TOKEN）→ 头 X-Internal-Service-Token；
 *   没配置时退回 config('partner.internal_token')（PARTNER_INTERNAL_TOKEN）→ 头 X-Partner-Internal-Token（网关两者都认）。
 * 非 final：单测里可以 mock 或换成假实现。
 */
class GatewayNotifier
{
    public const PATH = '/api/v1/internal/jdy2/delegation/notify';

    private const DEFAULT_URL = 'http://127.0.0.1:8081';

    public function active(int $companyId, int $delegationId, ?DateTimeInterface $until = null): bool
    {
        return $this->batch([array_filter([
            'event' => 'active', 'company_id' => $companyId, 'delegation_id' => $delegationId,
            'until' => $until?->getTimestamp(),
        ], static fn ($v) => $v !== null)]);
    }

    /** @param list<int> $userIds 这张委托里的伙伴人员（网关据此立即作废他们的鉴权缓存） */
    public function inactive(int $companyId, int $delegationId, array $userIds = []): bool
    {
        return $this->batch([[
            'event' => 'inactive', 'company_id' => $companyId, 'delegation_id' => $delegationId,
            'user_ids' => array_values(array_filter(array_map('intval', $userIds), static fn (int $v) => $v > 0)),
        ]]);
    }

    public function scopeChanged(int $companyId, int $delegationId): bool
    {
        return $this->batch([['event' => 'scope_changed', 'company_id' => $companyId, 'delegation_id' => $delegationId]]);
    }

    public function locksChanged(int $companyId, int $delegationId = 0): bool
    {
        return $this->batch([['event' => 'locks_changed', 'company_id' => $companyId, 'delegation_id' => $delegationId]]);
    }

    /**
     * 一次推多条（最多 500 条一批，超出自动分批）。全部被网关接受才返回 true。
     *
     * @param  list<array<string, mixed>>  $items
     */
    public function batch(array $items): bool
    {
        $items = array_values(array_filter($items, static fn ($i) => is_array($i) && (int) ($i['company_id'] ?? 0) > 0));
        if ($items === []) {
            return true;
        }
        $ok = true;
        foreach (array_chunk($items, 500) as $chunk) {
            $ok = $this->send($chunk) && $ok;
        }

        return $ok;
    }

    /** @param list<array<string, mixed>> $items */
    protected function send(array $items): bool
    {
        $base = config('delegation.gateway_url');
        $base = $base === null ? self::DEFAULT_URL : rtrim(trim((string) $base), '/');
        if ($base === '') {
            return false;
        }
        $headers = ['Accept' => 'application/json', 'X-Service-Name' => 'partner-service'];
        $svc = (string) config('delegation.internal_service_token', '');
        $partner = (string) config('partner.internal_token', '');
        if ($svc !== '') {
            $headers['X-Internal-Service-Token'] = $svc;
        } elseif ($partner !== '') {
            $headers['X-Partner-Internal-Token'] = $partner;
        } else {
            Log::warning('delegation.gateway_notify_no_token');

            return false;
        }

        try {
            $r = Http::connectTimeout(2)->timeout(5)->withHeaders($headers)->post($base.self::PATH, ['items' => $items]);
        } catch (Throwable $e) {
            Log::warning('delegation.gateway_notify_failed', ['error' => $e->getMessage(), 'events' => array_column($items, 'event')]);

            return false;
        }
        if (! $r->successful()) {
            Log::warning('delegation.gateway_notify_rejected', ['status' => $r->status(), 'events' => array_column($items, 'event'),
                'results' => is_array($r->json('data.results')) ? array_slice($r->json('data.results'), 0, 20) : null]);

            return false;
        }

        return true;
    }
}
