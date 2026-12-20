<?php

namespace App\Billing\Support;

/**
 * 新企业第一次被问到、本地还没有订阅，而 company-service 问不到它在上游的套餐（复核 P1-3）：
 * 不能贸然开免费版（可能是 UNLIMITED 企业，写回上游就被降级），这次不落库。
 * EntitlementService::context 接住它按「暂时豁免」放行；购买 / 报价这类需要订阅的接口直接回 503。
 */
class ProvisionPendingException extends BillingException
{
    public function __construct()
    {
        parent::__construct('BILLING_UNAVAILABLE', '暂时无法确认企业的套餐，请稍后重试', 503);
    }
}
