<?php

namespace App\SiteAdmin\Support;

use App\Site\Support\SiteException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * L3 的二次验证（Y1 §5，复用不另造；写法同 custops OpsIdentity::verify2fa）：
 *   1. 网关已验过本人凭证：X-Ops-Verified: 1 且带 X-Ops-Staff-Id（网关重拼，浏览器同名头不透传）→ 过；
 *   2. 否则取 X-Ops-Verify-Token（或体 verify_token）→ ops-service POST /api/v1/internal/ops/2fa/check {token, user_id}；
 *      凭证必须是本人的（已知员工号时两边一致）；
 *   3. 没带 / 无效 → 428 OPS_STEP_UP_REQUIRED；ops-service 没配 / 不通 → 503 OPS_2FA_UNAVAILABLE（fail-closed）。
 * site_admin.require_2fa=false 只给开发环境（直接过）。
 */
final class OpsStepUp
{
    /** @return array{staff_id: ?int, via: string} */
    public static function verify(Request $request, int $userId): array
    {
        $hdrStaff = (string) $request->headers->get('X-Ops-Staff-Id', '');
        $staffId = preg_match('/^[1-9][0-9]{0,17}$/', $hdrStaff) === 1 ? (int) $hdrStaff : null;
        if (! (bool) config('site_admin.require_2fa', true)) {
            return ['staff_id' => $staffId, 'via' => 'disabled'];
        }
        if ((string) $request->headers->get('X-Ops-Verified', '') === '1' && $staffId !== null) {
            return ['staff_id' => $staffId, 'via' => 'gateway'];
        }
        $token = trim((string) $request->headers->get('X-Ops-Verify-Token', ''));
        if ($token === '') {
            $token = trim((string) $request->input('verify_token', ''));
        }
        if ($token === '' || preg_match('/^[A-Za-z0-9._~-]{16,512}$/', $token) !== 1) {
            throw new SiteException(428, 'OPS_STEP_UP_REQUIRED', '这是 L3 敏感操作，请先完成二次验证（输入 6 位动态码）', ['totp_enabled' => null]);
        }
        $url = (string) config('site_admin.ops_url', '');
        $secret = (string) config('site_admin.ops_internal_token', '');
        if ($url === '' || $secret === '') {
            throw new SiteException(503, 'OPS_2FA_UNAVAILABLE', '平台员工服务未接入，暂时不能做 L3 操作');
        }
        try {
            $res = Http::timeout(3)->connectTimeout(1)->acceptJson()
                ->withHeaders(['X-Ops-Internal-Token' => $secret, 'X-Service-Name' => 'site-service'])
                ->post($url.'/api/v1/internal/ops/2fa/check', ['token' => $token, 'user_id' => $userId]);
        } catch (Throwable $e) {
            Log::warning('site_admin.2fa_unavailable', ['error' => class_basename($e)]);
            throw new SiteException(503, 'OPS_2FA_UNAVAILABLE', '二次验证服务暂时不可用，请稍后再试');
        }
        if ($res->status() >= 500 || in_array($res->status(), [401, 403], true)) {
            throw new SiteException(503, 'OPS_2FA_UNAVAILABLE', '二次验证服务暂时不可用，请稍后再试');
        }
        if ($res->successful() && $res->json('data.valid') === true) {
            $sid = (int) $res->json('data.staff_id', 0);
            if ($staffId === null || $sid <= 0 || $sid === $staffId) {
                return ['staff_id' => $staffId ?? ($sid > 0 ? $sid : null), 'via' => 'ops-service'];
            }
        }
        throw new SiteException(428, 'OPS_STEP_UP_REQUIRED', '二次验证已过期或不是本人的，请重新验证');
    }

    /**
     * 通过要求两个人都登记为平台员工（RT1）：任何一方查不到、员工对照表读不到或过期，一律拒绝。$requester = null：正在发起，只查本人。
     */
    public static function assertStaff(?int $requester, int $user): void
    {
        $cls = \Jdy2\OpsClient\SameStaff::class;
        $problem = ! class_exists($cls) ? 'STAFF_MAP_UNAVAILABLE' : ($requester === null ? $cls::problem($user) : $cls::pair($requester, $user));
        if ($problem === 'SAME_PERSON') {
            throw new SiteException(403, 'TWO_PERSON_REQUIRED', '不能复核自己提交的单子，请另一位平台员工复核');
        }
        if ($problem !== null) {
            throw new SiteException(409, $problem, class_exists($cls) ? $cls::message($problem, $requester === null) : '员工登记组件没有装好，暂时不能审核，请联系运维');
        }
    }

    /** 「不能自审」：同一 user_id，或两边员工号相同，或 Y1 SameStaff 认出是同一员工 */
    public static function samePerson(int $userA, ?int $staffA, int $userB, ?int $staffB): bool
    {
        if ($userA > 0 && $userA === $userB) {
            return true;
        }
        if ($staffA !== null && $staffB !== null && $staffA === $staffB) {
            return true;
        }
        if (class_exists(\Jdy2\OpsClient\SameStaff::class)) {
            try {
                return \Jdy2\OpsClient\SameStaff::same($userA, $userB);
            } catch (Throwable) {
                return false;
            }
        }

        return false;
    }
}
