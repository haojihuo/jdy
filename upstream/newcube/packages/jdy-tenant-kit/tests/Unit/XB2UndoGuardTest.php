<?php

namespace Jdy2\TenantKit\Tests\Unit;

use Jdy2\TenantKit\Merge\MergeApplier;
use Jdy2\TenantKit\Snapshot\IncompleteUndo;
use Jdy2\TenantKit\Snapshot\Rollbacker;
use Jdy2\TenantKit\Tests\Support\Fixture;

/**
 * XB2（RB2 P1-3）：回滚 / 残留重试前核对生产现状——企业在发布之后自己改过的对象不覆盖、不删除，照实进残留队列。
 */
final class XB2UndoGuardTest extends KitTestCase
{
    /** 生产里只建了栏目、没设计；伙伴在沙箱里设计了表单 → 发布时为它新写一份发布配置（灰度：只给审核人 2） */
    private function publishToBareColumn(): array
    {
        $app = $this->ids['app'];
        $col = $this->prodWriter->createColumn($app, 'form', '巡检记录', null, 'seed:e');
        $this->sbx->insert('system_columns', $this->prod->first('SELECT * FROM system_columns WHERE id = ?', [$col]));
        $base = $this->read($this->sbx, $this->sbxDocs);
        $this->sbxWriter->createDefinition($app, $col, ['formSchema' => ['title' => '巡检记录', 'fieldCodeSeq' => 1], 'fieldSchema' => [Fixture::field('fld_1', 'spot', 'input_text', '巡检点')]]);
        $target = $this->read($this->sbx, $this->sbxDocs);
        $pre = $this->read($this->prod, $this->prodDocs);
        $r = (new MergeApplier())->apply($base, $target, $pre, $this->prodWriter, ['tag' => 'dlg9', 'gray_release' => true, 'reviewer_iam_user_ids' => [2]]);
        $this->assertSame('succeeded', $r['status']);

        return [$col, $r];
    }

    private function entry(array $journal, string $op): array
    {
        return array_values(array_filter($journal, static fn ($e) => $e['op'] === $op))[0];
    }

    public function test_form_published_records_written_scopes(): void
    {
        [, $r] = $this->publishToBareColumn();
        $pub = $this->entry($r['journal'], 'form_published');
        $this->assertSame([['data_scope' => 'manage_all', 'member_scope' => 'custom', 'iam_user_ids' => [2]]], $pub['new_scopes'], '读回发布写进去的范围');
    }

    public function test_customer_widened_scope_is_not_deleted_on_retry(): void
    {
        $app = $this->ids['app'];
        [$col, $r] = $this->publishToBareColumn();
        $pub = $this->entry($r['journal'], 'form_published');
        // 企业之后自己把发布范围放开给全员
        $this->prodWriter->publishForm($app, $col, [['data_scope' => 'manage_all', 'member_scope' => 'all', 'sort_order' => 0]]);

        foreach ([false, true] as $strict) {
            try {
                (new Rollbacker())->undoEntry($pub, $this->prodWriter, $strict);
                $this->fail('企业改过范围，不能删除');
            } catch (IncompleteUndo $e) {
                $this->assertStringContainsString('改过发布范围', $e->getMessage());
            }
        }
        $this->assertSame([['data_scope' => 'manage_all', 'member_scope' => 'all', 'iam_user_ids' => []]], $this->prodWriter->currentPublishScopes($app, $col), '企业的配置原样保留');

        // 整次回滚：这一条进残留，其余照常撤
        $rb = (new Rollbacker())->rollback($r['journal'], $this->prodWriter);
        $this->assertFalse($rb['ok']);
        $this->assertSame(['form_published'], array_map(static fn ($x) => $x['entry']['op'], $rb['incomplete_entries']));
        $this->assertNotNull($this->prod->first('SELECT id FROM form_publish WHERE column_id = ?', [$col]));
    }

    public function test_unchanged_scope_is_still_undone_and_retry_is_idempotent(): void
    {
        $app = $this->ids['app'];
        [$col, $r] = $this->publishToBareColumn();
        $pub = $this->entry($r['journal'], 'form_published');
        $this->assertStringContainsString('删除发布时', (string) (new Rollbacker())->undoEntry($pub, $this->prodWriter, true));
        $this->assertNull($this->prodWriter->currentPublishScopes($app, $col));
        $this->assertStringContainsString('无需处理', (string) (new Rollbacker())->undoEntry($pub, $this->prodWriter, true), '再重试一次：已经没有配置，幂等');
    }

    public function test_strict_refuses_entries_without_written_scopes(): void
    {
        [, $r] = $this->publishToBareColumn();
        $pub = $this->entry($r['journal'], 'form_published');
        unset($pub['new_scopes']); // 第二批之前的补偿记录
        try {
            (new Rollbacker())->undoEntry($pub, $this->prodWriter, true);
            $this->fail('严格模式：无法核对就不动');
        } catch (IncompleteUndo $e) {
            $this->assertStringContainsString('无法核对', $e->getMessage());
        }
        $this->assertStringContainsString('删除发布时', (string) (new Rollbacker())->undoEntry($pub, $this->prodWriter, false), '非严格（企业自己回滚）保持原行为');
    }

    public function test_strict_keeps_new_column_with_data(): void
    {
        $app = $this->ids['app'];
        $col = $this->prodWriter->createColumn($app, 'form', '新栏目', null, 'dlg9:x');
        $entry = ['op' => 'column_created', 'app' => $app, 'col' => $col, 'key' => 'col:x'];
        $this->prod->insert('form_instances_index', ['definition_id' => 1, 'mongo_instance_id' => 'z', 'system_id' => $app, 'column_id' => $col, 'status' => 'submitted']);

        try {
            (new Rollbacker())->undoEntry($entry, $this->prodWriter, true);
            $this->fail('残留重试：栏目里已有数据就不软删');
        } catch (IncompleteUndo $e) {
            $this->assertStringContainsString('已有 1 条数据', $e->getMessage());
        }
        $this->assertNull($this->prod->first('SELECT deleted_at FROM system_columns WHERE id = ?', [$col])['deleted_at']);
        (new Rollbacker())->undoEntry($entry, $this->prodWriter, false);
        $this->assertNotNull($this->prod->first('SELECT deleted_at FROM system_columns WHERE id = ?', [$col])['deleted_at'], '企业自己回滚：照旧软删（可恢复）');
    }

    public function test_flow_enabled_later_by_customer_is_not_reverted(): void
    {
        $app = $this->ids['app'];
        $col = $this->ids['hazard'];
        $old = $this->prodWriter->activeApprovalFlowId($app, $col);
        $this->assertNotNull($old);
        $new = $this->prodWriter->createApprovalFlowVersion($app, $col);
        $this->prodWriter->enableApprovalFlow($app, $new);
        $entry = ['op' => 'flow_enabled', 'app' => $app, 'col' => $col, 'new' => $new, 'old' => $old, 'col_is_new' => false];
        // 企业之后又启用了一个新版本
        $later = $this->prodWriter->createApprovalFlowVersion($app, $col);
        $this->prodWriter->enableApprovalFlow($app, $later);

        try {
            (new Rollbacker())->undoEntry($entry, $this->prodWriter);
            $this->fail('企业又启用过别的版本，不改回');
        } catch (IncompleteUndo $e) {
            $this->assertStringContainsString('又启用过别的审批流版本', $e->getMessage());
        }
        $this->assertSame($later, $this->prodWriter->activeApprovalFlowId($app, $col));
    }
}
