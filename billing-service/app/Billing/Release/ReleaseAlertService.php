<?php

namespace App\Billing\Release;

use App\Billing\AlertService;
use Illuminate\Support\Facades\DB;

/**
 * 规则管得着的到期，改由 ReleaseNotices 提醒（日期和「数据会怎样」说得准），原来的「还有几天到期」「宽限期……数据不删」不再重复发。
 * 开关关着、规则没生效、到期时间早于规则生效时间：原样发。
 */
class ReleaseAlertService extends AlertService
{
    public function raise(?int $companyId, string $level, string $type, string $title, ?string $message = null, array $data = [], ?string $dedupeKey = null): bool
    {
        if ($companyId !== null && in_array($type, ['EXPIRING', 'GRACE'], true) && Switches::enabled() && $this->governed($companyId)) {
            return false;
        }

        return parent::raise($companyId, $level, $type, $title, $message, $data, $dedupeKey);
    }

    private function governed(int $companyId): bool
    {
        $s = DB::table('subscriptions')->where('company_id', $companyId)->first();

        return $s !== null && app(ReleaseCases::class)->inScope($s);
    }
}
