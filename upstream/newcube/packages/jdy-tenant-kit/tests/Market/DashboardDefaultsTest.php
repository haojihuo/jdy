<?php

namespace Jdy2\TenantKit\Tests\Market;

use Jdy2\TenantKit\Portable\DashboardDefaults;
use Jdy2\TenantKit\Portable\PortablePackage;
use Jdy2\TenantKit\Support\Canonical;
use Jdy2\TenantKit\Tests\Support\CompanyDashboardRule;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use PHPUnit\Framework\TestCase;

/** 比较时补的统计范围缺省，必须和企业服务第一次保存时补的一样。这里红了，多半是企业服务的规则改了：两边要一起改 */
final class DashboardDefaultsTest extends TestCase
{
    #[DataProviderExternal(CompanyDashboardRule::class, 'cases')]
    public function test_matches_the_shared_cases_and_the_real_rule(array $c): void
    {
        $real = null;
        try {
            $real = CompanyDashboardRule::onSave($c['schema'], $c['previous'] ?? null);
        } catch (\InvalidArgumentException) {
        }
        $this->assertSame(empty($c['rejected']), $real !== null, '企业服务收不收，和对照用例说的不一样');
        if ($real !== null) {
            $this->assertSame(Canonical::json($c['expect']), Canonical::json($real), '企业服务的规则和对照用例不一样');
        }
        if (isset($c['previous'])) {
            return; // 有上一版的只管企业服务，比较用不到
        }
        $mine = DashboardDefaults::firstSave($c['schema']);
        $this->assertSame(Canonical::json($real ?? $c['schema']), Canonical::json($mine), '公用包补的和企业服务存的不一样');
    }

    public function test_only_dashboards_are_touched_and_the_object_is_left_alone(): void
    {
        $page = static fn (?string $kind, array $schema): array => ['key' => 'page:a', 'type' => 'page', 'name' => 'A', 'parent' => 'col:a', 'data' => ($kind === null ? [] : ['kind' => $kind]) + ['schema' => $schema], 'meta' => []];
        $scope = static fn (string $v): array => ['globalSettings' => ['dataScope' => $v]];
        $o = $page('dashboard', []);
        $copy = $o;
        $this->assertTrue(DashboardDefaults::untouched($o, $page('dashboard', $scope('viewer'))), '系统自动补的');
        $this->assertTrue(DashboardDefaults::untouched($page(null, []), $page(null, $scope('viewer'))));
        $this->assertTrue(DashboardDefaults::untouched($o, $o), '规则上线前装的，没补过');
        $this->assertSame($copy, $o, '不能改动传进来的对象');
        $this->assertFalse(DashboardDefaults::untouched($o, $page('dashboard', $scope('all'))));
        $this->assertFalse(DashboardDefaults::untouched($page('dashboard', $scope('viewer')), $o), '包里明写按查看人，装完却没了：等于按全部数据，必须认出来');
        $this->assertFalse(DashboardDefaults::untouched($page('aggregate', []), $page('aggregate', $scope('viewer'))), '聚合表没有这条规则');
        $form = ['type' => 'form', 'data' => ['schema' => []]] + $o;
        $this->assertSame(PortablePackage::objectHash($form), DashboardDefaults::storedHash($form));
    }
}
