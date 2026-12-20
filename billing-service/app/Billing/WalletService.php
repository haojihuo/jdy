<?php

namespace App\Billing;

use App\Billing\Support\Accounts;
use App\Billing\Support\BillingException;
use App\Billing\Support\Ids;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * 钱包：复式记账（§6）。每笔资金变动一条 wallet_txns + 至少两条 wallet_entries（借贷相等）。
 * wallets 表的余额是缓存，和流水在同一个事务里改；billing:reconcile 每天拿流水重算对一遍。
 *
 * 并发：所有改钱的路径都先 SELECT ... FOR UPDATE 锁这家企业的钱包行（lockedQuery），同一钱包上的扣款串行执行，
 * 扣完任何一个企业科目为负就整笔回滚（抛 INSUFFICIENT_BALANCE），所以两笔同时扣不可能把余额扣成负数。
 * 幂等：wallet_txns.idempotency_key 唯一，同一个键第二次进来直接返回第一次的流水号，不再记账。
 */
class WalletService
{
    public function ensure(int $companyId): void
    {
        if (! DB::table('wallets')->where('company_id', $companyId)->exists()) {
            DB::table('wallets')->insertOrIgnore([
                'company_id' => $companyId, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    /** 锁钱包行的查询（单独拿出来，测试里可以断言它确实带了 FOR UPDATE） */
    public function lockedQuery(int $companyId): Builder
    {
        return DB::table('wallets')->where('company_id', $companyId)->lockForUpdate();
    }

    /** 锁住并返回钱包行。必须在事务里调用。 */
    public function lock(int $companyId): object
    {
        if (DB::transactionLevel() === 0) {
            throw new InvalidArgumentException('wallet lock requires a transaction');
        }
        $this->ensure($companyId);

        return $this->lockedQuery($companyId)->first();
    }

    public function get(int $companyId): object
    {
        $this->ensure($companyId);

        return DB::table('wallets')->where('company_id', $companyId)->first();
    }

    /**
     * 记一笔账。调用方负责开事务；这里会锁钱包行。
     *
     * 腿的第 4 个元素是类型化钱包编码（只有 TYPED_* 科目要带，合作伙伴体系 product/13 H3）。锁顺序固定：
     * 先锁主钱包行，再按编码顺序锁类型化钱包行 —— 所有改钱路径都走这里，所以保证金扣罚和余额扣款同时发生时
     * 在主钱包行上串行，任何一个企业科目（主钱包或类型化钱包）扣成负数就整笔回滚。
     *
     * @param  list<array{0:string,1:string,2:int,3?:string|null}>  $legs  [科目, 'D'|'C', 金额（分，>0）, 钱包类型编码?]
     * @return array{txn_no:string, duplicate:bool}
     */
    public function post(int $companyId, string $bizType, ?string $bizNo, string $idempotencyKey, array $legs, string $memo = '', int $operator = 0): array
    {
        $wallet = $this->lock($companyId);

        $existing = DB::table('wallet_txns')->where('idempotency_key', $idempotencyKey)->first();
        if ($existing !== null) {
            return ['txn_no' => (string) $existing->txn_no, 'duplicate' => true];
        }

        $debit = 0;
        $credit = 0;
        $delta = ['cash_cents' => 0, 'gift_cents' => 0, 'frozen_cents' => 0];
        /** @var array<string, array<string, int>> $typedDelta */
        $typedDelta = [];
        $legs = array_values(array_filter($legs, static fn ($l) => (int) $l[2] !== 0));
        foreach ($legs as $leg) {
            [$account, $dir, $amount] = $leg;
            $code = $leg[3] ?? null;
            if (! in_array($account, Accounts::ALL, true) || ! in_array($dir, ['D', 'C'], true) || $amount < 0) {
                throw new InvalidArgumentException('bad ledger leg');
            }
            $isTyped = isset(Accounts::TYPED[$account]);
            if ($isTyped !== ($code !== null && $code !== '')) {
                // 类型化科目必须带钱包编码，其他科目不能带
                throw new InvalidArgumentException('bad ledger leg wallet code');
            }
            $dir === 'D' ? $debit += $amount : $credit += $amount;
            if (isset(Accounts::COMPANY[$account])) {
                $delta[Accounts::COMPANY[$account]] += $dir === 'C' ? $amount : -$amount;
            }
            if ($isTyped) {
                $typedDelta[$code] ??= ['available_cents' => 0, 'gift_cents' => 0, 'frozen_cents' => 0];
                $typedDelta[$code][Accounts::TYPED[$account]] += $dir === 'C' ? $amount : -$amount;
            }
        }
        if ($debit !== $credit || $debit === 0) {
            throw new InvalidArgumentException('ledger not balanced');
        }

        $after = [];
        foreach ($delta as $col => $d) {
            $after[$col] = (int) $wallet->{$col} + $d;
        }
        if ($after['cash_cents'] < 0 || $after['gift_cents'] < 0 || $after['frozen_cents'] < 0) {
            $need = 0;
            foreach (['cash_cents', 'gift_cents'] as $c) {
                $need += max(0, -$delta[$c]);
            }
            throw BillingException::insufficientBalance($need, (int) $wallet->cash_cents + (int) $wallet->gift_cents);
        }

        // 类型化钱包：在主钱包锁之后按编码顺序锁，算出新余额，不许为负
        ksort($typedDelta);
        $typedAfter = [];
        foreach ($typedDelta as $code => $d) {
            $tw = $this->lockTyped($companyId, (string) $code);
            $row = [];
            foreach ($d as $col => $v) {
                $row[$col] = (int) $tw->{$col} + $v;
            }
            if ($row['available_cents'] < 0 || $row['gift_cents'] < 0 || $row['frozen_cents'] < 0) {
                throw new BillingException('INSUFFICIENT_BALANCE', '余额不足', 402, [
                    'need_cents' => max(0, -$d['available_cents']) + max(0, -$d['gift_cents']) + max(0, -$d['frozen_cents']),
                    'balance_cents' => (int) $tw->available_cents + (int) $tw->gift_cents,
                    'wallet_code' => (string) $code,
                ]);
            }
            $typedAfter[(int) $tw->id] = $row;
        }

        $txnNo = Ids::make('TX');
        $now = now();
        DB::table('wallet_txns')->insert([
            'txn_no' => $txnNo,
            'company_id' => $companyId,
            'biz_type' => $bizType,
            'biz_no' => $bizNo,
            'idempotency_key' => $idempotencyKey,
            'amount_cents' => $debit,
            'memo' => mb_substr($memo, 0, 255),
            'operator_user_id' => $operator,
            'created_at' => $now,
        ]);
        foreach ($legs as $leg) {
            $entry = [
                'txn_no' => $txnNo,
                'company_id' => $companyId,
                'account' => $leg[0],
                'direction' => $leg[1],
                'amount_cents' => $leg[2],
                'biz_type' => $bizType,
                'created_at' => $now,
            ];
            if (isset(Accounts::TYPED[$leg[0]])) {
                $entry['wallet_code'] = $leg[3];
            }
            DB::table('wallet_entries')->insert($entry);
        }
        DB::table('wallets')->where('id', $wallet->id)->update($after + ['updated_at' => $now]);
        foreach ($typedAfter as $id => $row) {
            DB::table('typed_wallets')->where('id', $id)->update($row + ['updated_at' => $now]);
        }
        // 赠送金花掉（或调减）的部分从带有效期的批次里按先到期先用扣掉，保证「批次剩余合计 ≤ 赠送金余额」
        if ($delta['gift_cents'] < 0 && $bizType !== 'GIFT_EXPIRE') {
            $this->consumeGiftLots($companyId, -$delta['gift_cents']);
        }

        return ['txn_no' => $txnNo, 'duplicate' => false];
    }

    /** 类型化钱包账户行（没有就建一行，靠 (company_id, wallet_code) 唯一兜底） */
    public function ensureTyped(int $companyId, string $code): void
    {
        if (! DB::table('typed_wallets')->where('company_id', $companyId)->where('wallet_code', $code)->exists()) {
            DB::table('typed_wallets')->insertOrIgnore([
                'company_id' => $companyId, 'wallet_code' => $code, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    /** 锁类型化钱包行。必须在事务里、并且已经锁了主钱包行之后调用（post 里保证顺序）。 */
    public function lockTyped(int $companyId, string $code): object
    {
        if (DB::transactionLevel() === 0) {
            throw new InvalidArgumentException('wallet lock requires a transaction');
        }
        $this->ensureTyped($companyId, $code);

        return DB::table('typed_wallets')->where('company_id', $companyId)->where('wallet_code', $code)->lockForUpdate()->first();
    }

    /**
     * 按企业 + 钱包类型重算类型化钱包余额（贷 − 借）。
     *
     * @return array<string, array{available_cents:int, gift_cents:int, frozen_cents:int}>
     */
    public function recomputeTyped(int $companyId): array
    {
        $out = [];
        $rows = DB::table('wallet_entries')->where('company_id', $companyId)->whereNotNull('wallet_code')
            ->whereIn('account', array_keys(Accounts::TYPED))
            ->select('wallet_code', 'account', 'direction', DB::raw('SUM(amount_cents) as s'))
            ->groupBy('wallet_code', 'account', 'direction')->get();
        foreach ($rows as $r) {
            $out[$r->wallet_code] ??= ['available_cents' => 0, 'gift_cents' => 0, 'frozen_cents' => 0];
            $out[$r->wallet_code][Accounts::TYPED[$r->account]] += $r->direction === 'C' ? (int) $r->s : -(int) $r->s;
        }

        return $out;
    }

    // ---------------- 赠送金有效期（复核 P2-2） ----------------
    // 钱包里的赠送金是一个数；带有效期的部分另记在 gift_lots（批次）里，没有批次的部分永不过期。
    // 花赠送金时先扣快到期的批次；过期没花完的，记一笔 GIFT_EXPIRE（借 企业赠送金 贷 调账）扣回，对账照样平。

    /** 记一批带有效期的赠送金（调用方在同一个事务里刚把这笔钱记进了赠送金） */
    public function addGiftLot(int $companyId, string $sourceNo, int $amount, mixed $expiresAt): void
    {
        if ($amount <= 0 || $expiresAt === null) {
            return;
        }
        DB::table('gift_lots')->insert([
            'company_id' => $companyId, 'source_no' => $sourceNo, 'amount_cents' => $amount, 'remaining_cents' => $amount,
            'expires_at' => \Illuminate\Support\Carbon::parse($expiresAt), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function consumeGiftLots(int $companyId, int $amount): void
    {
        $lots = DB::table('gift_lots')->where('company_id', $companyId)->whereNull('expired_at')->where('remaining_cents', '>', 0)
            ->orderBy('expires_at')->orderBy('id')->lockForUpdate()->get();
        foreach ($lots as $lot) {
            if ($amount <= 0) {
                break;
            }
            $take = min($amount, (int) $lot->remaining_cents);
            DB::table('gift_lots')->where('id', $lot->id)->update(['remaining_cents' => (int) $lot->remaining_cents - $take, 'updated_at' => now()]);
            $amount -= $take;
        }
    }

    /**
     * 把这家企业已过期批次的剩余赠送金扣回。必须在事务里调用（会锁钱包行）。返回扣回的分数。
     * 幂等：批次标了 expired_at 就不会再扣；流水的幂等键带批次号。
     */
    public function expireGifts(int $companyId): int
    {
        $wallet = $this->lock($companyId);
        $lots = DB::table('gift_lots')->where('company_id', $companyId)->whereNull('expired_at')->where('expires_at', '<=', now())
            ->orderBy('id')->lockForUpdate()->get();
        if ($lots->isEmpty()) {
            return 0;
        }
        $sum = (int) $lots->sum('remaining_cents');
        // 理论上批次剩余合计 ≤ 赠送金余额；万一不是（比如历史数据），最多扣到 0，不让余额变负
        $take = min($sum, (int) $wallet->gift_cents);
        $txnNo = null;
        if ($take > 0) {
            $r = $this->post($companyId, 'GIFT_EXPIRE', null, 'gift-expire:'.$companyId.':'.$lots->pluck('id')->implode(','), [
                [Accounts::GIFT, 'D', $take],
                [Accounts::ADJUSTMENT, 'C', $take],
            ], '赠送金过期');
            $txnNo = $r['txn_no'];
        }
        DB::table('gift_lots')->whereIn('id', $lots->pluck('id')->all())->update([
            'remaining_cents' => 0, 'expired_at' => now(), 'expire_txn_no' => $txnNo, 'updated_at' => now(),
        ]);

        return $take;
    }

    /** billing:settle：处理所有到期的批次 */
    public function expireDueGifts(int $limit = 500): int
    {
        $ids = DB::table('gift_lots')->whereNull('expired_at')->where('expires_at', '<=', now())
            ->distinct()->limit($limit)->pluck('company_id');
        $n = 0;
        foreach ($ids as $cid) {
            $n += DB::transaction(fn () => $this->expireGifts((int) $cid));
        }

        return $n;
    }

    /**
     * 余额支付：先赠送金（use_gift=true 时）再现金，全部记到平台收入。钱不够抛 INSUFFICIENT_BALANCE。
     *
     * @return array{gift:int, cash:int, txn_no:?string}
     */
    public function pay(int $companyId, int $amount, bool $useGift, string $bizType, string $bizNo, string $idempotencyKey, int $operator): array
    {
        $this->lock($companyId);
        if ($amount <= 0) {
            return ['gift' => 0, 'cash' => 0, 'txn_no' => null];
        }
        // 过期的赠送金先扣回，不能拿来付款
        if ($useGift) {
            $this->expireGifts($companyId);
        }
        $wallet = $this->lockedQuery($companyId)->first();
        $gift = $useGift ? min((int) $wallet->gift_cents, $amount) : 0;
        $cash = $amount - $gift;
        if ($cash > (int) $wallet->cash_cents) {
            throw BillingException::insufficientBalance($amount, (int) $wallet->cash_cents + ($useGift ? (int) $wallet->gift_cents : 0));
        }
        $r = $this->post($companyId, $bizType, $bizNo, $idempotencyKey, [
            [Accounts::GIFT, 'D', $gift],
            [Accounts::CASH, 'D', $cash],
            [Accounts::REVENUE, 'C', $amount],
        ], '余额支付 '.$bizNo, $operator);

        return ['gift' => $gift, 'cash' => $cash, 'txn_no' => $r['txn_no']];
    }

    /**
     * 按企业重算三个企业科目的余额（贷 − 借）。
     *
     * @return array{cash_cents:int, gift_cents:int, frozen_cents:int}
     */
    public function recompute(int $companyId): array
    {
        $out = ['cash_cents' => 0, 'gift_cents' => 0, 'frozen_cents' => 0];
        $rows = DB::table('wallet_entries')->where('company_id', $companyId)
            ->whereIn('account', array_keys(Accounts::COMPANY))
            ->select('account', 'direction', DB::raw('SUM(amount_cents) as s'))
            ->groupBy('account', 'direction')->get();
        foreach ($rows as $r) {
            $col = Accounts::COMPANY[$r->account];
            $out[$col] += $r->direction === 'C' ? (int) $r->s : -(int) $r->s;
        }

        return $out;
    }
}
