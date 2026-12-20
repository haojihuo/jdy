<?php

use Database\Seeders\CatalogSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 计量项「语音转文字」（asr_minutes，按识别的语音时长累计，单位分钟）。
 *
 * 目录数据平时由 CatalogSeeder 补（只补缺的行），但它的配额只补模板 v1；已经在用的环境里版本可能已经有 v2、v3，
 * 新计量项在这些模板里没有行 = 额度按 0 算，所有企业一开语音输入就被拦。所以这里给「现有的每个版本 × 每个模板号」都补上。
 *
 * - 全新安装：迁移跑在种子之前，这时 meters 还是空的，本迁移什么都不做，后面种子照常建；
 * - 已有环境：补计量项、各版本各模板号的配额、资源包；已有的行一律不动（平台在后台改过的值不会被冲掉），重跑安全；
 * - 数值只有一份，取自 CatalogSeeder（沙箱版照专业版）。种子里没有的版本编码给 0。
 */
return new class extends Migration
{
    private const KEY = 'asr_minutes';

    public function up(): void
    {
        if (! Schema::hasTable('meters') || ! DB::table('meters')->exists()) {
            return;
        }
        $def = CatalogSeeder::meters()[self::KEY] ?? null;
        if ($def === null) {
            return;
        }
        [$name, $type, $unit, $executors, $limits, $price, $reverse] = $def;
        $now = now();

        DB::transaction(function () use ($name, $type, $unit, $executors, $limits, $price, $reverse, $now): void {
            if (! DB::table('meters')->where('key', self::KEY)->exists()) {
                // 排在「文字识别」后面；找不到就放在最后
                $after = DB::table('meters')->where('key', 'ocr_calls')->value('sort');
                DB::table('meters')->insert([
                    'key' => self::KEY, 'name' => $name, 'type' => $type, 'unit' => $unit,
                    'unit_price_micros' => $price, 'unit_cost_micros' => 0, 'enforce' => true, 'reverse' => $reverse,
                    'executors' => $executors,
                    'sort' => $after !== null ? (int) $after + 5 : (int) DB::table('meters')->max('sort') + 10,
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            }

            $byEdition = array_combine(CatalogSeeder::EDITIONS, $limits);
            $byEdition['SANDBOX'] = $byEdition['PRO'];
            $templates = DB::table('edition_quotas')->select('edition_code', 'version')->distinct()->get();
            foreach ($templates as $t) {
                $where = ['edition_code' => $t->edition_code, 'version' => (int) $t->version, 'meter_key' => self::KEY];
                if (! DB::table('edition_quotas')->where($where)->exists()) {
                    DB::table('edition_quotas')->insert($where + [
                        'limit_value' => $byEdition[$t->edition_code] ?? 0, 'created_at' => $now, 'updated_at' => $now,
                    ]);
                }
            }

            [$code, $packName, $meter, $amount, $priceCents, $validity] = CatalogSeeder::ASR_PACK;
            if (Schema::hasTable('packs') && DB::table('packs')->exists() && ! DB::table('packs')->where('code', $code)->exists()) {
                DB::table('packs')->insert([
                    'code' => $code, 'name' => $packName, 'meter_key' => $meter, 'amount' => $amount, 'price_cents' => $priceCents,
                    'validity' => $validity, 'min_edition_rank' => 1, 'status' => 1,
                    'sort' => (int) DB::table('packs')->max('sort') + 10,
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        });
    }

    public function down(): void
    {
        // 不删：用量账本、已购资源包可能已经引用这个计量项，删了账就对不上。要停用在平台后台把 enforce 关掉或把配额设成 0。
    }
};
