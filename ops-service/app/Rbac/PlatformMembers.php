<?php

namespace App\Rbac;

use App\Support\OpsException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * FD8 F2（E10 P1-3）：「添加员工」前核对登录用户 ID 真是平台企业的在职成员。
 *
 * 之前 linked_user_id 填 999999 也能添加成在职员工：可以给不存在 / 将来的账号预占员工身份，
 * 那个账号哪天进了平台企业就直接带着角色。这里问 users-service（GET /api/v1/users/batch?ids=&company_id=，
 * 带服务间口令 X-Internal-Service-Token）：账号存在，且在任一平台企业（ops.platform_company_ids）的成员状态是 active，才允许添加。
 *
 * 配置（server/36-ops-service.sh 写进 .env）：OPS_USERS_URL、OPS_USERS_TOKEN。
 * 没配置 / 查不到时拒绝添加（503），不放行——添加员工是低频操作，宁可让人重试也不能把校验变成摆设。
 */
final class PlatformMembers
{
    /** @return 'active'|'inactive'|'not_member'|'not_found' */
    public static function status(int $userId): string
    {
        $base = rtrim((string) config('ops.users_url', ''), '/');
        $token = (string) config('ops.users_token', '');
        if ($base === '' || $token === '') {
            throw new OpsException('MEMBER_CHECK_UNAVAILABLE', '员工服务还没接入账号服务（OPS_USERS_URL / OPS_USERS_TOKEN），暂时不能添加员工，请联系运维重跑 36-ops-service.sh', 503);
        }
        $best = 'not_member';
        $found = false;
        foreach ((array) config('ops.platform_company_ids', [1]) as $cid) {
            try {
                $resp = Http::withHeaders(['X-Internal-Service-Token' => $token])->acceptJson()->connectTimeout(2)->timeout(5)
                    ->get($base.'/api/v1/users/batch', ['ids' => (string) $userId, 'company_id' => (int) $cid]);
            } catch (Throwable $e) {
                Log::warning('ops.platform_members.unreachable', ['error' => $e->getMessage()]);
                throw new OpsException('MEMBER_CHECK_UNAVAILABLE', '账号服务暂时不可用，请稍后再试', 503);
            }
            if (! $resp->successful()) {
                Log::warning('ops.platform_members.failed', ['status' => $resp->status()]);
                throw new OpsException('MEMBER_CHECK_UNAVAILABLE', '账号服务暂时不可用，请稍后再试', 503);
            }
            foreach ((array) $resp->json('items') as $item) {
                if (! is_array($item) || (int) ($item['id'] ?? 0) !== $userId) {
                    continue;
                }
                $found = true;
                $ms = $item['member_status'] ?? null;
                if ($ms === 'active') {
                    return 'active';
                }
                if ($ms !== null) {
                    $best = 'inactive';
                }
            }
        }

        return $found ? $best : 'not_found';
    }

    /** 不是平台企业在职成员就抛 422（给「添加员工」用） */
    public static function assertActive(int $userId): void
    {
        $status = self::status($userId);
        if ($status === 'active') {
            return;
        }
        $message = match ($status) {
            'not_found' => '没有这个登录用户 ID，请到「组织权限 → 内部组织」核对成员的用户 ID',
            'inactive' => '这个用户在平台企业里已被冻结或停用，先在「内部组织」恢复他再添加',
            default => '这个用户不是平台企业的成员：先在「组织权限 → 内部组织」把他加为成员，再来添加员工',
        };
        throw new OpsException('NOT_PLATFORM_MEMBER', $message, 422, ['status' => $status]);
    }
}
