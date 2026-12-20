<?php

namespace App\Billing\Partner;

use App\Billing\Support\Accounts;
use App\Billing\Support\BillingException;
use App\Billing\Support\Ids;
use App\Billing\Support\TwoPerson;
use App\Billing\WalletService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * 类型化钱包（合作伙伴体系，product/13 H3；属性见 P1 §4.2）。
 *
 * 每家企业每个钱包类型一个账户（typed_wallets），和主钱包共用复式记账（wallet_txns / wallet_entries，
 * 分录带 wallet_code）。所有改钱都走 WalletService::post：先锁主钱包行、再锁类型化钱包行，任何企业科目不许为负。
 *
 * 内部操作（POST /internal/billing/typed-wallets/{op}，全部带幂等键、操作人、原因）：
 *   freeze           可用 → 冻结（扣罚待定、调查、退出冻结期）
 *   unfreeze         冻结 → 可用
 *   deduct           冻结（默认，from=AVAILABLE 时从可用）→ 平台违约金收入；要求 approver_id ≠ operator_id
 *   release          冻结 → 企业现金余额（保证金退出冻结期满后转现金，Z4）
 *   transfer-to-cash 可用 → 企业现金余额（预存款退出时转现金，D1；钱包类型的退出处理必须是 TO_MAIN_CASH）
 *   refund-to-cash   可用 → 企业现金余额（保证金退超出应缴的部分，D10：一律退到企业现金余额）
 */
class TypedWalletService
{
    public const OPS = ['freeze', 'unfreeze', 'deduct', 'release', 'transfer-to-cash', 'refund-to-cash'];

    /** 订单类型 → 钱包类型属性 payable_order_types 里的叫法 */
    public const ORDER_TYPE_GROUP = [
        'NEW' => 'EDITION', 'RENEW' => 'EDITION', 'UPGRADE' => 'EDITION', 'DOWNGRADE' => 'EDITION',
        'PACK' => 'PACK', 'PARTNER_FEE' => 'PARTNER_FEE', 'WALLET_TOPUP' => 'WALLET_TOPUP', 'PENALTY' => 'PENALTY',
        // 应用市场（product/15 C9：预存款能买任何市场商品，钱包规则 payable_order_types 里写 MARKET）
        'MARKET' => 'MARKET', 'MARKET_RENEW' => 'MARKET', 'MARKET_ADDON' => 'MARKET', 'MARKET_PROMO' => 'MARKET',
    ];

    public function __construct(private readonly WalletService $wallets) {}

    /** @return array<string, object> code => 行（rules 已解码成数组） */
    public function types(bool $enabledOnly = false): array
    {
        $out = [];
        $q = DB::table('wallet_types')->orderBy('sort')->orderBy('id');
        if ($enabledOnly) {
            $q->where('status', 1);
        }
        foreach ($q->get() as $row) {
            $row->rules = json_decode((string) $row->rules, true) ?: [];
            $out[$row->code] = $row;
        }

        return $out;
    }

    public function type(string $code): ?object
    {
        $row = DB::table('wallet_types')->where('code', strtoupper($code))->first();
        if ($row !== null) {
            $row->rules = json_decode((string) $row->rules, true) ?: [];
        }

        return $row;
    }

    public function typeOrFail(string $code, bool $mustBeEnabled = false): object
    {
        $t = $this->type($code);
        if ($t === null) {
            throw BillingException::invalid('UNKNOWN_WALLET_TYPE', '没有这个钱包类型：'.$code, ['wallet_code' => $code]);
        }
        if ($mustBeEnabled && (int) $t->status !== 1) {
            throw BillingException::conflict('WALLET_TYPE_DISABLED', '这个钱包类型已停用', ['wallet_code' => $t->code]);
        }

        return $t;
    }

    public static function rule(object $type, string $key, mixed $default = null): mixed
    {
        return $type->rules[$key] ?? $default;
    }

    public function find(int $companyId, string $code): ?object
    {
        return DB::table('typed_wallets')->where('company_id', $companyId)->where('wallet_code', strtoupper($code))->first();
    }

