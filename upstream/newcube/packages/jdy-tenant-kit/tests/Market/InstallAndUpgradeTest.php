<?php

namespace Jdy2\TenantKit\Tests\Market;

use Jdy2\TenantKit\Adapters\AdapterRegistry;
use Jdy2\TenantKit\Mapping\FieldMapper;
use Jdy2\TenantKit\Merge3\Upgrader;
use Jdy2\TenantKit\Portable\ExportScope;
use Jdy2\TenantKit\Portable\InstallScope;
use Jdy2\TenantKit\Portable\PackageInstaller;
use Jdy2\TenantKit\Portable\PortablePackage;
use Jdy2\TenantKit\Portable\Portabilizer;
use Jdy2\TenantKit\Portable\PostInstaller;
use Jdy2\TenantKit\Portable\TemplateInstaller;
use Jdy2\TenantKit\Support\Canonical;
use Jdy2\TenantKit\Tests\Market\Support\MarketTestCase;
use Jdy2\TenantKit\Tests\Market\Support\MemoryAssets;
use Jdy2\TenantKit\Tests\Support\Fixture;

/** 装进已有系统（灰度）、挂到已有表单的模板（字段映射）、升级（三方合并落库）。 */
final class InstallAndUpgradeTest extends MarketTestCase
{
    public function test_install_into_existing_system_with_gray_release(): void
    {
        $pkg = $this->exportSource()['package'];
        [$tdb, $tdocs, $tw] = $this->tenant(22);
        $app = $tw->createApp('客户自己的系统');
        $mine = $tw->createColumn($app, 'form', '客户台账', null, 'own:1');
        $tw->createDefinition($app, $mine, ['formSchema' => ['title' => '客户台账', 'fieldCodeSeq' => 1], 'fieldSchema' => [Fixture::field('fld_1', 'name', 'input_text', '名称')]]);

        $res = (new PackageInstaller(new AdapterRegistry(), new MemoryAssets()))->install($pkg, $tw, [
            'target' => 'into_system', 'system_id' => $app, 'existing' => $this->read($tdb, $tdocs, $app),
            'bindings' => $this->bindings(), 'tag' => 'mk2', 'installer_iam_user_id' => 7,
        ]);
        $this->assertSame('succeeded', $res['status'], json_encode($res['errors'], JSON_UNESCAPED_UNICODE));
        $this->assertSame($app, $res['system_id']);
        $this->assertNotEmpty($res['pending_publish'], '装进已有系统默认灰度：发布范围挂起');

        $now = $this->read($tdb, $tdocs, $app);
        $this->assertTrue($now->has('col:'.$mine), '客户原有栏目不动');
        $hazardCol = $res['installed_keys']['col:yin_huan_deng_ji'];
        $form = $now->get('form:'.substr($hazardCol, 4));
        $this->assertGreaterThanOrEqual(10000, $form['data']['formSchema']['fieldCodeSeq'], '装进已有系统 code 水位抬到 ≥ 10000');

        // 全员上线
        $scope = new InstallScope($res['installed_keys'], $this->bindings(), [], [], InstallScope::ID, static fn (int $a, int $c): ?int => $tw->latestDefinitionId($a, $c));
        $journal = (new PostInstaller())->goLive($pkg, $res['pending_publish'], $res['installed_keys'], $tw, $scope);
        $this->assertNotEmpty($journal);
        $pub = $this->read($tdb, $tdocs, $app)->get('publish:'.substr($hazardCol, 4));
        $this->assertSame([7, 8], $pub['data']['scopes'][0]['iam_user_ids'] ?? null, '发布范围按角色绑定展开');
    }

    public function test_print_template_maps_fields_onto_existing_form(): void
    {
        ['package' => $pkg, 'report' => $rep] = $this->exportSource(['kind' => 'template.print', 'anchor' => 'col:'.$this->ids['hazard']]);
        $this->assertFalse($rep->hasErrors(), json_encode($rep->toArray(), JSON_UNESCAPED_UNICODE));
        $this->assertSame('template.print', $pkg->kind());
        $req = $pkg->manifest['requires']['fields'];
        $this->assertNotEmpty($req);
        $this->assertStringNotContainsString('"fieldCode":"title"', Canonical::json(array_map(static fn ($o) => $o['data'], $pkg->ofType('print'))), '模板里的字段引用要抽象成 $field');

        [$tdb, $tdocs, $tw] = $this->tenant(22);
        $app = $tw->createApp('客户系统');
        $col = $tw->createColumn($app, 'form', '隐患上报', null, 'own:2');
        $target = [Fixture::field('fld_8', 'amount', 'number', '整改费用'), Fixture::field('fld_9', 'desc', 'input_text', '隐患描述')];
        $tw->createDefinition($app, $col, ['formSchema' => ['title' => '隐患上报', 'fieldCodeSeq' => 9], 'fieldSchema' => $target]);

        $m = (new FieldMapper())->map($req, $target);
        $this->assertSame([], $m['missing_required'], json_encode($m, JSON_UNESCAPED_UNICODE));
        $res = (new TemplateInstaller(new AdapterRegistry(), new MemoryAssets()))->install($pkg, $tw, ['system_id' => $app, 'column_id' => $col, 'field_map' => FieldMapper::scopeMap($m['map'])]);
        $this->assertSame('succeeded', $res['status'], json_encode($res['errors'], JSON_UNESCAPED_UNICODE));
        $prints = Canonical::json(array_map(static fn ($o) => $o['data'], $this->read($tdb, $tdocs, $app)->ofType('print')));
        $this->assertStringContainsString('"fieldCode":"desc"', $prints);
        $this->assertStringContainsString('"fieldCode":"amount"', $prints);
        $this->assertStringNotContainsString('$field', $prints);
    }

