<?php

namespace App\Support\Jdy2;

use App\Jdy2SmsAuth\SmsAuthChannel;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * jdy2 overlay 新增文件（G3，2026-12-19，功能缺口第 6 项「账号自助」）：短信通道没开时，已登录的人可以用「旧密码 + 新密码」改密码。
 *
 * 上游 AuthService::changePasswordWithCurrentPassword 只给「初始密码强制改密」用，平时改密必须短信验证码；
 * 开发服 / 多数环境没有短信通道（GET /api/v1/auth/sms/options 的 channel_ready=false），结果员工根本改不了密码。
 * 补丁 99z-g3-account-self.mjs 把那里的判断改成「不是强制改密，且短信通道可用」才要求短信；短信开了以后行为和原来一样。
 *
 * 旧密码试错有上限：每个账号 15 分钟内最多错 5 次（登录态被人拿到时，不能拿这个接口无限猜原密码）。
 */
final class PasswordChangeFallback
{
    private const MAX_FAILURES = 5;

    private const DECAY_SECONDS = 900;

    /** 短信通道能不能用；判断不了时按「能用」处理，即保持上游原来的要求（宁可要短信，也不放开） */
    public static function smsReady(): bool
    {
        try {
            return app(SmsAuthChannel::class)->ready();
        } catch (Throwable $e) {
            Log::warning('jdy2.pwd_fallback.channel_check_failed', ['error' => $e->getMessage()]);

            return true;
        }
    }

    /**
     * 在核对旧密码之前调：超过次数直接拒绝；这次旧密码不对就记一次，对了就清零。
     *
     * @throws ValidationException
     */
    public static function throttle(User $user, string $currentPassword): void
    {
        $key = 'jdy2:pwd-current:'.$user->getKey();
        if (RateLimiter::tooManyAttempts($key, self::MAX_FAILURES)) {
            $minutes = max(1, (int) ceil(RateLimiter::availableIn($key) / 60));
            throw ValidationException::withMessages([
                'current_password' => ["原密码输错次数太多，请 {$minutes} 分钟后再试；忘记原密码请联系企业管理员重置为初始密码"],
            ]);
        }
        if (Hash::check($currentPassword, (string) $user->password)) {
            RateLimiter::clear($key);
        } else {
            RateLimiter::hit($key, self::DECAY_SECONDS);
        }
    }
}
