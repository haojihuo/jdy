<?php

namespace App\Modules\Trade\Services;

use App\Modules\Core\Services\MarketEvents;
use App\Support\Clock;
use App\Support\MarketException;
use Illuminate\Support\Facades\DB;

/**
 * 订单行状态（M1 §3.6，契约 §4.2）：**行状态只经 mark() 改**，非法跳转抛 STATE_CONFLICT；每次改完重算订单头状态。
 * 跳转发事件 trade.line.status {order_no, line_no, line_id, from, to}，交付 / 完成等副作用由 Trade 的监听器做（结算明细、义务、依赖行开工）。
 */
final class OrderLines
{
    public const TRANSITIONS = [
        'CREATED' => ['PENDING', 'TO_INSTALL', 'INSTALLING', 'ENTITLED', 'IN_SERVICE', 'OWNED', 'DELIVERED', 'BLOCKED', 'CLOSED', 'INSTALL_FAILED'],
        'PENDING' => ['TO_INSTALL', 'INSTALLING', 'ENTITLED', 'IN_SERVICE', 'BLOCKED', 'INSTALL_FAILED', 'DELIVERED', 'REFUNDED', 'PART_REFUNDED'],
        'TO_INSTALL' => ['INSTALLING', 'DELIVERED', 'BLOCKED', 'REFUNDED', 'PART_REFUNDED'],
        'INSTALLING' => ['DELIVERED', 'INSTALL_FAILED', 'TO_INSTALL', 'REFUNDED'],
        // 没有 task_id 的 INSTALL_FAILED = 付款后开通（发授权 / 建工单）就没成功，重试时先回 PENDING 再开通（Orders::reopenLine）
        'INSTALL_FAILED' => ['PENDING', 'INSTALLING', 'DELIVERED', 'TO_INSTALL', 'BLOCKED', 'REFUNDED', 'PART_REFUNDED'],
        'BLOCKED' => ['PENDING', 'TO_INSTALL', 'INSTALLING', 'REFUNDED', 'PART_REFUNDED'],
        'ENTITLED' => ['DELIVERED', 'REFUNDED', 'PART_REFUNDED'],
        'IN_SERVICE' => ['DELIVERED', 'REFUNDED', 'PART_REFUNDED'],
        'DELIVERED' => ['COMPLETED', 'REFUNDED', 'PART_REFUNDED'],
        'COMPLETED' => ['REFUNDED', 'PART_REFUNDED'],
        'PART_REFUNDED' => ['DELIVERED', 'COMPLETED', 'IN_SERVICE', 'REFUNDED', 'PART_REFUNDED'],
        'OWNED' => [],
        'REFUNDED' => [],
        'CLOSED' => [],
    ];

    /** 「已交付」口径：订单头汇总、售后期起算 */
    public const DONE = ['DELIVERED', 'COMPLETED', 'PART_REFUNDED'];

    /** 未安装（可无理由退 / K3 部分退） */
    public const NOT_INSTALLED = ['PENDING', 'TO_INSTALL', 'BLOCKED', 'INSTALL_FAILED'];

    public function mark(int $lineId, string $status, array $ctx = []): void
    {
        $evt = null;
        DB::transaction(function () use ($lineId, $status, $ctx, &$evt) {
            $l = DB::table('mkt_order_lines')->where('id', $lineId)->lockForUpdate()->first() ?? throw MarketException::orderNotFound();
            $from = (string) $l->status;
            if ($from === $status && $status !== 'PART_REFUNDED') {
                return;
            }
            $allowed = self::TRANSITIONS[$from] ?? [];
            if (! in_array($status, $allowed, true)) {
                throw MarketException::stateConflict($from, $allowed, '订单行状态「'.$from.'」不能变成「'.$status.'」');
            }
            $upd = ['status' => $status, 'cas' => DB::raw('cas + 1'), 'updated_at' => now()];
            foreach (['license_id', 'task_id', 'installation_id', 'version_id', 'next_retry_at', 'retry_count', 'installed_at', 'delivered_at', 'failed_at'] as $k) {
                if (array_key_exists($k, $ctx)) {
                    $upd[$k] = $ctx[$k];
                }
            }
            if ($status === 'DELIVERED' && ! array_key_exists('delivered_at', $ctx)) {
                $upd['delivered_at'] = $l->delivered_at ?? Clock::ts();
            }
            if ($status === 'INSTALL_FAILED') {
                $upd['failed_at'] = $ctx['failed_at'] ?? $l->failed_at ?? Clock::ts();
            }
            if ($status === 'COMPLETED') {
                $upd['completed_at'] = Clock::ts();
            }
            DB::table('mkt_order_lines')->where('id', $lineId)->update($upd);
            DB::table('mkt_order_logs')->insert(['order_no' => $l->order_no, 'line_no' => $l->line_no, 'from' => $from, 'to' => $status,
                'reason' => isset($ctx['reason']) ? mb_substr((string) $ctx['reason'], 0, 255) : null, 'operator_id' => $ctx['operator_id'] ?? null, 'created_at' => now()]);
            $this->refreshOrder((int) $l->order_id);
            $evt = ['order_no' => $l->order_no, 'order_id' => (int) $l->order_id, 'line_no' => (int) $l->line_no, 'line_id' => $lineId, 'from' => $from, 'to' => $status, 'ctx' => $ctx];
        });
        if ($evt !== null) {
            MarketEvents::emit('trade.line.status', $evt, 'tls:'.$lineId.':'.$evt['from'].':'.$evt['to'].':'.bin2hex(random_bytes(4)));
        }
    }

    /** 订单头状态 = 行状态汇总（M1 §3.6）；只在履约阶段（已支付之后）重算 */
    public function refreshOrder(int $orderId): void
    {
        $o = DB::table('mkt_orders')->where('id', $orderId)->first();
        if ($o === null || ! in_array($o->status, ['PAID', 'FULFILLING', 'PARTIAL', 'DELIVERED', 'COMPLETED'], true)) {
            return;
        }
        $lines = DB::table('mkt_order_lines')->where('order_id', $orderId)->pluck('status')->all();
        $live = array_values(array_filter($lines, fn ($s) => ! in_array($s, ['REFUNDED', 'OWNED', 'CLOSED'], true)));
        if ($live === []) {
            $to = in_array('REFUNDED', $lines, true) ? 'REFUNDED' : 'COMPLETED';
        } elseif (array_diff($live, ['COMPLETED']) === []) {
            $to = 'COMPLETED';
        } elseif (array_diff($live, self::DONE) === []) {
            $to = 'DELIVERED';
        } elseif (array_intersect($live, ['INSTALL_FAILED', 'BLOCKED']) !== [] && array_intersect($live, self::DONE) !== []) {
            $to = 'PARTIAL';
        } elseif (array_diff($live, ['CREATED']) === []) {
            $to = 'PAID';
        } else {
            $to = 'FULFILLING';
        }
        if ($to === $o->status) {
            return;
        }
        $upd = ['status' => $to, 'cas' => DB::raw('cas + 1'), 'updated_at' => now()];
        if ($to === 'DELIVERED' && $o->delivered_at === null) {
            $upd['delivered_at'] = Clock::ts();
        }
        if ($to === 'COMPLETED') {
            $upd['completed_at'] = Clock::ts();
        }
        DB::table('mkt_orders')->where('id', $orderId)->update($upd);
        DB::table('mkt_order_logs')->insert(['order_no' => $o->order_no, 'line_no' => null, 'from' => $o->status, 'to' => $to, 'reason' => '行状态汇总', 'created_at' => now()]);
    }
}
