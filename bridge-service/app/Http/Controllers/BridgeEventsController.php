<?php

namespace App\Http\Controllers;

use App\Bridge\BridgeException;
use App\Bridge\CompanyClient;
use App\Bridge\OrgSyncService;
use App\Bridge\Payload;
use App\Bridge\SyncReport;
use App\Bridge\TenantPlanService;
use App\Bridge\TenantResolver;
use App\Models\BridgeEvent;
use App\Models\BridgeTenant;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 组织推送接收（方案 §5.5 D）：普惠智巡 outbox → sync_job → HMAC POST /bridge-api/bridge/v1/events。
 *
 *  - 幂等：eventId 唯一；已成功（ok / partial）的事件重复投递原样返回上次响应
 *  - kind：MEMBER（增量，一个或多个成员）/ MEMBER_FULL（成员全量档案，可带部门）/ DEPT_TREE（整树）/ RECONCILE（全量对账，含 prune）
 *          / TENANT_PROFILE（机构资料，v1.1）/ TENANT_PLAN（套餐 / 席位 / 有效期，v1.2）/ PING
 *  - 响应：200 {ok:true, externalIds:{staffId: jdy user_id}} ；部分失败 409 {ok:false, code:PARTIAL_FAILED, failed:[…]}（手机号脱敏）；
 *          上游不可用 503（对方退避重试）；验签失败 401（对方标 DEAD）；报文格式坏 422（对方标 DEAD，人工看）
 *  - 契约 §4.3：不认识的 kind 返回 200 {ok:true, ignored:true}（对方只会做向后兼容的增量，4xx 会在它那边堆 DEAD）
 */
class BridgeEventsController extends Controller
{
    public const KINDS = ['MEMBER', 'MEMBER_FULL', 'DEPT_TREE', 'RECONCILE', 'TENANT_PROFILE', 'TENANT_PLAN', 'PING'];

    public function __construct(
        private readonly TenantResolver $tenants,
        private readonly OrgSyncService $sync,
        private readonly CompanyClient $company,
        private readonly TenantPlanService $plans,
    ) {}

    public function ping(Request $request): JsonResponse
    {
        return response()->json([
            'ok' => true,
            'system' => (string) config('bridge.self_code'),
            'peer' => (string) $request->attributes->get('peer_system', config('bridge.peer_code')),
            'time' => now()->toIso8601String(),
            'contract' => (string) config('bridge.contract', '1.0'),
            'version' => 'bridge-service/1.2',
            'kinds' => self::KINDS,
        ]);
    }

