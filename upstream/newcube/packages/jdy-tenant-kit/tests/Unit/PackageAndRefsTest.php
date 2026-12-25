<?php

namespace Jdy2\TenantKit\Tests\Unit;

use Jdy2\TenantKit\Diff\FieldTypes;
use Jdy2\TenantKit\Package\LogicalPackage;
use Jdy2\TenantKit\Refs\RefRegistry;
use Jdy2\TenantKit\Support\Canonical;

final class PackageAndRefsTest extends KitTestCase
{
    public function test_canonical_hash_ignores_key_order_but_not_list_order(): void
    {
        $this->assertSame(Canonical::hash(['a' => 1, 'b' => [1, 2]]), Canonical::hash(['b' => [1, 2], 'a' => 1.0]));
        $this->assertNotSame(Canonical::hash(['b' => [1, 2]]), Canonical::hash(['b' => [2, 1]]));
    }

    public function test_identical_tenants_export_identical_packages(): void
    {
        $a = $this->read($this->prod, $this->prodDocs);
        $b = $this->read($this->sbx, $this->sbxDocs);
        $this->assertSame($a->hashes(), $b->hashes());
        $this->assertSame($a->contentHash(), $b->contentHash());
        // 系统、4 个栏目、2 张表单、审批、打印、看板、3 份发布配置
        $this->assertSame(['approval' => 1, 'column' => 4, 'form' => 2, 'page' => 1, 'print' => 1, 'publish_scope' => 3, 'system' => 1], $this->countTypes($a));
    }

    public function test_package_round_trip_and_tamper_detection(): void
    {
        $p = $this->read($this->prod, $this->prodDocs);
        $copy = LogicalPackage::fromArray($p->toJson());
        $this->assertSame($p->hashes(), $copy->hashes());

        $raw = json_decode($p->toJson(), true);
        $raw['objects']['sys:'.$this->ids['app']]['data']['name'] = '被改了';
        $this->expectException(\UnexpectedValueException::class);
        LogicalPackage::fromArray($raw);
    }

    public function test_references_are_encoded_as_logical_keys(): void
    {
        $p = $this->read($this->prod, $this->prodDocs);
        $fields = $p->get('form:'.$this->ids['hazard'])['data']['fieldSchema'];
        $s = $fields[2]['specialSettings'];
        $this->assertSame(['$ref' => 'sys:'.$this->ids['app']], $s['sourceSystemId']);
        $this->assertSame(['$ref' => 'col:'.$this->ids['area']], $s['sourceColumnId']);
        // 定义 id 换成「所在栏目的表单」，定义另存一版也不影响
        $this->assertSame(['$ref' => 'form:'.$this->ids['area']], $s['sourceDefinitionId']);
        $this->assertSame(['$ref' => 'col:'.$this->ids['hazard']], $p->get('page:'.$this->ids['board'])['data']['schema']['widgets'][0]['dataSource']['columnId']);

        $refs = new RefRegistry();
        $decoded = $refs->decode($s, fn (string $r) => ['sys:'.$this->ids['app'] => 501, 'col:'.$this->ids['area'] => 777, 'form:'.$this->ids['area'] => 888][$r] ?? null);
        $this->assertSame([501, 777, 888], [$decoded['sourceSystemId'], $decoded['sourceColumnId'], $decoded['sourceDefinitionId']]);
    }

    public function test_leak_scan_and_partner_member_scan(): void
    {
        $refs = new RefRegistry();
        $hits = $refs->leakScan(['a' => ['$ref' => 'col:4242'], 'b' => ['x' => 4242], 'c' => 7], [4242 => '栏目 id', 7 => '小数字']);
        $this->assertCount(1, $hits);
        $this->assertSame('$.b.x', $hits[0]['path']);
        $this->assertSame(['$.m.0.id'], $refs->partnerMembers(['m' => [['id' => '9000000003']], 'ok' => 123]));
    }

    public function test_field_type_compatibility_matrix(): void
    {
        $this->assertTrue(FieldTypes::compatible('input_text', 'textarea'));
        $this->assertTrue(FieldTypes::compatible('number', 'currency'));
        $this->assertTrue(FieldTypes::compatible('radio', 'select'));
        $this->assertTrue(FieldTypes::compatible('select', 'checkbox'));
        $this->assertFalse(FieldTypes::compatible('input_text', 'number'));
        $this->assertFalse(FieldTypes::compatible('checkbox', 'radio'));
        $this->assertFalse(FieldTypes::compatible('member_picker', 'department_picker'));
    }

    private function countTypes(LogicalPackage $p): array
    {
        $c = [];
        foreach ($p->objects as $o) {
            $c[$o['type']] = ($c[$o['type']] ?? 0) + 1;
        }
        ksort($c);

        return $c;
    }
}
