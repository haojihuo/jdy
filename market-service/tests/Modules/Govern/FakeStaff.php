<?php

namespace Tests\Modules\Govern;

use App\Modules\Core\Services\PlatformStaff;
use App\Support\MarketException;

/** 平台员工状态假数据：缺省都在职；gone = 已离职 / 降级，down = 查不到 */
final class FakeStaff extends PlatformStaff
{
    /** @var list<int> */
    public array $gone = [];

    public bool $down = false;

    public function active(int $userId, int $companyId): bool
    {
        if ($this->down) {
            throw MarketException::upstream('gateway');
        }

        return ! in_array($userId, $this->gone, true);
    }
}
