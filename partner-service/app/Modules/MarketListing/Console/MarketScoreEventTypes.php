<?php

namespace App\Modules\MarketListing\Console;

use App\Modules\Score\Support\Defaults;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 给已部署的评分模型补应用市场的事件类型（MB.md「partner 运维」；MKI 集成写成幂等命令，部署时跑）。
 *
 * 为什么要：评分模型建好时把 Defaults::eventTypes() 复制进了 ps_event_types；之后 MB 在 Defaults 里加的 13 个 MARKET_* 事件类型，
 * 老模型里没有 → EventIngest 收到 market.* 事件找不到类型就不计分。
 * 做什么：对每个非归档模型（ACTIVE / DRAFT / SCHEDULED），把 Defaults 里 code 以 MARKET_ 开头、模型里还没有的行插进去。
 * 不做什么：不改模型里已有的行（平台可能调过分值）；不碰非 MARKET_ 的类型（那些归 ScoreSeeder）；不改已归档的历史版本。
 *
 *   php artisan partner:market-score-event-types [--dry-run]
 * 重复执行结果不变（第二次输出 inserted=0）。
 */
final class MarketScoreEventTypes extends Command
{
    protected $signature = 'partner:market-score-event-types {--dry-run : 只列出要补的，不写库}';

    protected $description = '幂等：给已有评分模型补应用市场 MARKET_* 事件类型（不改已有行）';

    public function handle(): int
    {
        if (! Schema::hasTable('ps_models') || ! Schema::hasTable('ps_event_types')) {
            $this->warn('评分表不存在，跳过');

            return self::SUCCESS;
        }
        $market = array_values(array_filter(Defaults::eventTypes(), static fn (array $e): bool => str_starts_with((string) $e['code'], 'MARKET_')));
        $dry = (bool) $this->option('dry-run');
        $inserted = 0;
        $models = 0;
        foreach (DB::table('ps_models')->whereIn('status', ['ACTIVE', 'DRAFT', 'SCHEDULED'])->orderBy('id')->get(['id', 'role_type_code', 'version']) as $m) {
            $models++;
            $have = DB::table('ps_event_types')->where('model_id', $m->id)->pluck('code')->all();
            $missing = array_values(array_filter($market, static fn (array $e): bool => ! in_array($e['code'], $have, true)));
            if ($missing === []) {
                continue;
            }
            $this->line(sprintf('模型 #%d（%s v%d）缺 %d 个：%s', $m->id, $m->role_type_code, $m->version, count($missing), implode(',', array_column($missing, 'code'))));
            if ($dry) {
                $inserted += count($missing);

                continue;
            }
            DB::transaction(function () use ($m, $missing, &$inserted): void {
                foreach ($missing as $e) {
                    // 并发 / 重跑兜底：插之前再查一次
                    if (DB::table('ps_event_types')->where('model_id', $m->id)->where('code', $e['code'])->exists()) {
                        continue;
                    }
                    DB::table('ps_event_types')->insert(['model_id' => $m->id] + $e);
                    $inserted++;
                }
            });
        }
        $this->line(json_encode(['models' => $models, 'market_types' => count($market), ($dry ? 'would_insert' : 'inserted') => $inserted], JSON_UNESCAPED_UNICODE));

        return self::SUCCESS;
    }
}
