<?php

namespace App\Domain\Auth;

use Exception;

class CompanyWechatConfigException extends Exception
{
    public function __construct(
        string $message,
        public readonly int $httpStatus = 503,
    ) {
        parent::__construct($message);
    }

    public static function companyNotFound(int $companyId): self
    {
        return new self(__('auth.company_missing', ['id' => $companyId]), 404);
    }

    public static function notConfigured(int $companyId): self
    {
        return new self(
            __('auth.wechat_oa_not_configured'),
            503,
        );
    }

    public static function serviceUnavailable(): self
    {
        return new self(
            __('auth.company_service_unavailable'),
            503,
        );
    }
}
