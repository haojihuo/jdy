<?php

namespace Tests\Feature;

use Database\Seeders\CatalogSeeder;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** 低代码第四波 Z1：表单 Excel 导入导出进套餐（f_form_import / f_form_export / form_import_rows / form_export_max_rows） */
class FormsIoCatalogTest extends TestCase
{
    private function check(int $cid, array $body)
    {
        return $this->postJson('/api/v1/internal/billing/check', $body, $this->internal($cid, 'forms-service'));
    }

    public function test_catalog_values_per_edition(): void
    {
        $q = fn (string $e, string $k) => (int) DB::table('edition_quotas')->where(['edition_code' => $e, 'version' => 1, 'meter_key' => $k])->value('limit_value');
        $this->assertSame([0, 1, 1, 1, 1], array_map(fn ($e) => $q($e, 'f_form_import'), CatalogSeeder::EDITIONS));
        $this->assertSame([1, 1, 1, 1, 1], array_map(fn ($e) => $q($e, 'f_form_export'), CatalogSeeder::EDITIONS));
        $this->assertSame([0, 20000, 200000, -1, -1], array_map(fn ($e) => $q($e, 'form_import_rows'), CatalogSeeder::EDITIONS));
        $this->assertSame([1000, 5000, 10000, 10000, 10000], array_map(fn ($e) => $q($e, 'form_export_max_rows'), CatalogSeeder::EDITIONS));
        // 沙箱按专业版
        $this->assertSame(1, $q('SANDBOX', 'f_form_import'));
        $this->assertSame(200000, $q('SANDBOX', 'form_import_rows'));
        $this->assertSame('FLOW', DB::table('meters')->where('key', 'form_import_rows')->value('type'));
        $this->assertSame('CAP', DB::table('meters')->where('key', 'form_export_max_rows')->value('type'));
        $this->assertSame('FEATURE', DB::table('meters')->where('key', 'f_form_import')->value('type'));
    }

    public function test_free_company_snapshot_and_checks(): void
    {
        $this->getJson('/api/v1/internal/billing/entitlements/5', $this->internal(5))->assertOk()
            ->assertJsonPath('data.features.f_form_import', 0)->assertJsonPath('data.features.f_form_export', 1)
            ->assertJsonPath('data.meters.form_import_rows.limit', 0)->assertJsonPath('data.meters.form_export_max_rows.limit', 1000);
        $this->check(5, ['meter' => 'f_form_import'])->assertStatus(403)
            ->assertJsonPath('code', 'FEATURE_NOT_IN_PLAN')->assertJsonPath('data.upgrade_to', 'BASIC');
        $this->check(5, ['meter' => 'form_export_max_rows', 'qty' => 1001])->assertStatus(402)
            ->assertJsonPath('code', 'QUOTA_EXCEEDED')->assertJsonPath('data.upgrade_to', 'BASIC');

        $this->putOn(6, 'BASIC');
        $this->check(6, ['meter' => 'f_form_import'])->assertOk();
        $this->check(6, ['meter' => 'form_import_rows', 'qty' => 20000])->assertOk();
        $this->check(6, ['meter' => 'form_import_rows', 'qty' => 20001])->assertStatus(402)->assertJsonPath('code', 'QUOTA_EXCEEDED');
        // 同一幂等键只记一次
        $this->commit(6, 'form_import_rows', 150, 'forms-import:6:1:1')->assertOk();
        $this->commit(6, 'form_import_rows', 150, 'forms-import:6:1:1')->assertOk();
        $this->getJson('/api/v1/internal/billing/entitlements/6', $this->internal(6))->assertJsonPath('data.meters.form_import_rows.used', 150)
            ->assertJsonPath('data.meters.form_import_rows.available', 19850);
        // 平台企业不限
        $this->getJson('/api/v1/internal/billing/entitlements/1', $this->internal(1))->assertJsonPath('data.features.f_form_import', 1)
            ->assertJsonPath('data.meters.form_import_rows.limit', -1);
    }

    public function test_seeder_backfills_later_quota_versions_without_touching_existing_values(): void
    {
        // 模拟：平台在上线新项之前把 BASIC 改出了模板 v2（只含当时的项）
        $rows = DB::table('edition_quotas')->where(['edition_code' => 'BASIC', 'version' => 1])
            ->whereNotIn('meter_key', ['f_form_import', 'f_form_export', 'form_import_rows', 'form_export_max_rows'])->get();
        foreach ($rows as $r) {
            DB::table('edition_quotas')->insert(['edition_code' => 'BASIC', 'version' => 2, 'meter_key' => $r->meter_key,
                'limit_value' => $r->meter_key === 'ai_points' ? 4321 : $r->limit_value, 'created_at' => now(), 'updated_at' => now()]);
        }
        DB::table('editions')->where('code', 'BASIC')->update(['version' => 2]);
        $this->putOn(9, 'BASIC');
        $this->assertSame(2, (int) DB::table('subscriptions')->where('company_id', 9)->value('edition_version'));

        $this->seed(CatalogSeeder::class);
        $this->seed(CatalogSeeder::class); // 幂等
        $v2 = DB::table('edition_quotas')->where(['edition_code' => 'BASIC', 'version' => 2])->pluck('limit_value', 'meter_key');
        $this->assertSame(1, (int) $v2['f_form_import']);
        $this->assertSame(20000, (int) $v2['form_import_rows']);
        $this->assertSame(4321, (int) $v2['ai_points'], '已有值不动');
        $this->assertSame(1, DB::table('edition_quotas')->where(['edition_code' => 'BASIC', 'version' => 2, 'meter_key' => 'f_form_import'])->count());
        $this->getJson('/api/v1/internal/billing/entitlements/9', $this->internal(9))->assertJsonPath('data.features.f_form_import', 1)
            ->assertJsonPath('data.meters.form_import_rows.limit', 20000);
    }
}
