<?php

namespace Jdy2\TenantKit\Tests\Unit;

use Jdy2\TenantKit\Merge\MergeApplier;
use Jdy2\TenantKit\Reader\TenantReader;
use Jdy2\TenantKit\Snapshot\IncompleteUndo;
use Jdy2\TenantKit\Snapshot\Rollbacker;
use Jdy2\TenantKit\Snapshot\SnapshotVerifier;
use Jdy2\TenantKit\Support\OssRefs;
use Jdy2\TenantKit\Tests\Support\Fixture;

/**
 * 第二批 W1（G §5 ①③⑤）：删除定义 / 按原 id 恢复打印模板后，回滚与发布前快照逐对象一致；
 * 撤不掉的照实带回补偿记录（残留清理队列用）；灰度没找到审核人时报告里标「只发布给超管」；oss 引用改写。
 */
final class W1UndoTest extends KitTestCase
{
    private function publish(array $opts = []): array
    {
        $base = $this->read($this->sbx, $this->sbxDocs);
        $new = Fixture::partnerEdits($this->sbxWriter, $this->ids);
        // 伙伴在沙箱删掉原有的打印模板（G 第一批回滚只能重建成新 id）
        $this->sbxWriter->deletePrintTemplate($this->ids['app'], $this->ids['print']);
        $target = $this->read($this->sbx, $this->sbxDocs);
        $pre = $this->read($this->prod, $this->prodDocs);
        $r = (new MergeApplier())->apply($base, $target, $pre, $this->prodWriter, $opts + ['tag' => 'dlg9', 'gray_release' => true, 'reviewer_iam_user_ids' => [2]]);
        $this->assertSame('succeeded', $r['status'], json_encode($r['errors'], JSON_UNESCAPED_UNICODE));

        return [$pre, $r, $new];
    }

    private function newKeys(array $journal): array
    {
        $keys = [];
        foreach ($journal as $e) {
            if ($e['op'] === 'column_created') {
                foreach (['col', 'form', 'flow', 'publish', 'page'] as $p) {
                    $keys[] = $p.':'.$e['col'];
                }
            } elseif ($e['op'] === 'print_created') {
                $keys[] = 'print:'.$e['app'].'/'.$e['tpl'];
            }
        }

        return $keys;
    }

    public function test_rollback_deletes_saved_definition_and_restores_print_by_original_id(): void
    {
        $preDef = $this->prodWriter->latestDefinitionId($this->ids['app'], $this->ids['hazard']);
        [$pre, $r] = $this->publish();
        $ops = array_column($r['journal'], 'op');
        $this->assertContains('print_deleted', $ops);
        $del = array_values(array_filter($r['journal'], static fn ($e) => $e['op'] === 'print_deleted'))[0];
        $this->assertSame($this->ids['print'], $del['tpl'], '补偿记录带原模板 id');
        $saved = array_values(array_filter($r['journal'], fn ($e) => $e['op'] === 'definition_saved' && $e['col'] === $this->ids['hazard']))[0];
        $this->assertFalse($saved['col_is_new']);

        $rb = (new Rollbacker())->rollback($r['journal'], $this->prodWriter);
        $this->assertTrue($rb['ok'], implode("\n", $rb['incomplete']));
        $this->assertSame([], $rb['incomplete_entries']);
        $this->assertSame($preDef, $this->prodWriter->latestDefinitionId($this->ids['app'], $this->ids['hazard']), '另存的那一版被删掉，最新定义回到发布前那一版');
        $this->assertNull($this->prod->first('SELECT deleted_at FROM system_'.$this->ids['app'].'_print_templates WHERE id = ?', [$this->ids['print']])['deleted_at'], '按原 id 恢复');
        $back = $this->read($this->prod, $this->prodDocs);
        $this->assertSame([], (new SnapshotVerifier())->mismatches($pre, $back, $this->newKeys($r['journal']), true));
    }

