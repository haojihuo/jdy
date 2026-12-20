<?php

namespace App\Modules\Referral\Console;

use App\Modules\Referral\Binding\BindingEngine;
use App\Modules\Referral\Stats\EffectiveClients;
use App\Modules\Referral\Tickets\TicketService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * PR 模块定时任务入口（Schedule.php 调；也可手工跑）：
 *   php artisan partner:referral reconcile   每 10 分钟：已挂用户、未消费、未过期的票据经 central_ro 补做绑定（开关关闭时什么都不做）
 *   php artisan partner:referral maintain    每天 03:20：票据过期清扫、点击按天汇总 + 清理 90 天前明细、「有效客户」判定
 */
final class ReferralRun extends Command
{
    protected $signature = 'partner:referral {job : reconcile|maintain}';

    protected $description = '服务商推广：对账补绑 / 每日维护（票据过期、点击汇总清理、有效客户）';

    public function handle(): int
    {
        $job = (string) $this->argument('job');
        $out = match ($job) {
            'reconcile' => app(BindingEngine::class)->reconcile(),
            'maintain' => [
                'expired' => app(TicketService::class)->sweepExpired(),
                'clicks' => self::rollupClicks(),
                'effective' => app(EffectiveClients::class)->evaluate(),
            ],
            default => null,
        };
        if ($out === null) {
            $this->error('未知任务 '.$job);

            return self::FAILURE;
        }
        $this->line(json_encode($out, JSON_UNESCAPED_UNICODE));

        return self::SUCCESS;
    }

    /**
     * 点击按天汇总：重算「最近一次汇总那天 ~ 昨天」（至少重算昨天，补漏也安全：整天覆盖写），再删保留期外的明细。
     * 汇总一定先于清理，所以统计时「保留期外读汇总、保留期内读明细」两段不会漏。
     *
     * @return array{days:int, purged:int}
     */
    public static function rollupClicks(): array
    {
        $keep = (int) config('referral.click_retention_days', 90);
        $yesterday = now()->startOfDay()->subDay();
        $last = DB::table('pr_click_daily')->max('day');
        $oldestDetail = DB::table('pr_clicks')->min('created_at');
        $start = $last !== null ? Carbon::parse((string) $last)->startOfDay() : ($oldestDetail !== null ? Carbon::parse((string) $oldestDetail)->startOfDay() : $yesterday->copy());
        // 从「最近汇总的那天」重算：清理总在汇总之后、且只删整天，所以那天及之后的明细一定还在（停跑很久也一样）
        if ($start->greaterThan($yesterday)) {
            $start = $yesterday->copy();
        }
        $days = 0;
        for ($d = $start->copy(); $d->lessThanOrEqualTo($yesterday); $d->addDay()) {
            $from = $d->copy();
            $to = $d->copy()->endOfDay();
            $rows = DB::table('pr_clicks')->whereBetween('created_at', [$from, $to])
                ->selectRaw("code_id, subject_id, COALESCE(s, '') AS s2, COUNT(*) AS n, COUNT(DISTINCT ip_hash) AS u")
                ->groupBy('code_id', 'subject_id', DB::raw("COALESCE(s, '')"))->get();
            DB::transaction(function () use ($from, $rows) {
                DB::table('pr_click_daily')->where('day', $from->toDateString())->delete();
                foreach ($rows as $r) {
                    DB::table('pr_click_daily')->insert(['day' => $from->toDateString(), 'code_id' => $r->code_id, 'subject_id' => $r->subject_id, 's' => (string) $r->s2,
                        'clicks' => (int) $r->n, 'uniq_ips' => (int) $r->u, 'created_at' => now(), 'updated_at' => now()]);
                }
            });
            $days++;
        }
        $purged = DB::table('pr_clicks')->where('created_at', '<', now()->startOfDay()->subDays($keep - 1))->delete();

        return ['days' => $days, 'purged' => $purged];
    }
}
