<?php

namespace App\Modules\Trade\Services;

use App\Modules\Core\Services\Notifier;
use App\Modules\License\Services\Installations;
use App\Modules\License\Services\InstallProof;
use App\Modules\License\Services\InstallRecovery;
use App\Support\Clock;
use App\Support\MarketException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * M1 §3.8 交易侧定时任务（全部按状态 + CAS 幂等）：
 *   openPaid       已付款却停在「没开通」的行（开通到一半进程断了、依赖已交付却没接上）接着开通
 *   install_watch  安装中却没动静的，问 installer 要结果（事件丢了 / 任务没了都不会再卡住，见 InstallRecovery）
 *   installRetry   安装失败后 1 / 5 / 30 分钟自动重试（installer retry），3 次后转人工
 *   autoRefund     人工处理 48 小时未恢复 → 先核对安装记录（InstallProof），确实没装成功才退失败行及被它阻塞的行（source AUTO，伙伴责任）
 *   autoComplete   交付 + 售后期 → COMPLETED（有进行中的售后单不完成）
 *   remind         待安装提醒：支付后 1 / 3 / 7 天
 *   Orders::poll   兜底查单、超时关单、退款重提；采购申请 7 天失效
 */
final class TradeSweeper
{
    public function __construct(
        private readonly Orders $orders,
        private readonly OrderLines $lines,
        private readonly InstallRecovery $recovery,
        private readonly Installations $installations,
        private readonly Notifier $notifier,
        private readonly PurchaseRequests $prs,
    ) {}

    public function run(): array
    {
        return ['poll' => $this->orders->poll(), 'opened' => $this->openPaid(), 'install_watch' => $this->recovery->sweep(), 'retry' => $this->installRetry(), 'refund' => $this->autoRefund(), 'complete' => $this->autoComplete(),
            'remind' => $this->remind(), 'pr_expired' => $this->prs->expire()];
    }

    public function openPaid(): int
    {
        $n = 0;
        $now = Clock::ts();
        $idle = Clock::now()->subMinutes(Orders::OPEN_LEASE_MINUTES)->format('Y-m-d H:i:s');
        // 只自动处理最近几天的（同 install_watch）；更早的由平台看过再处理
        $since = Clock::now()->subDays((int) config('market.trade.install_watch_days', 3))->format('Y-m-d H:i:s');
        $rows = DB::table('mkt_order_lines as l')->join('mkt_orders as o', 'o.id', '=', 'l.order_id')
            ->leftJoin('mkt_order_lines as d', fn ($j) => $j->on('d.order_id', '=', 'l.order_id')->on('d.line_no', '=', 'l.depends_on_line_no'))
            ->whereIn('l.status', ['CREATED', 'PENDING', 'BLOCKED'])->whereNotNull('o.paid_at')->whereIn('o.status', ['PAID', 'FULFILLING', 'PARTIAL', 'DELIVERED'])
            ->where('l.aftersale_open', false)->where('l.updated_at', '<=', $idle)
            ->where(fn ($q) => $q->whereNull('l.next_retry_at')->orWhere('l.next_retry_at', '<=', $now))
            ->where(fn ($q) => $q->where(fn ($x) => $x->whereNull('l.depends_on_line_no')->where('l.status', '<>', 'BLOCKED')->where('o.paid_at', '>=', $since))
                ->orWhere(fn ($x) => $x->whereIn('d.status', Orders::DEP_READY)->where('d.updated_at', '>=', $since)))
            ->orderBy('l.id')->limit(100)->get(['l.id', 'l.order_id', 'l.order_no', 'l.line_no', 'l.status', 'l.fulfill_type']);
        foreach ($rows as $l) {
            if (! Fulfillers::has((string) $l->fulfill_type)) {
                continue;
            }
            try {
                if ($l->status === 'BLOCKED') {
                    $this->lines->mark((int) $l->id, 'PENDING', ['reason' => '依赖的行已交付']);
                }
                $this->orders->startLine($l, DB::table('mkt_orders')->where('id', $l->order_id)->first());
                $n++;
            } catch (Throwable $e) {
                Log::warning('market.open_paid_failed', ['line' => $l->id, 'error' => $e->getMessage()]);
            }
        }

        return $n;
    }

