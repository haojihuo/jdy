<?php

namespace Tests\Modules\Coop\Fakes;

use App\Modules\Coop\Ports\BillingPort;

final class FakeBillingPort implements BillingPort
{
    /** @var array<int, ?int> company_id => 每周可接收邀约数（null = 取不到，走默认） */
    public array $weekly = [];

    public function outreachWeeklyLimit(int $companyId): ?int
    {
        return $this->weekly[$companyId] ?? null;
    }
}
