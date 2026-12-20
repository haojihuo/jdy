<?php

namespace App\Modules\SiteItems\Console;

use App\Modules\SiteItems\Services\OfficialSeed;
use Illuminate\Console\Command;

/**
 * 平台官方官网主题 / 区块上架（契约 29 Q1；数据 app/Modules/SiteItems/Data/official.json，幂等）。
 *   php artisan market:site-items-seed --dry-run
 *   php artisan market:site-items-seed [--operator=<user id>]
 */
class SiteItemsSeedCommand extends Command
{
    protected $signature = 'market:site-items-seed {--dry-run : 只打印计划} {--operator=0 : 操作人 user id}';

    protected $description = '平台官方官网主题 / 区块：建商品、免费规格、内置版本并上架（幂等）';

    public function handle(OfficialSeed $seed): int
    {
        $rows = $seed->run((bool) $this->option('dry-run'), (int) $this->option('operator') ?: (int) config('market.system_operator_id', 0));
        $this->table(['编码', '结果'], array_map(static fn ($r) => [$r['code'], $r['result']], $rows));

        return self::SUCCESS;
    }
}