    /** @return array<string, mixed> */
    public function present(object $type, ?object $w): array
    {
        $available = (int) ($w->available_cents ?? 0);
        $required = (int) ($w->required_cents ?? 0);

        return [
            'wallet_code' => $type->code,
            'code' => $type->code,
            'name' => $type->name,
            'nature' => $type->nature,
            'description' => $type->description,
            'status' => (int) $type->status === 1 ? 'ENABLED' : 'DISABLED',
            'available_cents' => $available,
            'gift_cents' => (int) ($w->gift_cents ?? 0),
            'frozen_cents' => (int) ($w->frozen_cents ?? 0),
            'balance_cents' => $available + (int) ($w->gift_cents ?? 0),
            'required_cents' => $required,
            // 低于应缴的差额（保证金不足）
            'shortfall_cents' => max(0, $required - $available),
            'consumable' => (bool) self::rule($type, 'consumable', false),
            'rechargeable' => (bool) self::rule($type, 'rechargeable', true),
            'withdraw_mode' => (string) self::rule($type, 'withdraw_mode', 'NONE'),
            'payable_order_types' => array_values((array) self::rule($type, 'payable_order_types', [])),
            'recharge_min_cents' => (int) self::rule($type, 'recharge_min_cents', 0),
            'recharge_max_cents' => (int) self::rule($type, 'recharge_max_cents', 0),
            // A / J 包用的名字（同值）；0 = 不限
            'min_recharge_cents' => (int) self::rule($type, 'recharge_min_cents', 0),
            'max_recharge_cents' => (int) self::rule($type, 'recharge_max_cents', 0),
            // 退出冻结到期日由 partner-service 记（billing 不知道伙伴何时退出），这里固定 null
            'hold_until' => null,
            'updated_at' => isset($w->updated_at) && $w->updated_at ? Carbon::parse($w->updated_at)->toIso8601String() : null,
        ];
    }

    /**
     * 某企业的全部类型化钱包：启用的类型都列（没开户的余额为 0），停用但有余额的也列。
     *
     * @return list<array<string, mixed>>
     */
    public function listForCompany(int $companyId): array
    {
        $rows = DB::table('typed_wallets')->where('company_id', $companyId)->get()->keyBy('wallet_code');
        $out = [];
        foreach ($this->types() as $code => $t) {
            $w = $rows[$code] ?? null;
            $hasMoney = $w !== null && ((int) $w->available_cents + (int) $w->gift_cents + (int) $w->frozen_cents) > 0;
            if ((int) $t->status !== 1 && ! $hasMoney) {
                continue;
            }
            $out[] = $this->present($t, $w);
        }

        return $out;
    }

    /** 设置应缴额（partner-service 在身份 / 套餐变化时推送）。revision 只能变大，旧的推送忽略。 */
    public function setRequired(int $companyId, string $code, int $requiredCents, int $revision): array
    {
        $t = $this->typeOrFail($code);
        DB::transaction(function () use ($companyId, $t, $requiredCents, $revision): void {
            $this->wallets->lock($companyId);
            $w = $this->wallets->lockTyped($companyId, $t->code);
            if ($revision > 0 && $revision <= (int) $w->required_revision) {
                return;
            }
            DB::table('typed_wallets')->where('id', $w->id)->update([
                'required_cents' => max(0, $requiredCents), 'required_revision' => max($revision, (int) $w->required_revision), 'updated_at' => now(),
            ]);
        });

        return $this->present($t, $this->find($companyId, $t->code));
    }

