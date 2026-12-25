<?php

namespace App\Market\Tests\Support;

use App\Tenant\WriterFactory;
use Jdy2\TenantKit\Merge\ProductionWriter;
use Tests\Support\FakeTenants;

/** 在另一个写口替身外面加上企业服务对「被冻结的人」的规矩，见 FreezingWriter */
final class FreezingWriters extends WriterFactory
{
    /** @var list<int> 被冻结的 iam_user id */
    public array $frozen = [];

    /** 升级前能不能问到谁被冻结 */
    public bool $known = true;

    public function __construct(private readonly FakeTenants $fake, private readonly WriterFactory $inner)
    {
        parent::__construct($fake);
    }

    public function make(int $companyId, int $operatorUserId): ProductionWriter
    {
        return new FreezingWriter($this->inner->make($companyId, $operatorUserId), $this->fake->db($companyId), $companyId, $this->frozen, $this->known);
    }
}
