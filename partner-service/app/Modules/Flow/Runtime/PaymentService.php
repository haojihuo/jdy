<?php

namespace App\Modules\Flow\Runtime;

use App\Modules\Flow\Definition\NodeTypes;
use App\Modules\Flow\Ports\BillingClient;
use App\Modules\Flow\Support\FlowException;
use App\Modules\Flow\Support\J;
use App\Support\Clock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * 缴费节点（P2 §4.4-4、§4.11；契约 §5 H1/H2）。只下单不碰钱：
 *   进入节点 → 按已发布配置算应付（固定 / 取套餐价 / 取变量）→ 减去本实例本节点已付（按费用类型）→ 只对差额建 PARTNER_FEE 订单（外发箱）。
 *   已付 ≥ 应付 → 直接完成（「已缴，无需重复缴纳」）。
 *   支付成功：A 把 billing 回调转成进程内事件 billing.order_paid → onPaid；另有 partner:flow-pay-sync 每 5 分钟兜底查单。
 *   超时：先查单（已付按已付；转账审核中延长 24 小时），否则关单，走「超时未付」出口。
 *   自建单没有单号时（建单应答丢了）：按 pay_no 向 billing 反查，只查不建；明确没有才只关本地，问不清的不关、稍后再查；
 *   本地关掉后才建成的单，由建单应答 / sync 关掉，已付的照常入账或退款。
 *   流程失败 / 撤回 / 终止：已付按节点退款策略退到企业现金余额（Z4 / D10）；通过时多付的差额同样处理。
 *
 * 身份订单模式（source=core）：入驻 / 加身份 / 续费 / 升级的缴费由 A 定价建单（A 的 feeOrder / renewalOrder / changeOrder，
 * 订单记在 A 的 pt_billing_orders，付款回调由 A 履约），本节点只记下订单号、等 billing.order_paid。退款也由 A 负责
 * （驳回 / 撤回时 A 的 endApplication 按原单全额退）。节点配置 fee_source=custom 时才走本服务自建订单。
 */
class PaymentService
{
    public const REF_TYPE = 'partner_flow_payment';

    public function __construct(private readonly Timers $timers, private readonly BillingClient $billing) {}

    private function engine(): Engine
    {
        return app(Engine::class);
    }

    /** 某实例某节点按费用类型已付金额 @return array<string, int> */
    public function paidByKind(int $instanceId, string $nodeId): array
    {
        $out = [];
        foreach (DB::table('pf_payments')->where('instance_id', $instanceId)->where('node_id', $nodeId)->where('status', 'PAID')->get() as $p) {
            foreach (J::dec($p->lines) as $l) {
                $out[(string) $l['kind']] = ($out[(string) $l['kind']] ?? 0) + (int) $l['amount_cents'];
            }
        }

        return $out;
    }

    /** 应付明细 @return list<array{kind:string, name:string, amount_cents:int, target_wallet_type:?string}> */
    public function due(object $inst, array $node): array
    {
        $e = $this->engine();
        $vars = $e->vars($inst);
        $plan = $inst->to_plan_code ? $e->core->plan((string) $inst->to_plan_code) : null;
        $out = [];
        foreach ((array) ($node['config']['items'] ?? []) as $it) {
            $kind = (string) $it['fee_kind'];
            $src = (string) ($it['amount']['source'] ?? 'fixed');
            $cents = (int) ($it['amount']['cents'] ?? 0);
            if ($src === 'plan') {
                $col = ['annual_fee' => 'annual_fee_cents', 'deposit' => 'deposit_cents', 'prepay' => 'prepay_cents'][$kind] ?? null;
                if ($col !== null && $plan !== null && $plan[$col] !== null) {
                    $cents = (int) $plan[$col];
                }
            } elseif ($src === 'var') {
                $v = $vars[(string) ($it['amount']['var'] ?? '')] ?? null;
                $cents = is_numeric($v) ? (int) round((float) $v * (($it['amount']['unit'] ?? 'cents') === 'yuan' ? 100 : 1)) : $cents;
            }
            if ($cents > 0) {
                // X1（R2 P1-7）：保证金 / 预存款行没配钱包时按系统默认钱包入账（否则 billing 记成平台收入）
                $wallet = $it['wallet_type'] ?? match ($kind) {
                    'deposit' => (string) config('partner.lifecycle.deposit_wallet', 'DEPOSIT'),
                    'prepay' => (string) config('partner.lifecycle.prepaid_wallet', 'PREPAID'),
                    default => null,
                };
                $out[] = ['kind' => $kind, 'name' => (string) ($it['name'] ?? NodeTypes::FEE_KINDS[$kind] ?? $kind), 'amount_cents' => $cents, 'target_wallet_type' => $wallet];
            }
        }

        return $out;
    }

    /** 本节点走 A 的身份订单时返回订单类型（NEW / RENEW / UPGRADE），否则 null */
    public function coreKind(object $inst, array $node): ?string
    {
        if (($node['config']['fee_source'] ?? 'auto') === 'custom' || empty($inst->membership_id)) {
            return null;
        }
        $kind = ['onboard' => 'NEW', 'add_role' => 'NEW', 'renew' => 'RENEW', 'upgrade' => 'UPGRADE'][$inst->purpose] ?? null;
        if ($kind === 'UPGRADE' && empty($this->engine()->vars($inst)['apply.change_id'])) {
            return null; // 没有 A 的变更单（平台直接发起的升级）→ 自建订单
        }

        return $kind;
    }

