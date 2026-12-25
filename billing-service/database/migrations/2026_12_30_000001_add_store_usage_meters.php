<?php

use Database\Seeders\CatalogSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 应用商店用量自检要用的四项：自动生成规则条数、报表张数、自建生成规则（开关）、外部数据源（开关）。
 *
 * 某个版本没写到的项按 0 算，会把老企业拦住；所以给「库里现有的每个版本 × 每个模板号」都写上，版本和模板号从库里查，不写死。
 * 种子里没有数值的版本（下架的 JDY 各版、平台自建的版本）给不限 / 打开。
 *
 * 新项先不拦（enforce=0）：代码发完、逐档核对过，再用 billing:store-fit enforce 打开；要退也只需 unenforce。
 * 已有的行一律不动，重跑安全。全新安装时 meters 还是空的，本迁移什么都不做，由种子建。
 */
return new class extends Migration
{
    public const KEYS = ['max_docgen_rules', 'max_reports', 'f_docgen_custom', 'f_df_external'];

    public function up(): void
    {
        if (! Schema::hasTable('meters') || ! DB::table('meters')->exists()) {
            return;
        }
        $meters = CatalogSeeder::meters();
        $features = CatalogSeeder::features();
        $now = now();
        DB::transaction(function () use ($meters, $features, $now): void {
            $templates = DB::table('edition_quotas')->select('edition_code', 'version')->distinct()->get();
            foreach (self::KEYS as $key) {
                $feature = isset($features[$key]);
                if ($feature) {
                    [$name, $hint, $limits] = $features[$key];
                    $row = ['name' => $name, 'type' => 'FEATURE', 'unit' => '', 'executors' => $key === 'f_df_external' ? 'datafactory-service' : 'docgen-service', 'route_hint' => $hint, 'unit_price_micros' => 0, 'reverse' => false];
                } else {
                    [$name, $type, $unit, $executors, $limits, $price, $reverse] = $meters[$key];
                    $row = ['name' => $name, 'type' => $type, 'unit' => $unit, 'executors' => $executors, 'unit_price_micros' => $price, 'reverse' => $reverse];
                }
                if (! DB::table('meters')->where('key', $key)->exists()) {
                    $after = DB::table('meters')->where('key', $key === 'f_df_external' ? 'f_data_factory' : ($feature ? 'f_docgen' : 'data_factory_cards'))->value('sort');
                    DB::table('meters')->insert($row + ['key' => $key, 'unit_cost_micros' => 0, 'enforce' => false,
                        'sort' => $after !== null ? (int) $after + ($key === 'max_reports' ? 6 : 5) : (int) DB::table('meters')->max('sort') + 10,
                        'created_at' => $now, 'updated_at' => $now]);
                }
                $by = array_combine(CatalogSeeder::EDITIONS, $limits);
                $by['SANDBOX'] = CatalogSeeder::SANDBOX_OVERRIDES[$key] ?? $by['PRO'];
                foreach ($templates as $t) {
                    $where = ['edition_code' => $t->edition_code, 'version' => (int) $t->version, 'meter_key' => $key];
                    if (! DB::table('edition_quotas')->where($where)->exists()) {
                        DB::table('edition_quotas')->insert($where + ['limit_value' => $by[$t->edition_code] ?? ($feature ? 1 : -1), 'created_at' => $now, 'updated_at' => $now]);
                    }
                }
            }
        });
    }

    public function down(): void
    {
        // 不删：删了行，已经上线的拦截会读不到上限。要停用：php artisan billing:store-fit unenforce
    }
};