    /**
     * 内部操作。幂等：同一个 idempotency_key 再来，内容相同返回第一次的结果（duplicate=true），内容不同 409。
     *
     * @param  array<string, mixed>  $in  company_id, wallet_code, amount_cents, idempotency_key, operator_id, approver_id?, reason, from?, ref_type?, ref_id?
     * @return array<string, mixed>
     */
    public function op(string $op, array $in, string $service = ''): array
    {
        if (! in_array($op, self::OPS, true)) {
            throw BillingException::notFound('没有这个操作');
        }
        $cid = (int) $in['company_id'];
        $t = $this->typeOrFail((string) $in['wallet_code']);
        $amount = (int) $in['amount_cents'];
        $idem = (string) $in['idempotency_key'];
        $operator = (int) ($in['operator_id'] ?? 0);
        $approver = (int) ($in['approver_id'] ?? 0);
        $from = strtoupper((string) ($in['from'] ?? ($op === 'deduct' ? 'FROZEN' : 'AVAILABLE')));

        $existing = DB::table('typed_wallet_ops')->where('idempotency_key', $idem)->first();
        if ($existing !== null) {
            return $this->replay($existing, $op, $cid, $t->code, $amount);
        }

        // 规则检查（P1 §4.2）
        $rules = $t->rules;
        $violation = fn (string $msg) => BillingException::conflict('WALLET_RULE_VIOLATION', $msg, ['wallet_code' => $t->code, 'op' => $op]);
        if ($op === 'freeze' && ! ($rules['freezable'] ?? true)) {
            throw $violation('这个钱包类型不能冻结');
        }
        if ($op === 'deduct' && ! ($rules['penaltyable'] ?? false)) {
            throw $violation('这个钱包类型不能被扣罚');
        }
        if ($op === 'transfer-to-cash' && ($rules['exit_mode'] ?? '') !== 'TO_MAIN_CASH' && ! in_array('MAIN_CASH', (array) ($rules['transfer_out_to'] ?? []), true)) {
            throw $violation('这个钱包类型不能转入企业现金余额（退出处理不是「转入企业余额」）');
        }
        if ($op === 'refund-to-cash') {
            $mode = (string) ($rules['withdraw_mode'] ?? 'NONE');
            if ($mode === 'NONE') {
                throw $violation('这个钱包类型不能退回');
            }
            if (! in_array('MAIN_CASH', (array) ($rules['withdraw_to'] ?? ['MAIN_CASH']), true)) {
                throw $violation('这个钱包类型不能退到企业现金余额');
            }
        }
        // 从哪个桶出：deduct 可选（默认冻结），unfreeze / release 一定是冻结，其他一定是可用
        $from = match ($op) {
            'deduct' => in_array($from, ['FROZEN', 'AVAILABLE'], true) ? $from : 'FROZEN',
            'unfreeze', 'release' => 'FROZEN',
            default => 'AVAILABLE',
        };
        // X1（R2 P0-1 兜底）：退出结算退保证金带 reason_code=EXIT —— 伙伴身份已全部退出，应缴额不再有意义，
        // 跳过 EXCESS_ONLY（否则 partner-service 没推到 0 的旧应缴额会把钱永远卡在钱包里），但一律要双人。
        $exitRefund = $op === 'refund-to-cash' && strtoupper((string) ($in['reason_code'] ?? '')) === 'EXIT';
        // 双人：deduct 一律要；其他按钱包类型配置的 dual_review（既认操作名，也认平台配置页的业务名，见 DUAL_REVIEW_ALIASES）
        if ($op === 'deduct' || $exitRefund || in_array($op, self::dualReviewOps((array) ($rules['dual_review'] ?? [])), true)) {
            $same = BillingException::conflict('DUAL_REVIEW_REQUIRED', '这个操作需要另一个人审核（approver_id 必须填且不同于 operator_id）', ['op' => $op]);
            if ($operator <= 0 || $approver <= 0) {
                throw $same;
            }
            TwoPerson::assertPair($operator, $approver, $same, TwoPerson::isSystem($operator));
        }

        $code = $t->code;
        $legs = match ($op) {
            'freeze' => [[Accounts::TYPED_AVAILABLE, 'D', $amount, $code], [Accounts::TYPED_FROZEN, 'C', $amount, $code]],
            'unfreeze' => [[Accounts::TYPED_FROZEN, 'D', $amount, $code], [Accounts::TYPED_AVAILABLE, 'C', $amount, $code]],
            'deduct' => [[$from === 'FROZEN' ? Accounts::TYPED_FROZEN : Accounts::TYPED_AVAILABLE, 'D', $amount, $code], [Accounts::PENALTY_INCOME, 'C', $amount]],
            'release' => [[Accounts::TYPED_FROZEN, 'D', $amount, $code], [Accounts::CASH, 'C', $amount]],
            default => [[Accounts::TYPED_AVAILABLE, 'D', $amount, $code], [Accounts::CASH, 'C', $amount]],
        };
        $bizType = 'TYPED_'.strtoupper(str_replace('-', '_', $op));

        try {
            $row = DB::transaction(function () use ($op, $cid, $code, $amount, $idem, $operator, $approver, $from, $in, $service, $legs, $bizType, $rules, $exitRefund) {
                $this->wallets->lock($cid);
                $w = $this->wallets->lockTyped($cid, $code);
                if ($op === 'refund-to-cash' && ! $exitRefund && ($rules['withdraw_mode'] ?? '') === 'EXCESS_ONLY') {
                    $excess = (int) $w->available_cents - (int) $w->required_cents;
                    if ($amount > $excess) {
                        throw BillingException::conflict('WALLET_RULE_VIOLATION', '只能退回超出应缴的部分', [
                            'wallet_code' => $code, 'op' => $op, 'refundable_cents' => max(0, $excess), 'required_cents' => (int) $w->required_cents,
                        ]);
                    }
                }
                $opNo = Ids::make('TW');
                $r = $this->wallets->post($cid, $bizType, $opNo, 'typed-op:'.$idem, $legs, mb_substr((string) ($in['reason'] ?? ''), 0, 200), $operator);
                DB::table('typed_wallet_ops')->insert([
                    'op_no' => $opNo, 'idempotency_key' => $idem, 'company_id' => $cid, 'wallet_code' => $code, 'op' => $op,
                    'amount_cents' => $amount, 'from_bucket' => $from, 'operator_id' => $operator, 'approver_id' => $approver,
                    'reason' => mb_substr(($exitRefund ? '[EXIT] ' : '').(string) ($in['reason'] ?? ''), 0, 255),
                    'ref_type' => isset($in['ref_type']) ? mb_substr((string) $in['ref_type'], 0, 48) : null,
                    'ref_id' => isset($in['ref_id']) ? mb_substr((string) $in['ref_id'], 0, 64) : null,
                    'service' => mb_substr($service, 0, 48), 'txn_no' => $r['txn_no'], 'created_at' => now(),
                ]);

                return DB::table('typed_wallet_ops')->where('op_no', $opNo)->first();
            }, 3);
        } catch (QueryException $e) {
            // 并发的同键请求先写成了
            $again = DB::table('typed_wallet_ops')->where('idempotency_key', $idem)->first();
            if ($again === null) {
                throw $e;
            }

            return $this->replay($again, $op, $cid, $code, $amount);
        }

        return $this->presentOp($row, false);
    }

