<?php

namespace App\Http\Controllers;

use App\Billing\FinanceService;
use App\Billing\Payments\ChannelException;
use App\Billing\Payments\ChannelRegistry;
use App\Billing\Payments\OnlinePayments;
use App\Billing\Support\Api;
use App\Billing\Support\BillingException;
use App\Billing\WalletService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** 企业端：钱包、流水、充值（财务权限，D8） */
class WalletController extends Controller
{
    private const TITLES = [
        'RECHARGE' => '充值入账', 'ORDER_PAY' => '余额支付', 'OVERAGE' => '按量续用扣费', 'ADJUST' => '平台调账',
        'ADMIN_CREDIT' => '平台入账', 'REFUND_FREEZE' => '退款冻结', 'REFUND' => '退款', 'REFUND_UNFREEZE' => '退款驳回解冻',
        // 合作伙伴体系（product/13 H1–H6）
        'PARTNER_PAY' => '伙伴订单支付', 'PARTNER_REFUND' => '伙伴订单退款', 'PARTNER_GIFT' => '伙伴礼包赠送', 'PARTNER_GIFT_REVOKE' => '伙伴礼包收回',
        'PENALTY_FREEZE' => '违约账单冻结', 'PENALTY_EXECUTE' => '违约金扣除', 'PENALTY_UNFREEZE' => '违约账单撤销解冻', 'PENALTY_PAY' => '违约金补缴',
        'TYPED_RELEASE' => '保证金冻结期满转入', 'TYPED_TRANSFER_TO_CASH' => '钱包余额转入', 'TYPED_REFUND_TO_CASH' => '钱包退回', 'GIFT_EXPIRE' => '赠送金过期',
    ];

    public function __construct(
        private readonly WalletService $wallets,
        private readonly FinanceService $finance,
    ) {}

    public function show(Request $request): JsonResponse
    {
        return Api::ok(EnterpriseController::presentWallet($this->wallets->get((int) $request->attributes->get('company_id'))));
    }

    /** 流水：只列企业科目（现金 / 赠送金 / 冻结）的变动，平台科目不给企业看 */
    public function transactions(Request $request): JsonResponse
    {
        $in = $request->validate([
            'account' => 'sometimes|nullable|in:COMPANY_CASH,COMPANY_GIFT,COMPANY_FROZEN,CASH,GIFT,FROZEN',
            'page' => 'sometimes|integer|min:1',
            'limit' => 'sometimes|integer|min:1|max:100',
            'page_size' => 'sometimes|integer|min:1|max:100',
        ]);
        if (! empty($in['account']) && ! str_starts_with($in['account'], 'COMPANY_')) {
            $in['account'] = 'COMPANY_'.$in['account'];
        }
        $in['limit'] = $in['page_size'] ?? $in['limit'] ?? 20;
        $cid = (int) $request->attributes->get('company_id');
        $q = DB::table('wallet_entries as e')->join('wallet_txns as t', 't.txn_no', '=', 'e.txn_no')
            ->where('e.company_id', $cid)->whereIn('e.account', ['COMPANY_CASH', 'COMPANY_GIFT', 'COMPANY_FROZEN']);
        if (! empty($in['account'])) {
            $q->where('e.account', $in['account']);
        }
        $limit = (int) ($in['limit'] ?? 20);
        $page = (int) ($in['page'] ?? 1);
        $total = (clone $q)->count();
        $items = $q->orderByDesc('e.id')->forPage($page, $limit)
            ->get(['e.id', 'e.txn_no', 'e.account', 'e.direction', 'e.amount_cents', 'e.biz_type', 't.biz_no', 't.memo', 'e.created_at'])
            ->map(fn ($e) => [
                'id' => (int) $e->id,
                'txn_no' => $e->txn_no,
                'account' => $e->account,
                // 企业视角：贷方 = 增加，借方 = 减少
                'change_cents' => $e->direction === 'C' ? (int) $e->amount_cents : -(int) $e->amount_cents,
                'amount_cents' => $e->direction === 'C' ? (int) $e->amount_cents : -(int) $e->amount_cents,
                'biz_type' => $e->biz_type,
                'type' => $e->biz_type,
                'title' => self::TITLES[$e->biz_type] ?? $e->biz_type,
                'biz_no' => $e->biz_no,
                'ref_no' => $e->biz_no,
                'memo' => $e->memo,
                'remark' => $e->memo,
                'created_at' => Carbon::parse($e->created_at)->toIso8601String(),
            ])->all();

        return Api::ok(['items' => $items, 'total' => $total, 'page' => $page, 'limit' => $limit]);
    }