    public function installRetry(): int
    {
        $n = 0;
        $rows = DB::table('mkt_order_lines')->where('status', 'INSTALL_FAILED')->whereNotNull('next_retry_at')->where('next_retry_at', '<=', Clock::ts())->orderBy('id')->limit(100)->get();
        foreach ($rows as $l) {
            // 组合里几行共用一个任务：前面那行重试时已经一起带走了
            if (DB::table('mkt_order_lines')->where('id', $l->id)->value('status') !== 'INSTALL_FAILED') {
                continue;
            }
            try {
                if (! $l->task_id) { // 付款后开通就没成功，还没到安装
                    $this->orders->reopenLine($l, '自动重试第 '.((int) $l->retry_count + 1).' 次', true);
                    $n++;

                    continue;
                }
                $this->recovery->retry((string) $l->task_id, 0, '自动重试第 '.((int) $l->retry_count + 1).' 次', true);
                $n++;
            } catch (MarketException $e) {
                Log::warning('market.install_retry_failed', ['line' => $l->id, 'code' => $e->errorCode, 'error' => $e->getMessage()]);
                if ($e->errorCode === 'STATE_CONFLICT') {
                    // 售后中 / 授权失效 / 没有任务：自动重试没有意义，转人工（48 小时后走自动退款）
                    DB::table('mkt_order_lines')->where('id', $l->id)->where('status', 'INSTALL_FAILED')->update(['next_retry_at' => null, 'updated_at' => now()]);
                }
            } catch (Throwable $e) {
                Log::warning('market.install_retry_failed', ['line' => $l->id, 'error' => $e->getMessage()]);
            }
        }

        return $n;
    }

    public function autoRefund(): int
    {
        $n = 0;
        $cut = Clock::now()->subHours((int) config('market.trade.install_fail_refund_hours', 48))->format('Y-m-d H:i:s');
        // 每次 50 行，轮着来：前面一直查不清的不挡后面的
        $from = (int) Cache::get('mkt:auto-refund-cursor', 0);
        $rows = DB::table('mkt_order_lines')->where('status', 'INSTALL_FAILED')->whereNull('next_retry_at')->where('failed_at', '<=', $cut)->where('aftersale_open', false)->where('id', '>', $from)->orderBy('id')->limit(50)->get();
        Cache::put('mkt:auto-refund-cursor', $rows->count() < 50 ? 0 : (int) $rows->last()->id, 86400);
        foreach ($rows as $l) {
            $order = DB::table('mkt_orders')->where('id', $l->order_id)->first();
            $targets = [$l];
            // 依赖它的行（含隔了几层的）也开不了工，一起退
            for ($nos = [(int) $l->line_no]; $nos !== [];) {
                $deps = DB::table('mkt_order_lines')->where('order_id', $l->order_id)->whereIn('depends_on_line_no', $nos)->whereIn('status', ['BLOCKED', 'PENDING'])
                    ->whereNotIn('line_no', array_map(fn ($t) => (int) $t->line_no, $targets))->get()->all();
                $targets = array_merge($targets, $deps);
                $nos = array_map(fn ($t) => (int) $t->line_no, $deps);
            }
            $plan = [];
            foreach ($targets as $t) {
                if ((int) $t->pay_cents - (int) $t->refunded_cents > 0 || (int) $t->pay_cents === 0) {
                    $plan[] = ['line_no' => (int) $t->line_no, 'amount_cents' => (int) $t->pay_cents - (int) $t->refunded_cents];
                }
            }
            if (! $this->proved($l, $plan)) {
                continue;
            }
            try {
                $this->orders->refund($order, $plan, ($l->task_id ? '安装' : '开通').'失败 48 小时未恢复，自动退款', 'autofail:'.$l->id, 'AUTO', (int) $l->id, 0, $l->task_id ? 'PARTNER' : 'PLATFORM', 0, 'install_failed');
                $n++;
            } catch (Throwable $e) {
                Log::warning('market.auto_refund_failed', ['line' => $l->id, 'error' => $e->getMessage()]);
                $this->installations->platformOnce('market.refund.auto_failed', '安装失败的自动退款没有成功，请人工处理',
                    '订单 '.$l->order_no.' 第 '.$l->line_no.' 行：'.mb_substr($e->getMessage(), 0, 300), '/platform-manage/market-orders?no='.$l->order_no, 'autofail:'.$l->id);
            }
        }

        return $n;
    }