    public function test_upgrade_merges_vendor_changes_with_customer_changes(): void
    {
        $v1 = $this->exportSource()['package'];
        // 厂商出 2.0.0：隐患登记加「整改期限」、等级加选项、打印改纸张方向
        Fixture::partnerEdits($this->srcWriter, $this->ids);
        $v2 = $this->exportSource(['previous_keys' => $v1->keys, 'package' => ['id' => 'pkg_safety', 'name' => '安全隐患管理', 'version' => '2.0.0', 'publisher' => ['partner_id' => 0, 'name' => '平台']]])['package'];
        $this->assertSame($v1->keys['form:yin_huan_deng_ji'] ?? null, $v2->keys['form:yin_huan_deng_ji'] ?? null, '沿用上一版业务键');

        // 客户装 1.0.0，然后自己加一个字段、改一个字段名
        [$tdb, $tdocs, $tw] = $this->tenant(22);
        $ins = (new PackageInstaller(new AdapterRegistry(), new MemoryAssets()))->install($v1, $tw, ['target' => 'new_system', 'bindings' => $this->bindings(), 'tag' => 'mk3']);
        $this->assertSame('succeeded', $ins['status']);
        $sys = $ins['system_id'];
        $col = (int) substr($ins['installed_keys']['col:yin_huan_deng_ji'], 4);
        $cur = $this->read($tdb, $tdocs, $sys)->get('form:'.$col)['data'];
        $schema = ['formSchema' => $cur['formSchema'], 'fieldSchema' => $cur['fieldSchema']];
        $schema['fieldSchema'][0]['label'] = '隐患情况（客户改）';
        $schema['fieldSchema'][] = Fixture::field('fld_10001', 'field_10001', 'input_text', '客户加的字段');
        $schema['formSchema']['fieldCodeSeq'] = 10001;
        $tw->createDefinition($sys, $col, $schema);

        // ours = 客户现状（mirror 模式，沿用 installedKeys）
        $prodNow = $this->read($tdb, $tdocs, $sys);
        $ours = (new Portabilizer())->export($prodNow, ['mode' => ExportScope::MIRROR, 'previous_keys' => $ins['installed_keys'],
            'roles' => [['key' => 'role:director', 'name' => '安全总监', 'members' => [7]], ['key' => 'role:safety', 'name' => '安全员', 'members' => [8]]]])['package'];

        $up = (new Upgrader())->upgrade($v1, $v2, $ours, $ins['installed_keys'], $prodNow, $tw, ['bindings' => $this->bindings(), 'tag' => 'mk3']);
        $this->assertContains($up['status'], ['succeeded'], json_encode($up['errors'], JSON_UNESCAPED_UNICODE));

        $after = $this->read($tdb, $tdocs, $sys);
        $fields = [];
        foreach ($after->get('form:'.$col)['data']['fieldSchema'] as $f) {
            $fields[$f['code']] = $f;
        }
        $this->assertSame('隐患情况（客户改）', $fields['title']['label'], '客户改的名字保留');
        $this->assertArrayHasKey('field_10001', $fields, '客户加的字段保留');
        $this->assertArrayHasKey('deadline', $fields, '厂商加的字段进来了');
        $this->assertSame(['一般', '较大', '重大'], array_column($fields['level']['specialSettings']['options'], 'label'));
        $this->assertFalse($fields['area_name']['visible'] ?? true, '厂商删掉的字段被隐藏');
        $this->assertGreaterThanOrEqual(10001, $after->get('form:'.$col)['data']['formSchema']['fieldCodeSeq']);
        $this->assertArrayHasKey('col:zheng_gai_yan_shou', $up['installed_keys'], '新栏目装上并登记');

        // 升级可回滚
        $rb = (new PackageInstaller())->rollback($up['journal'], $tw);
        $this->assertTrue($rb['ok'], json_encode($rb, JSON_UNESCAPED_UNICODE));
    }
}
