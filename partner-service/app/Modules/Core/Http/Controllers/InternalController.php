<?php

namespace App\Modules\Core\Http\Controllers;

use App\Modules\Core\Events\PartnerEvents;
use App\Modules\Core\Services\MenuContext;
use App\Modules\Core\Services\PartnerDirectory;
use App\Modules\Core\Services\PartnerEntitlements;
use App\Modules\Core\Services\PartnerLifecycle;
use App\Modules\Core\Services\PartnerOrders;
use App\Modules\Core\Services\Rules;
use App\Support\Api;
use App\Support\Clock;
use App\Support\PartnerException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;

/** /api/v1/internal/partner/**（X-Partner-Internal-Token；网关不对外转发） */
class InternalController extends Controller
{
    /** 事件入口（Z17）：单条 {event_uid, type|event_name, payload, occurred_at} 或批量 {events:[...]}（≤ 100） */
    public function events(Request $request): JsonResponse
    {
        $list = $request->has('events') ? (array) $request->input('events') : [$request->all()];
        if (count($list) > 100) {
            throw PartnerException::validation(['events' => ['一次最多 100 条']]);
        }
        $source = (string) $request->attributes->get('service', 'external') ?: 'external';
        $out = [];
        foreach ($list as $i => $e) {
            $type = (string) ($e['type'] ?? $e['event_name'] ?? '');
            $uid = (string) ($e['event_uid'] ?? '');
            if ($type === '' || $uid === '' || ! preg_match('/^[a-z][a-z0-9_.]{2,63}$/', $type)) {
                $out[] = ['index' => $i, 'event_uid' => $uid, 'status' => 'INVALID'];

                continue;
            }
            $payload = is_array($e['payload'] ?? null) ? $e['payload'] : array_diff_key($e, array_flip(['event_uid', 'type', 'payload']));
            $new = PartnerEvents::emit($type, $payload, $uid, $source, isset($e['occurred_at']) ? (string) $e['occurred_at'] : null);
            $out[] = ['index' => $i, 'event_uid' => $uid, 'status' => $new ? 'ACCEPTED' : 'DUPLICATE'];
        }

        return Api::ok(['items' => $out]);
    }

    /** billing 支付回调（契约 H2）{order_no, type, status, ref_type, ref_id, paid_at, lines} */
    public function billingCallback(Request $request, PartnerOrders $orders): JsonResponse
    {
        $data = $request->validate(['order_no' => 'required|string|max:64', 'status' => 'required|string|max:16', 'type' => 'nullable|string|max:24', 'ref_type' => 'nullable|string|max:32', 'ref_id' => 'nullable', 'paid_at' => 'nullable|string', 'lines' => 'nullable|array', 'company_id' => 'nullable|integer', 'amount_cents' => 'nullable|integer', 'event_key' => 'nullable|string|max:128']);

        // 只校验关键字段；其余字段（event_key、penalty、paid_cents、paid_wallet_code、refund_no、refund_cents、refunded_cents、refund_to…）原样带给 handleCallback
        // X1（R1 P1-5）：回调体只当「通知」，先回查 billing 订单（状态 / 金额 / 类型 / 企业）一致才履约
        return Api::ok($orders->handleBillingCallback($data + $request->all()));
    }

    /** 网关菜单注入（契约 §6.2）。company_role / platform_admin 建议网关一并传 */
    public function menuContext(Request $request, MenuContext $menu): JsonResponse
    {
        $cid = (int) ($request->query('company_id') ?: $request->headers->get('X-Company-Id', 0));
        $uid = (int) ($request->query('user_id') ?: $request->headers->get('X-User-Id', 0));
        if ($cid <= 0 || $uid <= 0) {
            throw PartnerException::validation(['company_id' => ['company_id、user_id 必填']]);
        }
        $role = $request->query('company_role') ?? $request->headers->get('X-Company-Role');
        $pa = $request->query('platform_admin') ?? $request->headers->get('X-Platform-Admin');

        return Api::ok($menu->build($cid, $uid, $role !== null ? strtolower((string) $role) : null, $pa !== null ? in_array((string) $pa, ['1', 'true'], true) : null));
    }

