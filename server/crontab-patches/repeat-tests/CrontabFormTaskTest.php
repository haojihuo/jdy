<?php
/**
 * jdy2（XL 第 11 节）：configs/jdy2_formtask.php 里不连库的两个判断。连库的停用和跑批跳过由真 HTTP 测试覆盖。
 * 跑法：vendor/bin/phpunit server/crontab-patches/repeat-tests/CrontabFormTaskTest.php
 */

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__) . '/files/configs/jdy2_formtask.php';

class CrontabFormTaskTest extends TestCase
{
    public function test_target_from_columns_rules_and_meta(): void
    {
        $this->assertSame([4, 40], jdy2_formtask_target(['systemid' => '4', 'projectid' => '40']));
        $this->assertSame([4, 40], jdy2_formtask_target(['systemid' => '', 'filter_rules' => '{"systemId":4,"columnId":40}']));
        $this->assertSame([4, 41], jdy2_formtask_target(['systemid' => '4', 'condition' => '{"column_id":"41"}']));
        $meta = 'S4 / 单::__meta=' . rawurlencode(json_encode(['systemId' => 5, 'columnId' => 50]));
        $this->assertSame([5, 50], jdy2_formtask_target(['sendtype' => $meta]));
        $this->assertSame([0, 0], jdy2_formtask_target(['types' => 'auto', 'systemid' => '0', 'projectid' => 'abc']));
        $this->assertSame([4, 40], jdy2_formtask_target(['systemid' => '4', 'projectid' => '40', 'filter_rules' => '{"systemId":9}']), '表里的列优先');
    }

    public function test_uses_fields(): void
    {
        $task = ['datefield' => 'f_date', 'condition' => '[{"fieldKey":"f_amount","op":">","value":"f_note"}]',
            'filter_rules' => '{"conditions":[{"field_key":"f_dept"}]}', 'sendmantype' => 'form', 'sendman' => 'f_owner, f_helper'];
        $this->assertTrue(jdy2_formtask_uses_fields($task, ['f_date']));
        $this->assertTrue(jdy2_formtask_uses_fields($task, ['f_amount']));
        $this->assertTrue(jdy2_formtask_uses_fields($task, ['f_dept']));
        $this->assertTrue(jdy2_formtask_uses_fields($task, ['x', 'f_helper']));
        $this->assertFalse(jdy2_formtask_uses_fields($task, ['f_other']));
        $this->assertFalse(jdy2_formtask_uses_fields($task, ['f_da']), '只认整个字段编号');
        $this->assertFalse(jdy2_formtask_uses_fields($task, []));
        $this->assertFalse(jdy2_formtask_uses_fields(['sendmantype' => 'specifial', 'sendman' => 'f_owner'], ['f_owner']), '不是按表单控件选人时 sendman 是人名');
    }
}
