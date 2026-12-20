<?php

namespace App\Modules\Coop\Ports;

interface BillingPort
{
    /** 企业套餐计量项 partner_outreach_weekly 的上限（Z7）：-1 不限、0 不接受；billing 不可用时返回 null */
    public function outreachWeeklyLimit(int $companyId): ?int;
}
