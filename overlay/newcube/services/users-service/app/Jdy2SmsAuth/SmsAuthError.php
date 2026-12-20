<?php

namespace App\Jdy2SmsAuth;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * jdy2 overlay 新增文件（SL 包）：短信登录 / 找回密码的业务错误。
 * 响应形状与上游 ApiError 一致：{code, message, errors: {字段: [message]}}，PC 取 errors 第一条、H5 取 message，都能直接显示。
 */
final class SmsAuthError extends RuntimeException
{
    /**
     * @param  array<string, mixed>  $extra
     */
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $status,
        public readonly string $field = 'mobile',
        public readonly array $extra = [],
    ) {
        parent::__construct($message);
    }

    public static function featureDisabled(string $scene): self
    {
        return new self(
            'SMS_FEATURE_DISABLED',
            match ($scene) {
                SmsAuthService::SCENE_LOGIN => '短信验证码登录暂未开放，请使用密码登录',
                SmsAuthService::SCENE_REGISTER => '自助注册即将开放，敬请期待',
                default => '找回密码暂未开放，请联系企业管理员重置密码',
            },
            403,
        );
    }

    public static function channelUnavailable(): self
    {
        return new self('SMS_CHANNEL_UNAVAILABLE', '短信服务未开通', 503);
    }

    public static function codeInvalid(): self
    {
        return new self('SMS_CODE_INVALID', '验证码错误或已失效', 422, 'code');
    }

    public static function attemptsExceeded(): self
    {
        return new self('SMS_CODE_ATTEMPTS_EXCEEDED', '验证码错误次数过多，请重新获取验证码', 429, 'code');
    }

    /** 同号 24 小时验错总数到上限（XS / RS P1-3）。注册与否表现相同，文案不提账号 */
    public static function mobileLocked(int $retryAfter): self
    {
        return self::tooMany('SMS_MOBILE_LOCKED', '该手机号验证码错误次数过多，已暂停短信验证 24 小时，请稍后再试或使用密码登录', $retryAfter);
    }

    public static function tooMany(string $code, string $message, int $retryAfter): self
    {
        return new self($code, $message, 429, 'mobile', ['retry_after' => max(1, $retryAfter)]);
    }

    public function toResponse(): JsonResponse
    {
        $response = response()->json([
            'code' => $this->errorCode,
            'message' => $this->getMessage(),
            'errors' => [$this->field => [$this->getMessage()]],
        ] + $this->extra, $this->status);
        if (isset($this->extra['retry_after'])) {
            $response->header('Retry-After', (string) $this->extra['retry_after']);
        }

        return $response;
    }
}
