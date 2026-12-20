<?php

namespace App\Ops;

use App\Support\CustopsException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 平台员工身份、权限点、二次验证（契约 24 F1–F4；接口按 product/admin-handoff/Y1-权限点.md §5 / §6）。
 *
 * 来源（取严，不信浏览器）：
 *   - 网关 CustopsBridgeController 重拼的头（浏览器同名头到不了这里，且整条链要 X-Custops-Gateway-Token）：
 *       X-Ops-Staff-Id   ops.perm 解析到的员工号（off 模式为空）
 *       X-Ops-Verified   = 1：网关已验过本人的 2FA 凭证（X-Ops-Verify-Token）
 *   - ops-service 内部接口（X-Ops-Internal-Token = custops_ops.ops_service.token）：
 *       GET  /api/v1/internal/ops/staff/check?user_id=&perm=   → data: {allowed, staff_id, reason}
 *       POST /api/v1/internal/ops/2fa/check {token, user_id}    → data: {valid, staff_id}
 *
 * 规则：
 *   - 员工号：网关头 > ops-service；都没有 → null，只影响单子上显示的员工号；放行审核另由 Support/StaffReview 查员工对照表，查不到就拒绝。
 *   - 同一人：Jdy2\OpsClient\SameStaff（Y1 的 packages/jdy-ops-client），再加 staff_id 相同；查不到员工身份的一律拒绝，见 Support/StaffReview。
 *   - 权限点（F3 三档，custops_ops.rbac，跟网关 JDY2_OPS_RBAC_ENFORCE 一致）：off 不判；shadow 判了只记日志；on 不满足 403 OPS_FORBIDDEN、
 *     问不到 ops-service 503 OPS_UNAVAILABLE（fail-closed）。网关 ops.perm 已按路径判过一次，这里是第二道（直连 custops 也绕不过）。
 *   - 二次验证（F4，custops_ops.require_2fa）：L3 的发起与复核都要。网关 X-Ops-Verified: 1 → 过；否则请求体 verify_token
 *     （或头 X-Ops-Verify-Token，网关若透传）交 ops-service 核验。没带 / 无效 → 428 OPS_STEP_UP_REQUIRED（前端 isOpsStepUpError 会重弹验证码）；
 *     ops-service 没接入 / 不通 → 503 OPS_2FA_UNAVAILABLE（fail-closed）。
 */
final class OpsIdentity
{
    /** @return array{user_id: int, staff_id: int|null, source: string} */
    public function resolve(Request $request): array
    {
        $cached = $request->attributes->get('cs_ops_identity');
        if (is_array($cached)) {
            return $cached;
        }
        $uid = (int) $request->attributes->get('user_id', 0);
        $hdr = (string) $request->headers->get('X-Ops-Staff-Id', '');
        if (preg_match('/^[1-9][0-9]{0,17}$/', $hdr) === 1) {
            $id = ['user_id' => $uid, 'staff_id' => (int) $hdr, 'source' => 'gateway'];
        } elseif (! $this->configured()) {
            $id = ['user_id' => $uid, 'staff_id' => null, 'source' => 'ops_not_configured'];
        } else {
            $chk = $this->check($uid, OpsActions::VIEW_PERM);
            $id = ['user_id' => $uid, 'staff_id' => $chk['staff_id'] ?? null,
                'source' => $chk === null ? 'ops_unavailable' : (($chk['staff_id'] ?? null) !== null ? 'staff' : 'not_staff')];
        }
        $request->attributes->set('cs_ops_identity', $id);

        return $id;
    }

    public function configured(): bool
    {
        return (string) config('custops_ops.ops_service.url', '') !== '' && (string) config('custops_ops.ops_service.token', '') !== '';
    }

    /** F3：按权限点放行（off / shadow / on） */
    public function authorize(Request $request, string $perm): void
    {
        $mode = (string) config('custops_ops.rbac', 'shadow');
        if ($mode === 'off') {
            return;
        }
        $uid = (int) $request->attributes->get('user_id', 0);
        $chk = $this->configured() ? $this->check($uid, $perm) : null;
        if ($chk !== null && $chk['allowed']) {
            return;
        }
        $reason = $chk === null ? ($this->configured() ? 'ops_unavailable' : 'ops_not_configured') : (string) ($chk['reason'] ?? 'missing_perm');
        if ($mode === 'shadow') {
            Log::info('custops.ops.rbac_shadow_deny', ['user_id' => $uid, 'perm' => $perm, 'reason' => $reason]);

            return;
        }
        if ($chk === null) {
            throw new CustopsException('OPS_UNAVAILABLE', '平台员工服务暂时不可用，请稍后再试', 503);
        }
        $code = match ($reason) {
            'not_staff' => 'OPS_NOT_STAFF',
            'disabled' => 'OPS_STAFF_DISABLED',
            default => 'OPS_FORBIDDEN',
        };
        throw new CustopsException($code, '没有这个操作的权限（'.$perm.'）', 403, ['perm' => $perm]);
    }

