<?php

namespace App\Modules\Commission\Http\Controllers;

use App\Http\Middleware\PartnerContext;
use App\Modules\Core\Services\BillingClient;
use App\Modules\Core\Services\WalletRefunds;
use App\Support\Api;
use App\Support\AuditLogger;
use App\Support\PartnerException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * 伙伴端「推广收益」（product/20 V6；N1 概览页也用 overview）：/api/v1/partner/commission/*（gateway.token + partner.context）。
 *   GET  overview                本月预估 / 待结算 / 已结算 / 欠款 / 推广收益钱包余额
 *   GET  items                   佣金明细（分页，可按状态 / 收入类型 / 账单 / 日期筛）
 *   GET  statements              月度账单
 *   GET  statements/{id}         账单详情（含明细）
 *   POST withdraw {amount_cents} 推广收益提现到企业现金余额：走现有流程（Core WalletRefunds → 平台双审单 WALLET_REFUND → billing refund-to-cash）
 * 主体只从网关上下文推导（企业主体，或自然人主体），不收前端传的主体 id。数据在 billing，经伙伴专用口令取。
 * 看：团队任一角色（超管视为全部）；提现：超管 / 伙伴事务管理员 / 财务。
 */
final class PartnerController
{
    public function __construct(private readonly BillingClient $billing) {}

    /** @return array{0:int, 1:?int} [主体 id, 主体企业 id（自然人为 null）] */
    private function subject(Request $r, bool $money = false): array
    {
        if (! config('commission.enabled', true)) {
            throw PartnerException::featureDisabled('commission');
        }
        $s = $r->attributes->get('partner_subject');
        if (is_array($s)) {
            $money ? PartnerContext::requireStaff($r, 'PARTNER_ADMIN', 'FINANCE') : PartnerContext::requireStaff($r);

            return [(int) $s['id'], (int) $r->attributes->get('company_id', 0) ?: null];
        }
        $p = $r->attributes->get('partner_person');
        if (is_array($p) && ! $money) {
            return [(int) $p['id'], null];
        }
        throw PartnerException::notFound();
    }

    private function get(string $path, array $query = []): array
    {
        $q = array_filter($query, fn ($v) => $v !== null && $v !== '');

        return $this->billing->send('GET', '/commission/subjects/'.$path.($q !== [] ? '?'.http_build_query($q) : ''), 0);
    }

    public function overview(Request $r): JsonResponse
    {
        [$sid, $cid] = $this->subject($r);

        return Api::ok($this->get($sid.'/overview', ['company_id' => $cid]) + ['can_withdraw' => $cid !== null && $this->canMoney($r)]);
    }

    public function items(Request $r): JsonResponse
    {
        [$sid] = $this->subject($r);
        $in = $r->validate([
            'status' => 'sometimes|nullable|string|max:16', 'revenue_type' => 'sometimes|nullable|string|max:24', 'statement_id' => 'sometimes|nullable|integer|min:1',
            'from' => 'sometimes|nullable|date', 'to' => 'sometimes|nullable|date', 'page' => 'sometimes|integer|min:1', 'page_size' => 'sometimes|integer|min:1|max:100',
        ]);

        return Api::ok($this->get($sid.'/items', $in));
    }

    public function statements(Request $r): JsonResponse
    {
        [$sid] = $this->subject($r);
        $in = $r->validate(['page' => 'sometimes|integer|min:1', 'page_size' => 'sometimes|integer|min:1|max:100']);

        return Api::ok($this->get($sid.'/statements', $in));
    }

    public function statement(Request $r, int $id): JsonResponse
    {
        [$sid] = $this->subject($r);

        return Api::ok($this->get($sid.'/statements/'.$id));
    }

    public function withdraw(Request $r, WalletRefunds $refunds, AuditLogger $audit): JsonResponse
    {
        [$sid, $cid] = $this->subject($r, true);
        if ($cid === null) {
            throw PartnerException::notFound();
        }
        $in = $r->validate(['amount_cents' => 'required|integer|min:1', 'idempotency_key' => 'sometimes|nullable|string|max:64']);
        $code = (string) config('commission.wallet_code', 'PROMO_EARNINGS');
        $amount = (int) $in['amount_cents'];
        $key = 'commission-withdraw:'.$sid.':'.($in['idempotency_key'] ?? Str::uuid()->toString());
        // R18：提现申请要先占住额度。同一主体的申请排队（锁主体行），可用 = billing 钱包可用 − 还没处理完的提现（待复核单 + 补偿队列），
        // 不够就不让建单。真正扣钱在复核通过时由 billing 在钱包锁里再核一次余额，不够就失败，不会超付。
        [$res, $available, $pending] = DB::transaction(function () use ($sid, $cid, $code, $amount, $key, $refunds): array {
            DB::table('pt_subjects')->where('id', $sid)->lockForUpdate()->first();
            $wallets = $this->billing->typedWallets($cid);
            $available = (int) ($wallets[$code]['available_cents'] ?? 0);
            $pending = WalletRefunds::pendingCents($cid, $code, $key);
            if ($amount > $available - $pending) {
                throw new PartnerException('INSUFFICIENT_BALANCE', $pending > 0 ? '推广收益余额不足：还有 '.number_format($pending / 100, 2).' 元的提现在等平台复核' : '推广收益余额不足', 402,
                    ['available_cents' => $available, 'pending_cents' => $pending, 'withdrawable_cents' => max(0, $available - $pending)]);
            }

            return [$refunds->refund($cid, $code, $amount, $key, '推广收益提现到企业余额（伙伴主体 '.$sid.'）', $sid), $available, $pending];
        });
        $audit->log($r, 'commission.withdraw_requested', 'subject', $sid, ['available_cents' => $available, 'pending_cents' => $pending], ['amount_cents' => $amount, 'result' => $res['status'] ?? null]);

        return Api::ok(['status' => $res['status'] ?? 'UNKNOWN', 'admin_request_id' => $res['admin_request_id'] ?? null, 'amount_cents' => (int) $in['amount_cents']]);
    }

    private function canMoney(Request $r): bool
    {
        $have = (array) $r->attributes->get('partner_staff_roles', []);

        return array_intersect(['SUPER_ADMIN', 'PARTNER_ADMIN', 'FINANCE'], $have) !== [];
    }
}
