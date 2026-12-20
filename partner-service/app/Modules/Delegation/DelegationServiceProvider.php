<?php

namespace App\Modules\Delegation;

use App\Modules\Core\Events\PartnerEvents;
use App\Modules\Core\Services\DualReview;
use App\Modules\Core\Http\Controllers\Admin\PartnerAdminController;
use App\Modules\Delegation\Listeners\PartnerLifecycleListener;
use App\Modules\Delegation\Services\DelegationService;
use App\Modules\Delegation\Services\DesignLocks;
use App\Modules\Delegation\Support\Status;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\ServiceProvider;

/** F 模块注册：配置、设计锁单例（G 调 DesignLocks::lock）、生命周期 / 合作事件订阅、平台报表 */
final class DelegationServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/config.php', 'delegation');
        $this->app->singleton(DesignLocks::class);
    }

    public function boot(): void
    {
        foreach (['membership.hold_changed', 'membership.status_changed', 'membership.exit_requested', 'membership.exited', 'coop.ended', 'coop.frozen', 'coop.unfrozen'] as $ev) {
            PartnerEvents::on($ev, [PartnerLifecycleListener::class, 'handle']);
        }
        PartnerAdminController::report('delegation', [self::class, 'report']);

        // W4（F §5 第 24 条）：卡在发布中的单子由平台双人终止。发起在委托监管页，复核在 /admin/reviews 或委托监管页（另一位平台管理员）
        DualReview::executor(DelegationService::FORCE_TERMINATE_ACTION, static function (array $payload, object $req): array {
            $svc = app(DelegationService::class);

            return $svc->forceTerminatePublishing($svc->find((int) ($payload['delegation_id'] ?? 0)), (int) ($req->reviewer_id ?? 0), (int) $req->requested_by,
                (string) ($payload['reason'] ?? $req->reason ?? ''));
        });
    }

    /**
     * 平台报表「委托交付」（W4，F §5 第 25 条）：一律按「进入该状态的时间」落在区间里统计（dlg_events.to_status + created_at），
     * 不再按创建时间——上月建、本月才完成的单子算本月完成。
     * 接受率 = 区间内接受数 ÷ 区间内「已响应」数（接受 + 拒绝）；超时未响应另列，不进分母（那是响应率的问题）。
     *
     * @param  array{from:string, to:string}  $r
     * @return array<string, mixed>
     */
    public static function report(array $r): array
    {
        $entered = DB::table('dlg_events')->whereBetween('created_at', [$r['from'], $r['to']])->whereNotNull('to_status')
            ->select('to_status', DB::raw('count(distinct delegation_id) as c'))->groupBy('to_status')->pluck('c', 'to_status')->all();
        $byEvent = fn (string $ev) => (int) DB::table('dlg_events')->whereBetween('created_at', [$r['from'], $r['to']])->where('event', $ev)->distinct()->count('delegation_id');
        $sent = $byEvent('sent');
        $accepted = $byEvent('accepted');
        $declined = $byEvent('declined');
        $expired = (int) ($entered[Status::EXPIRED] ?? 0);
        $responded = $accepted + $declined;
        $completed = (int) ($entered[Status::COMPLETED] ?? 0);
        $terminated = (int) ($entered[Status::TERMINATED] ?? 0);
        $avgResponse = DB::table('dlg_delegations')->whereNotNull('sent_at')->whereNotNull('accepted_at')->whereBetween('accepted_at', [$r['from'], $r['to']])
            ->get(['sent_at', 'accepted_at'])->map(fn ($d) => max(0, strtotime((string) $d->accepted_at) - strtotime((string) $d->sent_at)))->avg();

        $labels = [
            Status::PENDING_ACCEPT => '发出', Status::DECLINED => '被拒绝', Status::EXPIRED => '超时未接受', Status::CANCELLED => '取消',
            Status::PREPARING => '接受（搭建，准备沙箱）', Status::READY => '就绪', Status::IN_PROGRESS => '开始 / 继续干活', Status::SUBMITTED => '提交审核',
            Status::REJECTED => '驳回', Status::APPROVED => '审核通过', Status::PUBLISHING => '发布中', Status::PUBLISHED => '发布成功', Status::PUBLISH_FAILED => '发布失败',
            Status::ACCEPTANCE => '进入验收', Status::ROLLED_BACK => '回滚', Status::COMPLETED => '完成', Status::CLOSED => '关闭', Status::TERMINATED => '终止',
            Status::PAUSED => '暂停', Status::PREPARE_FAILED => '沙箱准备失败',
        ];
        $rows = [];
        foreach ($labels as $status => $label) {
            if (isset($entered[$status])) {
                $rows[] = ['label' => $label, 'key' => $status, 'values' => ['count' => (int) $entered[$status]]];
            }
        }

        return [
            'kpis' => [
                ['key' => 'sent', 'label' => '发出委托', 'value' => $sent],
                ['key' => 'responded', 'label' => '已响应', 'value' => $responded],
                ['key' => 'accept_rate', 'label' => '接受率（按已响应）', 'value' => $responded > 0 ? round($accepted / $responded * 100, 1) : null, 'unit' => '%'],
                ['key' => 'expired', 'label' => '超时未响应', 'value' => $expired],
                ['key' => 'avg_response_hours', 'label' => '平均响应（小时）', 'value' => $avgResponse !== null ? round($avgResponse / 3600, 1) : null],
                ['key' => 'completed', 'label' => '已完成', 'value' => $completed],
                ['key' => 'terminated', 'label' => '已终止', 'value' => $terminated],
                ['key' => 'open', 'label' => '在途（此刻）', 'value' => DB::table('dlg_delegations')->whereIn('status', Status::OPEN)->count()],
            ],
            'columns' => [['key' => 'count', 'label' => '进入该状态的委托数']],
            'rows' => $rows,
            'note' => '按进入各状态的时间统计；接受率 = 接受 ÷（接受 + 拒绝），超时未响应不计入分母',
        ];
    }
}