    /** 两次操作是不是同一个人（F2：按 staff_id，兼容 user_id，取严） */
    public static function samePerson(?int $staffA, int $userA, ?int $staffB, int $userB): bool
    {
        if ($userA > 0 && $userA === $userB) {
            return true;
        }
        if ($staffA !== null && $staffA > 0 && $staffA === $staffB) {
            return true;
        }
        $cls = '\\Jdy2\\OpsClient\\SameStaff';
        if ($userA > 0 && $userB > 0 && class_exists($cls)) {
            try {
                return (bool) $cls::same($userA, $userB);
            } catch (Throwable) {
                return false;
            }
        }

        return false;
    }

    /**
     * F4：L3 二次验证。通过返回 true；require_2fa 关掉返回 false（不算验过）。
     */
    public function verify2fa(Request $request): bool
    {
        if (! (bool) config('custops_ops.require_2fa', true)) {
            return false;
        }
        $id = $this->resolve($request);
        if ((string) $request->headers->get('X-Ops-Verified', '') === '1' && $id['source'] === 'gateway') {
            return true;
        }
        $token = trim((string) $request->input('verify_token', ''));
        if ($token === '') {
            $token = trim((string) $request->headers->get('X-Ops-Verify-Token', ''));
        }
        if ($token === '') {
            throw new CustopsException('OPS_STEP_UP_REQUIRED', '这是 L3 敏感操作，请先完成二次验证（输入 6 位动态码）', 428, ['totp_enabled' => null]);
        }
        if (preg_match('/^[A-Za-z0-9._~-]{16,512}$/', $token) !== 1) {
            throw new CustopsException('OPS_STEP_UP_REQUIRED', '二次验证凭证无效或已过期，请重新验证', 428);
        }
        if (! $this->configured()) {
            throw new CustopsException('OPS_2FA_UNAVAILABLE', '平台员工服务未接入，暂时不能做 L3 操作', 503);
        }
        try {
            $res = $this->client()->post(config('custops_ops.ops_service.url').'/api/v1/internal/ops/2fa/check', [
                'token' => $token, 'user_id' => $id['user_id'],
            ]);
        } catch (Throwable $e) {
            Log::warning('custops.ops.2fa_unavailable', ['error' => class_basename($e)]);
            throw new CustopsException('OPS_2FA_UNAVAILABLE', '二次验证服务暂时不可用，请稍后再试', 503);
        }
        if ($res->status() >= 500 || in_array($res->status(), [401, 403], true)) {
            throw new CustopsException('OPS_2FA_UNAVAILABLE', '二次验证服务暂时不可用，请稍后再试', 503);
        }
        if ($res->successful() && $res->json('data.valid') === true) {
            $sid = (int) $res->json('data.staff_id', 0);
            // 凭证必须是本人的：已知员工号时两边要一致
            if ($id['staff_id'] === null || $sid <= 0 || $sid === $id['staff_id']) {
                return true;
            }
        }
        throw new CustopsException('OPS_STEP_UP_REQUIRED', '二次验证已过期或不是本人的，请重新验证', 428);
    }

    /** @return array{allowed: bool, staff_id: int|null, reason: string|null}|null null = ops-service 不可用 */
    private function check(int $uid, string $perm): ?array
    {
        if ($uid <= 0) {
            return ['allowed' => false, 'staff_id' => null, 'reason' => 'not_staff'];
        }
        $ttl = (int) config('custops_ops.ops_service.cache_seconds', 30);
        $fetch = function () use ($uid, $perm): ?array {
            try {
                $res = $this->client()->get(config('custops_ops.ops_service.url').'/api/v1/internal/ops/staff/check', ['user_id' => $uid, 'perm' => $perm]);
            } catch (Throwable $e) {
                Log::warning('custops.ops.staff_unavailable', ['error' => class_basename($e)]);

                return null;
            }
            $d = $res->json('data');
            if (! $res->successful() || ! is_array($d) || ! array_key_exists('allowed', $d)) {
                return null;
            }
            $sid = (int) ($d['staff_id'] ?? 0);

            return ['allowed' => $d['allowed'] === true, 'staff_id' => $sid > 0 ? $sid : null, 'reason' => isset($d['reason']) ? (string) $d['reason'] : null];
        };
        if ($ttl <= 0) {
            return $fetch();
        }
        $key = 'cs:ops-staff:'.$uid.':'.$perm;
        $hit = Cache::get($key);
        if (is_array($hit)) {
            return $hit;
        }
        $v = $fetch();
        if ($v !== null) {
            Cache::put($key, $v, $ttl);
        }

        return $v;
    }

    private function client(): \Illuminate\Http\Client\PendingRequest
    {
        return Http::timeout((int) config('custops_ops.ops_service.timeout', 3))->connectTimeout(1)->acceptJson()
            ->withHeaders(['X-Ops-Internal-Token' => (string) config('custops_ops.ops_service.token'), 'X-Service-Name' => 'custops-service']);
    }
}
