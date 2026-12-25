<?php

namespace App\Market\Tests;

use App\Market\Services\ReviewSandbox;
use App\Market\Tests\Support\RealRuleWriters;
use App\Tenant\WriterFactory;
use Illuminate\Support\Facades\DB;
use Jdy2\TenantKit\Portable\PortablePackage;

/** 看板没写统计范围的老包：试装时企业服务会补上，不能因此判不通过；真有差别的照样要认出来 */
class DashboardScopeSandboxTest extends MarketTestBase
{
    private static function pkg(array $schema, string $kind = 'dashboard'): PortablePackage
    {
        $p = new PortablePackage(['package' => ['kind' => 'system']]);
        $p->put('page:a', 'page', '安全看板', 'col:a', ['kind' => $kind, 'schema' => $schema]);

        return $p;
    }

    private static function verdict(array $pkg, array $installed, string $kind = 'dashboard'): string
    {
        return ReviewSandbox::compare(self::pkg($pkg, $kind), self::pkg($installed, $kind))['status'];
    }

    public function test_compare(): void
    {
        $g = static fn (array $settings, array $w = [1]): array => ['widgets' => $w, 'globalSettings' => $settings];
        foreach ([['widgets' => [1]], $g([]), $g(['theme' => 'light'])] as $old) {
            $now = $old;
            $now['globalSettings']['dataScope'] = 'viewer';
            $this->assertSame('pass', self::verdict($old, $now));
            $this->assertSame('pass', self::verdict($old, $old));
            $now['globalSettings']['dataScope'] = 'all';
            $this->assertSame('fail', self::verdict($old, $now), '装完变成按全部数据');
        }
        $this->assertSame('pass', self::verdict($g(['dataScope' => 'all']), $g(['dataScope' => 'all'])));
        $this->assertSame('fail', self::verdict($g(['dataScope' => 'all']), $g(['dataScope' => 'viewer'])));
        $this->assertSame('fail', self::verdict($g(['dataScope' => 'viewer']), $g([])), '明写的按查看人装丢了');
        $this->assertSame('fail', self::verdict($g([]), $g(['dataScope' => 'viewer'], [2])), '图表不一样');
        $this->assertSame('fail', self::verdict($g(['theme' => 'light']), $g(['theme' => 'dark', 'dataScope' => 'viewer'])), '别的设置不一样');
        $this->assertSame('fail', self::verdict($g([]), $g(['dataScope' => 'viewer']), 'aggregate'), '聚合表没有这条规则');
    }

    /** 真跑一遍试装：沙箱里的看板按企业服务的真规则保存 */
    public function test_smoke_install_of_an_old_package_passes(): void
    {
        $this->app->instance(WriterFactory::class, new RealRuleWriters($this->tenants)); // 要在第一个任务之前换，安装器会记住写口
        [$sha] = $this->release('1.0.0');
        $t = $this->run_('smoke_install', 0, ['package_sha256' => $sha, 'sandbox_company_id' => self::SBX]);
        $this->assertSame('SUCCEEDED', $t->status, json_encode($t->result, JSON_UNESCAPED_UNICODE));
        $row = $this->tenants->db(self::SBX)->first('SELECT schema_json FROM dashboard_definitions ORDER BY id DESC LIMIT 1');
        $this->assertSame('viewer', json_decode((string) $row['schema_json'], true)['globalSettings']['dataScope'] ?? null, '沙箱里确实补过，不然这条用例等于没测');
        $this->assertSame('pass', $t->result['g5']['status'], json_encode($t->result['g5'], JSON_UNESCAPED_UNICODE));
        $this->assertTrue($t->result['passed'], json_encode($t->result, JSON_UNESCAPED_UNICODE));
    }
}
