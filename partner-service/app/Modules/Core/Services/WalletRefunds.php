<?php

namespace App\Modules\Core\Services;

use App\Support\PartnerException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * X1 复核修复：订单里「入账到钱包」那几行（保证金 / 预存款）的退回（R2 P1-6 / P1-7 / P1-8）。
 *
 * billing 的订单退款（refundOrder）只退平台收入那部分；保证金 / 预存款行的钱进了类型化钱包，要另外走钱包操作退到企业现金余额（D10）：
 *   - 保证金（DEPOSIT）：refund-to-cash。钱包规则 EXCESS_ONLY（只退超出应缴的部分），所以先把最新应缴额推给 billing；
 *     钱包配置了双人（种子：WITHDRAW）时 billing 回 DUAL_REVIEW_REQUIRED → 转平台双人审核单 WALLET_REFUND，审核人即 billing 的 approver。
 *   - 预存款（PREPAID）：伙伴期内只存不出（D1）。只有主体已经没有任何在册身份（申请被驳回 / 撤回、全部退出）时才 transfer-to-cash；
 *     否则留在预存款里（仍是伙伴自己的钱，可付年费），返回 KEPT。
 * 幂等：调用方给固定的幂等键；billing 按键去重。billing 不可用 → 进 pt_outbox（WALLET_REFUND）重试。
 */
class WalletRefunds
{
    public function __construct(private readonly BillingClient $billing) {}

    /** @return array{status:string, op?:string, admin_request_id?:int, billing?:array<string,mixed>, error?:string} */
    public function refund(int $companyId, string $walletCode, int $amount, string $key, string $reason, ?int $subjectId = null): array
    {
        if ($amount <= 0 || $companyId <= 0) {
            return ['status' => 'SKIPPED'];
        }
        $walletCode = strtoupper($walletCode);
        $prepaid = strtoupper((string) config('partner.lifecycle.prepaid_wallet', 'PREPAID'));
        $subjectId ??= (int) (DB::table('pt_subjects')->where('company_id', $companyId)->value('id') ?? 0);
        $op = $walletCode === $prepaid ? 'transfer-to-cash' : 'refund-to-cash';
        if ($op === 'transfer-to-cash' && $subjectId > 0 && DB::table('pt_memberships')->where('subject_id', $subjectId)->whereNotNull('live_key')->exists()) {
            return ['status' => 'KEPT', 'op' => $op];
        }
        if ($op === 'refund-to-cash' && $subjectId > 0) {
            // 应缴额先对齐（被驳回 / 撤销的身份不再计入），否则 EXCESS_ONLY 按旧应缴额拦
            try {
                app(DepositMonitor::class)->checkSubject($subjectId);
            } catch (Throwable $e) {
                Log::info('partner.wallet_refund_requirement_push_failed', ['subject_id' => $subjectId, 'error' => $e->getMessage()]);
            }
        }

        return $this->attempt($op, $companyId, $walletCode, $amount, $key, $reason, null);
    }

    /**
     * 这家企业这个钱包还没处理完的退回 / 提现（待复核的 WALLET_REFUND 单 + 补偿队列里没投递成功的），用来在新申请时先占住额度（R18）。
     * $exceptKey：同一个幂等键的重放不算两次。
     */
    public static function pendingCents(int $companyId, string $walletCode, ?string $exceptKey = null): int
    {
        $sum = 0;
        $rows = DB::table('pt_admin_requests')->where('action', 'WALLET_REFUND')->where('status', 'PENDING')->pluck('payload')
            ->merge(DB::table('pt_outbox')->where('kind', 'WALLET_REFUND')->where('status', 'PENDING')->pluck('payload'));
        foreach ($rows as $raw) {
            $p = is_array($raw) ? $raw : (array) json_decode((string) $raw, true);
            if ((int) ($p['company_id'] ?? 0) === $companyId && strtoupper((string) ($p['wallet_code'] ?? '')) === strtoupper($walletCode)
                && ($exceptKey === null || ! str_starts_with((string) ($p['idempotency_key'] ?? ''), $exceptKey))) {
                $sum += max(0, (int) ($p['amount_cents'] ?? 0));
            }
        }

        return $sum;
    }