    private function replay(object $existing, string $op, int $cid, string $code, int $amount): array
    {
        if ($existing->op !== $op || (int) $existing->company_id !== $cid || $existing->wallet_code !== $code || (int) $existing->amount_cents !== $amount) {
            throw BillingException::conflict('IDEMPOTENCY_CONFLICT', '这个 idempotency_key 已经用于另一笔操作', ['op_no' => $existing->op_no, 'op' => $existing->op]);
        }

        return $this->presentOp($existing, true);
    }

    /** @return array<string, mixed> */
    public function presentOp(object $o, bool $duplicate): array
    {
        $t = $this->type((string) $o->wallet_code);

        return [
            'op_no' => $o->op_no,
            'op' => $o->op,
            'company_id' => (int) $o->company_id,
            'wallet_code' => $o->wallet_code,
            'amount_cents' => (int) $o->amount_cents,
            'from' => $o->from_bucket,
            'operator_id' => (int) $o->operator_id,
            'approver_id' => (int) $o->approver_id,
            'reason' => $o->reason,
            'ref_type' => $o->ref_type,
            'ref_id' => $o->ref_id,
            'txn_no' => $o->txn_no,
            'created_at' => $o->created_at ? Carbon::parse($o->created_at)->toIso8601String() : null,
            'duplicate' => $duplicate,
            'wallet' => $t ? $this->present($t, $this->find((int) $o->company_id, (string) $o->wallet_code)) : null,
        ];
    }

