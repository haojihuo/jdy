<?php

namespace App\Support\Jdy2;

/** jdy2 overlay（XJ）：看板取数被数据权限或防反推规则挡下；message 直接给用户看。 */
final class DashboardLimitedException extends \RuntimeException
{
    public function __construct(string $message, public readonly int $status = 422, public readonly string $reason = 'DASHBOARD_FILTER_LIMITED')
    {
        parent::__construct($message);
    }
}
