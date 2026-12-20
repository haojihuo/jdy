<?php

namespace App\Modules\Score\Console;

use App\Modules\Score\Services\Complaints;
use App\Modules\Score\Services\ExitObligations;
use App\Modules\Score\Services\Models;
use App\Modules\Score\Services\PenaltyBills;
use App\Modules\Score\Services\Relations;
use App\Modules\Score\Services\Reviews;
use App\Modules\Score\Services\Rules;
use App\Modules\Score\Services\ScoreEngine;
use App\Modules\Score\Services\Tags;
use Illuminate\Console\Command;

/** E 模块定时任务入口（Schedule.php 调；也可手工：php artisan score:run daily [--date=2026-12-08] [--membership=]） */
final class ScoreRun extends Command
{
    protected $signature = 'score:run {job : daily|sla} {--date=} {--membership=}';

    protected $description = 'E 模块：每日评分重算/快照/标签/处罚建议（daily）；投诉时限、违约账单到期执行、退出义务（sla）';

    public function handle(): int
    {
        $job = (string) $this->argument('job');
        $out = match ($job) {
            'daily' => $this->daily(),
            'sla' => [
                'complaints' => app(Complaints::class)->tick(),
                'bills_executed' => app(PenaltyBills::class)->executeDue(),
                'obligations_resolved' => app(ExitObligations::class)->sweep(),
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

    /** 顺序有讲究：先生效到期模型 → 识别关联 → 重算快照 → 标签与处罚规则都读当天快照 */
    private function daily(): array
    {
        $engine = app(ScoreEngine::class);
        $out = ['models_activated' => app(Models::class)->activateDue()];
        // K 包：先经只读库补企业资料类信号（信用代码 / 法人 / 手机号哈希），再识别关联
        try {
            $out['signals'] = app(\App\Modules\Score\Services\RelationSignals::class)->collect();
        } catch (\Throwable $e) {
            report($e);
            $out['signals'] = ['error' => $e->getMessage()];
        }
        $out['relations'] = app(Relations::class)->detect();
        $mid = $this->option('membership');
        $out['snapshots'] = $engine->daily($this->option('date') ?: null, $mid !== null ? (int) $mid : null);
        if ($mid === null) {
            $out['tags'] = app(Tags::class)->daily($engine);
            $out['suggestions'] = app(Rules::class)->evaluateDaily($engine);
            $out['review_tasks'] = app(Reviews::class)->dailyTasks();
        }

        return $out;
    }
}
