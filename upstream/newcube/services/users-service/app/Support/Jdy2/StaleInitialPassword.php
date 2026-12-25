<?php

namespace App\Support\Jdy2;

use App\Models\User;
use Illuminate\Support\Facades\Log;

/**
 * jdy2 overlay 新增文件（XG）：代开账号很久没人用，初始密码就不再能登录。开关 STALE_INITIAL_PASSWORD_LOCK，缺省关。
 *
 * 只管同时满足三条的：还没改过初始密码、本人从没登录过、开通超过 N 天（STALE_INITIAL_PASSWORD_DAYS，缺省 7）。
 * 初始密码本身不变。恢复办法：本人用短信验证码登录，或者管理员在成员列表里「重置密码」（给的是临时密码，不受这里限制）。
 * 在密码输对之后才判断，所以不会告诉别人某个手机号有没有账号。
 */
final class StaleInitialPassword
{
    public static function check(User $user, string $password, string $field): void
    {
        if (! (bool) config('jdy2.stale_initial_password_lock', false) || ! $user->must_change_password || $user->last_login_at !== null) {
            return;
        }
        $initial = (string) config('auth.default_provision_password', '');
        $days = max(1, (int) config('jdy2.stale_initial_password_days', 7));
        if ($initial === '' || ! hash_equals($initial, $password) || $user->created_at === null || $user->created_at->gt(now()->subDays($days))) {
            return;
        }
        Log::notice('jdy2_guard.stale_initial_password_denied', ['user_id' => (int) $user->id]);
        $message = "这个账号开通后超过 {$days} 天没有登录过，初始密码已停用。请用短信验证码登录，或者请企业管理员重置密码。";
        throw new \Illuminate\Http\Exceptions\HttpResponseException(response()->json([
            'code' => 'AUTH_INITIAL_PASSWORD_EXPIRED', 'message' => $message, 'errors' => [$field => [$message]],
        ], 422));
    }
}
