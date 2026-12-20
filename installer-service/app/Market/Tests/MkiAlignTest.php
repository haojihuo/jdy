<?php

namespace App\Market\Tests;

use App\Market\Services\Installations;
use App\Market\Services\InstallService;
use Illuminate\Support\Facades\DB;
use Jdy2\TenantKit\Portable\PortablePackage;

/**
 * MKI 集成对齐：
 *   ① 企业端向导的选项本地化入参 {form: {"code.原标题": 新标题}} 展开成 kit Localizer 的 {'form:x/code': [按原顺序]}，kit 原生写法原样透传；
 *   ② 实例 brief 带 bindings / upgraded_at / rollback_until（MA 合并进 my/installations）。
 */
final class MkiAlignTest extends MarketTestBase
{
    public function test_option_overrides_wizard_shape_is_expanded_in_original_order(): void
    {
        $pkg = new PortablePackage(['package' => ['kind' => 'system']]);
        $pkg->put('form:f1', 'form', '隐患登记', null, ['fieldSchema' => [
            ['code' => 'level', 'specialSettings' => ['options' => [['label' => '一般'], ['label' => '较大'], ['label' => '重大']]]],
            ['code' => 'other', 'specialSettings' => ['options' => ['A', 'B']]],
        ]]);

        $out = InstallService::normalizeOptionOverrides($pkg, [
            'form:f1' => ['level.较大' => '中等', 'level.不存在' => 'x', 'nodot' => 'y'],
            'f1' => ['other.B' => '  乙 '],
            'form:missing' => ['level.一般' => 'z'],
            'form:f1/level2' => ['保留', '原样'],
        ]);

        $this->assertSame(['一般', '中等', '重大'], $out['form:f1/level']);
        $this->assertSame(['A', '乙'], $out['form:f1/other']);
        $this->assertSame(['保留', '原样'], $out['form:f1/level2']);
        $this->assertArrayNotHasKey('form:missing/level', $out);
    }

    public function test_brief_carries_bindings_and_rollback_window(): void
    {
        $repo = app(Installations::class);
        $id = $repo->create(['company_id' => self::TGT, 'product_code' => 'p', 'version' => '1.0.0', 'target_kind' => 'new_system', 'mode' => 'COPY', 'system_id' => 0,
            'bindings_json' => json_encode(['role:a' => [['id' => 7, 'name' => '张三']]]), 'dept_bindings_json' => json_encode(['dept:d1' => [501]])]);

        $b = $repo->brief($repo->find($id));
        $this->assertSame(['role:a' => [['id' => 7, 'name' => '张三']], 'dept:d1' => [501]], $b['bindings']);
        $this->assertNull($b['upgraded_at']);
        $this->assertNull($b['rollback_until']);

        DB::table('ins_snapshots')->insert(['installation_id' => $id, 'purpose' => 'pre_upgrade', 'task_id' => 1, 'expires_at' => now()->addDays(7), 'created_at' => now()]);
        $b = $repo->brief($repo->find($id));
        $this->assertNotNull($b['upgraded_at']);
        $this->assertNotNull($b['rollback_until']);

        DB::table('ins_snapshots')->where('installation_id', $id)->update(['used_at' => now()]);
        $this->assertNull($repo->brief($repo->find($id))['rollback_until']);
    }

    /** MKI（MB 建议）：build.done 直接带 inventory 与 manifest 摘要，形状与 GET packages/{sha}/inventory 一致 */
    public function test_build_done_carries_inventory_and_manifest(): void
    {
        [$unsigned] = $this->release();
        $build = $this->market->ofType('build.done')[0]['data'];
        $this->assertIsArray($build['inventory']);
        $this->assertNotSame([], $build['inventory']);
        $this->assertSame($build['kind'], $build['manifest']['kind']);
        $this->assertSame($build['content_hash'], $build['manifest']['content_hash']);
        $this->assertSame(array_column($build['departments'], 'key'), array_column($build['manifest']['departments'], 'key'));
        $inv = $this->getJson('/api/v1/internal/installer/market/packages/'.$unsigned.'/inventory', $this->h())->assertOk()->json('data');
        $this->assertEquals($inv['inventory'], $build['inventory']);
    }
}
