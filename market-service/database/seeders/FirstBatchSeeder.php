<?php

namespace Database\Seeders;

use App\Modules\Seed\Services\FirstBatch;
use Illuminate\Database\Seeder;

/**
 * MD · 首批平台自营商品（契约 MZ16）：只建 DRAFT 商品、SKU、类目标签、组合项；幂等（按 code，已存在的商品一个字段都不改，只补缺的关联与 SKU）。
 * 不建版本、不打包、不上架：打包见 `php artisan market:seed-first-batch --package`，上架由总控按 server/seed/market/README.md 执行。
 * DatabaseSeeder 按 Core → Catalog → … → FirstBatch 顺序调（依赖 CatalogSeeder 的类目、标签）。
 */
class FirstBatchSeeder extends Seeder
{
    public function run(): void
    {
        $st = app(FirstBatch::class)->seed(null, (int) config('market.system_operator_id', 0));
        $this->command?->info(sprintf('首批自营商品：新建 %d、已存在 %d、新 SKU %d、新关联 %d、组合项 %d',
            $st['products_inserted'], $st['products_kept'], $st['skus_inserted'], $st['links_inserted'], $st['bundle_items_set']));
        foreach ($st['warnings'] as $w) {
            $this->command?->warn('  '.$w);
        }
    }
}