    public function events(Request $request): JsonResponse
    {
        $body = $request->json()->all();
        if (! is_array($body) || $body === []) {
            return response()->json(['ok' => false, 'code' => 'BODY_INVALID', 'message' => '报文必须是 JSON 对象'], 422);
        }
        $eventId = Payload::str($body, ['eventId', 'event_id', 'id', 'messageId']);
        if ($eventId === '') {
            return response()->json(['ok' => false, 'code' => 'EVENT_ID_MISSING', 'message' => '报文缺少 eventId'], 422);
        }
        $eventId = mb_substr($eventId, 0, 96);
        $kind = strtoupper(Payload::str($body, ['kind', 'category']));
        $eventType = Payload::strOrNull($body, ['eventType', 'event_type', 'type', 'event']);
        if ($kind === '') {
            $kind = self::guessKind($eventType);
        }
        $data = Payload::get($body, ['data', 'payload', 'body']);
        $data = is_array($data) ? $data : $body;
        $tenantCode = Payload::str($body, ['tenant', 'tenantId', 'tenant_id', 'externalTenantId', 'external_tenant_id'])
            // 审计 Z-027：候选键里去掉 companyId / company_id，事件不能直接点名津点云企业 id
            ?: Payload::str($data, ['tenant', 'tenantId', 'tenant_id', 'externalTenantId', 'external_tenant_id', 'partnerNo', 'partner_no']);
        // 契约 §3.1 / §4.2：MEMBER_FULL / DEPT_TREE / RECONCILE 的 data 里带 partner = {id, name, status}
        $partner = Payload::get($data, ['partner']);
        $partner = is_array($partner) ? $partner : [];
        $partnerId = Payload::strOrNull($body, ['partnerId', 'partner_id', 'ownerId', 'owner_id'])
            ?? Payload::strOrNull($data, ['partnerId', 'partner_id'])
            ?? Payload::strOrNull($partner, ['id', 'partnerId', 'partner_id']);
        $partnerName = Payload::strOrNull($partner, ['name', 'partnerName']);
        $roleMap = Payload::get($body, ['roleMap', 'role_map']) ?? Payload::get($data, ['roleMap', 'role_map']);

        // 幂等
        /** @var BridgeEvent|null $event */
        $event = BridgeEvent::query()->where('event_id', $eventId)->first();
        if ($event !== null && in_array($event->result, ['ok', 'partial'], true) && is_array($event->response_json)) {
            return response()->json($event->response_json + ['replayed' => true], (int) ($event->http_status ?: 200));
        }
        if ($event === null) {
            try {
                $event = BridgeEvent::query()->create([
                    'event_id' => $eventId, 'event_type' => $eventType !== null ? mb_substr($eventType, 0, 64) : null,
                    'kind' => mb_substr($kind, 0, 32), 'tenant' => mb_substr($tenantCode, 0, 64), 'received_at' => now(), 'result' => 'pending',
                ]);
            } catch (QueryException) {
                // 审计 Z-095：同一个新 eventId 并发投递两次，第二个撞 event_id 唯一键。原来是 500，改成 409 让对端稍后重试
                return response()->json(['ok' => false, 'code' => 'EVENT_IN_PROGRESS', 'message' => '同一事件正在处理，请稍后重试', 'eventId' => $eventId], 409);
            }
        } else {
            $event->fill(['received_at' => now(), 'result' => 'pending', 'error' => null, 'kind' => mb_substr($kind, 0, 32)])->save();
        }

        $started = microtime(true);
        try {
            if ($kind === 'PING') {
                $payload = ['ok' => true, 'eventId' => $eventId, 'kind' => $kind];
                $this->finish($event, 'ok', 200, $payload, $started);

                return response()->json($payload);
            }
            if (! in_array($kind, self::KINDS, true)) {
                // 契约 §4.3：未实现 / 未知的 kind 一律 2xx 忽略（返回 4xx 会在普惠智巡侧堆 DEAD 任务）
                $payload = ['ok' => true, 'ignored' => true, 'code' => 'KIND_IGNORED', 'eventId' => $eventId, 'kind' => $kind,
                    'message' => "津点云暂不处理 kind={$kind}，已忽略（支持 ".implode(' / ', self::KINDS).'）'];
                $this->finish($event, 'ok', 200, $payload, $started);
                Log::warning('bridge.event_kind_ignored', ['event_id' => $eventId, 'kind' => $kind, 'event_type' => $eventType]);

                return response()->json($payload);
            }
            $tenant = $this->tenants->resolve($tenantCode, $partnerId, is_array($roleMap) ? $roleMap : null);
            $event->company_id = (int) $tenant->company_id;
            if ($partnerName !== null && $partnerName !== '' && $tenant->partner_name !== $partnerName) {
                $tenant->partner_name = mb_substr($partnerName, 0, 128);
                $tenant->save();
            }

            if ($kind === 'TENANT_PROFILE') {
                // 契约 v1.1 §4.4：机构资料 / 认证状态。只存档 + 同步企业名；不动成员 / 超管，证照字段不写上游认证表
                $payload = ['ok' => true, 'eventId' => $eventId, 'kind' => $kind] + $this->applyTenantProfile($tenant, $data);
                $this->finish($event, 'ok', 200, $payload, $started);

                return response()->json($payload);
            }

            if ($kind === 'TENANT_PLAN') {
                // 契约 v1.2 §4.5：套餐 / 席位 / 有效期快照。按 snapshotAt 丢旧（也返回 2xx）；锁定与席位由网关 / 成员同步执行
                $res = $this->plans->apply($tenant, $data, $eventId);
                $payload = ['ok' => true, 'eventId' => $eventId, 'kind' => $kind, 'applied' => $res['applied']];
                if (! $res['applied']) {
                    $payload['ignored'] = true;
                    $payload['reason'] = $res['reason'] ?? 'IGNORED';
                }
                $payload['plan'] = $res['plan'];
                $this->finish($event, 'ok', 200, $payload, $started);

                return response()->json($payload);
            }

            $depts = Payload::list($data, ['depts', 'departments', 'deptTree', 'dept_tree', 'tree', 'dept', 'department']);
            $members = Payload::list($data, ['members', 'member', 'staffs', 'staff', 'staffList', 'items', 'users']);
            if ($members === [] && in_array($kind, ['MEMBER', 'MEMBER_FULL'], true) && self::looksLikeMember($data)) {
                // 契约 §4.2：单成员事件的 data 就是成员对象本身（{staffId, userId, name, phone, status, …}）
                $members = [$data];
            }
            $report = new SyncReport;

            switch ($kind) {
                case 'DEPT_TREE':
                    $this->sync->syncDepts($tenant, $depts, true, $report);
                    break;
                case 'MEMBER':
                case 'MEMBER_FULL':
                    if ($depts !== []) {
                        $this->sync->syncDepts($tenant, $depts, false, $report);
                    }
                    $this->sync->syncMembers($tenant, $members, false, $report, $eventType);
                    break;
                case 'RECONCILE':
                    $this->sync->syncDepts($tenant, $depts, $depts !== [], $report);
                    $this->sync->syncMembers($tenant, $members, (bool) config('bridge.reconcile_prune'), $report, $eventType);
                    break;
                default:
                    // 走不到：上面已对非 KINDS 的 kind 返回 2xx 忽略
                    throw new BridgeException('UNKNOWN_KIND', "不认识的事件类型 kind={$kind}", 422);
            }
            $event->member_count = count($members);
            $event->dept_count = count($depts);

            if ($report->ok()) {
                $payload = ['ok' => true, 'eventId' => $eventId, 'kind' => $kind] + $report->toArray();
                unset($payload['failed']);
                $this->finish($event, 'ok', 200, $payload, $started);

                return response()->json($payload);
            }
            $n = count($report->failed);
            $first = $report->failed[0]['reason'] ?? '';
            $payload = [
                'ok' => false,
                'code' => 'PARTIAL_FAILED',
                'eventId' => $eventId,
                'kind' => $kind,
                'message' => "{$n} 项同步失败：{$first}".($n > 1 ? ' 等' : ''),
            ] + $report->toArray();
            if ($report->seats !== null) {
                // 契约 §4.5：席位超限时 message 里带 seats（上面 first 已是「成员配额已满（30/30）」），这里再给结构化字段
                $payload['seats'] = $report->seats;
                $payload['seatsUsed'] = $report->seatsUsed;
            }
            $this->finish($event, 'partial', 409, $payload, $started, $payload['message']);

            return response()->json($payload, 409);
        } catch (BridgeException $e) {
            $payload = $e->toArray() + ['eventId' => $eventId, 'kind' => $kind];
            $this->finish($event, 'error', $e->status, $payload, $started, $e->errorCode.': '.$e->getMessage());
            Log::warning('bridge.event_failed', ['event_id' => $eventId, 'kind' => $kind, 'code' => $e->errorCode, 'status' => $e->status]);

            return response()->json($payload, $e->status);
        } catch (Throwable $e) {
            $this->finish($event, 'error', 500, null, $started, get_class($e).': '.$e->getMessage());
            Log::error('bridge.event_crashed', ['event_id' => $eventId, 'kind' => $kind, 'error' => $e->getMessage(), 'at' => $e->getFile().':'.$e->getLine()]);

            return response()->json(['ok' => false, 'code' => 'INTERNAL_ERROR', 'message' => '津点云侧处理异常，请稍后重试', 'eventId' => $eventId], 500);
        }
    }

