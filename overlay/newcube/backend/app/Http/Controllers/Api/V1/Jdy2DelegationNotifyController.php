<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Support\Jdy2\AuthMeCache;
use App\Support\Jdy2\Jdy2DelegationActiveStore;
use App\Support\Jdy2\Jdy2DelegationPartnerClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * jdy2 委托第二批 W2（overlay 新增文件）：partner-service → 网关的委托状态推送（F §5 第 14、15 条）。
 *
 *   POST /api/v1/internal/jdy2/delegation/notify
 *   头  X-Internal-Service-Token: <INTERNAL_SERVICE_TOKEN>（或 X-Partner-Internal-Token: <PARTNER_INTERNAL_TOKEN>）
 *   体  单条 {event, company_id, delegation_id, user_ids?, until?}，或批量 {items: [单条, …]}（最多 500 条）
 *
 *   event          网关做什么
 *   active         落盘「company_id 有生效委托 delegation_id」，到期 until（unix 秒或 ISO 时间；不给 = 30 天，partner 定时续期）
 *   inactive       删掉这条标记；并让该委托的上下文缓存作废、user_ids 的鉴权缓存作废（吊销立刻生效，不等 15 秒）
 *   scope_changed  范围 / 付款方 / 敏感字段改了：上下文缓存作废（不等 30 秒）
 *   locks_changed  设计锁加了或解了：该企业的新鲜锁清单作废
 * 每种事件都会顺带作废 delegation_id 的上下文缓存和 company_id 的新鲜锁清单——多清一次没有坏处，少清一次就要等 TTL。
 *
 * 调用方是 partner-service 的 App\Modules\Delegation\Support\GatewayNotifier。推送失败不影响 partner 自己的状态机：
 * 网关这边上下文 30 秒、锁清单 30 秒仍会自然过期；active 标记丢了还有网关自己观察到的 24 小时 observed 兜底。
 * 口令没配置 / 不对一律 404（当接口不存在），与 /internal/jdy2/auth-cache/revoke 一致。
 */
class Jdy2DelegationNotifyController extends Controller
{
    private const EVENTS = ['active', 'inactive', 'scope_changed', 'locks_changed'];

    private const MAX_ITEMS = 500;

    public function notify(Request $request): JsonResponse
    {
        if (! $this->authorized($request)) {
            return response()->json(['message' => 'Not Found'], 404);
        }

        $items = $request->input('items');
        $items = is_array($items) ? array_values($items) : [$request->all()];
        if ($items === [] || count($items) > self::MAX_ITEMS) {
            return response()->json(['code' => 'VALIDATION_FAILED', 'message' => 'items 为 1~'.self::MAX_ITEMS.' 条'], 422);
        }

        $results = [];
        $failed = 0;
        foreach ($items as $i => $it) {
            $r = is_array($it) ? $this->apply($it) : ['ok' => false, 'error' => 'NOT_OBJECT'];
            if (! $r['ok']) {
                $failed++;
            }
            $results[] = ['index' => $i] + $r;
        }
        if ($failed > 0) {
            Log::warning('jdy2.delegation.notify_partial', ['failed' => $failed, 'total' => count($items)]);
        }

        // 有一条落不下就回 422 / 503，让 partner 侧知道要重推；其余已生效的不回滚（都是幂等操作）
        $status = $failed === 0 ? 200 : (collect($results)->contains(fn ($r) => ($r['error'] ?? '') === 'STORE_UNWRITABLE') ? 503 : 422);

        return response()->json(['code' => $failed === 0 ? 'OK' : 'PARTIAL', 'data' => ['results' => $results]], $status);
    }

    /**
     * @param  array<string, mixed>  $it
     * @return array{ok: bool, error?: string}
     */
    private function apply(array $it): array
    {
        $event = (string) ($it['event'] ?? '');
        $companyId = (int) ($it['company_id'] ?? 0);
        $delegationId = (int) ($it['delegation_id'] ?? 0);
        if (! in_array($event, self::EVENTS, true)) {
            return ['ok' => false, 'error' => 'BAD_EVENT'];
        }
        if ($companyId <= 0 || (in_array($event, ['active', 'inactive', 'scope_changed'], true) && $delegationId <= 0)) {
            return ['ok' => false, 'error' => 'BAD_IDS'];
        }

        // 缓存作废对所有事件都做（见类注释）
        Jdy2DelegationPartnerClient::forgetContext($delegationId);
        Jdy2DelegationPartnerClient::forgetLocks($companyId);

        if ($event === 'inactive') {
            foreach (array_slice((array) ($it['user_ids'] ?? []), 0, 200) as $uid) {
                if ((int) $uid > 0) {
                    AuthMeCache::revokeUser((int) $uid);
                }
            }
        }

        $stored = match ($event) {
            'active' => Jdy2DelegationActiveStore::activate($companyId, $delegationId, $this->until($it['until'] ?? null)),
            'inactive' => Jdy2DelegationActiveStore::deactivate($companyId, $delegationId),
            default => true,
        };

        return $stored ? ['ok' => true] : ['ok' => false, 'error' => 'STORE_UNWRITABLE'];
    }

    private function until(mixed $v): ?int
    {
        if (is_int($v) || (is_string($v) && ctype_digit($v))) {
            return (int) $v;
        }
        if (is_string($v) && $v !== '') {
            $ts = strtotime($v);

            return $ts === false ? null : $ts;
        }

        return null;
    }

    private function authorized(Request $request): bool
    {
        $pairs = [
            [(string) config('jdy2_guard.internal_service_token', ''), (string) $request->header('X-Internal-Service-Token', '')],
            [(string) config('jdy2_delegation.partner_internal_token', ''), (string) $request->header('X-Partner-Internal-Token', '')],
        ];
        foreach ($pairs as [$expected, $given]) {
            if ($expected !== '' && $given !== '' && hash_equals($expected, $given)) {
                return true;
            }
        }

        return false;
    }
}
