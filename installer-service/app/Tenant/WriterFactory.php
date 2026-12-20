<?php

namespace App\Tenant;

use Jdy2\TenantKit\Merge\ProductionWriter;

/** 生产写口工厂（测试里换成 EmulatedWriter） */
class WriterFactory
{
    public function __construct(private readonly TenantConnections $tenants) {}

    public function make(int $companyId, int $operatorUserId): ProductionWriter
    {
        return new HttpProductionWriter($companyId, $operatorUserId, $this->tenants->db($companyId), $this->tenants->names());
    }
}
