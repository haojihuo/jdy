<?php

namespace Jdy2\TenantKit\Tests\Unit;

use Jdy2\TenantKit\Package\LogicalPackage;
use Jdy2\TenantKit\Reader\TenantReader;
use Jdy2\TenantKit\Store\ArrayDocumentStore;
use Jdy2\TenantKit\Store\Db;
use Jdy2\TenantKit\Tests\Support\EmulatedWriter;
use Jdy2\TenantKit\Tests\Support\Fixture;
use Jdy2\TenantKit\Tests\Support\SqliteTenant;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * 「生产」和「沙箱」各一个 SQLite 内存库：两边按同一顺序造同一个小企业（id 完全一致 = ID 保真克隆的效果），
 * 沙箱再把自增抬到 10 亿，然后模拟伙伴修改。克隆器本身只支持 MySQL，由服务器上的回环测试覆盖。
 */
abstract class KitTestCase extends TestCase
{
    protected Db $prod;

    protected ArrayDocumentStore $prodDocs;

    protected EmulatedWriter $prodWriter;

    protected Db $sbx;

    protected ArrayDocumentStore $sbxDocs;

    protected EmulatedWriter $sbxWriter;

    /** @var array<string, int> */
    protected array $ids;

    protected function setUp(): void
    {
        [$this->prod, $this->prodDocs, $this->prodWriter] = $this->tenant(11);
        [$this->sbx, $this->sbxDocs, $this->sbxWriter] = $this->tenant(900);
        $this->ids = Fixture::seed($this->prodWriter, $this->prod);
        $sbxIds = Fixture::seed($this->sbxWriter, $this->sbx);
        $this->assertSame($this->ids, $sbxIds, '两边造出来的 id 必须一致');
        foreach (['system_apps', 'system_columns', 'form_designer_definitions', 'form_publish', 'form_publish_scope', 'dashboard_definitions', 'system_'.$this->ids['app'].'_approval_flows', 'system_'.$this->ids['app'].'_print_templates'] as $t) {
            $this->sbx->exec('DELETE FROM sqlite_sequence WHERE name = ?', [$t]);
            $this->sbx->exec('INSERT INTO sqlite_sequence (name, seq) VALUES (?, 999999999)', [$t]);
        }
    }

    /** @return array{0: Db, 1: ArrayDocumentStore, 2: EmulatedWriter} */
    protected function tenant(int $companyId): array
    {
        $db = new Db(new PDO('sqlite::memory:'));
        SqliteTenant::create($db);
        $docs = new ArrayDocumentStore();

        return [$db, $docs, new EmulatedWriter($db, $docs, $companyId)];
    }

    protected function read(Db $db, ArrayDocumentStore $docs): LogicalPackage
    {
        return (new TenantReader($db, $docs))->read([$this->ids['app']]);
    }
}
