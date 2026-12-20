<?php

namespace Jdy2\TenantKit\Tests\Market\Support;

use Jdy2\TenantKit\Package\LogicalPackage;
use Jdy2\TenantKit\Portable\PortablePackage;
use Jdy2\TenantKit\Portable\Portabilizer;
use Jdy2\TenantKit\Reader\TenantReader;
use Jdy2\TenantKit\Store\ArrayDocumentStore;
use Jdy2\TenantKit\Store\Db;
use Jdy2\TenantKit\Tests\Support\EmulatedWriter;
use Jdy2\TenantKit\Tests\Support\Fixture;
use Jdy2\TenantKit\Tests\Support\SqliteTenant;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * 市场测试底座：一个「源企业」（伙伴 / 平台做模板的企业，Fixture 造的小企业），按需再开「目标企业」。
 * 都是 SQLite 内存库 + EmulatedWriter（G 的测试支撑，只读复用）。
 */
abstract class MarketTestCase extends TestCase
{
    protected Db $src;

    protected ArrayDocumentStore $srcDocs;

    protected EmulatedWriter $srcWriter;

    /** @var array<string, int> */
    protected array $ids;

    protected function setUp(): void
    {
        [$this->src, $this->srcDocs, $this->srcWriter] = $this->tenant(11);
        $this->ids = Fixture::seed($this->srcWriter, $this->src);
    }

    /** @return array{0: Db, 1: ArrayDocumentStore, 2: EmulatedWriter} */
    protected function tenant(int $companyId): array
    {
        $db = new Db(new PDO('sqlite::memory:'));
        SqliteTenant::create($db);
        $docs = new ArrayDocumentStore();

        return [$db, $docs, new EmulatedWriter($db, $docs, $companyId)];
    }

    protected function read(Db $db, ArrayDocumentStore $docs, int $app): LogicalPackage
    {
        return (new TenantReader($db, $docs))->read([$app]);
    }

    /** 源企业成员 2（张三）→ 角色「安全总监」，3（李四）→「安全员」 */
    protected function roles(): array
    {
        return [
            ['key' => 'role:director', 'name' => '安全总监', 'members' => [2]],
            ['key' => 'role:safety', 'name' => '安全员', 'members' => [3]],
        ];
    }

    protected function bindings(): array
    {
        return ['role:director' => [['id' => 7, 'name' => '王五']], 'role:safety' => [['id' => 8, 'name' => '赵六']]];
    }

    /** @return array{package: PortablePackage, report: \Jdy2\TenantKit\Portable\Report} */
    protected function exportSource(array $opt = [], array $adapters = []): array
    {
        return (new Portabilizer(new MemoryAssets()))->export($this->read($this->src, $this->srcDocs, $this->ids['app']), $opt + [
            'roles' => $this->roles(),
            'package' => ['id' => 'pkg_safety', 'name' => '安全隐患管理', 'version' => '1.0.0', 'publisher' => ['partner_id' => 0, 'name' => '平台']],
        ], $adapters);
    }
}