    /** 每日活跃打点（网关 Jdy2ActivityPing）：(company_id, user_id, 北京日期) 唯一 */
    public function activity(Request $request): JsonResponse
    {
        $data = $request->validate([
            'company_id' => 'required|integer|min:1', 'user_id' => 'required|integer|min:1', 'day' => 'nullable|date_format:Y-m-d',
            // K 包：网关带的关联识别信号（加盐 SHA-256 的十六进制，不收明文）
            'ip_hash' => ['nullable', 'string', 'regex:/^[a-f0-9]{64}$/'], 'ua_hash' => ['nullable', 'string', 'regex:/^[a-f0-9]{64}$/'],
        ]);
        $day = $data['day'] ?? Clock::today();
        if ($day > Clock::today() || $day < Clock::now()->subDays(7)->format('Y-m-d')) {
            throw PartnerException::validation(['day' => ['只接受最近 7 天内的日期']]);
        }
        $n = DB::table('pt_activity_days')->insertOrIgnore(['company_id' => $data['company_id'], 'user_id' => $data['user_id'], 'day' => $day, 'created_at' => now()]);
        // 转给 E 的关联识别（进程内调用，等价 POST /internal/partner/score/signals）：IP → 弱信号 IP，UA → 弱信号 DEVICE。
        // E 没装 / 写失败都不影响打点本身。
        $signals = 0;
        $relations = 'App\\Modules\\Score\\Services\\Relations';
        if (class_exists($relations) && (! empty($data['ip_hash']) || ! empty($data['ua_hash']))) {
            try {
                foreach (['IP' => $data['ip_hash'] ?? null, 'DEVICE' => $data['ua_hash'] ?? null] as $kind => $hash) {
                    if (is_string($hash) && $hash !== '') {
                        app($relations)->signal((int) $data['company_id'], $kind, $hash, $day);
                        $signals++;
                    }
                }
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return Api::ok(['recorded' => $n > 0, 'signals' => $signals]);
    }

    /** 伙伴快照（P1 §8.2）：主体、各身份、合并后的能力与 p_* 权益 */
    public function entitlements(int $companyId, PartnerDirectory $dir, PartnerEntitlements $ent): JsonResponse
    {
        $s = $dir->subjectByCompany($companyId);
        if ($s === null) {
            return Api::ok(['subject' => null, 'memberships' => [], 'effective' => ['capabilities' => [], 'entitlements' => []]]);
        }
        $ms = $dir->memberships((int) $s['id']);
        $caps = [];
        foreach ($ms as $m) {
            $caps = array_merge($caps, $m['effective_capabilities']);
        }

        return Api::ok(['subject' => $s, 'memberships' => $ms, 'effective' => ['capabilities' => array_values(array_unique($caps)), 'entitlements' => $ent->snapshot((int) $s['id'])]]);
    }

    /** {company_id, membership_id?, capability?, key?, qty} → {allowed, ...} 或错误码 */
    public function check(Request $request, PartnerDirectory $dir, PartnerEntitlements $ent): JsonResponse
    {
        [$subjectId, $mid] = $this->resolve($request, $dir);
        $out = ['subject_id' => $subjectId, 'membership_id' => $mid];
        if ($request->filled('capability')) {
            $cap = (string) $request->input('capability');
            $mid ??= $dir->pickMembership($subjectId, $cap);
            if ($mid === null) {
                throw PartnerException::capabilityDenied($cap, null, [], '没有具备这项能力的身份（或有多个，需要指定 membership_id）');
            }
            $dir->assertCan($mid, $cap);
            $out['membership_id'] = $mid;
        }
        if ($request->filled('key')) {
            $res = $ent->check($subjectId, (string) $request->input('key'), max(1, (int) $request->input('qty', 1)));
            if (! $res['allowed']) {
                throw PartnerException::quotaExceeded($res['key'], $res['name'], $res['limit'], $res['used']);
            }
            $out += $res;
        }

        return Api::ok($out + ['allowed' => true]);
    }

    public function acquire(Request $request, PartnerDirectory $dir, PartnerEntitlements $ent): JsonResponse
    {
        [$subjectId] = $this->resolve($request, $dir);
        $data = $request->validate(['key' => 'required|string|max:48', 'idempotency_key' => 'required|string|max:128', 'qty' => 'nullable|integer|min:1|max:1000']);

        return Api::ok($ent->acquire($subjectId, $data['key'], $data['idempotency_key'], (int) ($data['qty'] ?? 1)));
    }

    public function release(Request $request, PartnerDirectory $dir, PartnerEntitlements $ent): JsonResponse
    {
        [$subjectId] = $this->resolve($request, $dir);
        $data = $request->validate(['key' => 'required|string|max:48', 'idempotency_key' => 'required|string|max:128']);
        $ent->release($subjectId, $data['key'], $data['idempotency_key']);

        return Api::ok(null);
    }

    /** 外部服务登记退出义务 {membership_id, kind, ref, owner, title?, deadline_at?} */
    public function registerObligation(Request $request, PartnerLifecycle $lc): JsonResponse
    {
        $d = $request->validate(['membership_id' => 'required|integer', 'kind' => 'required|string|max:16', 'ref' => 'required|string|max:64', 'owner' => 'nullable|string|max:24', 'title' => 'nullable|string|max:255', 'deadline_at' => 'nullable|date']);

        return Api::ok(['id' => $lc->registerObligation((int) $d['membership_id'], $d['kind'], $d['ref'], $d['owner'] ?? (string) $request->attributes->get('service'), $d['title'] ?? null, $d['deadline_at'] ?? null)]);
    }

    public function resolveObligation(Request $request, int $id, PartnerLifecycle $lc): JsonResponse
    {
        $lc->resolveObligation($id, $request->input('note'));

        return Api::ok(null);
    }

    /** 设置 / 解除限制标记（P4、平台工具）{membership_id, flag, on, reason, operator_id?} */
    public function holds(Request $request, PartnerLifecycle $lc, PartnerDirectory $dir): JsonResponse
    {
        $d = $request->validate(['membership_id' => 'required|integer', 'flag' => 'required|string|in:'.implode(',', Rules::FLAGS), 'on' => 'required|boolean', 'reason' => 'required|string|max:255', 'operator_id' => 'nullable|integer']);
        if ($d['on'] && ! empty($d['operator_id']) && in_array($d['flag'], Rules::DUAL_FLAGS, true)) { // 有人点的：不能从内部口绕过双人（契约 61 §8）；系统自动打的不带操作人，照旧
            throw new PartnerException('DUAL_REVIEW_REQUIRED', '人工冻结或清退伙伴要在平台端发起，由另一位同事批准', 409);
        }
        $lc->setFlag((int) $d['membership_id'], $d['flag'], (bool) $d['on'], $d['reason'], $d['operator_id'] ?? null);

        return Api::ok($dir->membership((int) $d['membership_id']));
    }

    /** @return array{0:int, 1:?int} [subject_id, membership_id] */
    private function resolve(Request $request, PartnerDirectory $dir): array
    {
        $mid = $request->filled('membership_id') ? (int) $request->input('membership_id') : null;
        if ($mid !== null) {
            $m = $dir->membership($mid) ?? throw PartnerException::notFound('身份不存在');
            if ($request->filled('company_id') && $m['company_id'] !== (int) $request->input('company_id')) {
                throw PartnerException::notFound('身份不属于这家企业');
            }

            return [$m['subject_id'], $mid];
        }
        if ($request->filled('subject_id')) {
            return [(int) $request->input('subject_id'), null];
        }
        $cid = (int) ($request->input('company_id') ?: $request->attributes->get('company_id', 0));
        $s = $cid > 0 ? $dir->subjectByCompany($cid) : null;
        if ($s === null) {
            throw PartnerException::notFound();
        }

        return [(int) $s['id'], null];
    }
}
