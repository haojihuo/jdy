<?php

namespace App\Modules\Trade\Http\Controllers;

use App\Http\Middleware\MarketContext as Ctx;
use App\Modules\License\Services\InstallFailure;
use App\Modules\License\Services\InstallRecovery;
use App\Modules\Trade\Services\Cart;
use App\Modules\Trade\Services\Checkout;
use App\Modules\Trade\Services\Orders;
use App\Modules\Trade\Services\PurchaseRequests;
use App\Support\Api;
use App\Support\MarketException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;

/**
 * 企业端交易：确认订单（任何成员可看报价；submit_token 只发给财务）、下单（财务，10 D8）、我的订单、取消、重新拉收银台；
 * 采购申请（成员发起，财务处理）；采购清单（开关 cart）。前端传的价格字段一律忽略。
 */
final class OrderController extends Controller
{
    public function __construct(private readonly Checkout $checkout, private readonly Orders $orders, private readonly PurchaseRequests $prs, private readonly Cart $cart) {}

    private const ITEM_RULES = ['items' => 'required|array|min:1|max:50', 'items.*.sku_id' => 'required|integer|min:1', 'items.*.qty' => 'nullable|integer|min:1|max:10000',
        'items.*.bundle_options' => 'nullable|array', 'items.*.addon_campaign_id' => 'nullable|integer', 'target' => 'nullable|array', 'coupon_nos' => 'nullable|array|max:2', 'coupon_nos.*' => 'string|max:32'];

    public function quote(Request $r): JsonResponse
    {
        $in = $r->validate(self::ITEM_RULES + ['purchase_request_id' => 'nullable|integer']);
        if (! empty($in['purchase_request_id'])) {
            $this->pendingPr($r, (int) $in['purchase_request_id']);
        }

        return Api::ok($this->quoteWithToken($r, $in));
    }

    public function submit(Request $r): JsonResponse
    {
        Ctx::requireFinance($r);
        $b = $r->validate(['submit_token' => 'required|string|max:64', 'invoice' => 'nullable|array', 'install_now' => 'nullable|boolean',
            'refund_terms' => 'nullable|array', 'refund_terms.version' => 'nullable|string|max:32', 'refund_terms.agreed' => 'nullable|boolean']);

        return Api::ok($this->orders->submit($b['submit_token'], Ctx::companyId($r), Ctx::userId($r), ['invoice' => $b['invoice'] ?? null, 'install_now' => (bool) ($b['install_now'] ?? false), 'refund_terms' => $b['refund_terms'] ?? null]));
    }

    public function index(Request $r): JsonResponse
    {
        $q = DB::table('mkt_orders')->where('company_id', Ctx::companyId($r))->orderByDesc('id');
        $r->filled('status') && $q->whereIn('status', explode(',', (string) $r->query('status')));
        if (! Ctx::isFinance($r)) {
            $q->where(fn ($w) => $w->where('user_id', Ctx::userId($r))->orWhere('requester_user_id', Ctx::userId($r)));
        }
        $fin = Ctx::isFinance($r);

        return Api::ok(Api::page($q, $r, fn ($o) => Orders::shape($o, false, $fin)));
    }

    public function show(Request $r, string $no): JsonResponse
    {
        $o = $this->own($r, $no);
        $out = Orders::shape($o, true, Ctx::isFinance($r));
        $out['logs'] = DB::table('mkt_order_logs')->where('order_no', $o->order_no)->orderBy('id')->get(['line_no', 'from', 'to', 'reason', 'created_at'])
            ->map(function ($g) {
                if ($g->to === 'INSTALL_FAILED') {
                    $g->reason = InstallFailure::explain($g->reason); // 技术原文只给平台看
                }

                return $g;
            })->all();

        return Api::ok($out);
    }

    public function cancel(Request $r, string $no): JsonResponse
    {
        Ctx::requireFinance($r);

        $o = $this->own($r, $no);
        try {
            $status = $this->orders->close($o, '买家取消', Ctx::userId($r));
        } catch (MarketException $e) {
            // billing 没让关、订单仍能付款：什么都没释放，跟客户说清楚（错误码、状态码照旧）
            if ($e->errorCode !== 'BILLING_MISMATCH' && in_array(DB::table('mkt_orders')->where('id', $o->id)->value('status'), ['PENDING_PAY', 'TRANSFER_REVIEW'], true)) {
                throw new MarketException($e->errorCode, '订单还没有取消，仍然可以付款；用的优惠券和报价继续为这张单保留。请稍后再试一次', $e->status, $e->data);
            }
            throw $e;
        }

        return Api::ok(['order_no' => $no, 'status' => $status]);
    }

    /** 安装失败的行重试（同安装：企业管理员）。重做的是原来那次安装，目标和选项不变 */
    public function retryInstall(Request $r, InstallRecovery $recovery, string $no, int $lineNo): JsonResponse
    {
        Ctx::requireAdmin($r);
        $o = $this->own($r, $no);
        $l = DB::table('mkt_order_lines')->where('order_id', $o->id)->where('line_no', $lineNo)->first() ?? throw MarketException::orderNotFound();

        return Api::ok($recovery->retryLine($l, Ctx::userId($r), '企业点了重试安装'));
    }

