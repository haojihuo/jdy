<?php

namespace Jdy2\TenantKit\Tests\Unit;

use Jdy2\TenantKit\Diff\DiffBuilder;
use Jdy2\TenantKit\Merge\ConflictDetector;
use Jdy2\TenantKit\Merge\MergeApplier;
use Jdy2\TenantKit\Package\LogicalPackage;
use Jdy2\TenantKit\Snapshot\Rollbacker;
use Jdy2\TenantKit\Snapshot\SnapshotVerifier;
use Jdy2\TenantKit\Tests\Support\Fixture;

final class MergeRollbackTest extends KitTestCase
{
    /** @return array{0: LogicalPackage, 1: LogicalPackage, 2: array<string, int>} */
    private function prepared(): array
    {
        $base = $this->read($this->sbx, $this->sbxDocs);
        $new = Fixture::partnerEdits($this->sbxWriter, $this->ids);

        return [$base, $this->read($this->sbx, $this->sbxDocs), $new];
    }

    private function options(array $extra = []): array
    {
        return $extra + ['tag' => 'dlg7', 'hidden_fields_mode' => 'hide', 'gray_release' => true, 'reviewer_iam_user_ids' => [2, 9000000005]];
    }

    public function test_publish_merges_into_production_then_rollback_restores_snapshot(): void
    {
        [$base, $target, $new] = $this->prepared();
        $pre = $this->read($this->prod, $this->prodDocs);
        $this->assertSame($base->hashes(), $pre->hashes(), '有设计锁：生产 = 基线');

        $r = (new MergeApplier())->apply($base, $target, $pre, $this->prodWriter, $this->options());
        $this->assertSame('succeeded', $r['status'], json_encode($r['errors'], JSON_UNESCAPED_UNICODE));
        $after = $this->read($this->prod, $this->prodDocs);

        // 新栏目在生产另发了 id（不会把沙箱的 10 亿号段写进生产），client_node_id 用委托标签
        $prodCol = $r['id_map']['col:'.$new['new_col']];
        $this->assertLessThan(1_000_000_000, $prodCol);
        $this->assertTrue($after->has('col:'.$prodCol));
        $this->assertSame('dlg7:'.$new['new_col'], $this->prod->first('SELECT client_node_id FROM system_columns WHERE id = ?', [$prodCol])['client_node_id']);
        // 新表单里指向已有对象的引用原样有效
        $this->assertSame(['$ref' => 'col:'.$this->ids['area']], $after->get('form:'.$prodCol)['data']['fieldSchema'][1]['specialSettings']['sourceColumnId']);
        // 灰度：新表单只给审核人；伙伴号段的审核人被剔除
        $members = array_merge(...array_column($after->get('publish:'.$prodCol)['data']['scopes'], 'iam_user_ids'));
        $this->assertSame([2], $members);

        // 改已有的对象：与沙箱一致（表单除外：删掉的字段被改成隐藏留在定义里）
        foreach (['sys:'.$this->ids['app'], 'col:'.$this->ids['hazard'], 'col:'.$this->ids['area'], 'flow:'.$this->ids['hazard'], 'print:'.$this->ids['app'].'/'.$this->ids['print']] as $k) {
            $this->assertSame($target->hashOf($k), $after->hashOf($k), $k);
        }
        $fields = array_column($after->get('form:'.$this->ids['hazard'])['data']['fieldSchema'], null, 'code');
        $this->assertFalse($fields['area_name']['visible'], '删除字段默认改隐藏，数据保留');
        $this->assertTrue($fields['deadline']['visible']);
        $this->assertSame(7, $after->get('form:'.$this->ids['hazard'])['data']['formSchema']['fieldCodeSeq']);
        // 发布配置没被伙伴改，生产原样
        $this->assertSame($pre->hashOf('publish:'.$this->ids['hazard']), $after->hashOf('publish:'.$this->ids['hazard']));

        // 回滚：逆序补偿后，生产与发布前快照逐对象一致；新建对象全部不可见
        $rb = (new Rollbacker())->rollback($r['journal'], $this->prodWriter);
        $this->assertTrue($rb['ok'], implode("\n", $rb['incomplete']));
        $back = $this->read($this->prod, $this->prodDocs);
        $newKeys = array_values(array_diff(array_keys($after->objects), array_keys($pre->objects)));
        $this->assertNotEmpty($newKeys);
        $this->assertSame([], (new SnapshotVerifier())->mismatches($pre, $back, $newKeys, true));
        // 审批是「重新启用旧版本」，不是复制一版
        $this->assertSame('active', $this->prod->first('SELECT status FROM system_'.$this->ids['app'].'_approval_flows WHERE id = ?', [$this->ids['flow_history'] + 1])['status']);
    }

