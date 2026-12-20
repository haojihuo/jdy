<?php

namespace Tests\Modules\Core;

use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** 服务商体系 V2 · N1：partner:reset-demo（先备份、再清空、再按新种子重建；--dry-run 只打印计数；幂等） */
class ResetDemoTest extends TestCase
{
    private string $dir = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->dir = sys_get_temp_dir().'/partner-reset-test-'.bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        if ($this->dir !== '') { // setUp 没走完时是空串，不能去 glob('/*')
            foreach (glob($this->dir.'/*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($this->dir);
        }
        parent::tearDown();
    }

    private function demoData(): void
    {
        $this->seed(\Tests\Fixtures\LegacyCatalogSeeder::class); // 旧体系目录（线上演示库里有）
        DB::table('pt_subjects')->insert(['company_id' => 100, 'subject_type' => 'ENTERPRISE', 'display_name' => '演示伙伴', 'status' => 'NORMAL', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('pt_audit_logs')->insert(['actor_user_id' => 1, 'actor_company_id' => 1, 'action' => 'demo', 'target_type' => 'x', 'target_id' => '1', 'created_at' => now()]);
        DB::table('pd_dicts')->insert(['kind' => 'TEST_KEEP', 'code' => 'K1', 'name' => '保留', 'sort' => 1, 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_requires_confirm_and_dry_run_changes_nothing(): void
    {
        $this->demoData();
        $this->artisan('partner:reset-demo')->assertExitCode(2);
        $this->artisan('partner:reset-demo', ['--dry-run' => true])->assertSuccessful();
        $this->assertSame(1, DB::table('pt_subjects')->count());
        $this->assertTrue(DB::table('pt_role_types')->where('code', 'SW_SP')->exists());
        $this->assertFalse(is_dir($this->dir));
    }

    public function test_confirm_backs_up_clears_and_reseeds_idempotently(): void
    {
        $this->demoData();
        $dicts = DB::table('pd_dicts')->count();
        $this->artisan('partner:reset-demo', ['--confirm' => true, '--backup-dir' => $this->dir])->assertSuccessful();

        $files = glob($this->dir.'/partner-demo-*.sql.gz');
        $this->assertCount(1, $files);
        $this->assertSame('0600', substr(sprintf('%o', fileperms($files[0])), -4));
        $this->assertSame('0700', substr(sprintf('%o', fileperms($this->dir)), -4));
        $sql = (string) gzdecode((string) file_get_contents($files[0]));
        $this->assertStringContainsString('INSERT INTO `pt_subjects`', $sql);
        $this->assertStringContainsString('演示伙伴', $sql);

        $this->assertSame(0, DB::table('pt_subjects')->count());
        $this->assertSame(1, DB::table('pt_audit_logs')->count()); // 只剩 reset 自己那条
        $this->assertSame('partner.reset_demo', DB::table('pt_audit_logs')->value('action'));
        $this->assertSame($dicts, DB::table('pd_dicts')->count()); // KEEP
        $this->assertSame(['PARTNER'], DB::table('pt_role_types')->pluck('code')->all()); // RESEED：旧角色没了
        $this->assertSame(4, DB::table('pt_tiers')->count());
        $this->assertTrue(DB::table('pf_flows')->where('flow_code', 'PARTNER_JOIN')->exists());
        $this->assertFalse(DB::table('pf_flows')->where('flow_code', 'SW_CERT_JOIN')->exists());

        $snapshot = fn () => [DB::table('pt_plans')->count(), DB::table('pt_plan_entitlements')->count(), DB::table('pf_flows')->count(), DB::table('pf_bindings')->count(), DB::table('pt_notify_templates')->count(), DB::table('ps_models')->count()];
        $first = $snapshot();
        $this->travel(2)->seconds();
        $this->artisan('partner:reset-demo', ['--confirm' => true, '--backup-dir' => $this->dir])->assertSuccessful();
        $this->assertSame($first, $snapshot());
        $this->assertCount(2, glob($this->dir.'/partner-demo-*.sql.gz'));
    }
}
