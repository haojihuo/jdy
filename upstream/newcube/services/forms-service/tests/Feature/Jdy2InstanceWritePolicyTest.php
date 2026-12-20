<?php

namespace Tests\Feature;

use App\Jdy2\InstanceWritePolicy;
use App\Jdy2Rules\RuleViewer;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/** jdy2 overlay（S05-01 / 04 / 07 / 09 / 14）：写入规矩的纯逻辑。真库的完整链路见 product/fix-handoff/XB-表单数据.md */
class Jdy2InstanceWritePolicyTest extends TestCase
{
    private const SCHEMA = [
        ['id' => 'f1', 'code' => 'name', 'type' => 'input_text', 'label' => '名称'],
        ['id' => 'f2', 'code' => 'sn', 'type' => 'serial_number', 'label' => '编号'],
        ['id' => 'sf', 'code' => 'lines', 'type' => 'subform', 'label' => '明细'],
        ['id' => 'c1', 'code' => 'qty', 'type' => 'number', 'label' => '数量', 'parentId' => 'sf'],
        ['id' => 'c2', 'code' => 'price', 'type' => 'number', 'label' => '单价', 'parentId' => 'sf', 'readonly' => true],
        ['id' => 'c3', 'code' => 'sum', 'type' => 'number', 'label' => '小计', 'parentId' => 'sf', 'readonly' => true, 'specialSettings' => ['formulaText' => 'qty*price']],
    ];

    public function test_client_serial_is_dropped_by_every_key(): void
    {
        $this->assertSame(['name' => 'a'], InstanceWritePolicy::dropSerials(self::SCHEMA, ['name' => 'a', 'sn' => '9', 'f2' => '9']));
        $this->assertNull(InstanceWritePolicy::dropSerials(self::SCHEMA, null));
    }

    public function test_line_target(): void
    {
        $this->assertSame('sf', InstanceWritePolicy::lineTarget(self::SCHEMA, 'lines', true));
        $this->assertSame('gone', InstanceWritePolicy::lineTarget(self::SCHEMA, 'gone', false));
        $this->expectException(\InvalidArgumentException::class);
        InstanceWritePolicy::lineTarget(self::SCHEMA, 'ghost', true);
    }

    public function test_shape_rejects_what_the_database_cannot_store(): void
    {
        InstanceWritePolicy::assertShape(self::SCHEMA, ['name' => str_repeat('长', 100000), 'old' => 'x'], ['lines' => [['qty' => 1]]]);
        $deep = 'x';
        for ($i = 0; $i < 60; $i++) {
            $deep = [$deep];
        }
        foreach ([['name' => $deep], ["a\0b" => 1], ['unknown' => str_repeat('x', 70000)]] as $bad) {
            try {
                InstanceWritePolicy::assertShape(self::SCHEMA, $bad, null);
                $this->fail('应当拒绝');
            } catch (\InvalidArgumentException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
    }

    public function test_approver_result_has_no_form_values(): void
    {
        $r = InstanceWritePolicy::approverResult(['mongo_instance_id' => 'm', 'updated_at' => 't', 'root_values' => ['salary' => 1], 'subform_values' => [],
            'approval' => ['ok' => true, 'changed' => 1, 'form_data' => ['salary' => 1]]]);
        $this->assertSame(['mongo_instance_id' => 'm', 'updated_at' => 't', 'approval' => ['ok' => true, 'changed' => 1]], $r);
    }

    public function test_hidden_duplicate_limit_is_per_person_and_form(): void
    {
        Cache::flush();
        config(['jdy2_form_rules.unseen_duplicate_limit' => 2]);
        $v = new RuleViewer(1, 7, [7]);
        $v->hit(1, 10);
        $this->assertFalse($v->exhausted(1, 10));
        $v->hit(1, 10);
        $this->assertTrue($v->exhausted(1, 10));
        $this->assertFalse($v->exhausted(1, 11));
        $this->assertFalse((new RuleViewer(1, 8, [8]))->exhausted(1, 10));
        $this->assertNull(RuleViewer::fromAccess(1, 7, null));
        $this->assertTrue(RuleViewer::fromAccess(1, 7, ['can_read' => false, 'created_by_user_ids' => null])->restricted());
    }
}