    public function test_remove_override_drops_field_instead_of_hiding(): void
    {
        [$base, $target] = $this->prepared();
        $pre = $this->read($this->prod, $this->prodDocs);
        $r = (new MergeApplier())->apply($base, $target, $pre, $this->prodWriter, $this->options(['field_overrides' => ['field:'.$this->ids['hazard'].'/area_name' => 'remove']]));
        $this->assertSame('succeeded', $r['status']);
        $after = $this->read($this->prod, $this->prodDocs);
        $this->assertSame($target->hashOf('form:'.$this->ids['hazard']), $after->hashOf('form:'.$this->ids['hazard']));
    }

    public function test_conflicts_must_be_resolved_and_skip_keeps_production_value(): void
    {
        [$base, $target] = $this->prepared();
        // 超管强制解锁后在生产改了栏目名
        $this->prodWriter->renameColumn($this->ids['app'], $this->ids['hazard'], '生产里改的名字');
        $pre = $this->read($this->prod, $this->prodDocs);
        $diff = (new DiffBuilder())->build($base, $target);
        $conflicts = (new ConflictDetector())->detect($base, $pre, $diff);
        $this->assertSame(['col:'.$this->ids['hazard']], array_column($conflicts, 'key'));

        $r = (new MergeApplier())->apply($base, $target, $pre, $this->prodWriter, $this->options());
        $this->assertSame('rejected', $r['status']);
        $this->assertSame([], $r['journal'], '冲突未处理时什么都不写');

        $r = (new MergeApplier())->apply($base, $target, $pre, $this->prodWriter, $this->options(['conflict_resolutions' => ['col:'.$this->ids['hazard'] => 'skip']]));
        $this->assertSame('succeeded', $r['status']);
        $after = $this->read($this->prod, $this->prodDocs);
        $this->assertSame('生产里改的名字', $after->get('col:'.$this->ids['hazard'])['name']);
        $this->assertSame($target->hashOf('flow:'.$this->ids['hazard']), $after->hashOf('flow:'.$this->ids['hazard']));
    }

    public function test_critical_failure_stops_and_journal_rolls_back_cleanly(): void
    {
        [$base, $target] = $this->prepared();
        $pre = $this->read($this->prod, $this->prodDocs);
        $this->prodWriter->failOn = 'createDefinition';
        $r = (new MergeApplier())->apply($base, $target, $pre, $this->prodWriter, $this->options());
        $this->assertSame('failed', $r['status']);
        $this->assertSame('createDefinition', $r['errors'][0]['step']);
        $this->assertNotEmpty($r['journal'], '系统 / 栏目已经改了，要能补偿');
        $this->assertNotContains('flow_enabled', array_column($r['journal'], 'op'), '关键步骤失败后不再继续');

        $this->prodWriter->failOn = null;
        $rb = (new Rollbacker())->rollback($r['journal'], $this->prodWriter);
        $this->assertTrue($rb['ok']);
        $this->assertSame([], (new SnapshotVerifier())->mismatches($pre, $this->read($this->prod, $this->prodDocs), [], true));
    }

    public function test_rollback_reports_incomplete_instead_of_pretending(): void
    {
        $journal = [['op' => 'flow_enabled', 'app' => $this->ids['app'], 'col' => $this->ids['area'], 'new' => 99, 'old' => null, 'col_is_new' => false]];
        $rb = (new Rollbacker())->rollback($journal, $this->prodWriter);
        $this->assertFalse($rb['ok']);
        $this->assertStringContainsString('手工', $rb['incomplete'][0]);
    }
}
