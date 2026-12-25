<?php

namespace App\Modules\License\Services;

use App\Modules\Catalog\Services\InstallGate;
use App\Modules\Core\Services\InstallerClient;
use App\Modules\Trade\Services\OrderLines;
use App\Modules\Trade\Services\Orders;
use App\Support\Clock;
use App\Support\MarketException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 安装失败后的出路（product/fix-handoff/M1 问题 1）。客户、平台、定时任务的重试都走 retry()，卡住的都靠 reconcile() 拉回来。
 *
 *   retry($taskId, ...)    先把用这个任务的行锁住改成「安装中」（= 抢占，重复点击只有一次生效）→ installer 重试 → 换成它返回的**新任务号**。
 *                          installer 的重试是新建任务，事件带新号；不换号的话失败事件对不上，行和任务会永远停在进行中。
 *   reconcile($taskId)     问 installer 这个任务到底怎样了，把结果当事件补一遍（事件丢了、任务没了、点了重放的旧任务都从这里收场）。
 *   sweep()                每分钟：安装中超过 N 分钟、或任务行 RUNNING 没动静的，逐个 reconcile。只看最近几天的；更早的用 market:install-reconcile 人工处理。
 */
final class InstallRecovery
{
    public const TYPES = ['install', 'bundle_install', 'repair'];

    private const ACTIVE = ['PENDING', 'RUNNING', 'COMPENSATING'];

    public function __construct(
        private readonly InstallerClient $installer,
        private readonly Installations $installations,
        private readonly OrderLines $lines,
    ) {}

    /** 按订单行重试（客户 / 平台点的） */
    public function retryLine(object $line, int $userId, string $by): array
    {
        if ($line->status === 'INSTALL_FAILED' && ! $line->task_id) { // 付款后开通就没成功，还没有安装任务
            return ['task_id' => '', 'status' => app(Orders::class)->reopenLine($line, $by)];
        }
        if (! $line->task_id || ! in_array($line->status, ['INSTALL_FAILED', 'INSTALLING'], true)) {
            throw MarketException::stateConflict((string) $line->status, ['INSTALL_FAILED'], '这一项现在不需要重试安装');
        }
        if ($line->status === 'INSTALLING') {
            // 可能其实已经结束了：先对一次账，真在装就告诉他在装
            $this->reconcile((string) $line->task_id);
            $line = DB::table('mkt_order_lines')->where('id', $line->id)->first();
            if ($line->status === 'INSTALLING') {
                throw MarketException::installInProgress((string) $line->task_id);
            }
            if ($line->status !== 'INSTALL_FAILED') {
                return ['task_id' => (string) $line->task_id, 'status' => (string) $line->status];
            }
        }

        return $this->retry((string) $line->task_id, $userId, $by);
    }

    /** @return array{task_id:string, status:string} */
    public function retry(string $taskId, int $userId, string $reason, bool $auto = false): array
    {
        $this->refuseRecalled($taskId, $auto);
        $claimed = $this->claim($taskId, $reason, $auto);
        $ids = array_map(static fn ($l) => (int) $l->id, $claimed);
        try {
            $res = $this->installer->retry($taskId);
        } catch (MarketException $e) {
            if ($e->errorCode === 'STATE_CONFLICT') {
                // installer 说它没失败（已成功 / 还在跑）：以 installer 为准
                $this->reconcile($taskId);

                return ['task_id' => $taskId, 'status' => (string) DB::table('mkt_order_lines')->where('id', $ids[0])->value('status')];
            }
            $this->putBack($claimed, $e, $auto);
            throw $e;
        }
        $newId = (string) ($res['task_id'] ?? '');
        if ($newId === '') {
            $e = MarketException::upstream('installer', 'installer 没有返回任务号');
            $this->putBack($claimed, $e, $auto);
            throw $e;
        }
        $old = DB::table('lic_tasks')->where('task_id', $taskId)->first();
        $this->installations->endTask($taskId, 'FAILED');
        $first = $claimed[0];
        $this->installations->registerTask($newId, (string) ($res['task_type'] ?? $old->task_type ?? 'install'), (int) $first->company_id,
            (int) ($old->license_id ?? $first->license_id), 'retry:'.$taskId.':'.$newId, $userId, $old->installation_id ?? null);
        DB::table('mkt_order_lines')->whereIn('id', $ids)->where('task_id', $taskId)->update(['task_id' => $newId, 'updated_at' => now()]);
        if (DB::table('lic_tasks')->where('task_id', $newId)->value('status') !== 'RUNNING') {
            $this->reconcile($newId); // 新任务结束得比行换号还快：事件来时对不上行，补一遍结果
        }

        return ['task_id' => $newId, 'status' => (string) DB::table('mkt_order_lines')->where('id', $ids[0])->value('status')];
    }