    /** @param array<string, mixed>|null $payload */
    private function finish(BridgeEvent $event, string $result, int $status, ?array $payload, float $started, ?string $error = null): void
    {
        $event->result = $result;
        $event->http_status = $status;
        $event->response_json = $payload !== null ? json_decode(json_encode($payload), true) : null;
        $event->error = $error !== null ? mb_substr($error, 0, 2000) : null;
        $event->duration_ms = (int) round((microtime(true) - $started) * 1000);
        $event->save();
    }

    /**
     * TENANT_PROFILE：机构资料存档 + 企业名同步（契约 §4.4）。
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function applyTenantProfile(BridgeTenant $tenant, array $data): array
    {
        $name = Payload::str($data, ['name', 'partnerName', 'partner_name']);
        $status = strtoupper(Payload::str($data, ['certificationStatus', 'certification_status']));
        $credit = Payload::str($data, ['unifiedCreditCode', 'unified_credit_code', 'creditCode', 'credit_code']);
        $partnerNo = Payload::strOrNull($data, ['partnerNo', 'partner_no']);

        $tenant->profile_json = $data;
        $tenant->profile_updated_at = now();
        if ($name !== '') {
            $tenant->partner_name = mb_substr($name, 0, 128);
        }
        $tenant->certification_status = $status !== '' ? mb_substr($status, 0, 16) : null;
        // 只有 APPROVED 的信用代码算数（提交中的材料不外发，对方也只在 APPROVED 时给）
        $tenant->credit_code = $status === 'APPROVED' && $credit !== '' ? mb_substr($credit, 0, 32) : null;
        if ($partnerNo !== null && $partnerNo !== '' && ($tenant->yh_partner_id === null || $tenant->yh_partner_id === '')) {
            $tenant->yh_partner_id = mb_substr($partnerNo, 0, 64);
        }
        $tenant->last_event_at = now();
        $tenant->save();

        $renamed = false;
        if ($name !== '' && (bool) config('bridge.sync_company_name', true)) {
            $company = $this->company->company((int) $tenant->company_id);
            if ($company !== null && trim((string) ($company['name'] ?? '')) !== trim($name)) {
                $this->company->updateCompany((int) $tenant->company_id, ['name' => mb_substr($name, 0, 255)]);
                $renamed = true;
            }
        }

        return ['profile' => ['name' => $name, 'certificationStatus' => $status, 'certified' => $status === 'APPROVED'], 'companyRenamed' => $renamed];
    }

    /** @param array<string, mixed> $data */
    private static function looksLikeMember(array $data): bool
    {
        foreach (['staffId', 'staff_id', 'phone', 'mobile', 'userId', 'user_id'] as $k) {
            if (array_key_exists($k, $data)) {
                return true;
            }
        }

        return false;
    }

    private static function guessKind(?string $eventType): string
    {
        $t = strtoupper((string) $eventType);

        return match (true) {
            str_contains($t, 'RECONCILE') => 'RECONCILE',
            str_contains($t, 'DEPT') => 'DEPT_TREE',
            str_contains($t, 'TENANTPROFILE') || str_contains($t, 'TENANT_PROFILE') => 'TENANT_PROFILE',
            str_contains($t, 'TENANTPLAN') || str_contains($t, 'TENANT_PLAN') || str_contains($t, 'ENTITLEMENT') || str_contains($t, 'SUBSCRIPTIONTERM') => 'TENANT_PLAN',
            str_contains($t, 'HANDOVER') => 'MEMBER_FULL',
            str_contains($t, 'PING') => 'PING',
            $t !== '' => 'MEMBER',
            default => '',
        };
    }
}
