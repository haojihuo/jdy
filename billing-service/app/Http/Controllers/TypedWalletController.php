<?php

namespace App\Http\Controllers;

use App\Billing\Partner\GiftService;
use App\Billing\Partner\TypedWalletService;
use App\Billing\Support\Accounts;
use App\Billing\Support\Api;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** 企业端（财务权限，D8）：类型化钱包余额与流水、套餐券（product/13 H3、H6、H11） */
class TypedWalletController extends Controller
{
    private const TITLES = [
        'PARTNER_PAY' => '伙伴订单支付', 'PARTNER_REFUND' => '伙伴订单退款', 'PARTNER_GIFT' => '伙伴礼包赠送', 'PARTNER_GIFT_REVOKE' => '伙伴礼包收回',
        'PENALTY_FREEZE' => '违约账单冻结', 'PENALTY_EXECUTE' => '违约金扣除', 'PENALTY_UNFREEZE' => '违约账单撤销解冻', 'PENALTY_PAY' => '违约金补缴',
        'TYPED_FREEZE' => '冻结', 'TYPED_UNFREEZE' => '解冻', 'TYPED_DEDUCT' => '扣罚', 'TYPED_RELEASE' => '冻结期满转入余额',
        'TYPED_TRANSFER_TO_CASH' => '转入企业余额', 'TYPED_REFUND_TO_CASH' => '退回企业余额', 'ORDER_PAY' => '支付订单',
    ];

    private const BUCKETS = [Accounts::TYPED_AVAILABLE => 'AVAILABLE', Accounts::TYPED_GIFT => 'GIFT', Accounts::TYPED_FROZEN => 'FROZEN'];

    public function __construct(private readonly TypedWalletService $typed) {}

    public function index(Request $request): JsonResponse
    {
        return Api::ok(['items' => $this->typed->listForCompany((int) $request->attributes->get('company_id'))]);
    }

    public function transactions(Request $request, string $code): JsonResponse
    {
        $in = $request->validate([
            'page' => 'sometimes|integer|min:1',
            'limit' => 'sometimes|integer|min:1|max:100',
            'page_size' => 'sometimes|integer|min:1|max:100',
        ]);
        $t = $this->typed->typeOrFail($code);
        $cid = (int) $request->attributes->get('company_id');
        $limit = (int) ($in['page_size'] ?? $in['limit'] ?? 20);
        $page = (int) ($in['page'] ?? 1);
        $q = DB::table('wallet_entries as e')->join('wallet_txns as t', 't.txn_no', '=', 'e.txn_no')
            ->where('e.company_id', $cid)->where('e.wallet_code', $t->code)->whereIn('e.account', array_keys(self::BUCKETS));
        $total = (clone $q)->count();
        $items = $q->orderByDesc('e.id')->forPage($page, $limit)
            ->get(['e.id', 'e.txn_no', 'e.account', 'e.direction', 'e.amount_cents', 'e.biz_type', 't.biz_no', 't.memo', 'e.created_at'])
            ->map(fn ($e) => [
                'id' => (int) $e->id,
                'txn_no' => $e->txn_no,
                'wallet_code' => $t->code,
                'bucket' => self::BUCKETS[$e->account] ?? $e->account,
                'account' => $e->account,
                'change_cents' => $e->direction === 'C' ? (int) $e->amount_cents : -(int) $e->amount_cents,
                'biz_type' => $e->biz_type,
                'title' => self::TITLES[$e->biz_type] ?? $e->biz_type,
                'biz_no' => $e->biz_no,
                'memo' => $e->memo,
                'created_at' => Carbon::parse($e->created_at)->toIso8601String(),
            ])->all();

        return Api::ok(['items' => $items, 'total' => $total, 'page' => $page, 'limit' => $limit]);
    }

    public function coupons(Request $request): JsonResponse
    {
        $items = DB::table('edition_coupons')->where('company_id', (int) $request->attributes->get('company_id'))
            ->orderByDesc('id')->limit(100)->get()->map(fn ($c) => GiftService::presentCoupon($c))->all();

        return Api::ok(['items' => $items]);
    }
}