    public function recharge(Request $request): JsonResponse
    {
        $in = $request->validate([
            'amount_cents' => 'required|integer|min:1',
            'channel' => 'required|string|in:'.implode(',', app(ChannelRegistry::class)->rechargeCodes()),
        ]);

        return Api::ok($this->finance->createRecharge((int) $request->attributes->get('company_id'), (int) $in['amount_cents'], $in['channel'], (int) $request->attributes->get('user_id')));
    }

    /**
     * 一张充值单。在线扫码付的页面每几秒问一次：没付的顺便向渠道查一次（同一张单 5 秒最多查一次），
     * 这样付款通知晚到也能马上看到「已到账」。
     */
    public function showRecharge(Request $request, string $no, OnlinePayments $online): JsonResponse
    {
        $q = DB::table('recharges')->where('recharge_no', $no)->where('company_id', (int) $request->attributes->get('company_id'));
        $r = (clone $q)->first();
        if ($r === null) {
            throw BillingException::notFound('充值单不存在');
        }
        if ($r->status === 'PENDING' && in_array($r->channel, app(ChannelRegistry::class)->onlineCodes(), true)
            && DB::table('payments')->where('pay_no', $r->pay_no)->where(fn ($w) => $w->whereNull('synced_at')->orWhere('synced_at', '<', now()->subSeconds(5)))->update(['synced_at' => now()]) > 0) {
            try {
                $online->sync((string) $r->pay_no);
                $r = $q->first();
            } catch (ChannelException) {
                // 渠道暂时连不上：照常返回现在的状态，回调和定时补查会接着处理
            }
        }

        return Api::ok($this->finance->presentRecharge($r));
    }

    public function receipt(Request $request, string $no): JsonResponse
    {
        $in = $request->validate([
            // file_id：oss-service 的文件 id；url：平台审核时直接打开的地址（平台管理员拿不到企业的 oss 文件，所以请尽量给 url）
            'file_id' => 'required_without:url|nullable|max:128',
            'url' => 'required_without:file_id|nullable|string|max:500',
            'name' => 'sometimes|nullable|string|max:255',
            'note' => 'sometimes|nullable|string|max:255',
        ]);

        return Api::ok($this->finance->submitReceipt((int) $request->attributes->get('company_id'), $no, $in));
    }

    public function recharges(Request $request): JsonResponse
    {
        $in = $request->validate([
            'page' => 'sometimes|integer|min:1',
            'limit' => 'sometimes|integer|min:1|max:100',
            'page_size' => 'sometimes|integer|min:1|max:100',
        ]);
        $in['limit'] = $in['page_size'] ?? $in['limit'] ?? 20;
        $q = DB::table('recharges')->where('company_id', (int) $request->attributes->get('company_id'));
        $limit = (int) ($in['limit'] ?? 20);
        $page = (int) ($in['page'] ?? 1);
        $total = (clone $q)->count();
        $items = $q->orderByDesc('id')->forPage($page, $limit)->get()->map(fn ($r) => $this->finance->presentRecharge($r))->all();

        return Api::ok(['items' => $items, 'total' => $total, 'page' => $page, 'limit' => $limit]);
    }
}
