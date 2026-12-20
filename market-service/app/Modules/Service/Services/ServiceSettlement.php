<?php

namespace App\Modules\Service\Services;

use App\Modules\Core\Services\Outbox;
use App\Support\Clock;
use Illuminate\Support\Facades\DB;

/**
 * 服务行的伙伴结算明细（M2 §5.4；MA.md §3「服务行由 MS2 按里程碑推，最后一条要带 line_final」）。
 * MA 的 Settlement::pushLine 对 SERVICE 行直接跳过，所以服务行的明细、冲回全部在这里，经 Core Outbox 'BILLING_SETTLEMENT' 外发。
 *
 *   pushMilestone：里程碑验收（或终止时进行中部分的伙伴保留）→ 一条明细，基数 = 该里程碑伙伴保留的结算基数，
 *                  settle_due_at = 验收 + 售后期；幂等键 = <订单>:<行>:<伙伴>:<里程碑号>:SALE（billing 约定）。
 *   finalize：工单终结、且本工单发起的退款都已到账后，保证 billing 行恒等式（明细 + 冲回 = 行结算基数，MH.md §3 第 9 条）：
 *             伙伴没保留的那部分（退给买家 / 人天差额）补一条明细（里程碑号 99）紧接着冲回，并带 line_final；
 *             全额退款（一条明细都没有）则什么都不推。
 */
final class ServiceSettlement
{
    public const OFFSET_NO = 99;

    public function __construct(private readonly Outbox $outbox) {}

    public function pushMilestone(object $wo, object $m): void
    {
        if ((int) $wo->owner_partner_id <= 0 || (int) $wo->basis_cents <= 0 || (int) $m->kept_basis_cents <= 0 || $m->settle_pushed_at !== null) {
            return;
        }
        $won = DB::table('mkv_milestones')->where('id', $m->id)->whereNull('settle_pushed_at')->update(['settle_pushed_at' => Clock::ts(), 'updated_at' => now()]);
        if ($won !== 1) {
            return;
        }
        $pushed = (int) DB::table('mkv_milestones')->where('work_order_id', $wo->id)->whereNotNull('settle_pushed_at')->sum('kept_basis_cents');
        $final = in_array($wo->status, WorkOrders::FINAL, true) && $pushed >= (int) $wo->basis_cents;
        $at = Clock::parse((string) ($m->accepted_at ?? Clock::ts())) ?? Clock::now();
        $this->item($wo, (int) $m->no, (int) $m->kept_basis_cents, $at->addDays((int) $wo->after_sale_days)->format('Y-m-d H:i:s'), $final, '里程碑 '.$m->no.'「'.$m->name.'」');
        if ($final) {
            DB::table('mkv_work_orders')->where('id', $wo->id)->update(['settle_finalized_at' => Clock::ts(), 'updated_at' => now()]);
        }
    }

    public function finalize(object $wo): void
    {
        if (! in_array($wo->status, WorkOrders::FINAL, true) || $wo->settle_finalized_at !== null) {
            return;
        }
        $line = DB::table('mkt_order_lines')->where('id', $wo->order_line_id)->first();
        if ($line === null || (int) $line->refunded_cents < (int) $wo->refund_planned_cents) {
            return; // 退款还在 billing 审批 / 处理中：到账后（onRefund 或定时任务）再来
        }
        $pushed = (int) DB::table('mkv_milestones')->where('work_order_id', $wo->id)->whereNotNull('settle_pushed_at')->sum('kept_basis_cents');
        $rest = (int) $wo->basis_cents - $pushed;
        if ((int) $wo->owner_partner_id > 0 && (int) $wo->basis_cents > 0 && $pushed > 0 && $rest > 0) {
            $this->item($wo, self::OFFSET_NO, $rest, Clock::ts(), true, '未保留部分（已退买家），随即冲回');
            $this->outbox->enqueue('BILLING_SETTLEMENT', ['op' => 'reverse', 'body' => [
                'order_no' => $wo->order_no, 'line_no' => (int) $wo->line_no, 'idempotency_key' => 'rv:svc:'.$wo->wo_no.':'.$wo->line_no,
                'basis_cents' => $rest, 'reason' => '服务工单 '.$wo->wo_no.' 退款部分冲回',
            ]], 'stlv:svc:'.$wo->wo_no);
        }
        DB::table('mkv_work_orders')->where('id', $wo->id)->whereNull('settle_finalized_at')->update(['settle_finalized_at' => Clock::ts(), 'updated_at' => now()]);
    }

    private function item(object $wo, int $milestoneNo, int $basis, string $dueAt, bool $final, string $note): void
    {
        $key = $wo->order_no.':'.$wo->line_no.':'.$wo->owner_partner_id.':'.$milestoneNo.':SALE';
        $line = DB::table('mkt_order_lines')->where('id', $wo->order_line_id)->first();
        $this->outbox->enqueue('BILLING_SETTLEMENT', ['op' => 'items', 'items' => [[
            'idempotency_key' => $key, 'item_type' => 'SALE', 'order_no' => $wo->order_no, 'market_order_no' => $wo->order_no, 'line_no' => (int) $wo->line_no,
            'partner_subject_id' => (int) $wo->owner_partner_id, 'membership_id' => $wo->membership_id !== null ? (int) $wo->membership_id : null,
            'product_id' => (int) $wo->product_id, 'basis_cents' => $basis, 'commission_bp' => (int) $wo->commission_bp, 'milestone_no' => $milestoneNo,
            'bundle_id' => $wo->bundle_product_id !== null ? (int) $wo->bundle_product_id : null, 'discount_bearer' => $line->discount_bearer ?? 'PARTNER',
            'retention_flag' => false, 'settle_due_at' => $dueAt, 'settle_mode' => $line->settle_mode ?? 'RESALE', 'line_final' => $final, 'note' => $note,
        ]]], 'stl:'.$key);
    }
}