    /** 这一行有还没结束的退款（自动退款要等平台审批）：这时再装，审批通过后会把刚装好的又收回 */
    public static function refunding(object $line): bool
    {
        foreach (DB::table('mkt_refunds')->where('order_no', $line->order_no)->whereIn('status', ['PENDING', 'SUBMITTED', 'PROCESSING'])->pluck('lines') as $json) {
            if (in_array((int) $line->line_no, array_map('intval', array_column(Clock::decode($json), 'line_no')), true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * installer 的重试是拿原来的包再装一遍，不再核令牌：包已召回就不能走这条路，要重新安装（会换成可用的版本）。
     * 已经装上一部分的不拦（重试 = 补装缺的内容，和修复一样）。
     */
    private function refuseRecalled(string $taskId, bool $auto): void
    {
        $rows = DB::table('mkt_order_lines')->where('task_id', $taskId)->where('status', 'INSTALL_FAILED')->get();
        $bad = $rows->first(fn ($l) => InstallGate::recalled(DB::table('lic_install_tokens')->where('license_id', $l->license_id)->orderByDesc('id')->value('version_id'))
            && ! DB::table('lic_installations')->where('license_id', $l->license_id)->whereIn('state', Installations::LIVE)->exists());
        if ($bad === null) {
            return;
        }
        $e = InstallGate::error((string) $bad->title, '不能再用原来的安装包重试，请重新安装');
        if ($auto && DB::table('mkt_order_lines')->whereIn('id', $rows->pluck('id'))->where('status', 'INSTALL_FAILED')->whereNotNull('next_retry_at')
            ->update(['next_retry_at' => null, 'updated_at' => now()]) > 0) { // 不再自动重试；到期没装好照旧自动退款
            foreach ($rows as $l) {
                $this->installations->notifyFailed($l, $e->getMessage(), true);
            }
        }
        throw $e;
    }

    /** @return list<object> 抢到的行（改状态前的样子） */
    private function claim(string $taskId, string $reason, bool $auto): array
    {
        return DB::transaction(function () use ($taskId, $reason, $auto): array {
            $rows = DB::table('mkt_order_lines')->where('task_id', $taskId)->where('status', 'INSTALL_FAILED')->orderBy('id')->lockForUpdate()->get()->all();
            if ($rows === []) {
                throw MarketException::stateConflict('INSTALLING', ['INSTALL_FAILED'], '已经在重试了，请稍后看结果');
            }
            foreach ($rows as $l) {
                if ($l->aftersale_open) {
                    throw MarketException::stateConflict('AFTERSALE_OPEN', [], '这一项正在售后处理中，不能重试安装');
                }
                if (self::refunding($l)) {
                    throw MarketException::stateConflict('REFUNDING', [], '这一项正在退款，不能重试安装');
                }
                $state = (string) DB::table('lic_licenses')->where('id', $l->license_id)->value('state');
                if (! in_array($state, Licenses::RUNNABLE, true)) {
                    throw MarketException::stateConflict($state, Licenses::RUNNABLE, '授权已经失效，不能重试安装');
                }
            }
            foreach ($rows as $l) {
                $this->lines->mark((int) $l->id, 'INSTALLING', ['next_retry_at' => null, 'retry_count' => (int) $l->retry_count + ($auto ? 1 : 0), 'reason' => $reason]);
            }

            return $rows;
        });
    }

    /** 重试没发出去：退回「安装失败」。installer 暂时连不上就过 5 分钟再试（不算次数），但不超过自动退款的期限；其他原因不再自动重试 */
    private function putBack(array $claimed, MarketException $e, bool $auto): void
    {
        $cut = Clock::now()->subHours((int) config('market.trade.install_fail_refund_hours', 48))->format('Y-m-d H:i:s');
        foreach ($claimed as $l) {
            $again = $auto && $e->errorCode === 'UPSTREAM_UNAVAILABLE' && ($l->failed_at === null || $l->failed_at > $cut);
            $this->lines->mark((int) $l->id, 'INSTALL_FAILED', ['retry_count' => (int) $l->retry_count, 'reason' => '重试没有发出去：'.$e->getMessage(),
                'next_retry_at' => $again ? Clock::now()->addMinutes(5)->format('Y-m-d H:i:s') : ($auto ? null : $l->next_retry_at)]);
            if ($auto && ! $again) {
                $this->installations->notifyFailed(DB::table('mkt_order_lines')->where('id', $l->id)->first(), '重试没有发出去：'.$e->getMessage(), true);
            }
        }
    }

    /**
     * 以 installer 的任务结果为准补一遍。返回 installer 侧状态（RUNNING = 还在跑；MISSING = installer 没有这个任务）。
     * installer 连不上时抛 UPSTREAM_UNAVAILABLE，什么都不改。
     */
    public function reconcile(string $taskId): string
    {
        $row = DB::table('lic_tasks')->where('task_id', $taskId)->first();
        try {
            $t = $this->installer->task($taskId);
            $st = strtoupper((string) ($t['status'] ?? ''));
        } catch (MarketException $e) {
            if (! in_array($e->errorCode, ['UPSTREAM_NOT_SUPPORTED', 'NOT_FOUND', 'TASK_NOT_FOUND'], true)) {
                throw $e;
            }
            [$t, $st] = [[], 'MISSING'];
        }
        if ($st === '' || in_array($st, self::ACTIVE, true)) {
            DB::table('lic_tasks')->where('task_id', $taskId)->where('status', 'RUNNING')->update(['updated_at' => now()]);

            return 'RUNNING';
        }
        $line = DB::table('mkt_order_lines')->where('task_id', $taskId)->first();
        $type = (string) ($row->task_type ?? $t['task_type'] ?? 'install');
        $ok = $st === 'SUCCEEDED';
        if (! in_array($type, self::TYPES, true)) {
            $this->installations->endTask($taskId, $ok ? 'DONE' : 'FAILED');

            return $st;
        }
        $res = (array) ($t['result'] ?? []);
        $status = $ok ? (($res['outcome'] ?? '') === 'partial' ? 'partial' : 'succeeded') : 'failed';
        $error = $st === 'MISSING' ? '安装记录已经不在了，请重新安装' : (string) ($res['errors'][0]['message'] ?? $res['message'] ?? $t['error'] ?? '安装失败');
        $data = $res + ['error' => $error];
        $children = (array) (($res['children'] ?? null) ?: ($t['children'] ?? []));
        $data['children'] = array_map(static fn ($c) => ['status' => ($c['status'] ?? '') === 'skipped' ? 'failed' : ($c['status'] ?? 'failed')] + (array) $c, $children);
        $this->installations->onInstallerEvent('installation.'.$status, [
            'task_id' => $taskId, 'company_id' => (int) ($row->company_id ?? $line->company_id ?? 0), 'license_id' => (int) ($t['license_id'] ?? 0) ?: (int) ($row->license_id ?? $line->license_id ?? 0),
            'installation_id' => (string) ($t['installation_id'] ?? $res['installation_id'] ?? ''), 'data' => $data,
        ]);
        // 任务已结束，行却没有被上面的结果带走（组合里缺这一项、授权对不上…）：也不能留在「安装中」
        foreach (DB::table('mkt_order_lines')->where('task_id', $taskId)->where('status', 'INSTALLING')->get() as $l) {
            $this->installations->failLine($l, '安装任务已结束，但没有返回这一项的结果');
        }

        return $st;
    }

    /** @return array{checked:int, ended:int} */
    public function sweep(): array
    {
        $stats = ['checked' => 0, 'ended' => 0];
        $idle = Clock::now()->subMinutes((int) config('market.trade.install_watch_minutes', 10))->format('Y-m-d H:i:s');
        $since = Clock::now()->subDays((int) config('market.trade.install_watch_days', 3))->format('Y-m-d H:i:s');
        $ids = DB::table('mkt_order_lines')->where('status', 'INSTALLING')->whereNotNull('task_id')->where('updated_at', '<=', $idle)->where('updated_at', '>=', $since)
            ->orderBy('id')->limit(100)->pluck('task_id')
            ->merge(DB::table('lic_tasks')->whereIn('task_type', self::TYPES)->where('status', 'RUNNING')->where('updated_at', '<=', $idle)->where('created_at', '>=', $since)
                ->orderBy('updated_at')->limit(50)->pluck('task_id'))->unique();
        foreach ($ids as $id) {
            $row = DB::table('lic_tasks')->where('task_id', $id)->first();
            if ($row !== null && $row->status === 'RUNNING' && $row->updated_at > $idle) {
                continue; // 刚问过，还在跑
            }
            if ($stats['checked'] >= 30) {
                break;
            }
            $stats['checked']++;
            try {
                if ($this->reconcile((string) $id) !== 'RUNNING') {
                    $stats['ended']++;
                } elseif ($row !== null && $row->created_at <= Clock::now()->subHours(2)->format('Y-m-d H:i:s')) {
                    $this->installations->platformOnce('market.install.stuck', '安装任务超过 2 小时没结束', '任务 '.$id.' 还在运行，请到安装任务里查看', '/platform-manage/market-installs', 'insstuck:'.$id);
                }
            } catch (MarketException $e) {
                Log::warning('market.install_reconcile_failed', ['task_id' => $id, 'code' => $e->errorCode]);
                if ($e->errorCode === 'UPSTREAM_UNAVAILABLE') {
                    break; // installer 连不上，后面的也别挨个等超时
                }
            } catch (Throwable $e) {
                Log::warning('market.install_reconcile_failed', ['task_id' => $id, 'error' => $e->getMessage()]);
            }
        }

        return $stats;
    }
}