    /** 双人审核单 WALLET_REFUND 通过后执行（CoreServiceProvider 注册）；approver = 审核人 */
    public function approve(array $p, int $approverId): array
    {
        $body = [
            'wallet_code' => (string) $p['wallet_code'], 'amount_cents' => (int) $p['amount_cents'], 'idempotency_key' => (string) $p['idempotency_key'],
            'operator_id' => (int) config('partner.system_operator_id', 1), 'approver_id' => $approverId, 'reason' => (string) $p['reason'].'（双人复核）',
        ];
        // W5：已退出主体的违约金撤销退回（ExitedPenaltyRefunds）带 reason_code=EXIT，让 billing 跳过 EXCESS_ONLY。
        // 发起到审核之间主体可能重新入驻：执行前再核一次，已有在册身份就不带 EXIT（按 EXCESS_ONLY 只退超出应缴的部分）
        if (($p['reason_code'] ?? null) === 'EXIT' && (string) $p['op'] === 'refund-to-cash'
            && app(ExitedPenaltyRefunds::class)->subjectExited((int) ($p['subject_id'] ?? 0))) {
            $body['reason_code'] = 'EXIT';
        }
        $res = $this->billing->typedWalletOp((string) $p['op'], (int) $p['company_id'], $body);
        app(Notifier::class)->resolveTodo('wallet-refund:'.$p['idempotency_key']);

        return ['refund' => $res, 'approver_id' => $approverId];
    }

    /** 补偿队列重放 */
    public function retry(array $p): void
    {
        $r = $this->attempt((string) $p['op'], (int) $p['company_id'], (string) $p['wallet_code'], (int) $p['amount_cents'], (string) $p['idempotency_key'], (string) $p['reason'], null, false);
        if ($r['status'] === 'QUEUED') {
            throw new \RuntimeException('钱包退回仍失败：'.($r['error'] ?? ''));
        }
    }

    private function attempt(string $op, int $cid, string $wallet, int $amount, string $key, string $reason, ?int $approver, bool $enqueue = true): array
    {
        $body = ['wallet_code' => $wallet, 'amount_cents' => $amount, 'idempotency_key' => $key, 'operator_id' => (int) config('partner.system_operator_id', 1), 'reason' => $reason];
        try {
            return ['status' => 'DONE', 'op' => $op, 'billing' => $this->billing->typedWalletOp($op, $cid, $body + ($approver ? ['approver_id' => $approver] : []))];
        } catch (PartnerException $e) {
            if ($e->errorCode === 'DUAL_REVIEW_REQUIRED') {
                $payload = ['op' => $op, 'company_id' => $cid, 'wallet_code' => $wallet, 'amount_cents' => $amount, 'idempotency_key' => $key, 'reason' => $reason];
                $reqId = DualReview::system('WALLET_REFUND', 'wallet_refund', mb_substr($key, 0, 64), $payload, '钱包退回企业余额待复核：'.$reason);
                app(Notifier::class)->todo('WALLET_REFUND_REVIEW', 0, null, '待复核：'.$reason.'（'.number_format($amount / 100, 2).' 元）', 'platform-manage_partner-reviews', null, 'wallet-refund:'.$key);

                return ['status' => 'REVIEW', 'op' => $op, 'admin_request_id' => $reqId];
            }
            $can = (int) ($e->data['refundable_cents'] ?? 0);
            if ($e->errorCode === 'WALLET_RULE_VIOLATION' && $can > 0 && $can < $amount && ! str_ends_with($key, ':cap')) {
                // 只能退超出应缴的部分：按可退额退（新键，原键在 billing 没用过）
                return $this->attempt($op, $cid, $wallet, $can, $key.':cap', $reason, $approver, $enqueue) + ['capped_from_cents' => $amount];
            }
            if ($e->status >= 500 || $e->errorCode === 'UPSTREAM_UNAVAILABLE') {
                if ($enqueue) {
                    app(Outbox::class)->enqueue('WALLET_REFUND', 'wallet-refund:'.$key, ['op' => $op, 'company_id' => $cid, 'wallet_code' => $wallet, 'amount_cents' => $amount, 'idempotency_key' => $key, 'reason' => $reason]);
                }

                return ['status' => 'QUEUED', 'op' => $op, 'error' => $e->getMessage()];
            }
            // 业务拒绝（余额已被扣罚等）：不再自动重试，给平台待办人工处理
            Log::warning('partner.wallet_refund_rejected', ['company_id' => $cid, 'wallet' => $wallet, 'amount' => $amount, 'code' => $e->errorCode]);
            app(Notifier::class)->todo('WALLET_REFUND_FAILED', 0, null, '钱包退回失败需人工处理：'.$reason.'（'.$e->errorCode.'）', 'platform-manage_partner-list', null, 'wallet-refund-failed:'.$key);

            return ['status' => 'FAILED', 'op' => $op, 'error' => $e->errorCode];
        } catch (Throwable $e) {
            if ($enqueue) {
                app(Outbox::class)->enqueue('WALLET_REFUND', 'wallet-refund:'.$key, ['op' => $op, 'company_id' => $cid, 'wallet_code' => $wallet, 'amount_cents' => $amount, 'idempotency_key' => $key, 'reason' => $reason]);
            }

            return ['status' => 'QUEUED', 'op' => $op, 'error' => $e->getMessage()];
        }
    }
}