    public function test_existing_column_without_form_is_back_to_no_definition_and_no_publish(): void
    {
        // 生产里只建了栏目、还没设计；伙伴在沙箱里给它设计了表单。真实服务验证时发现：回滚后发布配置也要删掉，否则快照不一致
        $app = $this->ids['app'];
        $col = $this->prodWriter->createColumn($app, 'form', '巡检记录', null, 'seed:e');
        $this->sbx->insert('system_columns', $this->prod->first('SELECT * FROM system_columns WHERE id = ?', [$col]));
        $base = $this->read($this->sbx, $this->sbxDocs);
        $this->sbxWriter->createDefinition($app, $col, ['formSchema' => ['title' => '巡检记录', 'fieldCodeSeq' => 1], 'fieldSchema' => [Fixture::field('fld_1', 'spot', 'input_text', '巡检点')]]);
        $target = $this->read($this->sbx, $this->sbxDocs);
        $pre = $this->read($this->prod, $this->prodDocs);
        $r = (new MergeApplier())->apply($base, $target, $pre, $this->prodWriter, ['tag' => 'dlg9', 'gray_release' => true, 'reviewer_iam_user_ids' => [2]]);
        $this->assertSame('succeeded', $r['status']);
        $pub = array_values(array_filter($r['journal'], static fn ($e) => $e['op'] === 'form_published'))[0];
        $this->assertFalse($pub['col_is_new']);
        $this->assertNull($pub['old_scopes']);

        $rb = (new Rollbacker())->rollback($r['journal'], $this->prodWriter);
        $this->assertTrue($rb['ok'], implode("\n", $rb['incomplete']));
        $this->assertNull($this->prodWriter->latestDefinitionId($app, $col));
        $this->assertNull($this->prod->first('SELECT id FROM form_publish WHERE column_id = ?', [$col]));
        $this->assertSame([], (new SnapshotVerifier())->mismatches($pre, $this->read($this->prod, $this->prodDocs), [], true));

        // 写口没有删除能力（补丁 57 没打）：两条都撤不掉，照实进残留
        $r2 = (new MergeApplier())->apply($base, $target, $pre, $this->prodWriter, ['tag' => 'dlg10', 'gray_release' => true, 'reviewer_iam_user_ids' => [2]]);
        $this->prodWriter->undoCapable = false;
        $rb2 = (new Rollbacker())->rollback($r2['journal'], $this->prodWriter);
        $this->assertEqualsCanonicalizing(['form_published', 'definition_saved'], array_map(static fn ($x) => $x['entry']['op'], $rb2['incomplete_entries']));
    }

    public function test_definition_used_by_data_falls_back_to_saving_old_schema(): void
    {
        $preDef = $this->prodWriter->latestDefinitionId($this->ids['app'], $this->ids['hazard']);
        [$pre, $r] = $this->publish();
        $newDef = $this->prodWriter->latestDefinitionId($this->ids['app'], $this->ids['hazard']);
        // 验收期里企业用新定义录了一条数据
        $this->prod->insert('form_instances_index', ['definition_id' => $newDef, 'mongo_instance_id' => 'x', 'system_id' => $this->ids['app'], 'column_id' => $this->ids['hazard'], 'status' => 'submitted']);

        $rb = (new Rollbacker())->rollback($r['journal'], $this->prodWriter);
        $this->assertTrue($rb['ok'], implode("\n", $rb['incomplete']));
        $this->assertNotNull($this->prod->first('SELECT id FROM form_designer_definitions WHERE id = ?', [$newDef]), '被数据引用的定义不删');
        $this->assertGreaterThan($newDef, $this->prodWriter->latestDefinitionId($this->ids['app'], $this->ids['hazard']));
        $this->assertNotSame($preDef, $this->prodWriter->latestDefinitionId($this->ids['app'], $this->ids['hazard']));
        $this->assertTrue((bool) array_filter($rb['done'], static fn ($m) => str_contains($m, '已被数据引用')));
        $back = $this->read($this->prod, $this->prodDocs);
        $this->assertSame([], (new SnapshotVerifier())->mismatches($pre, $back, $this->newKeys($r['journal']), true), '内容仍回到发布前');
    }

    public function test_writer_without_internal_endpoints_keeps_old_behaviour(): void
    {
        $this->prodWriter->undoCapable = false;
        [$pre, $r] = $this->publish();
        $rb = (new Rollbacker())->rollback($r['journal'], $this->prodWriter);
        $this->assertTrue($rb['ok'], implode("\n", $rb['incomplete']));
        $back = $this->read($this->prod, $this->prodDocs);
        $mm = array_column((new SnapshotVerifier())->mismatches($pre, $back, $this->newKeys($r['journal']), true), 'key');
        // 打印模板只能重建成新 id：原 id 的键读不到（照实被比对报出来）
        $this->assertContains('print:'.$this->ids['app'].'/'.$this->ids['print'], $mm);
    }

