<?php

namespace App\Support\Jdy2;

use Illuminate\Http\Request;

/**
 * 网关 → billing-service 用到的「当前登录人是谁」（overlay 新增文件，套餐钱包 D 包）。
 *
 * 契约 product/10 §2：网关转发时盖上 X-Company-Role（super_admin / admin / member）和 X-Platform-Admin（1 / 0）。
 * 这两个值只在这里算，转发控制器、平台菜单注入共用一份，免得两处口径不一致（菜单能看到、点进去 403）。
 *
 * 角色来源：鉴权中间件已经取到的 /auth/me 快照里的 identity 标签（users-service AuthConstants 的
 * 「企业超级管理员 / 管理员 / 企业成员」，标签名单在 config/jdy2_guard.php 的 admin_identity_labels，第一项是超管）。
 * 不额外请求下游；没有快照（鉴权别名被还原成上游类）时退回上游菜单服务的超管判断，问不到按 member。
 */
final class BillingContext
{
    public const ROLE_SUPER_ADMIN = 'super_admin';

    public const ROLE_ADMIN = 'admin';

    public const ROLE_MEMBER = 'member';

    /** /auth/me identity 里代表超级管理员的标签（users-service AuthConstants::MEMBERSHIP_OWNER_LABEL） */
    private const SUPER_ADMIN_LABEL = '企业超级管理员';

    public static function companyRole(Request $request): string
    {
        $cached = $request->attributes->get('jdy2_billing_role');
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }
        $companyId = GatewayIdentity::companyId($request);
        $userId = GatewayIdentity::userId($request);
        $role = self::ROLE_MEMBER;
        if ($companyId > 0 && $userId > 0) {
            $me = $request->attributes->get('jdy2_me');
            if (is_array($me)) {
                $identity = isset($me['identity']) && is_string($me['identity']) ? trim($me['identity']) : '';
                if ($identity === self::SUPER_ADMIN_LABEL) {
                    $role = self::ROLE_SUPER_ADMIN;
                } elseif ($identity !== '' && in_array($identity, (array) config('jdy2_guard.admin_identity_labels', [self::SUPER_ADMIN_LABEL, '管理员']), true)) {
                    $role = self::ROLE_ADMIN;
                }
            } elseif (GatewayIdentity::isSuperAdmin($companyId, $userId)) {
                $role = self::ROLE_SUPER_ADMIN;
            }
        }
        $request->attributes->set('jdy2_billing_role', $role);

        return $role;
    }

    /**
     * 是否「平台企业的管理员」（超管或管理员）：只有这时转发 /billing/admin/* 并带 X-Platform-Admin: 1。
     * 问不到是不是平台企业（company-service 不通）时按「不是」—— 平台端是资金操作，fail-closed。
     */
    public static function isPlatformAdmin(Request $request): bool
    {
        $cached = $request->attributes->get('jdy2_billing_platform_admin');
        if (is_bool($cached)) {
            return $cached;
        }
        $companyId = GatewayIdentity::companyId($request);
        $userId = GatewayIdentity::userId($request);
        $ok = false;
        if ($companyId > 0 && $userId > 0 && GatewayIdentity::isPlatformCompany($companyId, $userId) === true) {
            $ok = in_array(self::companyRole($request), [self::ROLE_SUPER_ADMIN, self::ROLE_ADMIN], true);
        }
        $request->attributes->set('jdy2_billing_platform_admin', $ok);

        return $ok;
    }
}