    /** 自动退款前核对安装记录；查不清或其实装好了就不退，告诉平台人工看，10 分钟后再查 */
    private function proved(object $l, array $plan): bool
    {
        $st = DB::table('mkt_refunds')->where('refund_key', 'autofail:'.$l->id)->value('status');
        if ($st !== null) { // 已经提过了：批准时和打款前 billing 会再来核对。没提成的一小时再试一次；被驳回的不再提
            return $st === 'FAILED' ? Cache::add('mkt:autofail-again:'.$l->id, 1, 3600) : $st !== 'REJECTED';
        }
        if (! Cache::add('mkt:install-proof:'.$l->id, 1, 600)) {
            return false;
        }
        try {
            app(InstallProof::class)->assertFailed((int) $l->order_id, array_column($plan, 'line_no'));

            return true;
        } catch (Throwable $e) {
            Log::warning('market.auto_refund_unproved', ['line' => $l->id, 'code' => $e instanceof MarketException ? $e->errorCode : $e::class, 'error' => $e->getMessage()]);
            $this->installations->platformOnce('market.refund.auto_unverified', '安装失败的自动退款没有提交，请人工核对',
                '订单 '.$l->order_no.' 第 '.$l->line_no.' 行：'.mb_substr($e->getMessage(), 0, 300), '/platform-manage/market-orders?no='.$l->order_no, 'autofail-proof:'.$l->id);

            return false;
        }
    }

    public function autoComplete(): int
    {
        $n = 0;
        foreach (DB::table('mkt_order_lines')->where('status', 'DELIVERED')->where('aftersale_open', false)->whereNotNull('delivered_at')->where('delivered_at', '<=', Clock::ts())->limit(500)->get() as $l) {
            if (Clock::parse((string) $l->delivered_at)->addDays((int) $l->after_sale_days) > Clock::now()) {
                continue;
            }
            try {
                $this->lines->mark((int) $l->id, 'COMPLETED', ['reason' => '售后期满']);
                $n++;
            } catch (Throwable) {
            }
        }

        return $n;
    }

    public function remind(): int
    {
        $n = 0;
        foreach ((array) config('market.trade.install_remind_days', [1, 3, 7]) as $d) {
            $day = Clock::now()->subDays((int) $d)->format('Y-m-d');
            $rows = DB::table('mkt_order_lines as l')->join('mkt_orders as o', 'o.id', '=', 'l.order_id')->where('l.status', 'TO_INSTALL')
                ->whereBetween('o.paid_at', [$day.' 00:00:00', $day.' 23:59:59'])->limit(500)->get(['l.id', 'l.company_id', 'l.title', 'l.license_id']);
            foreach ($rows as $l) {
                $this->notifier->notify('market.install.remind', [['company_id' => (int) $l->company_id, 'role' => 'SUPER_ADMIN']],
                    ['title' => '「'.$l->title.'」还没有安装', 'content' => '已购买 '.$d.' 天，去「我的应用」安装', 'link' => '/app-market/install?license='.$l->license_id, 'ref' => 'remind:'.$l->id.':'.$d]);
                $n++;
            }
        }

        return $n;
    }
}
