<?php

namespace App\Market\Tests\Support;

use App\Market\Ports\PortContext;
use App\Market\Ports\PortFactory;
use Jdy2\TenantKit\Adapters\AdapterRegistry;
use Jdy2\TenantKit\Adapters\DataFactory;
use Jdy2\TenantKit\Adapters\Docgen;
use Jdy2\TenantKit\Adapters\Message;
use Jdy2\TenantKit\Adapters\Ports\AssetPort;
use Jdy2\TenantKit\Adapters\Ports\MigrationPort;
use Jdy2\TenantKit\Tests\Market\Support\MemoryAssets;
use Jdy2\TenantKit\Tests\Market\Support\MemoryDataFactory;
use Jdy2\TenantKit\Tests\Market\Support\MemoryMigrationPort;
use Jdy2\TenantKit\Tests\Market\Support\MemoryRules;

/** 各服务换成 kit 的内存替身，每家企业一套（数据工厂、消息 / 单据转换、文件）；停用 / 还原只记账 */
final class FakePorts extends PortFactory
{
    /** @var array<int, MemoryDataFactory> */
    public array $df = [];

    /** @var array<int, MemoryRules> */
    public array $rules = [];

    /** @var array<int, MemoryAssets> */
    public array $assets = [];

    /** @var list<array{0: string, 1: string, 2: array}> */
    public array $enforced = [];

    public function __construct() {}

    public function df(int $c): MemoryDataFactory
    {
        if (! isset($this->df[$c])) {
            $this->df[$c] = new MemoryDataFactory('c'.$c.'_');
            $this->df[$c]->next = 100 * $c;
        }

        return $this->df[$c];
    }

    public function rulesOf(int $c): MemoryRules
    {
        if (! isset($this->rules[$c])) {
            $this->rules[$c] = new MemoryRules();
            $this->rules[$c]->next = 100 * $c;
        }

        return $this->rules[$c];
    }

    public function registry(PortContext $c, bool $mirror = false): AdapterRegistry
    {
        return new AdapterRegistry([new DataFactory($this->df($c->companyId)), new Message($this->rulesOf($c->companyId)), new Docgen($this->rulesOf($c->companyId))]);
    }

    public function assets(PortContext $c): AssetPort
    {
        return $this->assets[$c->companyId] ??= new MemoryAssets();
    }

    public function migration(PortContext $c, string $suffix = ''): MigrationPort
    {
        return new MemoryMigrationPort();
    }

    /** forms 的整行分页读：每张表 3 行假数据（两页） */
    public function forms(PortContext $c): object
    {
        return new class
        {
            public function page(int $sys, int $col, ?string $cursor, int $limit = 200): array
            {
                return $cursor === null
                    ? ['items' => [['id' => 'a1', 'values' => ['fld_1' => '第一行']], ['id' => 'a2', 'values' => ['fld_1' => ['x' => 1]]]], 'next' => 'p2']
                    : ['items' => [['id' => 'a3', 'values' => []]], 'next' => null];
            }
        };
    }

    public function enforcer(PortContext $c, string $object): array
    {
        return [
            'suspend' => function (array $ids, int $sys) use ($object) {
                $this->enforced[] = ['suspend', $object, $ids];

                return ['suspended' => array_map(static fn ($id) => ['id' => $id, 'prev_state' => 'on'], $ids)];
            },
            'resume' => function (array $items) use ($object) {
                $this->enforced[] = ['resume', $object, $items];

                return ['resumed' => array_column($items, 'id')];
            },
        ];
    }

    public function batch2(): bool
    {
        return false;
    }
}
