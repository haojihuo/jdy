<?php

namespace Tests\Feature;

use App\Billing\Catalog;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** 应用商店用量自检：四个新项写全、先不拦、免费版只升不降、能还原、推荐的档每一项都够 */
class StoreFitTest extends TestCase
{
    private function q(string $e, int $v, string $k): ?int
    {
        $x = DB::table('edition_quotas')->where(['edition_code' => $e, 'version' => $v, 'meter_key' => $k])->value('limit_value');

        return $x === null ? null : (int) $x;
    }

    /** 造一个「老环境」：没有新项，免费版两个模板号、一个下架版本 */
    private function old(): void
    {
        $this->seed(\Database\Seeders\CatalogSeeder::class);
        $keys = ['max_docgen_rules', 'max_reports', 'f_docgen_custom', 'f_df_external'];
        DB::table('meters')->whereIn('key', $keys)->delete();
        DB::table('edition_quotas')->whereIn('meter_key', $keys)->delete();
        foreach (['f_docgen' => 0, 'f_data_factory' => 0, 'max_forms_per_system' => 10, 'max_cube_systems' => 1] as $k => $v) {
            DB::table('edition_quotas')->where(['edition_code' => 'FREE', 'meter_key' => $k])->update(['limit_value' => $v]);
        }
        foreach (DB::table('edition_quotas')->where('edition_code', 'FREE')->where('version', 1)->get() as $r) {
            DB::table('edition_quotas')->insert(['edition_code' => 'FREE', 'version' => 2, 'meter_key' => $r->meter_key, 'limit_value' => $r->meter_key === 'max_cube_systems' ? 2 : $r->limit_value]);
        }
        DB::table('edition_quotas')->insert(['edition_code' => 'JDY9', 'version' => 1, 'meter_key' => 'max_records', 'limit_value' => 0]);
        DB::table('editions')->where('code', 'FREE')->update(['version' => 2]);
        app(Catalog::class)->flush();
    }

    private function migrateMeters(): void
    {
        (require database_path('migrations/2026_12_30_000001_add_store_usage_meters.php'))->up();
        app(Catalog::class)->flush();
    }

    public function test_migration_fills_every_template_and_does_not_enforce(): void
    {
        $this->old();
        $this->migrateMeters();
        $this->migrateMeters();
        foreach (DB::table('edition_quotas')->select('edition_code', 'version')->distinct()->get() as $t) {
            foreach (['max_docgen_rules', 'max_reports', 'f_docgen_custom', 'f_df_external'] as $k) {
                $this->assertNotNull($this->q($t->edition_code, (int) $t->version, $k), $t->edition_code.' '.$k);
            }
        }
        $this->assertSame([21, 1, 0], [$this->q('FREE', 2, 'max_docgen_rules'), $this->q('FREE', 1, 'max_reports'), $this->q('FREE', 1, 'f_docgen_custom')]);
        $this->assertSame([-1, -1, 1], [$this->q('JDY9', 1, 'max_docgen_rules'), $this->q('SANDBOX', 1, 'max_reports'), $this->q('JDY9', 1, 'f_docgen_custom')]);
        $this->assertSame(0, DB::table('meters')->whereIn('key', ['max_docgen_rules', 'max_reports', 'f_docgen_custom', 'f_df_external'])->where('enforce', true)->count());
        $this->assertSame(4, DB::table('meters')->whereIn('key', ['max_docgen_rules', 'max_reports', 'f_docgen_custom', 'f_df_external'])->count());
    }