    /** 身份订单模式进入缴费节点：向 A 要单（幂等），已付 / 免费直接通过，否则等待 */
    private function enterCore(object $inst, object $run, array $node, string $kind): ?string
    {
        $e = $this->engine();
        $vars = $e->vars($inst);
        try {
            $o = $e->core->membershipOrder($kind, (int) $inst->membership_id, isset($vars['apply.change_id']) ? (int) $vars['apply.change_id'] : null,
                $inst->to_plan_code, (int) ($inst->applicant_user_id ?? 0));
        } catch (\Throwable $ex) {
            // A 建单失败（billing 不可用等）：节点标 failed，平台「重试」干预或企业刷新缴费页时重试
            return $e->failRun($inst, $run, '建缴费单失败：'.$ex->getMessage(), ['type' => 'system']);
        }
        $amount = (int) $o['amount_cents'];
        $set = ['pay.'.$node['id'].'.amount' => $amount, 'pay.'.$node['id'].'.order_no' => $o['order_no']];
        $existing = $o['order_no'] ? DB::table('pf_payments')->where('order_no', $o['order_no'])->first() : null;
        if ($o['paid']) {
            if ($existing === null && $o['order_no'] !== null) {
                DB::table('pf_payments')->insert([
                    'pay_no' => 'PF'.now()->format('ymdHis').strtoupper(Str::random(6)), 'instance_id' => $inst->id, 'node_run_id' => $run->id, 'node_id' => $node['id'],
                    'company_id' => (int) $inst->company_id, 'order_no' => $o['order_no'], 'amount_cents' => $amount, 'paid_cents' => $amount, 'lines' => J::enc($o['lines']),
                    'status' => 'PAID', 'refund_policy' => 'core', 'source' => 'core', 'paid_at' => now(), 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            DB::table('pf_node_runs')->where('id', $run->id)->update([
                'status' => 'completed', 'result' => 'paid', 'finished_at' => now(), 'updated_at' => now(),
                'data' => J::enc(['already_paid' => true, 'order_no' => $o['order_no'], 'amount_cents' => $amount, 'message' => $amount > 0 ? '已缴，无需重复缴纳' : '无需缴费']),
            ]);
            $e->setVars($inst, $set + ['pay.'.$node['id'].'.status' => 'PAID']);

            return $e->target($inst, $node, 'paid');
        }
        $hours = (float) ($node['config']['expire_hours'] ?? 72);
        $expires = now()->addMinutes((int) round($hours * 60));
        if ($existing !== null) {
            // 退回后再进入、A 返回同一张未付单：沿用，挂到新的节点运行上
            DB::table('pf_payments')->where('id', $existing->id)->update(['node_run_id' => $run->id, 'status' => 'PENDING', 'expires_at' => $expires, 'updated_at' => now()]);
            $pid = (int) $existing->id;
        } else {
            $pid = (int) DB::table('pf_payments')->insertGetId([
                'pay_no' => 'PF'.now()->format('ymdHis').strtoupper(Str::random(6)), 'instance_id' => $inst->id, 'node_run_id' => $run->id, 'node_id' => $node['id'],
                'company_id' => (int) $inst->company_id, 'order_no' => $o['order_no'], 'amount_cents' => $amount, 'lines' => J::enc($o['lines']),
                'status' => 'PENDING', 'refund_policy' => 'core', 'source' => 'core', 'expires_at' => $expires, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        DB::table('pf_node_runs')->where('id', $run->id)->update(['status' => 'waiting', 'due_at' => $expires, 'updated_at' => now()]);
        $e->setVars($inst, $set + ['pay.'.$node['id'].'.status' => 'PENDING']);
        $e->updateInstance($inst, ['waiting_for' => 'payment']);
        $this->timers->add($inst->id, $run->id, 'pay_expire', $expires, ['payment_id' => $pid]);

        return null;
    }

    public function enter(object $inst, object $run, array $node, array $actor): ?string
    {
        $kind = $this->coreKind($inst, $node);
        if ($kind !== null) {
            return $this->enterCore($inst, $run, $node, $kind);
        }
        $e = $this->engine();
        $due = $this->due($inst, $node);
        $paid = $this->paidByKind((int) $inst->id, $node['id']);
        $lines = [];
        foreach ($due as $l) {
            $diff = $l['amount_cents'] - ($paid[$l['kind']] ?? 0);
            if ($diff > 0) {
                $lines[] = ['amount_cents' => $diff] + $l;
            }
        }
        $total = array_sum(array_column($due, 'amount_cents'));
        $vars = ['pay.'.$node['id'].'.amount' => $total];
        if ($lines === []) {
            // 退回后再次进入：已付 ≥ 应付 → 不重复收（多付的差额在流程结束时按退款策略处理）
            DB::table('pf_node_runs')->where('id', $run->id)->update([
                'status' => 'completed', 'result' => 'paid', 'finished_at' => now(), 'updated_at' => now(),
                'data' => J::enc(['already_paid' => true, 'due' => $due, 'paid' => $paid, 'message' => '已缴，无需重复缴纳']),
            ]);
            $e->setVars($inst, $vars + ['pay.'.$node['id'].'.status' => 'PAID']);

            return $e->target($inst, $node, 'paid');
        }
        $hours = (float) ($node['config']['expire_hours'] ?? 72);
        $expires = now()->addMinutes((int) round($hours * 60));
        $payNo = 'PF'.now()->format('ymdHis').strtoupper(Str::random(6));
        $amount = array_sum(array_column($lines, 'amount_cents'));
        $pid = (int) DB::table('pf_payments')->insertGetId([
            'pay_no' => $payNo, 'instance_id' => $inst->id, 'node_run_id' => $run->id, 'node_id' => $node['id'], 'company_id' => $inst->company_id,
            'amount_cents' => $amount, 'lines' => J::enc($lines), 'status' => 'CREATING',
            'refund_policy' => (string) ($node['config']['refund_policy'] ?? 'to_cash'), 'expires_at' => $expires, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $role = $e->core->roleType((string) $inst->role_type_code)['name'] ?? $inst->role_type_code;
        $e->pushOutbox('POST', '/api/v1/internal/billing/orders', [
            'type' => 'PARTNER_FEE', 'company_id' => (int) $inst->company_id, 'operator_id' => (int) ($inst->applicant_user_id ?? 0),
            'amount_cents' => $amount, 'title' => '伙伴'.(NodeTypes::PURPOSES[$inst->purpose] ?? '').'费用 · '.$role,
            // X1（R2 P1-7）：billing 的行字段是 {item, label, amount_cents, credit_to}（credit_to = REVENUE 或钱包编码）
            'lines' => array_map(static fn ($l) => [
                'item' => mb_substr(strtoupper((string) $l['kind']), 0, 32), 'label' => mb_substr((string) $l['name'], 0, 64), 'amount_cents' => (int) $l['amount_cents'],
                'credit_to' => strtoupper((string) ($l['target_wallet_type'] ?? 'REVENUE')),
            ], $lines),
            'ref_type' => self::REF_TYPE, 'ref_id' => $pid, 'caller_no' => $payNo, 'idempotency_key' => $payNo,
            'sub_type' => ['onboard' => 'NEW', 'add_role' => 'NEW', 'renew' => 'RENEW', 'upgrade' => 'UPGRADE', 'downgrade' => 'DOWNGRADE'][$inst->purpose] ?? 'OTHER',
            'membership_id' => $inst->membership_id ? (int) $inst->membership_id : null, 'plan_code' => $inst->to_plan_code,
            'allow_gift' => (bool) ($node['config']['allow_gift'] ?? false), 'pay_channels' => (array) ($node['config']['pay_channels'] ?? ['BALANCE', 'TRANSFER']),
            'expires_at' => $expires->toIso8601String(),
        ], 'order:'.$payNo, self::REF_TYPE, $pid);
        DB::table('pf_node_runs')->where('id', $run->id)->update(['status' => 'waiting', 'due_at' => $expires, 'updated_at' => now()]);
        $e->setVars($inst, $vars + ['pay.'.$node['id'].'.status' => 'PENDING', 'pay.'.$node['id'].'.pay_no' => $payNo]);
        $e->updateInstance($inst, ['waiting_for' => 'payment']);
        $this->timers->add($inst->id, $run->id, 'pay_expire', $expires, ['payment_id' => $pid]);
        $core = $e->core;
        $e->afterCommit(fn () => $core->todo('flow_payment', (int) $inst->company_id, null, '伙伴申请待缴费：'.$node['name'], 'partner-join?no='.$inst->instance_no, $expires->toDateTimeString(), 'flow-run:'.$run->id));

        return null;
    }

    /** 外发箱建单成功：记下 billing 订单号 */
    public function onOrderCreated(array $data, object $outboxRow): void
    {
        $no = (string) ($data['order_no'] ?? $data['no'] ?? '');
        if ($no === '' || $outboxRow->ref_id === null) {
            return;
        }
        // 单号一律存下：等应答期间本地已关单的也要存，否则那张单没人关
        DB::table('pf_payments')->where('id', $outboxRow->ref_id)->whereNull('order_no')->update(['order_no' => $no, 'updated_at' => now()]);
        DB::table('pf_payments')->where('id', $outboxRow->ref_id)->where('status', 'CREATING')->update(['status' => 'PENDING', 'updated_at' => now()]);
        $p = DB::table('pf_payments')->where('id', $outboxRow->ref_id)->first();
        if ($p !== null) {
            $inst = DB::table('pf_instances')->where('id', $p->instance_id)->first();
            $vars = J::dec($inst->vars);
            $vars['pay.'.$p->node_id.'.order_no'] = $no;
            DB::table('pf_instances')->where('id', $inst->id)->update(['vars' => J::enc($vars)]);
            // billing 建单时已经是已付（例如 0 元或余额自动扣）
            if (in_array(strtoupper((string) ($data['status'] ?? '')), ['PAID', 'COMPLETED'], true)) {
                $this->onPaid(['order_no' => $no, 'ref_id' => $p->id, 'status' => 'PAID', 'paid_at' => $data['paid_at'] ?? null]);
            } elseif ($p->status === 'CLOSED') {
                $this->engine()->outbox->push('POST', '/api/v1/internal/billing/orders/'.rawurlencode($no).'/close', ['company_id' => (int) $p->company_id, 'reason' => '伙伴申请缴费已关闭'], 'close:'.$p->pay_no);
            }
        }
    }

    /**
     * 支付成功（billing.order_paid 事件 / 兜底查单 / 建单即付）。幂等：已 PAID 的直接忽略。
     *
     * @param  array{order_no?:string, ref_type?:string, ref_id?:int|string, status?:string, paid_at?:?string, lines?:array, amount_cents?:int, paid_cents?:int}  $p
     */
    public function onPaid(array $p): bool
    {
        $pay = null;
        if (! empty($p['order_no'])) {
            // 按订单号匹配：自建订单与 A 的身份订单都能对上（A 的事件 ref_type 是它自己的）
            $pay = DB::table('pf_payments')->where('order_no', (string) $p['order_no'])->first();
        }
        $oursRef = ! isset($p['ref_type']) || $p['ref_type'] === self::REF_TYPE;
        if ($pay === null && $oursRef && ! empty($p['ref_id'])) {
            $pay = DB::table('pf_payments')->where('id', (int) $p['ref_id'])->first();
        }
        if ($pay === null) {
            if ($oursRef) {
                Log::warning('partner.flow.payment_unknown', $p);
            }
            if (($p['ref_type'] ?? null) === self::REF_TYPE) {
                $this->manual((string) ($p['order_no'] ?? $p['ref_id'] ?? ''), '企业已付款，但找不到对应的申请缴费记录，请人工处理：'.($p['order_no'] ?? ''));
            }

            return false;
        }
        $status = strtoupper((string) ($p['status'] ?? 'PAID'));
        if (! in_array($status, ['PAID', 'COMPLETED', 'SUCCESS'], true)) {
            return false;
        }
        // 自建单：企业、金额和本地记录不一致的不入账，转人工（A 的单由 PartnerOrders 核对过）
        if ($pay->source !== 'core' && $this->mismatch($pay, $p)) {
            Log::error('partner.flow.payment_mismatch', ['pay_no' => $pay->pay_no, 'order_no' => $p['order_no'] ?? null]);
            $this->manual((string) $pay->pay_no, '伙伴申请缴费金额或企业对不上，请人工核对：'.($p['order_no'] ?? $pay->pay_no));

            return false;
        }
        $e = $this->engine();

        return $e->tx(function () use ($pay, $p, $e) {
            $inst = $e->lock((int) $pay->instance_id);
            $pay = DB::table('pf_payments')->where('id', $pay->id)->lockForUpdate()->first();
            if ($pay->status === 'PAID') {
                return false;
            }
            DB::table('pf_payments')->where('id', $pay->id)->update([
                'status' => 'PAID', 'paid_cents' => (int) ($p['paid_cents'] ?? $p['amount_cents'] ?? $pay->amount_cents),
                'order_no' => $pay->order_no ?? ($p['order_no'] ?? null), 'paid_at' => Clock::db($p['paid_at'] ?? null), 'updated_at' => now(),
            ]);
            $e->event($inst, 'payment_paid', ['type' => 'system'], (int) $pay->node_run_id, ['pay_no' => $pay->pay_no, 'order_no' => $pay->order_no ?? ($p['order_no'] ?? null), 'amount_cents' => (int) $pay->amount_cents]);
            $e->emitAfter($inst, 'flow.payment_paid', ['pay_no' => $pay->pay_no, 'order_no' => $pay->order_no ?? ($p['order_no'] ?? null), 'amount_cents' => (int) $pay->amount_cents, 'lines' => J::dec($pay->lines)], $pay->pay_no);
            $run = DB::table('pf_node_runs')->where('id', $pay->node_run_id)->first();
            if (in_array($inst->status, Engine::TERMINAL, true)) {
                if ($pay->source === 'core') {
                    return true; // A 的单：晚到的款由 A 按身份状态退回（onMembershipPaid）
                }
                // 实例已结束（撤回 / 终止后才到账）：按退款策略退
                $this->refund($inst, DB::table('pf_payments')->where('id', $pay->id)->first(), null, '申请已结束，退回已付款', $e);

                return true;
            }
            if ($run !== null && in_array($run->status, ['waiting', 'active'], true) && $inst->status !== 'suspended') {
                $node = $e->node($inst, $run->node_id);
                $vars = ['pay.'.$node['id'].'.status' => 'PAID', 'pay.'.$node['id'].'.order_no' => $pay->order_no ?? ($p['order_no'] ?? null)];
                if ($pay->source === 'core') {
                    $e->complete($inst, (int) $run->id, 'paid', ['pay_no' => $pay->pay_no, 'order_no' => $pay->order_no, 'amount_cents' => (int) $pay->amount_cents], ['type' => 'system'], $vars);

                    return true;
                }
                // 只补差：本节点全部费用类型都已付齐才算完成（同节点可能有更早的支付）
                $due = $this->due($inst, $node);
                $paid = $this->paidByKind((int) $inst->id, $node['id']);
                foreach ($due as $l) {
                    if (($paid[$l['kind']] ?? 0) < $l['amount_cents']) {
                        $e->setVars($inst, $vars);

                        return true;
                    }
                }
                $e->complete($inst, (int) $run->id, 'paid', ['pay_no' => $pay->pay_no, 'order_no' => $pay->order_no ?? ($p['order_no'] ?? null), 'paid' => $paid, 'due' => $due], ['type' => 'system'], $vars);
            }

            return true;
        });
    }

    /** 缴费到期（定时器） */
    public function expire(object $inst, object $run, array $timerPayload): void
    {
        $e = $this->engine();
        $pay = DB::table('pf_payments')->where('id', (int) ($timerPayload['payment_id'] ?? 0))->first();
        // X1（R2 P1-10）：企业有「对公转账回单已传、财务审核中」的充值单 → 不按超时关单，顺延 24 小时（最多顺延 14 次）。
        // 审核状态在 billing 的充值单上（订单本身没有审核中状态），两种模式都查 H10 汇总
        if ($pay !== null && in_array($pay->status, ['CREATING', 'PENDING'], true) && (int) ($timerPayload['transfer_extended'] ?? 0) < 14) {
            try {
                $sum = $this->billing->summary((int) $inst->company_id);
            } catch (\Throwable) {
                $sum = [];
            }
            if ((int) ($sum['recharges_in_review'] ?? 0) > 0) {
                $this->timers->add($inst->id, $run->id, 'pay_expire', now()->addHours(24), ['transfer_extended' => (int) ($timerPayload['transfer_extended'] ?? 0) + 1] + $timerPayload);
                $e->event($inst, 'payment_extended', ['type' => 'system'], (int) $run->id, ['reason' => 'transfer_in_review']);

                return;
            }
        }
        if ($pay !== null && $pay->source === 'core') {
            $st = $pay->order_no ? $e->core->orderStatus((string) $pay->order_no) : null;
            if ($st === 'PAID') {
                $e->afterCommit(fn () => $this->onPaid(['order_no' => $pay->order_no, 'status' => 'PAID']));

                return;
            }
            DB::table('pf_payments')->where('id', $pay->id)->whereIn('status', ['CREATING', 'PENDING'])->update(['status' => 'CLOSED', 'updated_at' => now()]);
            if ($pay->order_no) {
                $core = $e->core;
                $e->afterCommit(fn () => $core->closeOrder((string) $pay->order_no, '伙伴申请缴费超时'));
            }
            $node = $e->node($inst, $run->node_id);
            $e->event($inst, 'payment_timeout', ['type' => 'system'], (int) $run->id);
            $e->complete($inst, (int) $run->id, 'timeout', ['timeout' => true], ['type' => 'system'], ['pay.'.$node['id'].'.status' => 'TIMEOUT']);

            return;
        }
        if ($pay !== null && $pay->order_no === null && in_array($pay->status, ['CREATING', 'PENDING'], true)) {
            // 没有单号：建单应答可能丢了。先查清，问不清 / 对不上的不关，半小时后再来
            try {
                if ($this->recover($pay) === null) {
                    $e->outbox->cancel('order:'.$pay->pay_no);
                }
            } catch (\Throwable $ex) {
                Log::info('partner.flow.pay_recover_failed', ['pay_no' => $pay->pay_no, 'error' => $ex->getMessage()]);
                $this->timers->add($inst->id, $run->id, 'pay_expire', now()->addMinutes(30), $timerPayload);

                return;
            }
            $pay = DB::table('pf_payments')->where('id', $pay->id)->lockForUpdate()->first();
        }
        if ($pay !== null && $pay->order_no !== null) {
            try {
                $o = $this->billing->order((string) $pay->order_no, (int) $inst->company_id);
                $st = strtoupper((string) ($o['status'] ?? ''));
                if (in_array($st, ['PAID', 'COMPLETED'], true)) {
                    $e->afterCommit(fn () => $this->onPaid(['order_no' => $pay->order_no, 'status' => 'PAID', 'paid_at' => $o['paid_at'] ?? null]));

                    return;
                }
                if (in_array($st, ['PENDING_REVIEW', 'REVIEWING'], true)) {
                    // 对公转账审核中：不超时，延长 24 小时
                    $this->timers->add($inst->id, $run->id, 'pay_expire', now()->addHours(24), $timerPayload);

                    return;
                }
            } catch (\Throwable $ex) {
                // 查不到单：稍后再试，避免把可能已付的单关掉
                $this->timers->add($inst->id, $run->id, 'pay_expire', now()->addMinutes(30), $timerPayload);

                return;
            }
        }
        if ($pay !== null) {
            DB::table('pf_payments')->where('id', $pay->id)->whereIn('status', ['CREATING', 'PENDING'])->update(['status' => 'CLOSED', 'updated_at' => now()]);
            if ($pay->order_no !== null) {
                $e->pushOutbox('POST', '/api/v1/internal/billing/orders/'.rawurlencode((string) $pay->order_no).'/close', ['company_id' => (int) $inst->company_id, 'reason' => '伙伴申请缴费超时'], 'close:'.$pay->pay_no);
            }
        }
        $node = $e->node($inst, $run->node_id);
        $e->event($inst, 'payment_timeout', ['type' => 'system'], (int) $run->id);
        $e->complete($inst, (int) $run->id, 'timeout', ['timeout' => true], ['type' => 'system'], ['pay.'.$node['id'].'.status' => 'TIMEOUT']);
    }

    /** 兜底查单（partner:flow-pay-sync 每 5 分钟） @return array{checked:int, paid:int} */
    public function sync(int $limit = 200): array
    {
        $checked = 0;
        $paid = 0;
        $flow = fn () => DB::table('pf_payments')->where('source', 'flow');
        $rows = $flow()->where('status', 'PENDING')->whereNotNull('order_no')->orderBy('id')->limit($limit)->get()
            // 建单应答丢了、没有单号的
            ->concat($flow()->whereIn('status', ['CREATING', 'PENDING'])->whereNull('order_no')->where('created_at', '<=', now()->subMinutes(2))->orderBy('id')->limit($limit)->get())
            // 本地已关、billing 可能还能付或已付的：没有单号的每半小时、有单号的每 6 小时核对一次，查 30 天
            ->concat($flow()->where('status', 'CLOSED')->where('created_at', '>=', now()->subDays(30))
                ->where(fn ($q) => $q->where('updated_at', '<=', now()->subHours(6))->orWhere(fn ($w) => $w->whereNull('order_no')->where('updated_at', '<=', now()->subMinutes(30))))
                ->orderBy('updated_at')->limit($limit)->get());
        foreach ($rows as $p) {
            $checked++;
            if ($p->status === 'CLOSED') {
                DB::table('pf_payments')->where('id', $p->id)->update(['updated_at' => now()]);
            }
            $paid += $this->reconcile($p) ? 1 : 0;
        }

        return ['checked' => $checked, 'paid' => $paid];
    }

    /**
     * 拿 billing 的真实状态核对一张自建单：已付 → 入账（申请已结束的按策略退）；已关 → 本地关；
     * 本地已关或申请已结束而 billing 还能付 → 关掉。问不清的什么都不动，下一轮再来。
     *
     * @return bool 这次是否入账
     */
    private function reconcile(object $p): bool
    {
        $ended = $p->status === 'CLOSED'
            || in_array((string) DB::table('pf_instances')->where('id', $p->instance_id)->value('status'), Engine::TERMINAL, true);
        try {
            $o = $p->order_no !== null ? $this->billing->order((string) $p->order_no, (int) $p->company_id) : $this->recover($p);
            if ($o === null) {
                if ($ended && $p->status !== 'CLOSED') {
                    $this->engine()->outbox->cancel('order:'.$p->pay_no);
                    DB::table('pf_payments')->where('id', $p->id)->whereNull('order_no')->whereIn('status', ['CREATING', 'PENDING'])->update(['status' => 'CLOSED', 'updated_at' => now()]);
                }

                return false;
            }
            $no = (string) ($p->order_no ?? $o['order_no']);
            $st = strtoupper((string) ($o['status'] ?? ''));
            if (in_array($st, ['PAID', 'COMPLETED'], true)) {
                return $this->onPaid(['order_no' => $no, 'status' => 'PAID', 'paid_at' => $o['paid_at'] ?? null, 'paid_cents' => $o['paid_cents'] ?? null]
                    + array_intersect_key($o, ['company_id' => 1, 'amount_cents' => 1]));
            }
            if ($ended && $st === 'PENDING') {
                $this->billing->closeOrder($no, (int) $p->company_id, '伙伴申请已结束');
                $st = 'CLOSED';
            }
            if (in_array($st, ['CLOSED', 'CANCELLED', 'EXPIRED'], true)) {
                DB::table('pf_payments')->where('id', $p->id)->whereIn('status', ['CREATING', 'PENDING'])->update(['status' => 'CLOSED', 'updated_at' => now()]);
            }
        } catch (\Throwable $ex) {
            Log::info('partner.flow.pay_reconcile_failed', ['pay_no' => $p->pay_no, 'error' => $ex->getMessage()]);
        }

        return false;
    }

    /**
     * 没有单号的自建单：按 pay_no 向 billing 反查，只查不建。查到且企业、金额都对 → 存回单号，返回 billing 订单；
     * null = billing 明确没有；问不清、对不上都抛错。
     *
     * @return array<string, mixed>|null
     */
    private function recover(object $pay): ?array
    {
        $o = $this->billing->orderByPayNo((string) $pay->pay_no, (int) $pay->company_id);
        if ($o === null) {
            return null;
        }
        if (! isset($o['company_id'], $o['amount_cents']) || $this->mismatch($pay, $o)) {
            Log::error('partner.flow.payment_mismatch', ['pay_no' => $pay->pay_no, 'order_no' => $o['order_no']]);
            $this->manual((string) $pay->pay_no, '伙伴申请缴费金额或企业对不上，请人工核对：'.$o['order_no']);

            throw FlowException::upstream('billing', '缴费单和 billing 记录对不上');
        }
        DB::table('pf_payments')->where('id', $pay->id)->whereNull('order_no')->update(['order_no' => (string) $o['order_no'], 'updated_at' => now()]);
        DB::table('pf_payments')->where('id', $pay->id)->where('status', 'CREATING')->update(['status' => 'PENDING', 'updated_at' => now()]);

        return $o;
    }

    /** 带了企业 / 金额就必须和本地一致 */
    private function mismatch(object $pay, array $o): bool
    {
        return (isset($o['company_id']) && (int) $o['company_id'] !== (int) $pay->company_id)
            || (isset($o['amount_cents']) && (int) $o['amount_cents'] !== (int) $pay->amount_cents);
    }

    /** 转人工：给平台建待办（同一张单只建一次） */
    private function manual(string $ref, string $title): void
    {
        $this->engine()->core->todo('flow_payment_check', Engine::platformCompanyId(), null, $title, 'platform-manage_partner-reviews', null, 'flow-pay-check:'.$ref);
    }

    /** 实例结束时的资金处理：失败类终态退全部已付；通过时退多付的差额 */
    public function settleOnEnd(object $inst, string $status, Engine $e): void
    {
        // 未付的单一律关掉
        foreach (DB::table('pf_payments')->where('instance_id', $inst->id)->whereIn('status', ['CREATING', 'PENDING'])->get() as $p) {
            if ($p->order_no === null && $p->source !== 'core') {
                // 没有单号：建单应答可能丢了，提交后先查清再关；问不清的保持原状，sync 每 5 分钟再来
                $e->afterCommit(function () use ($p): void {
                    $cur = DB::table('pf_payments')->where('id', $p->id)->first();
                    if ($cur !== null && in_array($cur->status, ['CREATING', 'PENDING'], true)) {
                        $this->reconcile($cur);
                    }
                });

                continue;
            }
            DB::table('pf_payments')->where('id', $p->id)->update(['status' => 'CLOSED', 'updated_at' => now()]);
            if ($p->order_no !== null && $p->source === 'core') {
                $core = $e->core;
                $e->afterCommit(fn () => $core->closeOrder((string) $p->order_no, '伙伴申请已结束'));
            } elseif ($p->order_no !== null) {
                $e->pushOutbox('POST', '/api/v1/internal/billing/orders/'.rawurlencode((string) $p->order_no).'/close', ['company_id' => (int) $inst->company_id, 'reason' => '伙伴申请已结束'], 'close:'.$p->pay_no);
            }
        }
        if ($status === 'approved') {
            $c = $e->compiled($inst);
            foreach (DB::table('pf_payments')->where('instance_id', $inst->id)->where('status', 'PAID')->where('source', 'flow')->distinct()->pluck('node_id') as $nodeId) {
                $node = $c['nodes'][$nodeId] ?? null;
                if ($node === null) {
                    continue;
                }
                $due = [];
                foreach ($this->due($inst, $node) as $l) {
                    $due[$l['kind']] = $l['amount_cents'];
                }
                foreach ($this->paidByKind((int) $inst->id, $nodeId) as $kind => $cents) {
                    $over = $cents - ($due[$kind] ?? 0);
                    if ($over > 0) {
                        $last = DB::table('pf_payments')->where('instance_id', $inst->id)->where('node_id', $nodeId)->where('status', 'PAID')->orderByDesc('id')->first();
                        $this->refund($inst, $last, [$kind => $over], '多付差额退回', $e);
                    }
                }
            }

            return;
        }
        // A 的身份订单不在这里退：入驻驳回 / 撤回由 A 的 endApplication 全额退；续费付款即已续期，不退
        foreach (DB::table('pf_payments')->where('instance_id', $inst->id)->where('status', 'PAID')->where('source', 'flow')->whereNull('refund_status')->get() as $p) {
            $this->refund($inst, $p, null, '申请未通过 / 已撤回，退回已付款', $e);
        }
    }

    /**
     * 退款：保证金 / 预存款 → billing 类型化钱包 refund-to-cash；年费等 → 标记「待人工退款」并通知平台（billing 的订单退款走双人审核）。
     * 退款策略 none → 不退；manual → 全部转人工。
     *
     * @param  array<string, int>|null  $only  只退这些费用类型的这些金额
     */
    public function refund(object $inst, object $pay, ?array $only, string $reason, Engine $e): void
    {
        $policy = (string) $pay->refund_policy;
        if ($policy === 'none') {
            DB::table('pf_payments')->where('id', $pay->id)->update(['refund_status' => 'NOT_REFUNDABLE', 'updated_at' => now()]);

            return;
        }
        $manual = false;
        $walletRefunds = [];
        foreach (J::dec($pay->lines) as $l) {
            $amount = $only === null ? (int) $l['amount_cents'] : (int) ($only[$l['kind']] ?? 0);
            if ($amount <= 0) {
                continue;
            }
            if ($policy === 'to_cash' && in_array($l['kind'], ['deposit', 'prepay'], true) && ! empty($l['target_wallet_type'])) {
                $walletRefunds[] = [(string) $l['target_wallet_type'], $amount, 'refund:'.$pay->pay_no.':'.$l['kind'].':'.$amount];
            } else {
                $manual = true;
            }
        }
        if ($walletRefunds !== []) {
            // X1（R2 P1-7）：不再直接外发 refund-to-cash（体字段不对、operator 为 0、保证金要双人 → 永远 422）。
            // 交给 Core 的 WalletRefunds：保证金 refund-to-cash（双人转平台审核），预存款只在主体没有在册身份时转现金，失败进补偿队列
            $cid = (int) $inst->company_id;
            $label = $reason.'（'.$inst->instance_no.'）';
            $payId = (int) $pay->id;
            $e->afterCommit(function () use ($walletRefunds, $cid, $label, $payId) {
                $statuses = [];
                foreach ($walletRefunds as [$wallet, $amt, $key]) {
                    $statuses[] = app(\App\Modules\Core\Services\WalletRefunds::class)->refund($cid, $wallet, $amt, $key, $label)['status'];
                }
                $final = match (true) {
                    in_array('FAILED', $statuses, true) => 'MANUAL_REQUIRED',
                    in_array('REVIEW', $statuses, true) || in_array('QUEUED', $statuses, true) => 'REFUNDING',
                    $statuses !== [] && array_unique($statuses) === ['KEPT'] => 'KEPT_IN_WALLET',
                    default => 'REFUNDED',
                };
                DB::table('pf_payments')->where('id', $payId)->where('refund_status', 'REFUNDING')->update(['refund_status' => $final, 'updated_at' => now()]);
            });
        }
        DB::table('pf_payments')->where('id', $pay->id)->update(['refund_status' => $manual ? 'MANUAL_REQUIRED' : 'REFUNDING', 'updated_at' => now()]);
        $e->event($inst, 'refund_requested', ['type' => 'system'], (int) $pay->node_run_id, ['pay_no' => $pay->pay_no, 'manual' => $manual, 'only' => $only], $reason);
        if ($manual) {
            $core = $e->core;
            $pc = Engine::platformCompanyId();
            $e->afterCommit(fn () => $core->todo('flow_refund', $pc, null, '伙伴申请需人工退款：'.$inst->instance_no.'（'.$pay->order_no.'）', 'platform-manage_partner-reviews?instance='.$inst->instance_no, null, 'flow-refund:'.$pay->id));
        }
    }

    /** @return list<array<string, mixed>> */
    public function summary(int $instanceId): array
    {
        return DB::table('pf_payments')->where('instance_id', $instanceId)->orderBy('id')->get()->map(fn ($p) => [
            'pay_no' => $p->pay_no, 'order_no' => $p->order_no, 'node_id' => $p->node_id, 'amount_cents' => (int) $p->amount_cents,
            'paid_cents' => (int) $p->paid_cents, 'status' => $p->status, 'lines' => J::dec($p->lines), 'refund_status' => $p->refund_status,
            'expires_at' => $p->expires_at, 'paid_at' => $p->paid_at,
        ])->all();
    }

    /** 企业端缴费页数据 */
    public function info(object $inst, object $run): array
    {
        $node = $this->engine()->node($inst, $run->node_id);
        $cur = DB::table('pf_payments')->where('node_run_id', $run->id)->orderByDesc('id')->first();
        if ($cur !== null && $cur->status === 'PENDING' && $cur->source === 'core' && $cur->order_no && $this->engine()->core->orderStatus((string) $cur->order_no) === 'PAID') {
            // 回调事件还没到但 A 已记为已付：立即推进
            $this->onPaid(['order_no' => $cur->order_no, 'status' => 'PAID']);
            $cur = DB::table('pf_payments')->where('id', $cur->id)->first();
        }
        if ($cur !== null && $cur->status === 'CREATING') {
            // 建单还没成功：立即再试一次
            $ob = DB::table('pf_outbox')->where('idempotency_key', 'order:'.$cur->pay_no)->value('id');
            if ($ob !== null) {
                $this->engine()->outbox->dispatch([(int) $ob]);
                $cur = DB::table('pf_payments')->where('id', $cur->id)->first();
            }
        }

        return [
            'node_id' => $node['id'], 'name' => $node['name'], 'source' => $cur->source ?? ($this->coreKind($inst, $node) ? 'core' : 'flow'),
            'due' => ($cur->source ?? '') === 'core' ? J::dec($cur->lines) : $this->due($inst, $node), 'paid_by_kind' => $this->paidByKind((int) $inst->id, $node['id']),
            'current' => $cur === null ? null : [
                'pay_no' => $cur->pay_no, 'order_no' => $cur->order_no, 'amount_cents' => (int) $cur->amount_cents, 'lines' => J::dec($cur->lines),
                'status' => $cur->status, 'expires_at' => $cur->expires_at, 'paid_at' => $cur->paid_at,
            ],
            'pay_channels' => (array) ($node['config']['pay_channels'] ?? ['BALANCE', 'TRANSFER']),
            'allow_gift' => (bool) ($node['config']['allow_gift'] ?? false),
            'refund_policy' => (string) ($node['config']['refund_policy'] ?? 'to_cash'),
            'history' => $this->summary((int) $inst->id),
        ];
    }
}
