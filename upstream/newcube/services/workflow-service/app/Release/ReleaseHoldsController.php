<?php

namespace App\Release;

use App\Jdy2\CustomerStats\TenantProbe;
use Jdy2\Release\HoldsEndpoint;
use RuntimeException;

/** 审批：企业库里每个系统的在办审批。表是懒建的，没有表 = 没发起过；企业库都找不到 = 没查到，不能当没有。 */
class ReleaseHoldsController extends HoldsEndpoint
{
    private const END = ['approved', 'rejected', 'revoked', 'cancelled'];

    public function __construct(private readonly TenantProbe $probe) {}

    protected function counts(int $companyId): array
    {
        $this->probe->forget(); // 每次都现查，不用上一次记住的表清单
        if (! $this->probe->exists($companyId)) {
            throw new RuntimeException('release.holds: tenant database not found');
        }
        $n = 0;
        $pattern = '/^'.preg_quote((string) config('tenant.app_table_prefix', 'system_'), '/').'\d+_approval_instances$/';
        foreach ($this->probe->tablesMatching($companyId, $pattern) as $table) {
            // 退回待改（returned）也算在办：发起人还可以改了再交
            $n += $this->probe->count($companyId, $table, static fn ($q) => $q->where(static fn ($w) => $w->whereNotIn('status', self::END)->orWhereNull('status')));
        }

        return ['APPROVAL_RUNNING' => $n];
    }
}
