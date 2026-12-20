<?php

namespace Tests\Unit;

use App\Domain\Dashboards\DashboardDataScope;
use PHPUnit\Framework\TestCase;

/** XJ / S08-1：看板的「统计范围」——新看板缺省按查看人，老看板不变，其他值不收。 */
class Jdy2DashboardDataScopeTest extends TestCase
{
    public function test_first_save_defaults_to_viewer(): void
    {
        $this->assertSame('viewer', DashboardDataScope::onSave(['widgets' => []], null)['globalSettings']['dataScope']);
        $this->assertSame('all', DashboardDataScope::onSave(['globalSettings' => ['dataScope' => 'all']], null)['globalSettings']['dataScope']);
    }

    public function test_old_dashboard_stays_unset_until_someone_chooses(): void
    {
        $old = ['globalSettings' => ['theme' => 'light'], 'widgets' => []];
        $this->assertSame($old, DashboardDataScope::onSave($old, $old));
        $this->assertSame(['widgets' => []], DashboardDataScope::onSave(['widgets' => []], ['widgets' => []]));
        $this->assertSame('viewer', DashboardDataScope::onSave(['globalSettings' => ['dataScope' => 'viewer']], $old)['globalSettings']['dataScope']);
    }

    public function test_missing_key_keeps_the_previous_choice(): void
    {
        foreach (['viewer', 'all'] as $v) {
            $this->assertSame($v, DashboardDataScope::onSave(['globalSettings' => []], ['globalSettings' => ['dataScope' => $v]])['globalSettings']['dataScope']);
        }
    }

    public function test_other_values_are_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        DashboardDataScope::onSave(['globalSettings' => ['dataScope' => 'everyone']], null);
    }
}
