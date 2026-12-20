<?php

namespace App\Console\Commands;

use App\Domain\CubeBuild\Models\CubeRun;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** 清理 AI 搭建的步骤、凭证、事件明细（默认留 90 天）。搭建记录和代号对应关系长期留；没结束的搭建不动。 */
class CubePruneCommand extends Command
{
    protected $signature = 'ai:cube-prune {--days= : 保留天数，默认读配置} {--sweep : 只巡查：发起人已经没有权限的搭建停下置为结束}';

    protected $description = '清理 AI 鼠标搭建的过期明细';

    public function handle(): int
    {
        // 授权不是从名单页收回的（库里删行、批量导入、离开企业、账号停用），请求到不了这边，靠巡查停（DX 复测）
        $sweep = app(\App\Domain\CubeBuild\RunService::class)->sweepOrphans();
        $this->info("巡查 {$sweep['checked']} 个没人续执行权的搭建，停下 {$sweep['stopped']} 个。");
        if ($this->option('sweep')) {
            return self::SUCCESS;
        }
        // 会话已经删掉（软删或不在了）、又没有在跑的搭建的绑定，清掉（S11 第三轮）
        $orphans = \App\Domain\CubeBuild\Models\CubeBinding::query()
            ->where(static fn ($q) => $q->whereNotExists(static fn ($s) => $s->selectRaw('1')->from('ai_gen_sessions')->whereColumn('ai_gen_sessions.id', 'ai_cube_bindings.session_id')->whereNull('ai_gen_sessions.deleted_at')))
            ->whereNotExists(static fn ($s) => $s->selectRaw('1')->from('ai_cube_runs')->whereColumn('ai_cube_runs.session_id', 'ai_cube_bindings.session_id')->whereIn('ai_cube_runs.status', CubeRun::ACTIVE))
            ->get();
        foreach ($orphans as $b) {
            $b->delete();
            \App\Domain\CubeBuild\CubeAudit::prunedOrphan($b);
        }
        $this->info('清掉会话已删的绑定 '.$orphans->count().' 条。');

        $days = max(7, (int) ($this->option('days') ?: config('cube_build.keep_days', 90)));
        $before = now()->subDays($days);
        $total = 0;
        foreach (['ai_cube_steps', 'ai_cube_tickets', 'ai_cube_events'] as $table) {
            do {
                $ids = DB::table($table)->where('created_at', '<', $before)
                    ->whereNotIn('run_id', CubeRun::query()->whereIn('status', CubeRun::ACTIVE)->select('id'))
                    ->orderBy('id')->limit(1000)->pluck('id');
                $total += $ids->isEmpty() ? 0 : DB::table($table)->whereIn('id', $ids)->delete();
            } while ($ids->count() === 1000);
        }
        $this->info("清理了 {$total} 行，保留 {$days} 天。");

        return self::SUCCESS;
    }
}
