<?php

namespace App\Modules\Seed\Console;

use App\Modules\Seed\Services\FirstBatch;
use Illuminate\Console\Command;

/**
 * 首批自营商品运维命令（契约 MZ16、§4.1 MD `Seed` 模块）。
 *
 *   php artisan market:seed-first-batch --dry-run                  只打印计划，不写库
 *   php artisan market:seed-first-batch [--only=com.platform.jxc,…] 建 / 补 DRAFT 商品（同 FirstBatchSeeder，幂等）
 *   php artisan market:seed-first-batch --package --map=/path/map.json [--only=…] [--dry-run]
 *       对系统商品发起打包（installer package_export + 机审），只产出 DRAFT 版本记录，不提审、不上架。
 *       map.json：{"com.platform.jxc": {"system_id": 123, "roles": [{"key":"role:warehouse","name":"仓管员","members":[45]}], "version":"1.0.0"}, …}
 *       system_id = 平台企业里按 server/seed/market/systems/<slug>.json 搭好的源系统；roles 把源系统里用到的成员归到角色（否则机审报成员泄漏）。
 */
class SeedFirstBatchCommand extends Command
{
    protected $signature = 'market:seed-first-batch {--dry-run : 只打印计划} {--only= : 逗号分隔的商品编码} {--package : 打包（需要 --map）} {--map= : 编码→源系统映射 JSON 文件} {--operator=0 : 操作人 user id}';

    protected $description = '首批平台自营商品：建 DRAFT 商品 / SKU（幂等），可选对平台企业的源系统打包（不上架）';

    public function handle(FirstBatch $fb): int
    {
        $only = $this->option('only') ? array_values(array_filter(array_map('trim', explode(',', (string) $this->option('only'))))) : null;
        $operator = (int) $this->option('operator') ?: (int) config('market.system_operator_id', 0);
        try {
            FirstBatch::products($only);
        } catch (\InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::INVALID;
        }

        if ($this->option('package')) {
            $file = (string) $this->option('map');
            if ($file === '' || ! is_file($file)) {
                $this->error('--package 要配 --map=<映射文件>（编码 → 平台企业里的源系统 id）');

                return self::INVALID;
            }
            $map = json_decode((string) file_get_contents($file), true);
            if (! is_array($map)) {
                $this->error('映射文件不是 JSON 对象');

                return self::INVALID;
            }
            $rows = $fb->package($map, $only, $operator, (bool) $this->option('dry-run'));
            $this->table(['编码', '结果'], array_map(static fn ($r) => [$r['code'], $r['result'].(isset($r['build']['id']) ? ' build#'.$r['build']['id'] : '')], $rows));
            $errors = count(array_filter($rows, static fn ($r) => str_starts_with($r['result'], 'error')));

            return $errors > 0 ? self::FAILURE : self::SUCCESS;
        }

        if ($this->option('dry-run')) {
            $rows = $fb->plan($only);
            $this->table(['编码', '标题', '类型', '动作', 'SKU', '定价', '价格(分)'], array_map(static fn ($r) => array_values($r), $rows));
            $this->line('计划 '.count($rows).' 个商品（dry-run，没有写库）');

            return self::SUCCESS;
        }

        $st = $fb->seed($only, $operator);
        $this->info(sprintf('inserted=%d kept=%d skus=%d links=%d bundle_items=%d', $st['products_inserted'], $st['products_kept'], $st['skus_inserted'], $st['links_inserted'], $st['bundle_items_set']));
        foreach ($st['warnings'] as $w) {
            $this->warn($w);
        }

        return self::SUCCESS;
    }
}
