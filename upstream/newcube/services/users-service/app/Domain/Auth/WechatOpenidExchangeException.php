<?php

namespace App\Domain\Auth;

use Exception;

class WechatOpenidExchangeException extends Exception
{
    public function __construct(
        string $message,
        public readonly int $httpStatus = 400,
        public readonly ?int $wechatErrcode = null,
    ) {
        parent::__construct($message);
    }

    public static function apiUnavailable(): self
    {
        return new self(
            __('auth.wechat_unavailable'),
            502,
        );
    }

    public static function invalidResponse(): self
    {
        return new self(
            __('auth.wechat_bad_response'),
            502,
        );
    }

    public static function missingOpenid(): self
    {
        return new self(
            __('auth.wechat_missing_openid'),
            502,
        );
    }

    public static function oauthNotConfigured(): self
    {
        return new self(
            __('auth.wechat_not_configured'),
            503,
        );
    }

    public static function fromWechatErrcode(int $errcode): self
    {
        $message = match ($errcode) {
            40029, 40163 => __('auth.wechat_code_invalid'),
            40125, 40013 => __('auth.wechat_app_misconfigured'),
            default => __('auth.wechat_auth_failed'),
        };

        $httpStatus = match ($errcode) {
            40029, 40163 => 400,
            40125, 40013 => 503,
            default => 400,
        };

        return new self($message, $httpStatus, $errcode);
    }
}
