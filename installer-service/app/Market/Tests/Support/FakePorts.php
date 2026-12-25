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
        if ($this->docgenError !== null) {
            $docgen = new class($this->rulesOf($c->companyId), $this->docgenError) implements \Jdy2\TenantKit\Adapters\Ports\DocgenPort
            {
                public function __construct(private readonly MemoryRules $r, private readonly string $error) {}

                public function listRules(int $systemId): array
                {
                    return [];
                }

                public function createRule(array $rule): int
                {
                    throw new \RuntimeException($this->error);
                }

                public function setEnabled(int $id, bool $enabled): void {}

                public function deleteRule(int $id): void {}
            };

            return new AdapterRegistry([new DataFactory($this->df($c->companyId)), new Message($this->rulesOf($c->companyId)), new Docgen($docgen)]);
        }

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

    public ?\Tests\Support\FakeTenants $tenants = null;

    /** @var array<int, ?string> 员工编号 → 账号状态，没写的都是 active；null = 用户服务查不到 */
    public array $status = [];

    public bool $companyDown = false;

    public function members(PortContext $c, ?int $sys): array
    {
        if ($this->companyDown) {
            throw new \RuntimeException('company down');
        }
        $out = [];
        foreach ($this->tenants->db($c->companyId)->select('SELECT id, user_id FROM iam_user WHERE deleted_at IS NULL'.($sys === null ? " AND permission_level = 'super_admin'" : '')) as $u) {
            $id = (int) $u['id'];
            $out[$id] = ['user' => (int) $u['user_id'], 'name' => '员工'.$id, 'status' => array_key_exists($id, $this->status) ? $this->status[$id] : 'active'];
        }

        return $out;
    }

    public bool $linksDown = false;

    public function links(PortContext $c, int $sys): array
    {
        if ($this->linksDown) {
            throw new \RuntimeException('down');
        }
        $r = $this->rulesOf($c->companyId);

        return ['数据流' => array_column($this->df($c->companyId)->listFlows($sys), 'id'), '消息提醒' => array_column($r->listMessages($sys), 'id'), '单据转换' => array_column($r->listRules($sys), 'id'), '二维码' => []];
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

    public bool $usageDown = false;

    /** 建单据规则时报这个错（模拟检查之后被别处占掉） */
    public ?string $docgenError = null;

    public function usage(PortContext $c, string $meter): int
    {
        if ($this->usageDown) {
            throw new \RuntimeException('down');
        }

        return $meter === 'data_factory_cards' ? count($this->df($c->companyId)->flows) : count($this->rulesOf($c->companyId)->rules);
    }

    public function batch2(): bool
    {
        return false;
    }
}
