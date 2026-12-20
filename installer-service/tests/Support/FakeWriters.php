<?php

namespace Tests\Support;

use App\Tenant\WriterFactory;
use Jdy2\TenantKit\Merge\ProductionWriter;
use Jdy2\TenantKit\Tests\Support\EmulatedWriter;

/** 生产写口换成 kit 的 EmulatedWriter（按各服务的语义写同一个 SQLite 库），可注入故障 */
final class FakeWriters extends WriterFactory
{
    public ?string $failOn = null;

    /** @var list<EmulatedWriter> */
    public array $made = [];

    public function __construct(private readonly FakeTenants $fake)
    {
        parent::__construct($fake);
    }

    public function make(int $companyId, int $operatorUserId): ProductionWriter
    {
        $w = new EmulatedWriter($this->fake->db($companyId), $this->fake->docs($companyId), $companyId);
        $w->failOn = $this->failOn;
        $this->made[] = $w;

        return $w;
    }
}
