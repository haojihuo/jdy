<?php

namespace App\Modules\Referral\Console;

use App\Modules\Score\Support\Defaults;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 给已部署的评分模型补推广的事件类型（照 partner:market-score-event-types）：
 * Defaults::eventTypes() 里新加了 REFERRAL_* 行，但已建好的模型早把旧的种子复制进了 ps_event_types，收到 referral.bound 找不到类型就不计分。
 * 只插模型里没有的 REFERRAL_* 行；不改已有行（平台可能调过分值）；不动已归档模型。重复执行结果不变。
 *
 *   php artisan partner:referral-score-event-types [--dry-run]
 */
final class ReferralScoreEventTypes extends Command
{
    protected $signature = 'partner:referral-score-event-types {--dry-run : 只列出要补的，不写库}';

    protected $description = '幂等：给已有评分模型补服务商推广 REFERRAL_* 事件类型（不改已有行）';

    public function handle(): int
    {
        if (! Schema::hasTable('ps_models') || ! Schema::hasTable('ps_event_types')) {
            $this->warn('评分表不存在，跳过');

            return self::SUCCESS;
        }
        $types = array_values(array_filter(Defaults::eventTypes(), static fn (array $e): bool => str_starts_with((string) $e['code'], 'REFERRAL_')));
        $dry = (bool) $this->option('dry-run');
        $inserted = 0;
        foreach (DB::table('ps_models')->whereIn('status', ['ACTIVE', 'DRAFT', 'SCHEDULED'])->orderBy('id')->get(['id']) as $m) {
            foreach ($types as $e) {
                if (DB::table('ps_event_types')->where('model_id', $m->id)->where('code', $e['code'])->exists()) {
                    continue;
                }
                if (! $dry) {
                    DB::table('ps_event_types')->insert(['model_id' => $m->id] + $e);
                }
                $inserted++;
            }
        }
        $this->line(json_encode(['types' => count($types), ($dry ? 'would_insert' : 'inserted') => $inserted], JSON_UNESCAPED_UNICODE));

        return self::SUCCESS;
    }
}
