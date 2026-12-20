<?php

namespace App\Domain\Auth;

/**
 * 认证域常量：平台账号状态、企业成员状态、短信验证码场景。
 */
final class AuthConstants
{
    /** users.status：正常 */
    public const USER_ACCOUNT_NORMAL = 1;

    /** users.status：全平台冻结 */
    public const USER_ACCOUNT_PLATFORM_FROZEN = 2;

    /** users.status：待激活 */
    public const USER_ACCOUNT_PENDING_ACTIVATION = 3;

    /** user_companies.member_status：正常可登录 */
    public const MEMBERSHIP_ACTIVE = 'active';

    public const MEMBERSHIP_INVITED = 'invited';

    public const MEMBERSHIP_FROZEN = 'frozen';

    public const MEMBERSHIP_DISABLED = 'disabled';

    public const SMS_SCENE_REGISTER = 'register';

    public const SMS_SCENE_RESET_PASSWORD = 'reset_password';

    public const SMS_SCENE_CHANGE_PASSWORD = 'change_password';

    public const MEMBERSHIP_OWNER_LABEL = '企业超级管理员';

    public const MEMBERSHIP_ADMIN_LABEL = '管理员';

    public const MEMBERSHIP_MEMBER_LABEL = '企业成员';

    /** user_companies.permission_level / 租户 iam_user.permission_level */
    public const PERMISSION_SUPER_ADMIN = 'super_admin';

    public const PERMISSION_ADMIN = 'admin';

    public const PERMISSION_EMPLOYEE = 'employee';

    /** @return list<string> */
    public static function permissionLevels(): array
    {
        return [
            self::PERMISSION_SUPER_ADMIN,
            self::PERMISSION_ADMIN,
            self::PERMISSION_EMPLOYEE,
        ];
    }

    public static function isValidPermissionLevel(string $level): bool
    {
        return in_array($level, self::permissionLevels(), true);
    }

    /** @return list<string> */
    public static function smsScenes(): array
    {
        return [
            self::SMS_SCENE_REGISTER,
            self::SMS_SCENE_RESET_PASSWORD,
            self::SMS_SCENE_CHANGE_PASSWORD,
        ];
    }

    public static function isValidSmsScene(string $scene): bool
    {
        return in_array($scene, self::smsScenes(), true);
    }

    public const AUTH_CLIENT_PC = 'pc';

    public const AUTH_CLIENT_H5 = 'h5';

    public const AUTH_CLIENT_WECHAT_OA = 'wechat_oa';

    public const AUTH_CLIENT_MINIPROGRAM = 'miniprogram';

    /** @return list<string> */
    public static function authClients(): array
    {
        return [
            self::AUTH_CLIENT_PC,
            self::AUTH_CLIENT_H5,
            self::AUTH_CLIENT_WECHAT_OA,
            self::AUTH_CLIENT_MINIPROGRAM,
        ];
    }

    /** @return list<string> */
    public static function passwordAuthClients(): array
    {
        return [
            self::AUTH_CLIENT_PC,
            self::AUTH_CLIENT_H5,
            self::AUTH_CLIENT_MINIPROGRAM, // jdy2-overlay: miniprogram password login
        ];
    }

    public static function isValidAuthClient(string $client): bool
    {
        return in_array($client, self::authClients(), true);
    }

    public static function isValidPasswordAuthClient(string $client): bool
    {
        return in_array($client, self::passwordAuthClients(), true);
    }

    public static function sessionTokenName(string $client, bool $prelogin = false): string
    {
        $safe = self::isValidAuthClient($client) ? $client : self::AUTH_CLIENT_PC;

        return ($prelogin ? 'prelogin' : 'auth').':'.$safe;
    }

    public static function clientFromSessionTokenName(?string $name): string
    {
        if (! is_string($name) || $name === '') {
            return self::AUTH_CLIENT_PC;
        }

        if (preg_match('/^(?:auth|prelogin):([a-z0-9_]+)$/', $name, $matches) !== 1) {
            return self::AUTH_CLIENT_PC;
        }

        $client = (string) $matches[1];

        return self::isValidAuthClient($client) ? $client : self::AUTH_CLIENT_PC;
    }

    public static function guessClientFromUserAgent(?string $userAgent): string
    {
        $ua = strtolower(trim((string) $userAgent));
        if ($ua === '') {
            return self::AUTH_CLIENT_PC;
        }

        if (preg_match('/mobile|android|iphone|ipad|ipod|micromessenger/', $ua) === 1) {
            return self::AUTH_CLIENT_H5;
        }

        return self::AUTH_CLIENT_PC;
    }
}
