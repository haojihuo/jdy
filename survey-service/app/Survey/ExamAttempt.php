<?php

namespace App\Survey;

use Illuminate\Support\Facades\Cache;

/**
 * 考试作答的「开考凭证」（审计 Z-054）。
 *
 * 原来开考时间、用时、是否超时全是填写端自己报的：带上 timeout=true 就能绕过必答交空卷拿答案，限时形同虚设。
 * 现在点「开始答题」时由服务端签发一枚带开考时间的令牌（HMAC，密钥是 APP_KEY），交卷时带回来，用时由服务端自己算。
 *
 * 令牌本身不落库。为了不让「刷新页面重新领一枚令牌」把计时清零，同一个人（登录用户按 user_id，匿名按设备标识）
 * 对同一份问卷同一版本的第一次开考时间记在缓存里，之后再领拿到的还是那个时间；交卷成功后清掉，允许多次作答的问卷可以重新开始。
 * 匿名考生换一个设备标识仍然能重新计时——匿名考试做不到可靠限时 / 限次，这一点在发布时给出提示（见 SurveyController::publishWarnings）。
 */
final class ExamAttempt
{
    /**
     * @return array{token: string, started_at: int}
     */
    public static function issue(int $surveyId, int $version, ?string $who, int $timeLimitMin): array
    {
        $now = now()->getTimestamp();   // 用框架时钟而不是 time()，测试里才能拨表
        $startedAt = $now;
        if ($who !== null) {
            // 记到「时限 + 1 天」：过了这个时间再来视为一次新的作答
            $ttl = max(1, $timeLimitMin) * 60 + 86400;
            $key = self::cacheKey($surveyId, $version, $who);
            Cache::add($key, $now, $ttl);
            $startedAt = (int) Cache::get($key, $now);
        }
        $payload = self::b64(json_encode(['s' => $surveyId, 'v' => $version, 't' => $startedAt, 'w' => $who === null ? '' : self::whoHash($who)]));

        return ['token' => $payload.'.'.self::sign($payload), 'started_at' => $startedAt];
    }

    /**
     * 校验令牌；通过返回服务端记录的开考时间戳，否则 null（篡改、别的问卷 / 版本 / 别人的令牌、开考时间在未来）。
     */
    public static function verify(mixed $token, int $surveyId, int $version, ?string $who): ?int
    {
        if (! is_string($token) || strlen($token) > 600 || substr_count($token, '.') !== 1) {
            return null;
        }
        [$payload, $sig] = explode('.', $token);
        if (! hash_equals(self::sign($payload), $sig)) {
            return null;
        }
        $data = json_decode((string) base64_decode(strtr($payload, '-_', '+/'), true), true);
        if (! is_array($data) || (int) ($data['s'] ?? 0) !== $surveyId || (int) ($data['v'] ?? 0) !== $version) {
            return null;
        }
        // 复核 R2-14：令牌必须绑定作答人。原来不带设备标识领的令牌对任何人都有效，开考时间就是领取时刻——
        // 看完题临交卷前再领一枚，服务端算出来的用时只有几秒
        $w = (string) ($data['w'] ?? '');
        if ($w === '' || $who === null || ! hash_equals($w, self::whoHash($who))) {
            return null;
        }
        $t = (int) ($data['t'] ?? 0);

        return $t > 0 && $t <= now()->getTimestamp() + 5 ? $t : null;
    }

    public static function forget(int $surveyId, int $version, ?string $who): void
    {
        if ($who !== null) {
            Cache::forget(self::cacheKey($surveyId, $version, $who));
        }
    }

    /** 作答人标识：登录用户 u:<id>，匿名 d:<设备标识>，都没有则 null */
    public static function who(?int $userId, ?string $deviceId): ?string
    {
        if ($userId !== null && $userId > 0) {
            return 'u:'.$userId;
        }

        return $deviceId !== null ? 'd:'.$deviceId : null;
    }

    private static function cacheKey(int $surveyId, int $version, string $who): string
    {
        return "survey:exam-start:{$surveyId}:{$version}:".self::whoHash($who);
    }

    private static function whoHash(string $who): string
    {
        return substr(hash('sha256', $who), 0, 24);
    }

    private static function sign(string $payload): string
    {
        return self::b64(hash_hmac('sha256', 'exam-attempt|'.$payload, (string) config('app.key'), true));
    }

    private static function b64(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }
}