    public function pay(Request $r, string $no): JsonResponse
    {
        Ctx::requireFinance($r);

        return Api::ok($this->orders->pay($this->own($r, $no)));
    }

    // ---------- 采购申请 ----------
    public function prIndex(Request $r): JsonResponse
    {
        $q = DB::table('mkt_purchase_requests')->where('company_id', Ctx::companyId($r))->orderByDesc('id');
        if (! Ctx::isFinance($r) || $r->query('scope') === 'mine') {
            $q->where('user_id', Ctx::userId($r));
        }
        $r->filled('status') && $q->where('status', $r->query('status'));

        return Api::ok(Api::page($q, $r, fn ($p) => PurchaseRequests::shape($p)));
    }

    public function prStore(Request $r): JsonResponse
    {
        $b = $r->validate(['items' => 'required|array|min:1|max:20', 'items.*.sku_id' => 'required|integer|min:1', 'items.*.qty' => 'nullable|integer|min:1', 'items.*.bundle_options' => 'nullable|array',
            'purpose' => 'nullable|string|max:1000']);

        return Api::ok($this->prs->create(Ctx::companyId($r), Ctx::userId($r), $b['items'], $b['purpose'] ?? null));
    }

    public function prAct(Request $r, int $id, string $act): JsonResponse
    {
        $pr = DB::table('mkt_purchase_requests')->where('id', $id)->where('company_id', Ctx::companyId($r))->first() ?? throw MarketException::notFound('采购申请不存在');
        if ($act === 'cancel') {
            return Api::ok($this->prs->cancel($pr, Ctx::userId($r)));
        }
        Ctx::requireFinance($r);
        if ($act === 'reject') {
            return Api::ok($this->prs->reject($pr, Ctx::userId($r), (string) $r->validate(['note' => 'required|string|max:255'])['note']));
        }
        if ($act === 'checkout') {
            $this->pendingPr($r, $id);
            $in = ['items' => json_decode((string) $pr->items, true), 'purchase_request_id' => $id] + $r->validate(['target' => 'nullable|array', 'coupon_nos' => 'nullable|array|max:2']);

            return Api::ok($this->quoteWithToken($r, $in));
        }
        throw MarketException::validation(['action' => ['不支持的操作']]);
    }

    // ---------- 采购清单 ----------
    public function cartShow(Request $r): JsonResponse
    {
        return Api::ok($this->cart->items(Ctx::companyId($r), Ctx::userId($r)));
    }

    public function cartAdd(Request $r): JsonResponse
    {
        $b = $r->validate(['sku_id' => 'required|integer|min:1', 'qty' => 'nullable|integer|min:1', 'bundle_options' => 'nullable|array']);

        return Api::ok($this->cart->add(Ctx::companyId($r), Ctx::userId($r), (int) $b['sku_id'], (int) ($b['qty'] ?? 1), $b['bundle_options'] ?? null));
    }

    public function cartUpdate(Request $r, int $id): JsonResponse
    {
        return Api::ok($this->cart->update(Ctx::companyId($r), Ctx::userId($r), $id, $r->validate(['qty' => 'nullable|integer|min:1', 'selected' => 'nullable|boolean'])));
    }

    public function cartRemove(Request $r, int $id): JsonResponse
    {
        return Api::ok($this->cart->remove(Ctx::companyId($r), Ctx::userId($r), $id));
    }

    public function cartCheckout(Request $r): JsonResponse
    {
        $in = $this->cart->checkoutInput(Ctx::companyId($r), Ctx::userId($r)) + $r->validate(['target' => 'nullable|array', 'coupon_nos' => 'nullable|array|max:2']);
        $skipped = $in['skipped']; // 买不了的几件不拖累其他件：单独列出来，留在清单里

        return Api::ok($this->quoteWithToken($r, array_diff_key($in, ['skipped' => 1])) + ['skipped' => $skipped]);
    }

    private function quoteWithToken(Request $r, array $in): array
    {
        $q = $this->checkout->quote(Ctx::companyId($r), Ctx::userId($r), $in);
        $token = $q['can_submit'] && Ctx::isFinance($r) ? $this->checkout->issueToken(Ctx::companyId($r), Ctx::userId($r), $q) : null;

        return $q + ['submit_token' => $token, 'need_purchase_request' => ! Ctx::isFinance($r), 'coupon_options' => Ctx::isFinance($r) ? $this->checkout->couponOptions(Ctx::companyId($r), $q) : [],
            'pay_limits' => ['balance_minutes' => (int) config('market.trade.pay_timeout_minutes', 30), 'transfer_days' => (int) config('market.trade.transfer_keep_days', 7)]];
    }

    private function pendingPr(Request $r, int $id): void
    {
        $ok = DB::table('mkt_purchase_requests')->where('id', $id)->where('company_id', Ctx::companyId($r))->whereIn('status', ['PENDING', 'APPROVED'])->exists();
        if (! $ok) {
            throw MarketException::notFound('采购申请不存在或已处理');
        }
    }

    private function own(Request $r, string $no): object
    {
        return DB::table('mkt_orders')->where('order_no', $no)->where('company_id', Ctx::companyId($r))->first() ?? throw MarketException::orderNotFound();
    }
}