    public function test_apply_needs_enforce_only_raises_and_rolls_back(): void
    {
        $this->old();
        $this->artisan('billing:store-fit', ['do' => 'verify'])->assertExitCode(1);
        $this->artisan('billing:store-fit', ['do' => 'enforce'])->assertExitCode(1);
        $this->migrateMeters();
        DB::table('edition_quotas')->where(['edition_code' => 'FREE', 'version' => 1, 'meter_key' => 'data_factory_cards'])->update(['limit_value' => 5]);
        $this->artisan('billing:store-fit', ['do' => 'apply'])->assertExitCode(1);
        $this->assertSame(10, $this->q('FREE', 2, 'max_forms_per_system'));
        $this->artisan('billing:store-fit', ['do' => 'enforce'])->assertExitCode(0);
        config(['billing.internal_token' => 'fit-test']);
        $before = \Illuminate\Support\Facades\DB::table('edition_quotas')->pluck('limit_value', 'id')->all();
        $this->artisan('billing:store-fit', ['do' => 'apply'])->assertExitCode(1); // 没有放行码：docgen 的拦截没确认上线
        $this->artisan('billing:store-fit', ['do' => 'apply', '--ready' => 'wrong'])->assertExitCode(1);
        $this->assertSame($before, \Illuminate\Support\Facades\DB::table('edition_quotas')->pluck('limit_value', 'id')->all());
        $this->artisan('billing:store-fit', ['do' => 'apply', '--ready' => substr(hash_hmac('sha256', 'store-fit:'.intdiv(time(), 1800), 'fit-test'), 0, 24)])->assertExitCode(0);
        foreach ([1, 2] as $v) {
            $this->assertSame([15, 2, 1, 1, 21, 1, 0, 0], array_map(fn ($k) => $this->q('FREE', $v, $k), ['max_forms_per_system', 'max_cube_systems', 'f_docgen', 'f_data_factory', 'max_docgen_rules', 'max_reports', 'f_docgen_custom', 'f_df_external']));
        }
        $this->assertSame([5, 2], [$this->q('FREE', 1, 'data_factory_cards'), $this->q('FREE', 2, 'data_factory_cards')], '只升不降');
        $this->artisan('billing:store-fit', ['do' => 'rollback'])->assertExitCode(0);
        $this->assertSame([10, 1, 0, 0], array_map(fn ($k) => $this->q('FREE', 1, $k), ['max_forms_per_system', 'max_cube_systems', 'f_docgen', 'f_data_factory']));
        $this->assertSame(2, $this->q('FREE', 2, 'max_cube_systems'));
        $this->artisan('billing:store-fit', ['do' => 'unenforce'])->assertExitCode(0);
        array_map('unlink', glob(storage_path('app/store-fit/free-*.json')) ?: []);
    }

    public function test_second_migration_only_adds_the_external_source_switch(): void
    {
        $this->old();
        $this->migrateMeters();
        DB::table('meters')->where('key', 'f_df_external')->delete();                 // 开发服现状：前一个迁移跑过，还没有这一项
        DB::table('edition_quotas')->where('meter_key', 'f_df_external')->delete();
        DB::table('meters')->where('key', 'max_reports')->update(['enforce' => true]);
        $rows = DB::table('edition_quotas')->count();
        (require database_path('migrations/2026_12_30_000002_add_df_external_feature.php'))->up();
        $n = DB::table('edition_quotas')->select('edition_code', 'version')->distinct()->get()->count();
        $this->assertSame($rows + $n, DB::table('edition_quotas')->count());
        $this->assertSame([0, 0, 1, 1, 1, 1], [$this->q('FREE', 1, 'f_df_external'), $this->q('FREE', 2, 'f_df_external'), $this->q('BASIC', 1, 'f_df_external'), $this->q('SANDBOX', 1, 'f_df_external'), $this->q('INTERNAL', 1, 'f_df_external'), $this->q('JDY9', 1, 'f_df_external')]);
        $this->assertSame([0, 1], [(int) DB::table('meters')->where('key', 'f_df_external')->value('enforce'), (int) DB::table('meters')->where('key', 'max_reports')->value('enforce')]);
    }

    public function test_fit_picks_the_tier_that_holds_everything(): void
    {
        $this->seed(\Database\Seeders\CatalogSeeder::class);
        $c = app(Catalog::class);
        $c->flush();
        $this->assertSame('BASIC', $c->fittingEdition(['max_forms_per_system' => 30, 'f_docgen_custom' => 1], 0)->code);
        $this->assertSame('PRO', $c->fittingEdition(['max_forms_per_system' => 16, 'max_reports' => 21], 0)->code, '一项基础版够、一项不够 → 不推荐基础版');
        $this->assertSame('FLAGSHIP', $c->fittingEdition(['max_docgen_rules' => 201], 0)->code);
        $this->assertNull($c->fittingEdition(['max_cube_systems' => 9999], 0));
        $this->assertNull($c->fittingEdition(['max_reports' => 1], 3), '已经是最高档');
    }
}
