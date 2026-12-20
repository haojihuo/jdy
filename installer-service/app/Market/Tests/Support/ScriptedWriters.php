<?php

namespace App\Market\Tests\Support;

use App\Tenant\WriterFactory;
use Jdy2\TenantKit\Merge\ProductionWriter;
use Jdy2\TenantKit\Tests\Support\EmulatedWriter;
use Tests\Support\FakeTenants;

/** 生产写口 = kit EmulatedWriter；可按「第几次 make()」注入故障（组合安装里只让某个子包失败） */
final class ScriptedWriters extends WriterFactory
{
    /** @var array<int, string> 第 n 次 make（从 1 数）→ failOn 方法名 */
    public array $failOnNth = [];

    public int $made = 0;

    public function __construct(private readonly FakeTenants $fake)
    {
        parent::__construct($fake);
    }

    public function make(int $companyId, int $operatorUserId): ProductionWriter
    {
        $this->made++;
        $w = new EmulatedWriter($this->fake->db($companyId), $this->fake->docs($companyId), $companyId);
        $w->failOn = $this->failOnNth[$this->made] ?? null;

        return $w;
    }
}
