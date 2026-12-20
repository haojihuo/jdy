<?php

namespace App\Domain\Auth;

/**
 * 企业微信公众号配置（来自 company-service GET /api/v1/companies/{id}）。
 */
final readonly class CompanyWechatConfig
{
    public function __construct(
        public int $companyId,
        public string $appId,
        public string $appSecret,
        public ?string $token,
    ) {}
}
