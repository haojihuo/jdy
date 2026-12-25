<?php

namespace App\Modules\Govern\Console;

use App\Modules\Govern\Services\GovernSwitch;
use App\Support\MarketException;
use Illuminate\Console\Command;

final class GovernSwitchCommand extends Command
{
    protected $signature = 'market:govern-switch {key? : use_product_requests / delete_enabled / delete_only_ids} {value? : on / off；delete_only_ids 填逗号分隔的商品编号，none = 清空} {--by= : 谁要改的} {--reason= : 为什么}';

    protected $description = '看或改商品处理的开关（改动写审计；没有网页入口）';

    public function handle(): int
    {
        if ($this->argument('key') !== null) {
            try {
                GovernSwitch::set((string) $this->argument('key'), (string) $this->argument('value'), (string) $this->option('by'), (string) $this->option('reason'));
            } catch (MarketException $e) {
                $this->error($e->getMessage());

                return self::FAILURE;
            }
        }
        $this->line((string) json_encode(GovernSwitch::all(), JSON_UNESCAPED_UNICODE));

        return self::SUCCESS;
    }
}
