<?php

namespace Jdy2\TenantKit\Tests\Unit;

use Jdy2\TenantKit\Diff\DiffBuilder;
use Jdy2\TenantKit\Lint\Linter;
use Jdy2\TenantKit\Reader\TenantReader;
use Jdy2\TenantKit\Tests\Support\Fixture;

final class DiffLintTest extends KitTestCase
{
    public function test_diff_lists_every_kind_of_change(): void
    {
        $base = $this->read($this->sbx, $this->sbxDocs);
        $new = Fixture::partnerEdits($this->sbxWriter, $this->ids);
        $this->assertGreaterThanOrEqual(1_000_000_000, $new['new_col'], '沙箱新建栏目的 id 在 10 亿以上');
        $target = $this->read($this->sbx, $this->sbxDocs);
        $counts = (new TenantReader($this->prod, $this->prodDocs))->dataCounts($this->ids['app'], [$this->ids['hazard']]);
        $diff = (new DiffBuilder())->build($base, $target, ['form:'.$this->ids['hazard'] => $counts[$this->ids['hazard']] ?? 0]);
        $ops = array_column($diff['items'], 'op', 'key');

        $a = $this->ids['app'];
        $this->assertSame('modified', $ops['sys:'.$a]);
        $this->assertSame('modified', $ops['col:'.$this->ids['hazard']]);
        $this->assertSame('modified', $ops['col:'.$this->ids['area']]);   // 移动
        $this->assertSame('added', $ops['col:'.$new['new_col']]);
        $this->assertSame('added', $ops['form:'.$new['new_col']]);
        $this->assertSame('modified', $ops['form:'.$this->ids['hazard']]);
        $this->assertSame('modified', $ops['flow:'.$this->ids['hazard']]);
        $this->assertSame('modified', $ops['print:'.$a.'/'.$this->ids['print']]);
        $this->assertSame('added', $ops['print:'.$a.'/'.$new['new_print']]);
        $this->assertArrayNotHasKey('form:'.$this->ids['area'], $ops, '没改的对象不进差异');

        $form = array_values(array_filter($diff['items'], fn ($i) => $i['key'] === 'form:'.$this->ids['hazard']))[0];
        $fields = array_column($form['fields'], null, 'code');
        $this->assertSame('removed', $fields['area_name']['op']);
        $this->assertSame(2, $fields['area_name']['data_count']);
        $this->assertSame('hide', $fields['area_name']['removal_default']);
        $this->assertSame('added', $fields['deadline']['op']);
        $this->assertSame('modified', $fields['level']['op']);

        $flow = array_values(array_filter($diff['items'], fn ($i) => $i['key'] === 'flow:'.$this->ids['hazard']))[0];
        $this->assertStringContainsString('抄送安全员', $flow['changes'][0]['label']);

        // 树：系统 → 台账 → 隐患排查登记 → 表单 → 字段
        $this->assertSame('sys:'.$a, $diff['tree'][0]['key']);
        $json = json_encode($diff['tree'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $this->assertStringContainsString('field:'.$this->ids['hazard'].'/deadline', $json);
        $this->assertSame(['added', 'modified', 'removed', 'by_type'], array_keys($diff['summary']));

        $lint = (new Linter())->lint($base, $target, $diff);
        $this->assertSame([], array_values(array_filter($lint, fn ($l) => $l['level'] === 'error')), json_encode($lint, JSON_UNESCAPED_UNICODE));
    }

    public function test_lint_blocks_removed_field_still_referenced_and_bad_changes(): void
    {
        $base = $this->read($this->sbx, $this->sbxDocs);
        $schema = Fixture::hazardAfterEdit($this->ids);
        // 删掉「整改费用」(fld_5)：公式 {整改费用}、打印绑定 cost、看板 fieldId=fld_5 都还在用
        $schema['fieldSchema'] = array_values(array_filter($schema['fieldSchema'], fn ($f) => $f['code'] !== 'cost'));
        // 不兼容类型变更：文本 → 数字
        $schema['fieldSchema'][0]['type'] = 'number';
        // 引用伙伴号段成员
        $schema['fieldSchema'][1]['specialSettings']['customScopeMembers'] = [['id' => 9000000001]];
        $this->sbxWriter->createDefinition($this->ids['app'], $this->ids['hazard'], $schema);
        $target = $this->read($this->sbx, $this->sbxDocs);
        $diff = (new DiffBuilder())->build($base, $target);
        $lint = (new Linter())->lint($base, $target, $diff, [999]);
        $codes = array_count_values(array_column(array_filter($lint, fn ($l) => $l['level'] === 'error'), 'code'));

        $this->assertSame(1, $codes['INCOMPATIBLE_TYPE_CHANGE'] ?? 0);
        $this->assertSame(1, $codes['PARTNER_MEMBER_REF'] ?? 0);
        $msgs = implode("\n", array_column(array_filter($lint, fn ($l) => $l['code'] === 'FIELD_STILL_REFERENCED'), 'msg'));
        $this->assertStringContainsString('公式', $msgs);
        $this->assertStringContainsString('打印模板', $msgs);
        $this->assertStringContainsString('页面', $msgs);
    }

    public function test_lint_reference_only_system_and_removed_system(): void
    {
        $base = $this->read($this->sbx, $this->sbxDocs);
        $this->sbxWriter->renameColumn($this->ids['app'], $this->ids['area'], '改了只读系统');
        $target = $this->read($this->sbx, $this->sbxDocs);
        $diff = (new DiffBuilder())->build($base, $target);
        $codes = array_column((new Linter())->lint($base, $target, $diff, [$this->ids['app']]), 'code');
        $this->assertContains('REFERENCE_ONLY_MODIFIED', $codes);

        $empty = (new TenantReader($this->sbx, $this->sbxDocs))->read([]);
        $diff2 = (new DiffBuilder())->build($base, $empty);
        $this->assertContains('SYSTEM_REMOVED', array_column((new Linter())->lint($base, $empty, $diff2), 'code'));
    }
}
