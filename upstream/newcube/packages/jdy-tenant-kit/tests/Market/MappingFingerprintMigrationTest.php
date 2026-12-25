<?php

namespace Jdy2\TenantKit\Tests\Market;

use Jdy2\TenantKit\Inventory\Fingerprint;
use Jdy2\TenantKit\Inventory\InventoryBuilder;
use Jdy2\TenantKit\Mapping\FieldMapper;
use Jdy2\TenantKit\Merge3\MigrationExecutor;
use Jdy2\TenantKit\Portable\PortablePackage;
use Jdy2\TenantKit\Tests\Market\Support\MarketTestCase;
use Jdy2\TenantKit\Tests\Market\Support\MemoryMigrationPort;
use Jdy2\TenantKit\Tests\Support\Fixture;

final class MappingFingerprintMigrationTest extends MarketTestCase
{
    public function test_field_mapper_label_synonym_similar_type_and_overrides(): void
    {
        $req = [
            ['key' => 'f.desc', 'label' => '隐患描述', 'type' => ['input_text'], 'required' => true],
            ['key' => 'f.cost', 'label' => '整改金额', 'type' => ['number'], 'required' => true],
            ['key' => 'f.owner', 'label' => '整改负责人', 'type' => ['member_picker'], 'required' => true],
            ['key' => 'f.level', 'label' => '隐患等级', 'type' => ['select'], 'required' => true],
            ['key' => 'f.photo', 'label' => '现场照片', 'type' => ['image'], 'required' => false],
        ];
        $target = [
            Fixture::field('fld_1', 'd', 'textarea', '隐患 描述'),            // 标题相同（去空白），text 组兼容
            Fixture::field('fld_2', 'c', 'currency', '整改费用'),             // 同义词
            Fixture::field('fld_3', 'o', 'input_text', '整改负责人'),         // 标题相同但类型不兼容 → 拒绝
            Fixture::field('fld_4', 'l', 'radio', '隐患等级（新）'),          // 相似
            Fixture::field('fld_5', 'x', 'member_picker', '责任人'),          // 同义词，类型对
        ];
        $m = (new FieldMapper())->map($req, $target);
        $this->assertSame('fld_1', $m['map']['f.desc']['id']);
        $this->assertSame('label', $m['map']['f.desc']['how']);
        $this->assertSame('fld_2', $m['map']['f.cost']['id']);
        $this->assertSame('synonym', $m['map']['f.cost']['how']);
        $this->assertSame('fld_5', $m['map']['f.owner']['id']);
        $this->assertContains('f.owner', array_column($m['rejected'], 'key'));
        $this->assertSame('fld_4', $m['map']['f.level']['id']);
        $this->assertSame(['f.photo'], $m['missing_optional']);
        $this->assertSame([], $m['missing_required']);

        $o = (new FieldMapper())->map($req, $target, ['f.cost' => 'fld_3']);
        $this->assertContains('f.cost', array_column($o['rejected'], 'key'), '改选也要校验类型');

        $add = (new FieldMapper())->addFields([['key' => 'f.photo', 'label' => '现场照片', 'type' => ['image']]], ['f.photo'], 12);
        $this->assertSame(13, $add['code_seq']);
        $this->assertSame('field_13', $add['map']['f.photo']['code']);
        $this->assertSame('image', $add['fields'][0]['type']);
    }

