<?php

namespace App\Release;

use Illuminate\Support\Facades\DB;
use Jdy2\Release\HoldsEndpoint;

/** 市场：没办完的退款、售后、赔付、服务工单和没装好的订单行。列的都是「已经了结」的状态，其余（含不认识的）都算没办完。 */
class ReleaseHoldsController extends HoldsEndpoint
{
    private const REFUND_END = ['SUCCESS', 'REJECTED'];

    private const AFTERSALE_END = ['DONE', 'CLOSED', 'CANCELLED'];

    private const WORK_ORDER_END = ['COMPLETED', 'TERMINATED', 'CLOSED_REFUNDED'];

    /** RECOVERING 起钱已经退给客户了，剩下的是平台和伙伴之间的事 */
    private const COMPENSATION_END = ['REJECTED', 'RECOVERING'];

    /** CREATED 没付款（计费自己会查订单）；TO_INSTALL / ENTITLED 是客户还没去用，不算没办完；IN_SERVICE 看工单也看这里 */
    private const LINE_END = ['CREATED', 'TO_INSTALL', 'ENTITLED', 'DELIVERED', 'COMPLETED', 'PART_REFUNDED', 'OWNED', 'REFUNDED', 'CLOSED'];

    protected function counts(int $companyId): array
    {
        $open = static fn (string $table, array $end): int => DB::table($table)->where('company_id', $companyId)->whereNotIn('status', $end)->count();

        // 退失败后重新提交会换一张单：同一来源后来退成功的，旧的失败单不算
        $refunds = DB::table('mkt_refunds as r')->where('r.company_id', $companyId)->whereNotIn('r.status', self::REFUND_END)
            ->whereNot(static fn ($q) => $q->where('r.status', 'FAILED')->where('r.source_id', '>', 0)->whereExists(
                static fn ($s) => $s->from('mkt_refunds as s')->whereColumn('s.order_no', 'r.order_no')->whereColumn('s.source', 'r.source')
                    ->whereColumn('s.source_id', 'r.source_id')->whereColumn('s.id', '>', 'r.id')->where('s.status', 'SUCCESS')))->count();

        return [
            'REFUND_OPEN' => $refunds,
            'AFTERSALE_OPEN' => $open('mka_after_sales', self::AFTERSALE_END) + $open('mka_compensations', self::COMPENSATION_END)
                + $open('mkv_work_orders', self::WORK_ORDER_END) + $open('mkt_order_lines', self::LINE_END),
        ];
    }
}
