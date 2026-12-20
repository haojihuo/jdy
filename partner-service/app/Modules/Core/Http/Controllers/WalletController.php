<?php

namespace App\Modules\Core\Http\Controllers;

use App\Modules\Core\Services\BillingClient;
use App\Modules\Core\Services\DepositMonitor;
use App\Modules\Core\Services\PartnerOrders;
use App\Support\Api;
use App\Support\PartnerException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * 伙伴钱包视图（读 billing typed-wallets，契约 H3）+ 充值下单（WALLET_TOPUP，H1）。
 * 只有超管、伙伴事务管理员、财务能看（P6 B.3.1）。付款在费用中心收银台。
 */
class WalletController extends CoreController
{
    public function __construct(private readonly BillingClient $billing, private readonly DepositMonitor $deposits, private readonly PartnerOrders $orders) {}

    public function index(Request $request): JsonResponse
    {
        $subject = $this->subject($request);
        $this->staff($request, 'PARTNER_ADMIN', 'FINANCE');
        $wallets = [];
        $error = null;
        try {
            $wallets = array_values($this->billing->typedWallets($this->cid($request)));
        } catch (PartnerException $e) {
            $error = $e->errorCode;
        }

        $required = $this->deposits->requiredCents((int) $subject['id']);
        $prepaid = (string) config('partner.lifecycle.prepaid_wallet');
        $deposit = (string) config('partner.lifecycle.deposit_wallet');
        // J 前端形状（items）；wallets 保留 billing 原样
        $items = [];
        foreach ([$prepaid => ['预存款', 'PREPAID'], $deposit => ['保证金', 'DEPOSIT']] as $code => [$name, $nature]) {
            $w = collect($wallets)->firstWhere('wallet_code', $code) ?? [];
            $avail = (int) ($w['available_cents'] ?? 0);
            $items[] = [
                'code' => $code, 'name' => (string) ($w['name'] ?? $name), 'nature' => (string) ($w['nature'] ?? $nature),
                'available_cents' => $avail, 'gift_cents' => (int) ($w['gift_cents'] ?? 0), 'frozen_cents' => (int) ($w['frozen_cents'] ?? 0),
                'required_cents' => $code === $deposit ? $required : 0,
                'arrears_cents' => $code === $deposit ? max(0, $required - $avail) : 0,
                'can_recharge' => true,
                // 12 §8.1：预存款单次充值 ≥ 1000 元；billing 的钱包类型配置若带了就用 billing 的
                'min_recharge_cents' => (int) ($w['min_recharge_cents'] ?? ($code === $prepaid ? 100000 : 1)),
                'max_recharge_cents' => isset($w['max_recharge_cents']) ? (int) $w['max_recharge_cents'] : null,
                'hold_until' => $w['hold_until'] ?? null,
            ];
        }

        return Api::ok([
            'items' => $items,
            'wallets' => $wallets,
            'deposit_required_cents' => $this->deposits->requiredCents((int) $subject['id']),
            'billing_error' => $error,
            'pay_link' => 'plan-center?tab=wallet',
        ]);
    }

    public function topup(Request $request, string $code): JsonResponse
    {
        $this->subject($request);
        $this->staff($request, 'FINANCE');
        $code = strtoupper($code);
        if (! in_array($code, [(string) config('partner.lifecycle.prepaid_wallet'), (string) config('partner.lifecycle.deposit_wallet')], true)) {
            throw PartnerException::validation(['code' => ['不支持的钱包类型']]);
        }
        $data = $request->validate(['amount_cents' => 'required|integer|min:1|max:100000000000', 'request_id' => 'nullable|string|max:40', 'purpose' => 'nullable|string|in:RECHARGE,SHORTFALL']);
        if ($code === (string) config('partner.lifecycle.prepaid_wallet') && ($data['purpose'] ?? 'RECHARGE') === 'RECHARGE' && (int) $data['amount_cents'] < 100000) {
            throw PartnerException::validation(['amount_cents' => ['预存款单次充值不少于 1000 元']]);
        }
        $requestNo = 'PTW-'.$this->cid($request).'-'.($data['request_id'] ?? Str::ulid()->toBase32());
        $res = $this->orders->create($requestNo, $this->cid($request), 'WALLET_TOPUP', null, PartnerOrders::REF_TOPUP, $code, (int) $data['amount_cents'],
            [['kind' => $code, 'amount_cents' => (int) $data['amount_cents'], 'target_wallet_type' => $code]], $code === 'DEPOSIT' ? '伙伴保证金充值' : '伙伴预存款充值', $this->uid($request), $code);

        return Api::ok($res + ['pay_link' => 'plan-center?tab=orders&no='.$res['order_no']]);
    }

    /**
     * 违约账单：以 E 的 ps_penalty_bills 为主（bill_no = PB 开头，申诉入口用它），billing 应收里的 PENALTY 条目按 order_no 合并进来（K 包对齐）。
     * billing 不可用时仍返回 E 的账单 + billing_error，不报错。
     */
    public function penalties(Request $request): JsonResponse
    {
        $s = $this->subject($request);
        $this->staff($request, 'PARTNER_ADMIN', 'FINANCE');

        return Api::ok(app(\App\Modules\Core\Services\PenaltyBillsView::class)->forSubject((int) $s['id'], $this->cid($request)));
    }
}
