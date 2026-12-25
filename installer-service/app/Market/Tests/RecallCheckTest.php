<?php

namespace App\Market\Tests;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Sleep;

/** 契约 61 §6.2：真正开始装 / 升级之前再问一次市场：版本已召回，或市场说停止安装（同一个应答 recalled），都不装；问不到也不装 */
final class RecallCheckTest extends MarketTestBase
{
    protected function setUp(): void
    {
        parent::setUp();
        Sleep::fake();
    }

    private function apps(): int
    {
        return (int) $this->tenants->db(self::TGT)->select('SELECT COUNT(*) AS n FROM system_apps')[0]['n'];
    }

    public function test_recalled_while_queued_is_not_installed(): void
    {
        [, $signed] = $this->release();
        $apps = $this->apps();
        $tok = $this->market->issue('q1', self::TGT, 5, $signed);
        $id = $this->task('install', self::TGT, ['install_token' => $tok, 'target' => ['kind' => 'new_system'], 'bindings' => $this->bindings(), 'operator_id' => 0],
            ['license_id' => 5, 'package_sha256' => $signed, 'version_id' => 9]);
        $this->market->recalled = [9]; // 令牌核过之后、开始装之前被召回
        $this->work();
        $t = DB::table('installer_tasks')->where('id', $id)->first();
        $this->assertSame('FAILED', $t->status, (string) $t->result);
        $this->assertSame('VERSION_RECALLED', json_decode((string) $t->result, true)['error']);
        $this->assertSame($apps, $this->apps(), '没建任何东西');
        $this->assertSame(0, DB::table('ins_installations')->where('company_id', self::TGT)->count());
        $ev = $this->market->ofType('installation.failed');
        $this->assertCount(1, $ev);
        $this->assertSame([5, 'VERSION_RECALLED'], [$ev[0]['license_id'], $ev[0]['data']['code']]);
    }

    public function test_other_version_recalled_installs_normally(): void
    {
        [, $signed] = $this->release();
        $this->market->recalled = [8];
        $this->assertSame('SUCCEEDED', $this->installSigned($signed)->status);
        $this->assertSame(1, $this->market->checks);
    }

    /** 市场出错、返回看不懂：试 3 次后按安装失败，不放行 */
    public function test_market_trouble_fails_closed(): void
    {
        [, $signed] = $this->release();
        foreach ([503, 500, 403, 'oops'] as $i => $bad) {
            $this->market->recalled = $bad;
            $this->market->checks = 0;
            $t = $this->installSigned($signed, 20 + $i);
            $this->assertSame(['FAILED', 'UPSTREAM_UNAVAILABLE', 3], [$t->status, $t->result['error'], $this->market->checks], json_encode($bad));
        }
        $this->assertSame(0, DB::table('ins_installations')->where('company_id', self::TGT)->count());
    }

    /** 市场是没有这个接口的旧版本：和以前一样照装 */
    public function test_old_market_without_the_endpoint_still_installs(): void
    {
        [, $signed] = $this->release();
        $this->market->recalled = 404;
        $this->assertSame('SUCCEEDED', $this->installSigned($signed)->status);
        $this->assertSame(1, $this->market->checks);
    }

    public function test_bundle_child_recalled_only_that_child_fails(): void
    {
        [, $signed] = $this->release();
        $children = [];
        foreach ([1 => 9, 2 => 10] as $lid => $ver) {
            $children[] = ['license_id' => $lid, 'product_code' => 'pkg_safety', 'version_id' => $ver, 'package_sha256' => $signed, 'mode' => 'COPY',
                'install_token' => $this->market->issue('b'.$lid, self::TGT, $lid, $signed, 'COPY', $ver)];
        }
        $this->market->recalled = [10];
        $t = $this->run_('bundle_install', self::TGT, ['children' => $children, 'bindings' => $this->bindings(), 'license_id' => 100]);
        $by = array_column($t->result['children'], null, 'license_id');
        $this->assertSame(['partial', 'succeeded', 'failed'], [$t->result['outcome'], $by[1]['status'], $by[2]['status']]);
        $this->assertStringContainsString('已召回', $by[2]['error']);
        $this->assertSame(1, DB::table('ins_installations')->where('company_id', self::TGT)->count());
    }

    public function test_upgrade_to_recalled_version_leaves_old_version_untouched(): void
    {
        [, $v1] = $this->release();
        $inst = (int) $this->installSigned($v1)->result['installation_id'];
        [, $v2] = $this->release('2.0.0');
        $tok = $this->market->issue('u1', self::TGT, 5, $v2, 'COPY', 10);
        $this->market->recalled = [10];
        $t = $this->run_('upgrade', self::TGT, ['installation_id' => $inst, 'install_token' => $tok], ['license_id' => 5, 'package_sha256' => $v2, 'version_id' => 10]);
        $this->assertSame(['FAILED', 'VERSION_RECALLED'], [$t->status, $t->result['error']]);
        $row = DB::table('ins_installations')->find($inst);
        $this->assertSame(['1.0.0', 'ACTIVE', $v1], [$row->version, $row->status, $row->package_sha256]);
    }
}