    public function test_existing_column_without_old_definition_is_reported_with_entry(): void
    {
        $def = $this->prodWriter->createDefinition($this->ids['app'], $this->ids['area'], ['formSchema' => ['title' => 'x'], 'fieldSchema' => []]);
        $this->prod->insert('form_instances_index', ['definition_id' => $def, 'mongo_instance_id' => 'y', 'system_id' => $this->ids['app'], 'column_id' => $this->ids['area'], 'status' => 'submitted']);
        $entry = ['op' => 'definition_saved', 'app' => $this->ids['app'], 'col' => $this->ids['area'], 'def' => $def, 'old_schema' => null, 'col_is_new' => false];

        $rb = (new Rollbacker())->rollback([$entry], $this->prodWriter);
        $this->assertFalse($rb['ok']);
        $this->assertCount(1, $rb['incomplete_entries']);
        $this->assertSame($entry, $rb['incomplete_entries'][0]['entry'], '原样带回补偿记录，残留清理可单条重试');
        $this->assertStringContainsString('撤不掉', $rb['incomplete_entries'][0]['message']);

        // 数据删掉后（企业人工处理），残留清理单条重试成功
        $this->prod->exec('DELETE FROM form_instances_index WHERE definition_id = ?', [$def]);
        $this->assertStringContainsString('删除发布时另存的表单定义', (string) (new Rollbacker())->undoEntry($entry, $this->prodWriter));

        $this->expectException(IncompleteUndo::class);
        (new Rollbacker())->undoEntry(['op' => 'nope'], $this->prodWriter);
    }

    public function test_gray_release_without_reviewer_is_marked_super_admin_only(): void
    {
        [, $r] = $this->publish(['reviewer_iam_user_ids' => [1], 'gray_audience' => 'super_admins']);
        $this->assertTrue((bool) array_filter($r['changes'], static fn ($c) => str_contains($c, '只发布给超管')));
        $this->assertFalse((bool) array_filter($r['changes'], static fn ($c) => str_contains($c, '仅审核人')));
    }

    public function test_gray_scope_is_filtered_by_system_access_members(): void
    {
        $app = $this->ids['app'];
        // 审核人 2、3 里只有 3 是系统访问成员 → 只发布给 3，并注明剔掉 1 人
        [, $r] = $this->publish(['reviewer_iam_user_ids' => [2, 3], 'access_members' => [$app => [3, 9]]]);
        $this->assertSame('succeeded', $r['status']);
        $this->assertTrue((bool) array_filter($r['changes'], static fn ($c) => str_contains($c, '另有 1 人不是该系统的访问成员')));
    }

    public function test_gray_without_any_access_member_does_not_publish_to_everyone(): void
    {
        [, $r] = $this->publish(['reviewer_iam_user_ids' => [2], 'access_members' => []]);
        $this->assertSame('succeeded', $r['status']);
        $this->assertFalse((bool) array_filter($r['journal'], static fn ($e) => $e['op'] === 'form_published'), '已有系统、灰度对象都不是访问成员：不发布');
        $this->assertTrue((bool) array_filter($r['skipped'], static fn ($c) => str_contains($c, '不是该系统的访问成员')));
    }

    public function test_oss_refs_find_and_rewrite(): void
    {
        $body = [
            'cells' => [[['binding' => ['type' => 'static_image', 'dataUrl' => 'data:image/png;base64,AAAA/oss/files/9']]], [['binding' => ['type' => 'static_image', 'dataUrl' => 'https://x.test/api/v1/oss/files/12/raw?w=1']]]],
            'logo' => ['fileId' => 7, 'file_id' => '8', 'name' => 'a'],
            'other' => ['id' => 99, 'ossFileId' => 0],
        ];
        $this->assertSame([7, 8, 12], OssRefs::find($body));
        $out = OssRefs::rewrite($body, [12 => 1012, 7 => 1007]);
        $this->assertSame('https://x.test/api/v1/oss/files/1012/raw?w=1', $out['cells'][1][0]['binding']['dataUrl']);
        $this->assertSame('data:image/png;base64,AAAA/oss/files/9', $out['cells'][0][0]['binding']['dataUrl'], 'data:URL 不动');
        $this->assertSame(1007, $out['logo']['fileId']);
        $this->assertSame('8', $out['logo']['file_id']);
        $this->assertSame(99, $out['other']['id']);
    }

    public function test_reader_maps_sandbox_oss_ids_back_to_origin(): void
    {
        $app = $this->ids['app'];
        $this->prodWriter->updatePrintTemplate($app, $this->ids['print'], '带图', ['cells' => [[['binding' => ['type' => 'static_image', 'dataUrl' => '/api/v1/oss/files/5/raw']]]]]);
        $this->sbxWriter->updatePrintTemplate($app, $this->ids['print'], '带图', ['cells' => [[['binding' => ['type' => 'static_image', 'dataUrl' => '/api/v1/oss/files/505/raw']]]]]);
        $prod = $this->read($this->prod, $this->prodDocs);
        $plain = $this->read($this->sbx, $this->sbxDocs);
        $mapped = (new TenantReader($this->sbx, $this->sbxDocs))->withOssMap([505 => 5])->read([$app]);
        $k = 'print:'.$app.'/'.$this->ids['print'];
        $this->assertNotSame($prod->hashOf($k), $plain->hashOf($k));
        $this->assertSame($prod->hashOf($k), $mapped->hashOf($k));
    }
}
