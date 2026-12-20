<?php

namespace App\Support\Jdy2;

use Illuminate\Validation\ValidationException;

/**
 * jdy2 overlay 新增文件（审计修复 Z-070）：代开账号的默认密码必须是配置出来的，没有就拒绝代开。
 *
 * 上游 config/auth.php 在没配 DEFAULT_PROVISION_PASSWORD 时回退到一个人人都猜得到的字面量，
 * 代开出来的账号在本人改密之前，知道手机号就能登录。20-identity.mjs 把这个回退值改成空串，
 * 并把 UserPlatformProvisionService 里两处取默认密码的地方换成这里的 require()。
 */
final class ProvisionPassword
{
    /**
     * 只拦「等于没设」的值（空、不到 6 位）。
     * 平台方 2026-12-15 确认：员工初始密码就是约定的 123456，首次登录由 must_change_password 强制改密，所以不再按弱口令拒绝。
     */
    private const MIN_LENGTH = 6;

    /**
     * @throws ValidationException
     */
    public static function require(): string
    {
        $password = (string) config('auth.default_provision_password', '');
        if (strlen($password) < self::MIN_LENGTH) {
            throw ValidationException::withMessages([
                'mobile' => ['平台尚未配置代开账号的初始密码，暂时不能为未注册的手机号开通账号，请联系平台管理员。'],
            ]);
        }

        return $password;
    }
}
