<?php

namespace App\Modules\Core\Services;

use App\Modules\Core\Events\PartnerEvent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * W5（Y §4 遗留第 3 条）：已退出主体的违约金「执行后撤销」退回保证金后，自动发起「钱包退回企业余额」复核单（WALLET_REFUND）。
 *
 * 背景：billing 冲正（POST /penalties/{no}/reverse）把扣过的钱按原路退回——从保证金扣的退回 DEPOSIT 钱包的可用余额。
 * 主体还在册时这笔钱留在保证金里是对的（继续当保证金）；主体已全部退出时没有身份需要保证金了，
 * 退出结算的 DEPOSIT_REFUND 只退「冻结时的固定金额」，这笔事后退回的钱会一直卡在 DEPOSIT 钱包里。
 *
 * 做法：订阅 billing 回调转成的 billing.penalty_reversed（执行器路径和 billing 主动冲正都会回调；回调内容 PartnerOrders 已回查 billing 核对过），
 * 满足「退回到保证金类钱包 + 金额 > 0 + 主体已无在册身份且有 EXITED 身份」时，只建一张系统发起的 WALLET_REFUND 双人审核单
 * （requested_by = 0），并给平台发待办。XB2（RB2 P1-4）：系统发起的资金单要两位不同的资金审核岗成员先后批准才执行
 * （DualReview::approve 统一处理所有 requested_by = 0 的资金类单），不再是一个人批完就退。
 * 不直接调 billing（WalletRefunds::refund 在钱包没配双人时会直接退款，这里要求一律人工复核，所以不走它）。
 *
 * 幂等：审核单 target = wallet_refund / pnrev-exit:{billing 单号}；不论这张单是待审、已通过还是已驳回，同一笔冲正只发起一次
 * （事件重派、billing 重复回调都不会再建）。驳回后如需再退，平台在伙伴详情里手工发起。
 */
class ExitedPenaltyRefunds
{
    public const TARGET_TYPE = 'wallet_refund';

    public static function key(string $billingNo): string
    {
        return mb_substr('pnrev-exit:'.$billingNo, 0, 64);
    }

    public function handle(PartnerEvent $e): void
    {
        $p = (array) $e->payload;
        $pen = (array) ($p['penalty'] ?? []);
        $this->onReversed((string) ($p['order_no'] ?? ''), $pen, isset($p['company_id']) ? (int) $p['company_id'] : null);
    }

    /** @return int|null 新建或已有的审核单 id；不需要发起时 null */
    public function onReversed(string $billingNo, array $pen, ?int $companyId = null): ?int
    {
        if ($billingNo === '' || strtoupper((string) ($pen['status'] ?? 'REVERSED')) !== 'REVERSED') {
            return null;
        }
        $amount = (int) ($pen['reversed_typed_cents'] ?? 0);
        $wallet = strtoupper((string) ($pen['reversed_wallet_code'] ?? ''));
        if ($amount <= 0 || $wallet === '' || ! in_array($wallet, $this->depositWallets(), true)) {
            return null; // 只处理退回到保证金类钱包的；现金原路退回现金，预存款由退出结算 / sweepExitedPrepaid 处理
        }
        $key = self::key($billingNo);
        $existing = DB::table('pt_admin_requests')->where('action', 'WALLET_REFUND')->where('target_type', self::TARGET_TYPE)->where('target_id', $key)->orderByDesc('id')->value('id');
        if ($existing !== null) {
            return (int) $existing;
        }
        // 主体：优先按本地违约账单（ps_penalty_bills.billing_no）找，找不到再按企业找
        $bill = DB::table('ps_penalty_bills')->where('billing_no', $billingNo)->first(['subject_id', 'company_id', 'bill_no']);
        $cid = (int) ($bill->company_id ?? $companyId ?? 0);
        $sid = (int) ($bill->subject_id ?? ($cid > 0 ? DB::table('pt_subjects')->where('company_id', $cid)->value('id') : 0));
        if ($cid <= 0 || $sid <= 0 || ! $this->subjectExited($sid)) {
            return null;
        }
        $billNo = (string) ($bill->bill_no ?? $billingNo);
        $reason = '已退出伙伴的违约账单 '.$billNo.' 撤销退回保证金，转入企业余额';
        $payload = [
            'op' => 'refund-to-cash', 'company_id' => $cid, 'wallet_code' => $wallet, 'amount_cents' => $amount,
            'idempotency_key' => $key, 'reason' => $reason,
            // 主体已全部退出：应缴额已无意义，带 EXIT 让 billing 跳过 EXCESS_ONLY（billing 对 EXIT 一律要求双人）；审核通过执行前会再核一次
            'reason_code' => 'EXIT', 'subject_id' => $sid, 'source' => 'penalty_reversed', 'billing_no' => $billingNo,
        ];
        $reqId = DualReview::system('WALLET_REFUND', self::TARGET_TYPE, $key, $payload, '钱包退回企业余额待复核：'.$reason);
        app(Notifier::class)->todo('WALLET_REFUND_REVIEW', 0, null, '待复核：'.$reason.'（'.number_format($amount / 100, 2).' 元）', 'platform-manage_partner-reviews', null, 'wallet-refund:'.$key);
        Log::info('partner.exited_penalty_refund_requested', ['billing_no' => $billingNo, 'subject_id' => $sid, 'amount' => $amount, 'request_id' => $reqId]);

        return $reqId;
    }

    /** 主体已退出 = 没有任何在册身份（live_key 为空）且至少有一个 EXITED 身份 */
    public function subjectExited(int $subjectId): bool
    {
        return ! DB::table('pt_memberships')->where('subject_id', $subjectId)->whereNotNull('live_key')->exists()
            && DB::table('pt_memberships')->where('subject_id', $subjectId)->where('status', 'EXITED')->exists();
    }

    /** 保证金类钱包：全局配置的保证金钱包 + 各套餐自定义的保证金钱包编码 */
    private function depositWallets(): array
    {
        $codes = [strtoupper((string) config('partner.lifecycle.deposit_wallet', 'DEPOSIT'))];
        foreach (DB::table('pt_plans')->whereNotNull('deposit_wallet_code')->distinct()->pluck('deposit_wallet_code') as $c) {
            $codes[] = strtoupper((string) $c);
        }
        $prepaid = strtoupper((string) config('partner.lifecycle.prepaid_wallet', 'PREPAID'));

        return array_values(array_diff(array_unique(array_filter($codes)), [$prepaid]));
    }
}
