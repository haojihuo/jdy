<?php

namespace App\Modules\Service\Services;

use App\Modules\Catalog\Services\Catalog;
use App\Modules\Core\Services\Notifier;
use App\Modules\Core\Services\Outbox;
use App\Modules\Core\Services\Sequence;
use App\Modules\Trade\Services\OrderLines;
use App\Modules\Trade\Services\Orders;
use App\Modules\Trade\Services\Settlement;
use App\Modules\Refund\Services\RefundSwitches;
use App\Support\Clock;
use App\Support\MarketException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * 服务工单状态机（M1 §3.7、§5.4；契约 §7.5）。工单状态只经 move() 改（CAS），每步写 mkv_logs。
 *
 *   WAITING_ACTIVATION 待开通：需要进企业，但 partner 的委托总开关关着（W4：createDraft 不判开关，由 partner 侧 MarketFulfil 先判）；
 *                       不起算接单时限，开关打开后自动生成委托草稿并进入待接单；买家也可以选「不进企业，直接开始」
 *   PENDING_ACCEPT → TO_START（伙伴接单）/ CLOSED_REFUNDED（拒单、48 小时未接单：全额自动退 + 评分事件）
 *   TO_START → IN_SERVICE（任一方启动 / 到排期开始日；需进企业的要先确认委托）
 *   IN_SERVICE → TO_ACCEPT（伙伴提交里程碑）→ IN_SERVICE（买家验收且还有下一个 / 驳回）→ COMPLETED（最后一个验收）
 *   驳回 ≥ 3 次 / 任一方申请 → INTERVENING；IN_SERVICE / TO_ACCEPT → TERMINATING（一方申请终止并提保留比例）→ 对方同意 TERMINATED / 不同意 INTERVENING
 *   INTERVENING → 平台裁定继续（回到原状态）/ 终止并定比例（TERMINATED）
 *
 * 钱（M1 §5.4）：已验收的里程碑不退；进行中的按比例；未开始的全额退；人天少用的最后一个里程碑验收时自动退差额。
 * 退款走 MA 的 Orders::refund（source = SERVICE，billing 停在待审由平台审批一次，同总控对售后单人退款的口径）。
 * 结算：每个里程碑验收后推一条结算明细（ServiceSettlement），工单终结且退款到账后补齐行恒等式并带 line_final。
 */
final class WorkOrders
{
    public const TRANSITIONS = [
        'WAITING_ACTIVATION' => ['PENDING_ACCEPT', 'CLOSED_REFUNDED'],
        'PENDING_ACCEPT' => ['TO_START', 'CLOSED_REFUNDED', 'WAITING_ACTIVATION'],
        'TO_START' => ['IN_SERVICE', 'CLOSED_REFUNDED'],
        'IN_SERVICE' => ['TO_ACCEPT', 'TERMINATING', 'INTERVENING', 'TERMINATED'],
        'TO_ACCEPT' => ['IN_SERVICE', 'COMPLETED', 'INTERVENING', 'TERMINATING', 'TERMINATED'],
        'TERMINATING' => ['TERMINATED', 'INTERVENING', 'IN_SERVICE', 'TO_ACCEPT'],
        'INTERVENING' => ['IN_SERVICE', 'TO_ACCEPT', 'TERMINATED', 'COMPLETED'],
        'COMPLETED' => [],
        'TERMINATED' => [],
        'CLOSED_REFUNDED' => [],
    ];

    public const FINAL = ['COMPLETED', 'TERMINATED', 'CLOSED_REFUNDED'];

    /** 买家可以直接取消（全额退）的阶段：未接单 / 已接单未启动 */
    public const CANCELLABLE = ['WAITING_ACTIVATION', 'PENDING_ACCEPT', 'TO_START'];

    public function __construct(
        private readonly Catalog $catalog,
        private readonly Sequence $seq,
        private readonly Outbox $outbox,
        private readonly Notifier $notifier,
        private readonly OrderLines $lines,
        private readonly ServiceSettlement $settlement,
    ) {}

    // ───────────────────────── 建单（ServiceFulfiller::start 调，幂等） ─────────────────────────

    public function createForLine(object $line, object $order): object
    {
        $existing = DB::table('mkv_work_orders')->where('order_line_id', $line->id)->first();
        if ($existing !== null) {
            return $existing;
        }
        $product = $this->catalog->product((int) $line->product_id) ?? throw MarketException::productNotFound();
        $sku = $this->catalog->sku((int) $line->sku_id) ?? throw MarketException::productNotFound();
        $bundleKind = $line->bundle_product_id ? (string) DB::table('mkt_products')->where('id', $line->bundle_product_id)->value('bundle_kind') : null;
        $types = (int) $line->owner_partner_id > 0 ? $this->delegationTypes($product, $sku) : []; // 平台自营服务没有合作关系，不走委托
        $pay = (int) $line->pay_cents;
        $basis = Settlement::basis($line);
        $mandays = $sku['pricing_mode'] === 'PER_MANDAY' ? max(1, (int) $line->qty) : null;
        $afterSale = max((int) config('market_ms2.service.settle_after_days', 3), (int) ($product['after_sale_days'] ?? 0));
        $now = Clock::now();
        $row = [
            'wo_no' => $this->seq->next('SV'), 'order_line_id' => (int) $line->id, 'order_no' => $line->order_no, 'line_no' => (int) $line->line_no,
            'company_id' => (int) $order->company_id, 'product_id' => (int) $line->product_id, 'sku_id' => (int) $line->sku_id,
            'owner_partner_id' => (int) $line->owner_partner_id, 'owner_company_id' => (int) ($product['owner_company_id'] ?? 0),
            'membership_id' => $line->listing_role_id !== null ? (int) $line->listing_role_id : null, 'title' => mb_substr((string) ($line->title ?? $product['title']), 0, 128),
            'pricing_mode' => (string) $sku['pricing_mode'], 'solution' => $bundleKind === 'SOLUTION', 'bundle_product_id' => $line->bundle_product_id,
            'pay_cents' => $pay, 'basis_cents' => $basis, 'commission_bp' => (int) $line->commission_bp, 'after_sale_days' => $afterSale,
            'manday_qty' => $mandays, 'status' => 'PENDING_ACCEPT', 'needs_delegation' => $types !== [], 'delegation_types' => $types ? json_encode($types) : null,
            'delegation_state' => $types !== [] ? 'REQUESTED' : 'NONE',
            'accept_due_at' => $now->addHours((int) config('market_ms2.service.accept_hours', 48))->format('Y-m-d H:i:s'),
            'meta' => json_encode(['sku_spec' => $sku['spec'] ?? null], JSON_UNESCAPED_UNICODE), 'created_at' => now(), 'updated_at' => now(),
        ];
        $inserted = DB::table('mkv_work_orders')->insertOrIgnore($row);
        $wo = DB::table('mkv_work_orders')->where('order_line_id', $line->id)->first();
        if ($inserted === 0) {
            return $wo; // 并发重放：别人已建
        }
        $sku['milestones'] = \App\Modules\Service\SiteBuild\SiteBuild::milestonesFor($product, (array) ($sku['milestones'] ?? [])); // Q3：官网建设服务没自定义里程碑时用模板
        $this->createMilestones($wo, (array) ($sku['milestones'] ?? []));
        $this->log($wo, 'created', null, 'PENDING_ACCEPT', 'system', null, $wo->solution ? '软服一体：软件已交付，服务开始' : null);
        if ($wo->owner_partner_id > 0) {
            // P8：自动建立合作关系（不走 48 小时答复）；需要进企业的，合作建好后再生成委托草稿（P9）
            $this->outbox->enqueue('MS2_COOP', ['wo_id' => (int) $wo->id], 'ms2coop:'.$wo->wo_no);
        }
        $this->notifyPartner($wo, 'market.service.new', '有新的服务订单待接单', '「'.$wo->title.'」请在 '.substr((string) $wo->accept_due_at, 0, 16).' 前接单，超时将全额退款给买家');
        $this->notifyBuyer($wo, 'market.service.created', '服务已开始履约', '「'.$wo->title.'」已通知服务商接单'.($wo->needs_delegation ? '；服务需要进入企业操作，稍后请在「服务商 → 委托」确认委托范围' : ''));
        if (\App\Modules\Service\SiteBuild\SiteBuild::isSiteBuild($product)) { // Q3：官网建设 → 提醒买家在官网后台授权服务商（不走合作伙伴委托）
            $this->notifyBuyer($wo, 'market.service.site_build', '请授权服务商代建官网', '「'.$wo->title.'」需要服务商进入你的官网编辑器：请到「官网 → 代建授权」授权该服务商（只能操作官网，最长 30 天，可随时撤销）', '/website/delegate');
        }

        return $wo;
    }