    public function test_fingerprint_similarity_tracks_structure(): void
    {
        $a = $this->exportSource()['package'];
        $b = $this->exportSource()['package'];
        $fa = Fingerprint::of($a->inventory);
        $this->assertSame(Fingerprint::ALGO, $fa['algo']);
        $this->assertCount(Fingerprint::K, $fa['sig']);
        $this->assertSame(1.0, Fingerprint::similarity($fa, Fingerprint::of($b->inventory)));

        // 改一点结构：相似度下降但仍高；完全不同的包很低
        \Jdy2\TenantKit\Tests\Support\Fixture::partnerEdits($this->srcWriter, $this->ids);
        $c = $this->exportSource()['package'];
        $sim = Fingerprint::similarity($fa, Fingerprint::of($c->inventory));
        $this->assertLessThan(1.0, $sim);
        $this->assertGreaterThan(0.4, $sim);
        $exact = Fingerprint::jaccard(Fingerprint::shingles($a->inventory), Fingerprint::shingles($c->inventory));
        $this->assertEqualsWithDelta($exact, $sim, 0.2, 'MinHash 估计接近真实 Jaccard');

        $other = new PortablePackage(['package' => ['kind' => 'system']]);
        $other->put('sys', 'system', '仓储', null, ['name' => '仓储']);
        $other->put('col:x', 'column', '入库单', 'sys', ['name' => '入库单', 'node_type' => 'form']);
        $other->put('form:x', 'form', '入库单', 'col:x', ['fieldSchema' => [Fixture::field('fld_1', 'sku', 'input_text', '物料编码'), Fixture::field('fld_2', 'qty', 'number', '数量')]]);
        $this->assertLessThan(0.2, Fingerprint::similarity($fa, Fingerprint::of((new InventoryBuilder())->build($other))));
    }

    public function test_migration_plan_and_execute_with_log_and_rollback(): void
    {
        $pkg = new PortablePackage(['package' => ['kind' => 'system', 'version' => '2.0.0']]);
        $pkg->put('form:h', 'form', '隐患', 'col:h', ['fieldSchema' => []]);
        $pkg->put('migration:1.x__2.0.0', 'migration', 'm', null, ['from' => '1.x', 'to' => '2.0.0', 'reversible' => true, 'steps' => [
            ['op' => 'backfill', 'form' => 'form:h', 'field' => 'status', 'value' => '待整改'],
            ['op' => 'map_values', 'form' => 'form:h', 'field' => 'level', 'map' => ['重大' => '重大隐患']],
            ['op' => 'transform', 'form' => 'form:h', 'field' => 'code', 'fn' => 'upper'],
            ['op' => 'transform', 'form' => 'form:h', 'field' => 'code', 'fn' => 'system'],
            ['op' => 'drop_table', 'form' => 'form:h', 'field' => 'x'],
        ]]);
        $pkg->put('migration:3.x__4.0.0', 'migration', 'm2', null, ['from' => '3.x', 'to' => '4.0.0', 'steps' => [['op' => 'backfill', 'form' => 'form:h', 'field' => 'x', 'value' => 1]]]);
        $ex = new MigrationExecutor();
        $plan = $ex->plan($pkg, '1.2.0', '2.0.0');
        $this->assertSame(['migration:1.x__2.0.0'], $plan['migrations']);
        $this->assertCount(3, $plan['steps']);
        $this->assertCount(2, $plan['errors'], '白名单外的函数和操作被拒');

        $port = new MemoryMigrationPort();
        $port->rows = ['i1' => ['f1' => '', 'f2' => '重大', 'f3' => 'ab'], 'i2' => ['f1' => '已整改', 'f2' => '一般', 'f3' => 'CD'], 'i3' => ['f2' => ['重大', '一般']]];
        $fieldIds = static fn (int $s, int $c): array => ['status' => 'f1', 'level' => 'f2', 'code' => 'f3'];
        $res = $ex->execute($plan['steps'], ['sys' => 'sys:5', 'col:h' => 'col:9'], $fieldIds, $port, 77, ['batch' => 2]);
        $this->assertSame([], $res['errors']);
        $this->assertSame('待整改', $port->rows['i1']['f1']);
        $this->assertSame('已整改', $port->rows['i2']['f1'], 'backfill 只填空值');
        $this->assertSame('重大隐患', $port->rows['i1']['f2']);
        $this->assertSame(['重大隐患', '一般'], $port->rows['i3']['f2']);
        $this->assertSame('AB', $port->rows['i1']['f3']);
        $this->assertSame(77, $res['log'][0]['installation_id']);
        $this->assertSame(count($res['log']), $res['patched']);

        $n = $ex->rollbackRows($res['log'], 5, 9, $fieldIds, $port);
        $this->assertGreaterThan(0, $n);
        $this->assertSame('', $port->rows['i1']['f1']);
        $this->assertSame('重大', $port->rows['i1']['f2']);
        $this->assertSame('ab', $port->rows['i1']['f3']);
    }
}