    /**
     * 钱包类型保存校验（P1 §4.2「禁止的组合」）。
     *
     * @param  array<string, mixed>  $rules
     */
    /**
     * 平台「钱包类型」配置页（J 包）的双人项用业务名：RECHARGE / WITHDRAW / PENALTY / ADJUST / UNFREEZE。
     * 这里翻成本服务的操作名；RECHARGE / ADJUST 不在 billing 的类型化钱包操作里（充值走订单、调账走平台调账），忽略。
     */
    private const DUAL_REVIEW_ALIASES = [
        'PENALTY' => ['deduct'],
        'WITHDRAW' => ['refund-to-cash', 'transfer-to-cash'],
        'UNFREEZE' => ['unfreeze', 'release'],
    ];

    /** @param list<string> $items @return list<string> */
    public static function dualReviewOps(array $items): array
    {
        $out = [];
        foreach ($items as $it) {
            $it = (string) $it;
            foreach (self::DUAL_REVIEW_ALIASES[strtoupper($it)] ?? [strtolower($it)] as $op) {
                $out[] = $op;
            }
        }

        return array_values(array_unique($out));
    }

    public static function validateRules(string $nature, array $rules): void
    {
        $bad = fn (string $msg) => BillingException::invalid('WALLET_RULE_VIOLATION', $msg);
        if (! in_array($nature, ['PREPAID', 'DEPOSIT'], true)) {
            throw $bad('会计性质只能是 PREPAID（预收）或 DEPOSIT（押金）');
        }
        $withdraw = (string) ($rules['withdraw_mode'] ?? 'NONE');
        if (! in_array($withdraw, ['NONE', 'EXCESS_ONLY', 'ANYTIME', 'ON_EXIT'], true)) {
            throw $bad('提现方式只能是 NONE / EXCESS_ONLY / ANYTIME / ON_EXIT');
        }
        if ($withdraw === 'ANYTIME' && $nature === 'PREPAID' && ! empty($rules['allow_gift'])) {
            throw $bad('预收性质、允许赠送的钱包不能「随时提现」（会变成可随意进出的储值账户）');
        }
        foreach ((array) ($rules['withdraw_to'] ?? []) as $to) {
            if (! in_array($to, ['MAIN_CASH', 'SAME_NAME_ACCOUNT'], true)) {
                throw $bad('退回去向只能是企业现金余额或原付款同名账户');
            }
        }
        foreach ((array) ($rules['transfer_in_from'] ?? []) as $from) {
            if ($from !== 'MAIN_CASH') {
                throw $bad('只能从同一企业的主钱包现金转入（不允许从其他主体或其他钱包转入）');
            }
        }
        foreach ((array) ($rules['payable_order_types'] ?? []) as $ot) {
            if (! in_array($ot, ['PARTNER_FEE', 'EDITION', 'PACK', 'MARKET'], true)) {
                throw $bad('可支付的订单类型只能是 PARTNER_FEE / EDITION / PACK / MARKET（不能付撮合制下的伙伴商品）');
            }
        }
        if (! empty($rules['consumable']) && $nature === 'DEPOSIT') {
            throw $bad('押金性质的钱包不能用于消费');
        }
        if (! empty($rules['interest'])) {
            throw $bad('钱包一律不计息');
        }
        if (isset($rules['penalty_income_to']) && $rules['penalty_income_to'] !== 'PLATFORM') {
            throw $bad('扣罚收入只能进平台');
        }
        $exit = (string) ($rules['exit_mode'] ?? 'MANUAL');
        if (! in_array($exit, ['REFUND_AFTER_HOLD', 'TO_MAIN_CASH', 'MANUAL'], true)) {
            throw $bad('退出处理只能是 REFUND_AFTER_HOLD / TO_MAIN_CASH / MANUAL（不允许没收）');
        }
        foreach (['recharge_min_cents', 'recharge_max_cents', 'appeal_days', 'exit_hold_days', 'shortfall_grace_days', 'withdraw_fee_permille', 'withdraw_min_interval_days'] as $k) {
            if (isset($rules[$k]) && (! is_int($rules[$k]) || $rules[$k] < 0)) {
                throw $bad($k.' 必须是非负整数');
            }
        }
    }
}