    /** 里程碑模板 [{name, pct}]（pct 是百分数，合计 100；空 = 一个「交付验收」）；金额按比例切，尾差归最后一个 */
    private function createMilestones(object $wo, array $tpl): void
    {
        $tpl = array_values(array_filter($tpl, fn ($m) => is_array($m) && (float) ($m['pct'] ?? 0) > 0));
        if ($tpl === [] || abs(array_sum(array_map(fn ($m) => (float) $m['pct'], $tpl)) - 100) > 0.01) {
            $tpl = [['name' => '交付验收', 'pct' => 100]];
        }
        $leftPay = (int) $wo->pay_cents;
        $leftBasis = (int) $wo->basis_cents;
        $last = count($tpl) - 1;
        foreach ($tpl as $i => $m) {
            $bp = (int) round((float) $m['pct'] * 100);
            $pay = $i === $last ? $leftPay : intdiv((int) $wo->pay_cents * $bp, 10000);
            $basis = $i === $last ? $leftBasis : intdiv((int) $wo->basis_cents * $bp, 10000);
            $leftPay -= $pay;
            $leftBasis -= $basis;
            DB::table('mkv_milestones')->insert(['work_order_id' => $wo->id, 'no' => $i + 1, 'name' => mb_substr((string) ($m['name'] ?? '里程碑 '.($i + 1)), 0, 64),
                'pct_bp' => $bp, 'pay_cents' => $pay, 'basis_cents' => $basis, 'status' => 'PENDING', 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    /** 服务包声明的委托类型（商品 meta.delegation.types 或 SKU spec.delegation_types），只认 build_new / modify / data */
    private function delegationTypes(array $product, array $sku): array
    {
        $raw = $sku['spec']['delegation_types'] ?? ($product['meta']['delegation']['types'] ?? ($product['meta']['delegation_types'] ?? []));

        return array_values(array_intersect((array) config('market_ms2.service.delegation_types'), array_map('strval', (array) $raw)));
    }

    // ───────────────────────── P8 / P9（Outbox 处理器） ─────────────────────────

    public function ensureCooperation(int $woId): void
    {
        $wo = $this->find($woId);
        if ($wo->cooperation_id === null) {
            $d = app(FulfilClient::class)->cooperation(['company_id' => (int) $wo->company_id, 'subject_id' => (int) $wo->owner_partner_id,
                'membership_id' => $wo->membership_id, 'order_no' => $wo->order_no, 'line_no' => (int) $wo->line_no, 'ref' => $wo->wo_no]);
            DB::table('mkv_work_orders')->where('id', $wo->id)->update(['cooperation_id' => (int) ($d['cooperation_id'] ?? 0) ?: null, 'updated_at' => now()]);
            $this->log($wo, 'cooperation', null, null, 'system', null, '已自动建立合作关系 #'.($d['cooperation_id'] ?? ''));
        }
        if ($wo->needs_delegation && in_array($wo->delegation_state, ['REQUESTED', 'DISABLED', 'FAILED'], true) && ! in_array($wo->status, self::FINAL, true)) {
            $this->requestDraft($woId);
        }
    }

    /**
     * P9：生成委托草稿。partner 侧委托总开关关着 → FEATURE_DISABLED：工单进「待开通」（不起算接单时限），按 draft_retry_minutes 重试。
     * 其他业务拒绝（如合作关系不成立）记 FAILED 并通知平台，不阻塞服务本身。连不上 → 抛出，Outbox 退避重试。
     */
    public function requestDraft(int $woId): void
    {
        $wo = $this->find($woId);
        if (! $wo->needs_delegation || in_array($wo->delegation_state, ['DRAFT', 'ACTIVE', 'SKIPPED', 'ENDED'], true) || in_array($wo->status, self::FINAL, true)) {
            return;
        }
        try {
            $d = app(FulfilClient::class)->delegationDraft([
                'company_id' => (int) $wo->company_id, 'subject_id' => (int) $wo->owner_partner_id, 'membership_id' => $wo->membership_id,
                'order_no' => $wo->order_no, 'line_no' => (int) $wo->line_no, 'order_line_id' => (int) $wo->order_line_id, 'work_order_no' => $wo->wo_no,
                'types' => json_decode((string) $wo->delegation_types, true) ?: [], 'title' => $wo->title,
                'requirement_md' => '应用市场服务订单 '.$wo->order_no.' 第 '.$wo->line_no.' 行「'.$wo->title.'」（工单 '.$wo->wo_no.'）。委托期限与服务工单绑定，请确认委托范围后发送给服务商。',
            ]);
        } catch (MarketException $e) {
            if ($e->errorCode === 'FEATURE_DISABLED') {
                DB::table('mkv_work_orders')->where('id', $wo->id)->update(['delegation_state' => 'DISABLED', 'updated_at' => now()]);
                if ($wo->status === 'PENDING_ACCEPT' && $wo->accepted_at === null) {
                    $this->move($wo, 'WAITING_ACTIVATION', 'waiting_activation', 'system', null, '委托功能暂未开通，服务子项待开通', ['accept_due_at' => null]);
                    $this->notifyBuyer($wo, 'market.service.waiting', '服务待开通', '「'.$wo->title.'」需要服务商进入企业操作，委托功能开通后会自动生成委托草稿；也可以在服务工单里选择「不进企业，直接开始」');
                    $this->notifyPartner($wo, 'market.service.waiting', '服务订单待开通', '「'.$wo->title.'」需要进企业，委托功能开通后才进入待接单');
                }

                return;
            }
            if ($e->errorCode === 'UPSTREAM_UNAVAILABLE') {
                throw $e;
            }
            DB::table('mkv_work_orders')->where('id', $wo->id)->update(['delegation_state' => 'FAILED', 'updated_at' => now()]);
            $this->log($wo, 'delegation_failed', null, null, 'system', null, $e->errorCode.'：'.$e->getMessage());
            $this->notifier->notify('market.service.delegation_failed', [['company_id' => 0, 'role' => 'PLATFORM_ADMIN']], ['title' => '服务工单委托草稿生成失败', 'content' => $wo->wo_no.' '.$e->errorCode, 'link' => '/platform-manage/market-orders', 'ref' => 'svdf:'.$wo->wo_no]);

            return;
        }
        $manual = ($d['state'] ?? 'DRAFT') === 'MANUAL';
        DB::table('mkv_work_orders')->where('id', $wo->id)->update(['delegation_state' => 'DRAFT', 'delegation_id' => (int) ($d['delegation_id'] ?? 0) ?: null,
            'delegation_no' => $d['delegation_no'] ?? null, 'updated_at' => now()]);
        $this->log($wo, 'delegation_draft', null, null, 'system', null, $manual ? '委托范围需要买家自己勾选：买家新建发给该服务商的委托会自动关联本工单' : '已生成委托草稿 '.($d['delegation_no'] ?? ''));
        $fresh = $this->find($woId);
        if ($fresh->status === 'WAITING_ACTIVATION') {
            $this->move($fresh, 'PENDING_ACCEPT', 'activated', 'system', null, '委托功能已开通', ['accept_due_at' => Clock::now()->addHours((int) config('market_ms2.service.accept_hours', 48))->format('Y-m-d H:i:s')]);
        }
        $this->notifyBuyer($fresh, 'market.service.delegation_draft', '请确认委托范围', $manual
            ? '「'.$wo->title.'」需要服务商进入企业操作：请到「服务商 → 委托」新建委托、选择该服务商并勾选系统 / 栏目范围后发送'
            : '「'.$wo->title.'」已生成委托草稿 '.($d['delegation_no'] ?? '').'，请到「服务商 → 委托」确认范围并发送给服务商', '/service-provider/delegations');
    }

    /** partner 转来的委托事件（fulfil.delegation.*）：只关心是否生效 / 结束 */
    public function onDelegationEvent(string $type, array $p): void
    {
        $wo = DB::table('mkv_work_orders')->where('wo_no', (string) ($p['work_order_no'] ?? ''))->first()
            ?? DB::table('mkv_work_orders')->where('delegation_id', (int) ($p['delegation_id'] ?? 0))->where('delegation_id', '>', 0)->first();
        if ($wo === null) {
            return;
        }
        $event = substr($type, strrpos($type, '.') + 1);
        // created = 客户已确认范围并发给服务商（还要服务商接受）；accepted = 生效，可以启动服务
        $state = match ($event) {
            'accepted', 'confirmed' => 'ACTIVE',
            'created' => in_array($wo->delegation_state, ['ACTIVE', 'ENDED'], true) ? null : 'DRAFT',
            'terminated', 'declined', 'accept_expired', 'completed', 'cancelled', 'expired' => 'ENDED',
            default => null,
        };
        if ($state !== null && $state !== $wo->delegation_state) {
            DB::table('mkv_work_orders')->where('id', $wo->id)->update(['delegation_state' => $state, 'delegation_id' => $wo->delegation_id ?? ((int) ($p['delegation_id'] ?? 0) ?: null), 'updated_at' => now()]);
            $this->log($wo, 'delegation_'.$event, null, null, 'system', null, $p['delegation_no'] ?? null);
        }
    }

    // ───────────────────────── 伙伴动作 ─────────────────────────

    public function partnerAccept(object $wo, int $userId, ?string $startAt): object
    {
        $start = $startAt ? (Clock::parse($startAt) ?? throw MarketException::validation(['scheduled_start_at' => ['时间格式不对']])) : Clock::now();
        $this->move($wo, 'TO_START', 'accept', 'partner', $userId, '排期开始 '.$start->format('Y-m-d'), ['accepted_at' => Clock::ts(), 'scheduled_start_at' => $start->format('Y-m-d H:i:s')]);
        $this->notifyBuyer($wo, 'market.service.accepted', '服务商已接单', '「'.$wo->title.'」排期 '.$start->format('Y-m-d').' 开始');

        return $this->find((int) $wo->id);
    }

    public function partnerReject(object $wo, int $userId, string $reason): object
    {
        if ($wo->status !== 'PENDING_ACCEPT') {
            throw MarketException::stateConflict((string) $wo->status, ['PENDING_ACCEPT'], '只有待接单的工单能拒单');
        }
        RefundSwitches::assert('service_not_started', $this->paidAt($wo));
        $this->closeAndRefund($wo, 'partner', $userId, '服务商拒单：'.$reason, 'rejected');

        return $this->find((int) $wo->id);
    }

    public function start(object $wo, string $side, ?int $userId): object
    {
        if ($wo->status !== 'TO_START') {
            throw MarketException::stateConflict((string) $wo->status, ['TO_START'], '只有已接单待启动的工单能启动');
        }
        if ($wo->needs_delegation && ! in_array($wo->delegation_state, ['ACTIVE', 'SKIPPED'], true)) {
            throw MarketException::stateConflict('DELEGATION_'.$wo->delegation_state, ['ACTIVE', 'SKIPPED'], '这项服务需要进入企业操作：请买家先在「服务商 → 委托」确认委托范围并发送，服务商接受后再启动');
        }
        $this->move($wo, 'IN_SERVICE', 'start', $side, $userId, null, ['started_at' => Clock::ts()]);
        DB::table('mkv_milestones')->where('work_order_id', $wo->id)->where('no', 1)->where('status', 'PENDING')->update(['status' => 'IN_PROGRESS', 'updated_at' => now()]);

        return $this->find((int) $wo->id);
    }

    public function submitMilestone(object $wo, int $no, int $userId, array $deliverable, ?float $mandays): object
    {
        if ($wo->status !== 'IN_SERVICE') {
            throw MarketException::stateConflict((string) $wo->status, ['IN_SERVICE'], '服务中才能提交里程碑');
        }
        $m = $this->milestone($wo, $no);
        if ($m->status !== 'IN_PROGRESS') {
            throw MarketException::stateConflict((string) $m->status, ['IN_PROGRESS'], '只能提交进行中的里程碑');
        }
        if ($wo->manday_qty !== null && $mandays === null) {
            throw MarketException::validation(['mandays' => ['人天类服务提交里程碑要附本阶段实际人天']]);
        }
        if ($mandays !== null && ($mandays < 0 || (float) $wo->manday_used + $mandays - (float) ($m->mandays ?? 0) > (float) ($wo->manday_qty ?? PHP_INT_MAX) + 0.001)) {
            throw MarketException::validation(['mandays' => ['累计人天不能超过购买的 '.$wo->manday_qty.' 人天']]);
        }
        DB::transaction(function () use ($wo, $m, $deliverable, $mandays, $userId) {
            DB::table('mkv_milestones')->where('id', $m->id)->update(['status' => 'SUBMITTED', 'deliverable' => json_encode($deliverable, JSON_UNESCAPED_UNICODE),
                'mandays' => $mandays, 'submitted_at' => Clock::ts(),
                'auto_accept_at' => Clock::now()->addDays((int) config('market_ms2.service.auto_accept_days', 7))->format('Y-m-d H:i:s'), 'updated_at' => now()]);
            if ($mandays !== null) {
                DB::table('mkv_work_orders')->where('id', $wo->id)->update(['manday_used' => DB::table('mkv_milestones')->where('work_order_id', $wo->id)->sum('mandays')]);
            }
            $this->move($wo, 'TO_ACCEPT', 'submit', 'partner', $userId, '提交第 '.$m->no.' 个里程碑「'.$m->name.'」', [], (int) $m->no);
        });
        $this->notifyBuyer($wo, 'market.service.submitted', '服务里程碑待验收', '「'.$wo->title.'」第 '.$m->no.' 个里程碑「'.$m->name.'」已提交，7 天内未处理将自动验收');

        return $this->find((int) $wo->id);
    }

    // ───────────────────────── 买家动作 ─────────────────────────

    /** 验收（买家 / 7 天自动 / 平台裁定）：推这个里程碑的结算明细；最后一个验收 → 人天差额退款、工单完成、订单行交付 */
    public function acceptMilestone(object $wo, int $no, string $by, ?int $userId): object
    {
        if ($wo->status !== 'TO_ACCEPT' && ! ($by === 'platform' && $wo->status === 'INTERVENING')) {
            throw MarketException::stateConflict((string) $wo->status, ['TO_ACCEPT'], '没有待验收的里程碑');
        }
        $m = $this->milestone($wo, $no);
        if ($m->status !== 'SUBMITTED') {
            throw MarketException::stateConflict((string) $m->status, ['SUBMITTED'], '这个里程碑不在待验收状态');
        }
        $isLast = ! DB::table('mkv_milestones')->where('work_order_id', $wo->id)->where('no', '>', $m->no)->exists();
        $keptBasis = (int) $m->basis_cents;
        $refund = 0;
        if ($isLast && $wo->manday_qty !== null) {
            // 人天类：实际少于购买 → 最后一个里程碑验收时按比例自动退差额（M1 §3.7）
            $used = (float) DB::table('mkv_milestones')->where('work_order_id', $wo->id)->sum('mandays');
            $short = max(0.0, (float) $wo->manday_qty - $used);
            if ($short > 0 && RefundSwitches::allowed('service_manday', $this->paidAt($wo))) {
                $refund = min((int) $m->pay_cents, (int) floor((int) $wo->pay_cents * $short / (float) $wo->manday_qty));
                $keptBasis = max(0, $keptBasis - (int) floor((int) $wo->basis_cents * $short / (float) $wo->manday_qty));
            }
        }
        DB::transaction(function () use ($wo, $m, $by, $userId, $keptBasis, $refund, $isLast) {
            $won = DB::table('mkv_milestones')->where('id', $m->id)->where('status', 'SUBMITTED')->update(['status' => 'ACCEPTED', 'accepted_at' => Clock::ts(), 'accepted_by' => $by,
                'kept_basis_cents' => $keptBasis, 'refund_cents' => $refund, 'updated_at' => now()]);
            if ($won !== 1) {
                throw MarketException::stateConflict('ACCEPTED', [], '里程碑刚刚已被验收');
            }
            if ($isLast) {
                $this->move($wo, 'COMPLETED', 'accept', $by === 'buyer' ? 'buyer' : ($by === 'auto' ? 'system' : 'platform'), $userId, '第 '.$m->no.' 个里程碑验收（最后一个）', ['finished_at' => Clock::ts()], (int) $m->no);
            } else {
                $this->move($wo, 'IN_SERVICE', 'accept', $by === 'buyer' ? 'buyer' : ($by === 'auto' ? 'system' : 'platform'), $userId, '第 '.$m->no.' 个里程碑验收', [], (int) $m->no);
                DB::table('mkv_milestones')->where('work_order_id', $wo->id)->where('no', $m->no + 1)->where('status', 'PENDING')->update(['status' => 'IN_PROGRESS', 'updated_at' => now()]);
            }
        });
        $wo = $this->find((int) $wo->id);
        $this->settlement->pushMilestone($wo, $this->milestone($wo, (int) $m->no));
        $this->scoreEvent($wo, 'market.service.accepted', 'acc:'.$m->no, ['milestone_no' => (int) $m->no, 'accepted_by' => $by]);
        if ($refund > 0) {
            $this->refund($wo, $refund, 'manday', '人天少于购买，按比例退差额', 'system', 0);
        }
        if ($isLast) {
            $this->deliverLine($wo);
            $this->settlement->finalize($wo);
        }
        $this->notifyPartner($wo, 'market.service.milestone_accepted', '里程碑已验收', '「'.$wo->title.'」第 '.$m->no.' 个里程碑已验收'.($by === 'auto' ? '（买家 7 天未处理，自动验收）' : ''));

        return $wo;
    }

    public function rejectMilestone(object $wo, int $no, int $userId, string $reason): object
    {
        if ($wo->status !== 'TO_ACCEPT') {
            throw MarketException::stateConflict((string) $wo->status, ['TO_ACCEPT'], '没有待验收的里程碑');
        }
        $m = $this->milestone($wo, $no);
        if ($m->status !== 'SUBMITTED') {
            throw MarketException::stateConflict((string) $m->status, ['SUBMITTED'], '这个里程碑不在待验收状态');
        }
        $count = (int) $m->reject_count + 1;
        $limit = (int) config('market_ms2.service.reject_limit', 3);
        DB::transaction(function () use ($wo, $m, $count, $userId, $reason, $limit) {
            DB::table('mkv_milestones')->where('id', $m->id)->update(['status' => 'IN_PROGRESS', 'reject_count' => $count, 'auto_accept_at' => null, 'updated_at' => now()]);
            $this->move($wo, 'IN_SERVICE', 'reject', 'buyer', $userId, '驳回第 '.$m->no.' 个里程碑（第 '.$count.' 次）：'.$reason, [], (int) $m->no);
            if ($count >= $limit) {
                $this->move($this->find((int) $wo->id), 'INTERVENING', 'auto_intervene', 'system', null, '同一里程碑驳回 '.$count.' 次，转平台介入', ['prev_status' => 'IN_SERVICE']);
            }
        });
        $count >= $limit && $this->notifyPlatform($wo, '服务工单需要裁定', '同一里程碑被驳回 '.$count.' 次');
        $this->notifyPartner($wo, 'market.service.rejected', '里程碑被驳回', '「'.$wo->title.'」第 '.$m->no.' 个里程碑被驳回：'.$reason.($count >= $limit ? '；已转平台介入' : ''));

        return $this->find((int) $wo->id);
    }

    /** 买家取消（未接单 / 已接单未启动 / 待开通）：全额退（M1 §5.4） */
    public function buyerCancel(object $wo, int $userId, string $reason): object
    {
        if (! in_array($wo->status, self::CANCELLABLE, true)) {
            throw MarketException::stateConflict((string) $wo->status, self::CANCELLABLE, '服务已启动，请走「申请终止」');
        }
        RefundSwitches::assert('service_not_started', $this->paidAt($wo));
        $this->closeAndRefund($wo, 'buyer', $userId, '买家取消：'.$reason, 'cancelled');

        return $this->find((int) $wo->id);
    }

    /** 待开通时买家选择「不进企业，直接开始」：跳过委托，进入待接单并起算接单时限 */
    public function skipDelegation(object $wo, int $userId): object
    {
        if (! $wo->needs_delegation || ! in_array($wo->delegation_state, ['REQUESTED', 'DISABLED', 'FAILED', 'DRAFT'], true) || in_array($wo->status, self::FINAL, true)) {
            throw MarketException::stateConflict((string) $wo->delegation_state, ['REQUESTED', 'DISABLED', 'FAILED', 'DRAFT'], '这张工单不需要或已经确认了委托');
        }
        DB::table('mkv_work_orders')->where('id', $wo->id)->update(['delegation_state' => 'SKIPPED', 'updated_at' => now()]);
        $this->log($wo, 'skip_delegation', null, null, 'buyer', $userId, '买家选择不进企业，直接开始');
        $wo = $this->find((int) $wo->id);
        if ($wo->status === 'WAITING_ACTIVATION') {
            $this->move($wo, 'PENDING_ACCEPT', 'activated', 'buyer', $userId, '不进企业，直接开始', ['accept_due_at' => Clock::now()->addHours((int) config('market_ms2.service.accept_hours', 48))->format('Y-m-d H:i:s')]);
        }

        return $this->find((int) $wo->id);
    }

    // ───────────────────────── 终止与介入（两边） ─────────────────────────

    public function requestTerminate(object $wo, string $side, int $userId, int $ratioBp, string $reason): object
    {
        if (! in_array($wo->status, ['IN_SERVICE', 'TO_ACCEPT'], true)) {
            throw MarketException::stateConflict((string) $wo->status, ['IN_SERVICE', 'TO_ACCEPT'], '服务中才能申请终止（未启动的请直接取消）');
        }
        RefundSwitches::assert('service_terminate', $this->paidAt($wo), '服务已经开工，不能自助终止退款；有争议可以申请平台介入');
        $this->move($wo, 'TERMINATING', 'terminate_request', $side, $userId, '提议进行中里程碑伙伴保留 '.($ratioBp / 100).'%：'.$reason,
            ['prev_status' => $wo->status, 'terminate_side' => $side, 'terminate_ratio_bp' => $this->ratio($ratioBp), 'terminate_reason' => mb_substr($reason, 0, 1000)]);
        $side === 'buyer'
            ? $this->notifyPartner($wo, 'market.service.terminate', '买家申请终止服务', '「'.$wo->title.'」买家申请终止，请同意或转平台介入')
            : $this->notifyBuyer($wo, 'market.service.terminate', '服务商申请终止服务', '「'.$wo->title.'」服务商申请终止，请同意或转平台介入');

        return $this->find((int) $wo->id);
    }

    /** 对方答复：agree → 按提议比例终止；disagree → 平台介入；发起方 withdraw → 回到原状态 */
    public function respondTerminate(object $wo, string $side, int $userId, string $act): object
    {
        if ($wo->status !== 'TERMINATING') {
            throw MarketException::stateConflict((string) $wo->status, ['TERMINATING'], '没有在协商终止');
        }
        if ($act === 'withdraw') {
            if ($side !== $wo->terminate_side) {
                throw MarketException::staffForbidden('只有发起方能撤回终止申请');
            }
            $this->move($wo, (string) $wo->prev_status, 'terminate_withdraw', $side, $userId, null, ['terminate_side' => null, 'terminate_ratio_bp' => null]);
            $this->restartAcceptClock($wo, (string) $wo->prev_status);

            return $this->find((int) $wo->id);
        }
        if ($side === $wo->terminate_side) {
            throw MarketException::staffForbidden('终止申请要由对方答复');
        }
        if ($act === 'agree') {
            return $this->terminate($wo, (int) $wo->terminate_ratio_bp, $side, $userId, '双方同意终止');
        }
        $this->move($wo, 'INTERVENING', 'terminate_disagree', $side, $userId, '不同意终止比例，转平台介入');
        $this->notifyPlatform($wo, '服务工单需要裁定', '双方没谈拢终止比例');

        return $this->find((int) $wo->id);
    }

    public function intervene(object $wo, string $side, int $userId, string $reason): object
    {
        if (! in_array($wo->status, ['IN_SERVICE', 'TO_ACCEPT', 'TERMINATING'], true)) {
            throw MarketException::stateConflict((string) $wo->status, ['IN_SERVICE', 'TO_ACCEPT', 'TERMINATING'], '当前状态不能申请平台介入');
        }
        $this->move($wo, 'INTERVENING', 'intervene', $side, $userId, $reason, ['prev_status' => $wo->status === 'TERMINATING' ? $wo->prev_status : $wo->status]);
        $this->notifier->notify('market.service.intervene', [['company_id' => 0, 'role' => 'PLATFORM_ADMIN']], ['title' => '服务工单申请平台介入', 'content' => $wo->wo_no.'：'.$reason, 'link' => '/platform-manage/market-orders', 'ref' => 'svi:'.$wo->wo_no]);

        return $this->find((int) $wo->id);
    }

    /** 平台裁定：continue（回到原状态）/ accept（裁定当前里程碑验收）/ terminate（按伙伴保留比例终止） */
    public function arbitrate(object $wo, int $adminId, string $decision, ?int $ratioBp, string $note): object
    {
        if ($wo->status !== 'INTERVENING') {
            throw MarketException::stateConflict((string) $wo->status, ['INTERVENING'], '只有平台介入中的工单能裁定');
        }

        return match ($decision) {
            'continue' => (function () use ($wo, $adminId, $note) {
                $to = in_array($wo->prev_status, ['IN_SERVICE', 'TO_ACCEPT'], true) ? (string) $wo->prev_status : 'IN_SERVICE';
                $this->move($wo, $to, 'arbitrate_continue', 'platform', $adminId, $note, ['terminate_side' => null, 'terminate_ratio_bp' => null]);
                $this->restartAcceptClock($wo, $to);

                return $this->find((int) $wo->id);
            })(),
            'accept' => $this->acceptMilestone($wo, (int) (DB::table('mkv_milestones')->where('work_order_id', $wo->id)->where('status', 'SUBMITTED')->value('no')
                ?? throw MarketException::stateConflict('NO_SUBMITTED', [], '没有已提交的里程碑可裁定验收')), 'platform', $adminId),
            'terminate' => $this->terminate($wo, $this->ratio((int) $ratioBp), 'platform', $adminId, '平台裁定终止：'.$note),
            default => throw MarketException::validation(['decision' => ['只能是 continue / accept / terminate']]),
        };
    }

    // ───────────────────────── 钱 ─────────────────────────

    /**
     * 终止（M1 §5.4）：已验收的不动；进行中（含已提交未验收）的按伙伴保留比例；未开始的全额退。
     * 伙伴保留部分推结算明细；退款合计一次提交（source = SERVICE）。
     */
    public function terminate(object $wo, int $ratioBp, string $side, int $userId, string $note): object
    {
        $ratioBp = $this->ratio($ratioBp);
        $refund = 0;
        $kept = [];
        DB::transaction(function () use ($wo, $ratioBp, $side, $userId, $note, &$refund, &$kept) {
            foreach (DB::table('mkv_milestones')->where('work_order_id', $wo->id)->orderBy('no')->lockForUpdate()->get() as $m) {
                if (in_array($m->status, ['IN_PROGRESS', 'SUBMITTED'], true)) {
                    $keepBasis = intdiv((int) $m->basis_cents * $ratioBp, 10000);
                    $back = (int) $m->pay_cents - intdiv((int) $m->pay_cents * $ratioBp, 10000);
                    DB::table('mkv_milestones')->where('id', $m->id)->update(['status' => 'SETTLED_PART', 'kept_basis_cents' => $keepBasis, 'refund_cents' => $back, 'accepted_at' => Clock::ts(), 'accepted_by' => 'terminate', 'updated_at' => now()]);
                    $refund += $back;
                    if ($keepBasis > 0) {
                        $kept[] = (int) $m->no;
                    }
                } elseif ($m->status === 'PENDING') {
                    DB::table('mkv_milestones')->where('id', $m->id)->update(['status' => 'REFUNDED', 'refund_cents' => (int) $m->pay_cents, 'updated_at' => now()]);
                    $refund += (int) $m->pay_cents;
                }
            }
            $this->move($wo, 'TERMINATED', 'terminate', $side, $userId, $note.'（进行中里程碑伙伴保留 '.($ratioBp / 100).'%）', ['terminate_ratio_bp' => $ratioBp, 'finished_at' => Clock::ts()]);
        });
        $wo = $this->find((int) $wo->id);
        foreach ($kept as $no) {
            $this->settlement->pushMilestone($wo, $this->milestone($wo, $no));
        }
        if ($refund > 0) {
            $this->refund($wo, $refund, 'terminate', '服务终止：未开始与进行中未保留部分退款', $side === 'platform' ? 'platform' : $side, $userId);
        }
        if (DB::table('mkv_milestones')->where('work_order_id', $wo->id)->where('kept_basis_cents', '>', 0)->exists()
            || DB::table('mkv_milestones')->where('work_order_id', $wo->id)->where('status', 'ACCEPTED')->exists()) {
            $this->deliverLine($wo);
        }
        $this->settlement->finalize($this->find((int) $wo->id));
        $this->notifyBuyer($wo, 'market.service.terminated', '服务已终止', '「'.$wo->title.'」已终止'.($refund > 0 ? '，退款 ¥'.number_format($refund / 100, 2).' 将退回企业余额' : ''));
        $this->notifyPartner($wo, 'market.service.terminated', '服务已终止', '「'.$wo->title.'」已终止');

        return $this->find((int) $wo->id);
    }

    /** 未开始就结束（拒单、超时未接单、买家取消）：全额退，工单 CLOSED_REFUNDED */
    public function closeAndRefund(object $wo, string $side, ?int $userId, string $note, string $reasonCode): void
    {
        DB::transaction(function () use ($wo, $side, $userId, $note) {
            DB::table('mkv_milestones')->where('work_order_id', $wo->id)->update(['status' => 'REFUNDED', 'refund_cents' => DB::raw('pay_cents'), 'updated_at' => now()]);
            $this->move($wo, 'CLOSED_REFUNDED', 'close', $side, $userId, $note, ['finished_at' => Clock::ts()]);
        });
        $wo = $this->find((int) $wo->id);
        $this->refund($wo, (int) $wo->pay_cents, 'close', $note, $side, (int) $userId);
        if (in_array($reasonCode, ['rejected', 'accept_timeout'], true)) {
            $this->scoreEvent($wo, 'market.service.milestone_overdue', $reasonCode, ['reason' => $reasonCode]);
        }
        $this->notifyBuyer($wo, 'market.service.closed', '服务订单已关闭', '「'.$wo->title.'」'.$note.'，全额退款将退回企业余额');
        $this->notifyPartner($wo, 'market.service.closed', '服务订单已关闭', '「'.$wo->title.'」'.$note);
    }

    private function paidAt(object $wo): ?string
    {
        return DB::table('mkt_orders')->where('order_no', $wo->order_no)->value('paid_at');
    }

    /** 退款经 MA 的 Orders::refund（幂等键 svc:<工单>:<原因>）；0 元行直接本地生效。平台 / 买家原因（取消）按伙伴不承担 */
    private function refund(object $wo, int $amount, string $tag, string $reason, string $side, int $userId): void
    {
        if ($amount <= 0) {
            return;
        }
        $order = DB::table('mkt_orders')->where('order_no', $wo->order_no)->first() ?? throw MarketException::orderNotFound();
        DB::table('mkv_work_orders')->where('id', $wo->id)->update(['refund_planned_cents' => DB::raw('refund_planned_cents + '.$amount), 'updated_at' => now()]);
        try {
            app(Orders::class)->refund($order, [['line_no' => (int) $wo->line_no, 'amount_cents' => $amount, 'revoke' => true, 'uninstall' => false]],
                mb_substr($reason, 0, 255), 'svc:'.$wo->wo_no.':'.$tag, 'SERVICE', (int) $wo->id, $userId, $side === 'buyer' ? 'PLATFORM' : 'PARTNER', 0, ['close' => 'service_not_started', 'manday' => 'service_manday'][$tag] ?? 'service_terminate');
        } catch (MarketException $e) {
            // billing 暂时不可用：退款单已落 mkt_refunds（PENDING），MA 兜底任务会重提
            if ($e->errorCode !== 'UPSTREAM_UNAVAILABLE') {
                throw $e;
            }
        }
        $this->log($wo, 'refund', null, null, 'system', null, $tag.' ¥'.number_format($amount / 100, 2));
    }

    /** 订单行「已交付」：售后期从此起算，之后 MA 自动完成（行状态只经 OrderLines::mark） */
    private function deliverLine(object $wo): void
    {
        $l = DB::table('mkt_order_lines')->where('id', $wo->order_line_id)->first();
        if ($l !== null && in_array($l->status, ['IN_SERVICE', 'PART_REFUNDED'], true)) {
            $this->lines->mark((int) $l->id, 'DELIVERED', ['reason' => '服务工单 '.$wo->wo_no.' '.($wo->status === 'COMPLETED' ? '全部里程碑验收' : '终止结算')]);
        }
    }

    /** MA 售后 / 平台退了这一行（LineFulfiller::onRefund）：整行退完而工单还没终结 → 关闭工单；退款到账后补齐结算恒等式 */
    public function onLineRefunded(object $line): void
    {
        $wo = DB::table('mkv_work_orders')->where('order_line_id', $line->id)->first();
        if ($wo === null) {
            return;
        }
        if ($line->status === 'REFUNDED' && ! in_array($wo->status, self::FINAL, true)) {
            DB::table('mkv_milestones')->where('work_order_id', $wo->id)->whereIn('status', ['PENDING', 'IN_PROGRESS', 'SUBMITTED'])->update(['status' => 'REFUNDED', 'refund_cents' => DB::raw('pay_cents'), 'updated_at' => now()]);
            $this->move($wo, 'CLOSED_REFUNDED', 'line_refunded', 'platform', null, '订单行已全额退款（售后）', ['finished_at' => Clock::ts()]);
        }
        $this->settlement->finalize($this->find((int) $wo->id));
    }

    // ───────────────────────── 定时 ─────────────────────────

    /** 每分钟：接单超时全额退、到排期开始日自动启动、里程碑 7 天自动验收、待开通重试委托草稿 */
    public function sweep(int $limit = 100): array
    {
        $now = Clock::ts();
        $out = ['accept_timeout' => 0, 'auto_start' => 0, 'auto_accept' => 0, 'draft_retry' => 0, 'terminate_timeout' => 0, 'reminded' => 0, 'finalize' => 0];
        foreach (DB::table('mkv_work_orders')->where('status', 'PENDING_ACCEPT')->whereNotNull('accept_due_at')->where('accept_due_at', '<=', $now)->limit($limit)->get() as $wo) {
            if (! RefundSwitches::allowed('service_not_started', $this->paidAt($wo))) {
                Cache::add('mkt:svc-accept-late:'.$wo->id, 1, 86400) && $this->notifyPlatform($wo, '服务工单超时没人接', '自动退款已关闭，请人工处理');

                continue;
            }
            $this->safely(function () use ($wo) {
                $this->closeAndRefund($wo, 'system', null, '服务商超过 '.config('market_ms2.service.accept_hours', 48).' 小时未接单，自动关闭', 'accept_timeout');
            }, $out, 'accept_timeout');
        }
        foreach (DB::table('mkv_work_orders')->where('status', 'TO_START')->where('scheduled_start_at', '<=', $now)->limit($limit)->get() as $wo) {
            if ($wo->needs_delegation && ! in_array($wo->delegation_state, ['ACTIVE', 'SKIPPED'], true)) {
                continue; // 等买家确认委托
            }
            $this->safely(fn () => $this->start($wo, 'system', null), $out, 'auto_start');
        }
        foreach (DB::table('mkv_milestones')->where('status', 'SUBMITTED')->whereNotNull('auto_accept_at')->where('auto_accept_at', '<=', $now)->limit($limit)->get() as $m) {
            $wo = DB::table('mkv_work_orders')->where('id', $m->work_order_id)->first();
            if ($wo !== null && $wo->status === 'TO_ACCEPT') {
                $this->safely(fn () => $this->acceptMilestone($wo, (int) $m->no, 'auto', null), $out, 'auto_accept');
            }
        }
        $retryBefore = Clock::now()->subMinutes((int) config('market_ms2.service.draft_retry_minutes', 60))->format('Y-m-d H:i:s');
        foreach (DB::table('mkv_work_orders')->where('delegation_state', 'DISABLED')->whereNotIn('status', self::FINAL)->where('updated_at', '<=', $retryBefore)->limit($limit)->get() as $wo) {
            DB::table('mkv_work_orders')->where('id', $wo->id)->update(['updated_at' => now()]);
            $this->outbox->enqueue('MS2_DRAFT', ['wo_id' => (int) $wo->id], 'ms2draft:'.$wo->wo_no.':'.Clock::now()->format('YmdH'));
            $out['draft_retry']++;
        }
        // 申请终止后对方一直不答复 → 转平台介入（否则会无限期卡住）
        $days = (int) config('market_ms2.service.terminate_reply_days', 7);
        foreach (DB::table('mkv_work_orders')->where('status', 'TERMINATING')->where('updated_at', '<=', Clock::ts(Clock::now()->subDays($days)))->limit($limit)->get() as $wo) {
            $this->safely(function () use ($wo, $days) {
                $this->move($wo, 'INTERVENING', 'terminate_timeout', 'system', null, '终止申请 '.$days.' 天没有答复，转平台介入');
                $this->notifyPlatform($wo, '服务工单需要裁定', '终止申请 '.$days.' 天没有答复');
            }, $out, 'terminate_timeout');
        }
        try {
            $this->remind($out, $limit);
        } catch (Throwable $e) {
            report($e); // 提醒出错不挡住后面的结算
        }
        // 退款到账后补齐结算（finalize 幂等）
        foreach (DB::table('mkv_work_orders')->whereIn('status', self::FINAL)->whereNull('settle_finalized_at')->limit($limit)->get() as $wo) {
            $this->safely(fn () => $this->settlement->finalize($wo), $out, 'finalize');
        }

        return $out;
    }

    /** 到点前提醒：接单快超时（服务商）、快自动验收（买家）、很久没动静（两边）。每种只提醒一次（停滞的每 14 天一次），靠工单日志去重 */
    private function remind(array &$out, int $limit): void
    {
        $now = Clock::now();
        $soon = Clock::ts($now->addHours((int) config('market_ms2.service.remind_before_hours', 24)));
        $once = function (object $wo, string $action, ?int $milestone, string $since, string $note) use (&$out): bool {
            $q = DB::table('mkv_logs')->where('work_order_id', $wo->id)->where('action', $action)->where('created_at', '>=', $since);
            $milestone === null || $q->where('milestone_no', $milestone);
            if ($q->exists()) {
                return false;
            }
            $this->log($wo, $action, null, null, 'system', null, $note, $milestone);
            $out['reminded']++;

            return true;
        };
        foreach (DB::table('mkv_work_orders')->where('status', 'PENDING_ACCEPT')->where('accept_due_at', '>', Clock::ts($now))->where('accept_due_at', '<=', $soon)->limit($limit)->get() as $wo) {
            $once($wo, 'remind_accept', null, (string) $wo->created_at, '提醒服务商接单')
                && $this->notifyPartner($wo, 'market.service.accept_soon', '服务订单快到接单时限', '「'.$wo->title.'」请在 '.substr((string) $wo->accept_due_at, 0, 16).' 前接单，超时将全额退款给买家');
        }
        foreach (DB::table('mkv_milestones')->where('status', 'SUBMITTED')->where('auto_accept_at', '>', Clock::ts($now))->where('auto_accept_at', '<=', $soon)->limit($limit)->get() as $m) {
            $wo = $this->find((int) $m->work_order_id);
            $wo->status === 'TO_ACCEPT' && $once($wo, 'remind_confirm', (int) $m->no, (string) $m->submitted_at, '提醒买家验收')
                && $this->notifyBuyer($wo, 'market.service.auto_accept_soon', '服务里程碑即将自动验收', '「'.$wo->title.'」第 '.$m->no.' 个里程碑「'.$m->name.'」将在 '.substr((string) $m->auto_accept_at, 0, 16).' 自动验收，有问题请在这之前驳回');
        }
        $cut = Clock::ts($now->subDays((int) config('market_ms2.service.stalled_days', 14)));
        foreach (DB::table('mkv_work_orders')->whereIn('status', ['TO_START', 'IN_SERVICE'])->where('updated_at', '<=', $cut)
            ->where(fn ($q) => $q->whereNull('scheduled_start_at')->orWhere('scheduled_start_at', '<=', $cut))->limit($limit)->get() as $wo) {
            if ($once($wo, 'remind_stalled', null, $cut, '提醒两边：很久没有进展')) {
                $this->notifyPartner($wo, 'market.service.stalled', '服务订单很久没有进展', '「'.$wo->title.'」请尽快推进并提交里程碑');
                $this->notifyBuyer($wo, 'market.service.stalled', '服务很久没有进展', '「'.$wo->title.'」已提醒服务商；也可以申请终止或请平台介入');
            }
        }
    }

    /** 从协商 / 介入回到「待验收」：自动验收重新计时，免得一恢复就被自动验收 */
    private function restartAcceptClock(object $wo, string $to): void
    {
        if ($to === 'TO_ACCEPT') {
            DB::table('mkv_milestones')->where('work_order_id', $wo->id)->where('status', 'SUBMITTED')
                ->update(['auto_accept_at' => Clock::ts(Clock::now()->addDays((int) config('market_ms2.service.auto_accept_days', 7))), 'updated_at' => now()]);
        }
    }

    private function safely(callable $fn, array &$out, string $key): void
    {
        try {
            $fn();
            $out[$key]++;
        } catch (Throwable $e) { // 一张工单出错不影响其他的，下一轮再来
            report($e);
        }
    }

    // ───────────────────────── 工具 ─────────────────────────

    public function move(object $wo, string $to, string $action, string $side, ?int $userId, ?string $note = null, array $extra = [], ?int $milestoneNo = null): void
    {
        $cur = DB::table('mkv_work_orders')->where('id', $wo->id)->first();
        $from = (string) $cur->status;
        $allowed = self::TRANSITIONS[$from] ?? [];
        if (! in_array($to, $allowed, true)) {
            throw MarketException::stateConflict($from, $allowed, '服务工单当前状态「'.$from.'」不能变成「'.$to.'」');
        }
        $n = DB::table('mkv_work_orders')->where('id', $wo->id)->where('cas', $cur->cas)->update($extra + ['status' => $to, 'cas' => DB::raw('cas + 1'), 'updated_at' => now()]);
        if ($n !== 1) {
            throw MarketException::stateConflict($from, [], '工单刚刚被别的操作更新，请刷新后重试');
        }
        $this->log($cur, $action, $from, $to, $side, $userId, $note, $milestoneNo);
    }

    public function log(object $wo, string $action, ?string $from, ?string $to, string $side, ?int $userId, ?string $note = null, ?int $milestoneNo = null): void
    {
        DB::table('mkv_logs')->insert(['work_order_id' => $wo->id, 'milestone_no' => $milestoneNo, 'action' => $action, 'from' => $from, 'to' => $to, 'side' => $side,
            'user_id' => $userId, 'note' => $note !== null ? mb_substr($note, 0, 1000) : null, 'created_at' => now()]);
    }

    public function find(int $id): object
    {
        return DB::table('mkv_work_orders')->where('id', $id)->first() ?? throw MarketException::notFound('服务工单不存在');
    }

    public function milestone(object $wo, int $no): object
    {
        return DB::table('mkv_milestones')->where('work_order_id', $wo->id)->where('no', $no)->first() ?? throw MarketException::notFound('里程碑不存在');
    }

    private function ratio(int $bp): int
    {
        if ($bp < 0 || $bp > 10000) {
            throw MarketException::validation(['ratio_bp' => ['保留比例要在 0～10000（万分比）之间']]);
        }

        return $bp;
    }

    /** 评分事件（契约 §7.6：service.* 由 MS2 发），经 Core Outbox 'PARTNER_EVENT' */
    private function scoreEvent(object $wo, string $type, string $suffix, array $extra = []): void
    {
        if ((int) $wo->owner_partner_id <= 0) {
            return;
        }
        $uid = $type.':'.$wo->wo_no.':'.$suffix;
        $this->outbox->enqueue('PARTNER_EVENT', ['event_uid' => $uid, 'type' => $type, 'payload' => [
            'partner_subject_id' => (int) $wo->owner_partner_id, 'membership_id' => $wo->membership_id !== null ? (int) $wo->membership_id : null,
            'product_id' => (int) $wo->product_id, 'order_no' => $wo->order_no, 'line_no' => (int) $wo->line_no, 'work_order_no' => $wo->wo_no, 'buyer_company_id' => (int) $wo->company_id,
        ] + $extra], 'pe:'.$uid);
    }

    private function notifyBuyer(object $wo, string $event, string $title, string $content, string $link = '/app-market/services'): void
    {
        $this->notifier->notify($event, [['company_id' => (int) $wo->company_id, 'role' => 'SUPER_ADMIN']], ['title' => $title, 'content' => $content, 'link' => $link.'?no='.$wo->wo_no, 'ref' => $event.':'.$wo->wo_no]);
    }

    private function notifyPartner(object $wo, string $event, string $title, string $content): void
    {
        if ((int) $wo->owner_partner_id === 0) { // 平台自营服务：通知平台运营
            $this->notifyPlatform($wo, $title, $content, $event);

            return;
        }
        if ((int) $wo->owner_company_id > 0) {
            $this->notifier->notify($event, [['company_id' => (int) $wo->owner_company_id, 'role' => 'SUPER_ADMIN']], ['title' => $title, 'content' => $content, 'link' => '/partner-center/market-sales?wo='.$wo->wo_no, 'ref' => $event.':'.$wo->wo_no]);
        }
    }

    private function notifyPlatform(object $wo, string $title, string $content, string $event = 'market.service.intervene'): void
    {
        $this->notifier->notify($event, [['company_id' => 0, 'role' => 'PLATFORM_ADMIN']], ['title' => $title, 'content' => $wo->wo_no.'：'.$content, 'link' => '/platform-manage/market-orders?wo='.$wo->wo_no, 'ref' => $event.':'.$wo->wo_no]);
    }

    /** 前端形状：工单 + 里程碑 + 日志（金额字段买家 / 伙伴都可见，属于自己的订单） */
    public function shape(object $wo, bool $withLogs = true): array
    {
        $a = (array) $wo;
        $a['delegation_types'] = json_decode((string) $wo->delegation_types, true) ?: [];
        $a['meta'] = Clock::decode($wo->meta);
        $a['milestones'] = DB::table('mkv_milestones')->where('work_order_id', $wo->id)->orderBy('no')->get()->map(function ($m) {
            $x = (array) $m;
            $x['deliverable'] = Clock::decode($m->deliverable);

            return $x;
        })->all();
        if ($withLogs) {
            $a['logs'] = DB::table('mkv_logs')->where('work_order_id', $wo->id)->orderBy('id')->get()->all();
        }
        $a['waiting_activation'] = $wo->status === 'WAITING_ACTIVATION';

        return $a;
    }
}
