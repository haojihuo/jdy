<?php

namespace App\Modules\AfterSale\Services;

use App\Modules\Catalog\Services\Catalog;
use App\Modules\Core\Services\MarketEvents;
use App\Modules\Core\Services\Notifier;
use App\Modules\Core\Services\Outbox;
use App\Modules\Core\Services\Sequence;
use App\Modules\SiteItems\Support\SiteTypes;
use App\Modules\Trade\Services\OrderLines;
use App\Modules\Trade\Services\Orders;
use App\Modules\Trade\Services\Settlement;
use App\Support\Clock;
use App\Support\MarketException;
use App\Support\StaffReview;
use Illuminate\Support\Facades\DB;

/**
 * 售后单（M1 §5.2 §5.6、§2.7；K3 K4）。状态：
 *   PARTNER_HANDLING 伙伴处理中（自营由平台运营处理）→ REPAIRING 修复中 / PARTNER_REJECTED 伙伴已拒绝 / REFUND_REVIEW
 *   PARTNER_REJECTED → PLATFORM_ARBITRATION（买家 7 天内申请）/ CLOSED（7 天未操作）
 *   PLATFORM_ARBITRATION → REFUND_REVIEW（判买家胜，全部或部分）/ CLOSED（判伙伴胜）
 *   REFUND_REVIEW（已提交 billing，billing 双人审核）→ DONE / REFUND_FAILED → REFUND_REVIEW（重试）
 *   PARTNER_HANDLING / REPAIRING → CANCELLED（买家撤销）
 * 自动判定（提交时同步完成）：UNUSED_REFUND 未安装 7 天内、BUNDLE_PARTIAL 组合未安装子项（K3）、MANAGED_NO_REASON 托管 7 天内一次、
 *   INSTALL_FAILED 安装失败 → 直接 REFUND_REVIEW；QUALITY → 伙伴处理（48h）；SUB_CANCEL 年付中途退订 → 平台审核（PLATFORM_ARBITRATION）。
 * K4：副本模式已安装、无质量问题不退。免费 / 赠品不退。售后期间行结算冻结，结束解冻。
 */
final class AfterSales
{
    public const KINDS = ['UNUSED_REFUND', 'BUNDLE_PARTIAL', 'MANAGED_NO_REASON', 'QUALITY', 'SUB_CANCEL', 'INSTALL_FAILED'];

    /** 写进处理记录和退款原因的中文名（买家、服务商、平台财务都会看到，不能是代码） */
    public const KIND_LABELS = [
        'UNUSED_REFUND' => '未安装退款', 'BUNDLE_PARTIAL' => '组合部分退', 'MANAGED_NO_REASON' => '托管无理由退',
        'QUALITY' => '质量问题', 'SUB_CANCEL' => '订阅退订', 'INSTALL_FAILED' => '安装失败',
    ];

    public const TRANSITIONS = [
        'PARTNER_HANDLING' => ['REPAIRING', 'PARTNER_REJECTED', 'REFUND_REVIEW', 'CANCELLED'],
        'REPAIRING' => ['CLOSED', 'PARTNER_HANDLING', 'CANCELLED'],
        'PARTNER_REJECTED' => ['PLATFORM_ARBITRATION', 'CLOSED'],
        'PLATFORM_ARBITRATION' => ['REFUND_REVIEW', 'CLOSED'],
        'REFUND_REVIEW' => ['DONE', 'REFUND_FAILED'],
        'REFUND_FAILED' => ['REFUND_REVIEW', 'CLOSED'],
        'DONE' => [], 'CLOSED' => [], 'CANCELLED' => [],
    ];

    public const OPEN = ['PARTNER_HANDLING', 'REPAIRING', 'PARTNER_REJECTED', 'PLATFORM_ARBITRATION', 'REFUND_REVIEW', 'REFUND_FAILED'];

    public function __construct(
        private readonly Orders $orders,
        private readonly OrderLines $lines,
        private readonly Settlement $settlement,
        private readonly Catalog $catalog,
        private readonly Sequence $seq,
        private readonly Notifier $notifier,
        private readonly Outbox $outbox,
    ) {}

    /** 买家提交（财务）。$in：{order_no, kind, line_nos[], reason, evidence?, whole_order?} */
    public function create(int $companyId, int $userId, array $in): array
    {
        $order = DB::table('mkt_orders')->where('order_no', (string) $in['order_no'])->where('company_id', $companyId)->first() ?? throw MarketException::orderNotFound();
        if (! in_array($order->status, ['PAID', 'FULFILLING', 'PARTIAL', 'DELIVERED', 'COMPLETED'], true)) {
            throw MarketException::stateConflict((string) $order->status, ['PAID', 'FULFILLING', 'PARTIAL', 'DELIVERED', 'COMPLETED'], '订单当前状态不能申请售后');
        }
        $kind = (string) $in['kind'];
        if (! in_array($kind, self::KINDS, true)) {
            throw MarketException::validation(['kind' => ['售后类型不对']]);
        }
        $all = DB::table('mkt_order_lines')->where('order_id', $order->id)->orderBy('line_no')->get()->keyBy('line_no');
        $nos = array_values(array_unique(array_map('intval', (array) ($in['line_nos'] ?? []))));
        if ($kind === 'INSTALL_FAILED' && ! empty($in['whole_order'])) {
            $nos = $all->filter(fn ($l) => ! in_array($l->status, ['REFUNDED', 'CLOSED', 'OWNED'], true))->keys()->map(fn ($v) => (int) $v)->all();
        }
        if ($nos === []) {
            throw MarketException::validation(['line_nos' => ['请选择要售后的订单行']]);
        }
        $sel = [];
        foreach ($nos as $no) {
            $l = $all[$no] ?? throw MarketException::validation(['line_nos' => ['订单没有第 '.$no.' 行']]);
            if ((int) $l->pay_cents - (int) $l->refunded_cents <= 0) {
                throw $this->notAllowed('第 '.$no.' 行是免费 / 赠品或已全额退款，不能退款（可随时卸载）');
            }
            if ($l->fulfill_type === 'SERVICE') {
                throw $this->notAllowed('服务行的售后在服务工单里处理');
            }
            if (DB::table('mka_after_sales')->where('order_no', $order->order_no)->whereIn('status', self::OPEN)->get()->contains(fn ($a) => in_array($no, Clock::decode($a->line_nos), true))) {
                throw MarketException::duplicate('第 '.$no.' 行已有进行中的售后单');
            }
            $sel[$no] = $l;
        }
        [$status, $refundLines, $responsible] = $this->judge($order, $kind, $sel, $all, $in);
        $ownerPartner = (int) (collect($sel)->first()->owner_partner_id ?? 0);
        $requested = array_sum(array_column($refundLines, 'amount_cents'));
        $id = (int) DB::table('mka_after_sales')->insertGetId([
            'as_no' => $this->seq->next('AS'), 'company_id' => $companyId, 'user_id' => $userId, 'order_no' => $order->order_no, 'kind' => $kind,
            'line_nos' => json_encode(array_keys($sel)), 'reason' => mb_substr((string) ($in['reason'] ?? ''), 0, 2000), 'evidence' => Clock::json($in['evidence'] ?? null),
            'status' => $status, 'owner_partner_id' => $ownerPartner, 'owner_company_id' => (int) (DB::table('mkt_products')->where('id', collect($sel)->first()->product_id)->value('owner_company_id') ?? 0),
            'request_cents' => $requested, 'refund_lines' => json_encode($refundLines), 'responsible' => $responsible,
            'partner_deadline_at' => $status === 'PARTNER_HANDLING' ? Clock::now()->addHours(48)->format('Y-m-d H:i:s') : null,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->log($id, null, $status, 'BUYER', $userId, '提交售后：'.(self::KIND_LABELS[$kind] ?? $kind));
        $a = $this->get($id);
        foreach ($sel as $l) {
            DB::table('mkt_order_lines')->where('id', $l->id)->update(['aftersale_open' => true, 'updated_at' => now()]);
            $this->settlement->hold($l, 'as:'.$a->as_no);
        }
        if ($status === 'REFUND_REVIEW') {
            $this->submit($a, 'SYSTEM', 0);
        } elseif ($status === 'PARTNER_HANDLING') {
            $this->tellOwner($a, '有新的售后单待处理', '请在 48 小时内处理，超时视为同意退款');
        }

        return self::shape($this->get($id));
    }

    /** 自动判定：返回 [状态, 退款行, 责任方] */
    private function judge(object $order, string $kind, array $sel, $all, array $in): array
    {
        $now = Clock::now();
        $cfg = (array) config('market.trade');
        $full = fn ($l) => ['line_no' => (int) $l->line_no, 'amount_cents' => (int) $l->pay_cents - (int) $l->refunded_cents];
        $installed = fn ($l) => $l->installed_at !== null || in_array($l->status, ['INSTALLING', 'DELIVERED', 'COMPLETED'], true)
            || ($l->license_id && DB::table('lic_installations')->where('license_id', $l->license_id)->whereIn('state', ['ACTIVE', 'PARTIAL', 'INSTALLING'])->exists());
        $mode = fn ($l) => $l->license_id ? (string) DB::table('lic_licenses')->where('id', $l->license_id)->value('mode') : (string) (DB::table('mkt_skus')->where('id', $l->sku_id)->value('install_mode') ?? 'COPY');
        switch ($kind) {
            case 'UNUSED_REFUND':
            case 'BUNDLE_PARTIAL':
                if ($order->paid_at === null || Clock::parse($order->paid_at)->addDays((int) $cfg['unpaid_install_refund_days']) < $now) {
                    throw $this->notAllowed('未安装自助退款只在支付后 '.$cfg['unpaid_install_refund_days'].' 天内');
                }
                foreach ($sel as $l) {
                    // F3（E07 P1-5，需产品确认）：官网素材（SITE_ITEM）不进安装器，付款即「授权已生效」→ 行 DELIVERED，
                    // 原来被当成「已安装的副本」拒退，和页面「支付后 7 天内可全额退」矛盾。官网素材的授权退款后可收回
                    // （SiteItemFulfiller::onRefund → 授权 REFUNDED，site-service 下次发布前拦），所以 7 天内按未安装处理。
                    if ($l->fulfill_type === SiteTypes::FULFILL && in_array($l->status, ['ENTITLED', 'DELIVERED', 'COMPLETED'], true)) {
                        continue;
                    }
                    if ($installed($l) || ! in_array($l->status, ['PENDING', 'TO_INSTALL', 'BLOCKED', 'INSTALL_FAILED', 'ENTITLED', 'CREATED'], true)) {
                        throw $this->notAllowed('第 '.$l->line_no.' 行已安装，'.($mode($l) === 'COPY' ? '副本模式已安装无质量问题不退' : '请走质量售后或托管无理由退'));
                    }
                }
                $groups = array_unique(array_filter(array_map(fn ($l) => $l->bundle_group, $sel)));
                if ($groups === []) {
                    return ['REFUND_REVIEW', array_values(array_map($full, $sel)), 'NONE'];
                }
                // K3：组合部分退 = 组合实付 − Σ 保留子项单品现价，不低于 0；只允许未安装的子项
                $lines = [];
                foreach ($groups as $g) {
                    $grp = $all->filter(fn ($l) => $l->bundle_group === $g);
                    $kept = $grp->reject(fn ($l) => isset($sel[(int) $l->line_no]));
                    $paid = $grp->sum(fn ($l) => (int) $l->pay_cents - (int) $l->refunded_cents);
                    if ($kept->isEmpty()) {
                        foreach ($grp as $l) {
                            $lines[] = $full($l);
                        }

                        continue;
                    }
                    $keptPrice = $kept->sum(fn ($l) => (int) ($this->catalog->sku((int) $l->sku_id)['list_price_cents'] ?? $l->list_price_cents) * max(1, (int) $l->qty));
                    $refund = max(0, $paid - $keptPrice);
                    $chosen = array_values(array_filter($sel, fn ($l) => $l->bundle_group === $g));
                    $left = $refund;
                    foreach ($chosen as $i => $l) {
                        $cap = (int) $l->pay_cents - (int) $l->refunded_cents;
                        $amt = $i === count($chosen) - 1 ? min($cap, $left) : min($cap, intdiv($refund, count($chosen)));
                        $left -= $amt;
                        // 退回的子项整行退货（钱按 K3 公式只退一部分，授权照样收回），否则行停在部分退、授权留着 = 白拿
                        $lines[] = ['line_no' => (int) $l->line_no, 'amount_cents' => $amt, 'returned' => true];
                    }
                    // 退额超过被退行实付的部分，从保留行里扣（保留行不回收授权）
                    foreach ($kept as $l) {
                        if ($left <= 0) {
                            break;
                        }
                        $amt = min($left, (int) $l->pay_cents - (int) $l->refunded_cents);
                        $left -= $amt;
                        $lines[] = ['line_no' => (int) $l->line_no, 'amount_cents' => $amt, 'revoke' => false, 'uninstall' => false];
                    }
                }

                return ['REFUND_REVIEW', $lines, 'NONE'];
            case 'MANAGED_NO_REASON':
                foreach ($sel as $l) {
                    if ($mode($l) !== 'MANAGED') {
                        throw $this->notAllowed('副本模式已安装无质量问题不退');
                    }
                    $at = Clock::parse($l->installed_at ?? $l->delivered_at);
                    if ($at === null || $at->addDays((int) $cfg['managed_noreason_days']) < $now) {
                        throw $this->notAllowed('托管模式无理由退只在安装后 '.$cfg['managed_noreason_days'].' 天内');
                    }
                    if (DB::table('mkt_skus')->where('product_id', $l->product_id)->where('trial_days', '>', 0)->exists()) {
                        throw $this->notAllowed('有试用的商品转正后不支持无理由退（质量问题除外）');
                    }
                    if (DB::table('mka_after_sales')->where('company_id', $order->company_id)->where('kind', 'MANAGED_NO_REASON')->whereNotIn('status', ['CANCELLED', 'CLOSED'])
                        ->whereIn('order_no', DB::table('mkt_order_lines')->where('company_id', $order->company_id)->where('product_id', $l->product_id)->pluck('order_no'))->exists()) {
                        throw $this->notAllowed('每个企业每个商品只能无理由退一次');
                    }
                    // 业务数据 ≤ 20 行（MI data-volume；数不到 = fail-closed 不让退，可走质量售后）
                    foreach ($l->license_id ? DB::table('lic_installations')->where('license_id', $l->license_id)->whereNotIn('state', ['UNINSTALLED', 'ROLLED_BACK', 'FAILED'])->pluck('installation_id') : [] as $iid) {
                        $max = (int) config('market.aftersale.managed_noreason_max_rows', 20);
                        $vol = app(\App\Modules\Core\Services\InstallerClient::class)->dataVolume((string) $iid, (int) $order->company_id, $max + 1);
                        if ((int) ($vol['total_rows'] ?? PHP_INT_MAX) > $max) {
                            throw $this->notAllowed('已录入超过 '.$max.' 行业务数据，托管无理由退不适用（可走质量售后）');
                        }
                    }
                }

                return ['REFUND_REVIEW', array_values(array_map($full, $sel)), 'PARTNER'];
            case 'INSTALL_FAILED':
                foreach ($sel as $l) {
                    if (! in_array($l->status, ['INSTALL_FAILED', 'BLOCKED', 'PENDING', 'TO_INSTALL'], true) && empty($in['whole_order'])) {
                        throw $this->notAllowed('第 '.$l->line_no.' 行不是安装失败状态');
                    }
                }

                return ['REFUND_REVIEW', array_values(array_map($full, $sel)), 'PARTNER'];
            case 'QUALITY':
                foreach ($sel as $l) {
                    $at = Clock::parse($l->delivered_at ?? $l->installed_at ?? $order->paid_at);
                    if ($at !== null && $at->addDays((int) $cfg['quality_days']) < $now) {
                        throw $this->notAllowed('质量售后只在交付后 '.$cfg['quality_days'].' 天内');
                    }
                }

                return ['PARTNER_HANDLING', array_values(array_map($full, $sel)), 'PARTNER'];
            case 'SUB_CANCEL':
                $lines = [];
                foreach ($sel as $l) {
                    if ((int) $l->period_months < 12 || ! $l->license_id) {
                        throw $this->notAllowed('只有年付订阅能中途退订；月付当期不退');
                    }
                    $lic = DB::table('lic_licenses')->where('id', $l->license_id)->first();
                    $used = max(1, (int) ceil(Clock::parse($lic->starts_at)->diffInDays($now) / 30));
                    $monthly = (int) (DB::table('mkt_skus')->where('product_id', $l->product_id)->where('pricing_mode', 'SUBSCRIPTION')->where('period_months', 1)->value('list_price_cents')
                        ?? intdiv((int) $l->list_price_cents, max(1, (int) $l->period_months)));
                    $amt = max(0, (int) $l->pay_cents - (int) $l->refunded_cents - $used * $monthly * max(1, (int) $l->qty));
                    $lines[] = ['line_no' => (int) $l->line_no, 'amount_cents' => $amt];
                }

                return ['PLATFORM_ARBITRATION', $lines, 'NONE'];
        }
        throw MarketException::validation(['kind' => ['售后类型不对']]);
    }

    /** 伙伴（或自营时的平台运营）：agree / repair / reject */
    public function partnerAct(object $a, string $act, string $actor, int $actorId, array $in): array
    {
        $note = trim((string) ($in['note'] ?? ''));
        switch ($act) {
            case 'agree':
                if ($actor === 'PLATFORM') { // 自营商品由平台的人同意退款
                    StaffReview::assertRequester($actorId);
                }
                $this->move($a, 'PARTNER_HANDLING', 'REFUND_REVIEW', $actor, $actorId, '同意退款'.($note ? '：'.$note : ''));
                $this->submit($this->get((int) $a->id), $actor, $actorId);
                break;
            case 'repair':
                $this->move($a, 'PARTNER_HANDLING', 'REPAIRING', $actor, $actorId, '提出修复：'.$note, ['repair_count' => (int) $a->repair_count + 1,
                    'buyer_deadline_at' => Clock::now()->addDays(7)->format('Y-m-d H:i:s'), 'partner_reply' => Clock::json(['note' => $note, 'evidence' => $in['evidence'] ?? null])]);
                $this->tellBuyer($a, '服务商已提出修复', '请确认是否修好');
                break;
            case 'reject':
                if ($note === '' || empty($in['evidence'])) {
                    throw MarketException::validation(['note' => ['拒绝必须填写原因并上传凭证']]);
                }
                $this->move($a, 'PARTNER_HANDLING', 'PARTNER_REJECTED', $actor, $actorId, '拒绝：'.$note, ['buyer_deadline_at' => Clock::now()->addDays(7)->format('Y-m-d H:i:s'),
                    'partner_reply' => Clock::json(['note' => $note, 'evidence' => $in['evidence']])]);
                $this->tellBuyer($a, '服务商拒绝了售后申请', '如不认可，可在 7 天内申请平台介入');
                break;
            default:
                throw MarketException::validation(['action' => ['不支持的操作']]);
        }

        return self::shape($this->get((int) $a->id));
    }

    /** 买家：confirm-fixed / not-fixed / escalate / cancel */
    public function buyerAct(object $a, string $act, int $userId, array $in): array
    {
        match ($act) {
            'confirm-fixed' => $this->move($a, 'REPAIRING', 'CLOSED', 'BUYER', $userId, '买家确认已修好', ['close_reason' => 'FIXED']),
            'not-fixed' => $this->move($a, 'REPAIRING', 'PARTNER_HANDLING', 'BUYER', $userId, '买家确认没修好：'.($in['note'] ?? ''), ['partner_deadline_at' => Clock::now()->addHours(48)->format('Y-m-d H:i:s')]),
            'escalate' => $this->move($a, 'PARTNER_REJECTED', 'PLATFORM_ARBITRATION', 'BUYER', $userId, '申请平台介入：'.($in['note'] ?? '')),
            'cancel' => $this->move($a, null, 'CANCELLED', 'BUYER', $userId, '买家撤销', ['close_reason' => 'CANCELLED']),
            default => throw MarketException::validation(['action' => ['不支持的操作']]),
        };

        return self::shape($this->get((int) $a->id));
    }

    /** 平台裁定：{winner: BUYER|PARTNER, lines?: [{line_no, amount_cents}], responsible?: PARTNER|PLATFORM, note} */
    public function arbitrate(object $a, int $operatorId, array $in): array
    {
        $note = (string) ($in['note'] ?? '');
        if (($in['winner'] ?? '') === 'BUYER') {
            StaffReview::assertRequester($operatorId); // 会生成一张等财务审核的退款，裁定人就是发起人
            $lines = isset($in['lines']) ? array_map(fn ($x) => ['line_no' => (int) $x['line_no'], 'amount_cents' => (int) $x['amount_cents']], (array) $in['lines']) : Clock::decode($a->refund_lines);
            $resp = in_array($in['responsible'] ?? '', ['PARTNER', 'PLATFORM', 'NONE'], true) ? $in['responsible'] : $a->responsible;
            $this->move($a, 'PLATFORM_ARBITRATION', 'REFUND_REVIEW', 'PLATFORM', $operatorId, '平台裁定买家胜：'.$note,
                ['refund_lines' => json_encode($lines), 'responsible' => $resp, 'arbitration' => Clock::json(['winner' => 'BUYER', 'note' => $note, 'by' => $operatorId])]);
            $this->submit($this->get((int) $a->id), 'PLATFORM', $operatorId);
        } elseif (($in['winner'] ?? '') === 'PARTNER') {
            $this->move($a, 'PLATFORM_ARBITRATION', 'CLOSED', 'PLATFORM', $operatorId, '平台裁定伙伴胜：'.$note,
                ['close_reason' => 'ARBITRATED', 'arbitration' => Clock::json(['winner' => 'PARTNER', 'note' => $note, 'by' => $operatorId])]);
        } else {
            throw MarketException::validation(['winner' => ['BUYER 或 PARTNER']]);
        }
        if ((int) $a->owner_partner_id > 0) {
            $this->outbox->enqueue('PARTNER_EVENT', ['event_uid' => 'market.arbitration:'.$a->as_no, 'type' => 'market.arbitration.decided', 'payload' => [
                'partner_subject_id' => (int) $a->owner_partner_id, 'as_no' => $a->as_no, 'winner' => $in['winner'], 'order_no' => $a->order_no]], 'pe:arb:'.$a->as_no);
        }

        return self::shape($this->get((int) $a->id));
    }

    public function retry(object $a, int $operatorId): array
    {
        StaffReview::assertRequester($operatorId);
        $this->move($a, 'REFUND_FAILED', 'REFUND_REVIEW', 'PLATFORM', $operatorId, '重试退款');
        $this->submit($this->get((int) $a->id), 'PLATFORM', $operatorId);

        return self::shape($this->get((int) $a->id));
    }

    /** 提交退款（refund_key = as:<as_no>:<重试次数> 幂等） */
    private function submit(object $a, string $actor, int $actorId): void
    {
        $order = DB::table('mkt_orders')->where('order_no', $a->order_no)->first();
        $key = $a->refund_key ?: 'as:'.$a->as_no;
        if ($a->refund_key && DB::table('mkt_refunds')->where('refund_key', $key)->whereIn('status', ['FAILED', 'REJECTED'])->exists()) {
            $key = 'as:'.$a->as_no.':'.DB::table('mkt_refunds')->where('refund_key', 'like', 'as:'.$a->as_no.'%')->count();
        }
        DB::table('mka_after_sales')->where('id', $a->id)->update(['refund_key' => $key, 'refund_cents' => array_sum(array_column(Clock::decode($a->refund_lines), 'amount_cents')), 'updated_at' => now()]);
        try {
            $res = $this->orders->refund($order, Clock::decode($a->refund_lines), '售后 '.$a->as_no.'：'.(self::KIND_LABELS[$a->kind] ?? $a->kind), $key, 'AFTERSALE', (int) $a->id, $actorId, $a->responsible === 'PLATFORM' ? 'PLATFORM' : 'PARTNER');
            if (($res['refund_no'] ?? null) !== null) {
                DB::table('mka_after_sales')->where('id', $a->id)->update(['billing_refund_no' => $res['refund_no']]);
            }
        } catch (MarketException $e) {
            if ($e->errorCode !== 'UPSTREAM_UNAVAILABLE') {
                $this->move($this->get((int) $a->id), 'REFUND_REVIEW', 'REFUND_FAILED', 'SYSTEM', 0, '提交退款失败：'.$e->getMessage());
            }
            // 服务暂不可用：保持 REFUND_REVIEW，trade 兜底任务重提（mkt_refunds PENDING）
        }
    }

    /** trade.refund.result（source = AFTERSALE）→ DONE / REFUND_FAILED */
    public function onRefundResult(string $type, array $p): void
    {
        if (($p['source'] ?? '') !== 'AFTERSALE' || empty($p['source_id'])) {
            return;
        }
        $a = DB::table('mka_after_sales')->where('id', (int) $p['source_id'])->first();
        if ($a === null || $a->status !== 'REFUND_REVIEW') {
            return;
        }
        if ($p['status'] === 'SUCCESS') {
            $this->move($a, 'REFUND_REVIEW', 'DONE', 'BILLING', 0, '退款成功');
            if ($a->kind === 'QUALITY' && $a->responsible === 'PARTNER' && (int) $a->owner_partner_id > 0) {
                $this->outbox->enqueue('PARTNER_EVENT', ['event_uid' => 'market.refund.quality:'.$a->as_no, 'type' => 'market.refund.quality', 'payload' => [
                    'partner_subject_id' => (int) $a->owner_partner_id, 'as_no' => $a->as_no, 'order_no' => $a->order_no, 'amount_cents' => (int) ($p['amount_cents'] ?? $a->refund_cents)]], 'pe:rq:'.$a->as_no);
            }
            $this->tellBuyer($a, '售后退款成功', '款项已原路退回');
        } elseif (in_array($p['status'], ['FAILED', 'REJECTED'], true)) {
            $this->move($a, 'REFUND_REVIEW', 'REFUND_FAILED', 'BILLING', 0, '退款失败 / 被驳回');
        }
    }

    /** 超时（每 10 分钟）：伙伴 48h 未处理视为同意；拒绝后买家 7 天未操作关闭；修复后买家 7 天未确认视为修好 */
    public function sweep(int $limit = 200): array
    {
        $s = ['agreed' => 0, 'closed' => 0, 'errors' => 0];
        $ts = Clock::ts();
        foreach (DB::table('mka_after_sales')->where('status', 'PARTNER_HANDLING')->where('partner_deadline_at', '<=', $ts)->limit($limit)->get() as $a) {
            try {
                $this->partnerAct($a, 'agree', 'SYSTEM', 0, ['note' => '48 小时未处理，视为同意']);
                $s['agreed']++;
            } catch (\Throwable $e) {
                $s['errors']++;
                report($e);
            }
        }
        foreach (['PARTNER_REJECTED' => '买家 7 天未申请平台介入', 'REPAIRING' => '买家 7 天未确认，视为已修好'] as $st => $why) {
            foreach (DB::table('mka_after_sales')->where('status', $st)->where('buyer_deadline_at', '<=', $ts)->limit($limit)->get() as $a) {
                try {
                    $this->move($a, $st, 'CLOSED', 'SYSTEM', 0, $why, ['close_reason' => 'TIMEOUT']);
                    $s['closed']++;
                } catch (\Throwable $e) {
                    $s['errors']++;
                }
            }
        }

        return $s;
    }

    /** CAS 改状态；结束态解除行的售后标记与结算冻结 */
    public function move(object $a, ?string $from, string $to, string $actor, int $actorId, string $note, array $extra = []): void
    {
        $cur = $from ?? (string) $a->status;
        if (! in_array($to, self::TRANSITIONS[$cur] ?? [], true) || ($from !== null && $a->status !== $from)) {
            throw MarketException::stateConflict((string) $a->status, self::TRANSITIONS[$a->status] ?? [], '售后单当前状态不允许这个操作');
        }
        $won = DB::table('mka_after_sales')->where('id', $a->id)->where('status', $cur)->where('cas', $a->cas)
            ->update(['status' => $to, 'cas' => (int) $a->cas + 1, 'updated_at' => now()] + $extra);
        if ($won !== 1) {
            throw MarketException::stateConflict((string) $a->status, [], '售后单已被其他人处理，请刷新');
        }
        $this->log((int) $a->id, $cur, $to, $actor, $actorId, $note);
        if (in_array($to, ['DONE', 'CLOSED', 'CANCELLED'], true)) {
            foreach (DB::table('mkt_order_lines')->where('order_no', $a->order_no)->whereIn('line_no', Clock::decode($a->line_nos))->get() as $l) {
                DB::table('mkt_order_lines')->where('id', $l->id)->update(['aftersale_open' => false, 'updated_at' => now()]);
                // 结束一律解冻（DONE 时退款冲回已在前面排队；没冲完的部分照常结算）
                $this->settlement->release($l, 'as:'.$a->as_no);
            }
            app(Notifier::class)->resolveTodo('as:'.$a->as_no);
        }
        MarketEvents::emit('aftersale.status', ['id' => (int) $a->id, 'as_no' => $a->as_no, 'from' => $cur, 'to' => $to], 'as:'.$a->id.':'.((int) $a->cas + 1));
    }

    public function get(int $id): object
    {
        return DB::table('mka_after_sales')->where('id', $id)->first() ?? throw MarketException::notFound('售后单不存在');
    }

    public static function shape(object $a, bool $withLogs = false): array
    {
        $out = ['id' => (int) $a->id, 'as_no' => $a->as_no, 'order_no' => $a->order_no, 'company_id' => (int) $a->company_id, 'kind' => $a->kind, 'status' => $a->status,
            'line_nos' => Clock::decode($a->line_nos), 'reason' => $a->reason, 'evidence' => Clock::decode($a->evidence), 'request_cents' => (int) $a->request_cents,
            'refund_cents' => (int) $a->refund_cents, 'refund_lines' => Clock::decode($a->refund_lines), 'responsible' => $a->responsible,
            'partner_deadline_at' => $a->partner_deadline_at, 'buyer_deadline_at' => $a->buyer_deadline_at,
            // 还没回复 / 还没裁决给 null：空数组在页面上会被当成「有」
            'partner_reply' => Clock::decode($a->partner_reply) ?: null, 'arbitration' => Clock::decode($a->arbitration) ?: null,
            'close_reason' => $a->close_reason, 'self_run' => (int) $a->owner_partner_id === 0, 'created_at' => $a->created_at];
        if ($withLogs) {
            $out['logs'] = DB::table('mka_logs')->where('after_sale_id', $a->id)->orderBy('id')->get(['from', 'to', 'actor', 'note', 'created_at'])->all();
        }

        return $out;
    }

    private function log(int $id, ?string $from, string $to, string $actor, int $actorId, string $note): void
    {
        DB::table('mka_logs')->insert(['after_sale_id' => $id, 'from' => $from, 'to' => $to, 'actor' => $actor, 'actor_id' => $actorId, 'note' => mb_substr($note, 0, 2000), 'created_at' => now()]);
    }

    private function notAllowed(string $msg): MarketException
    {
        return new MarketException('AFTERSALE_NOT_ALLOWED', $msg, 409);
    }

    private function tellOwner(object $a, string $title, string $content): void
    {
        if ((int) $a->owner_partner_id > 0 && (int) $a->owner_company_id > 0) {
            $this->notifier->notify('market.aftersale.partner', [['company_id' => (int) $a->owner_company_id, 'role' => 'PARTNER_SALES']], ['title' => $title.'（'.$a->as_no.'）', 'content' => $content, 'link' => '/partner-center/market-sales?tab=after-sales&no='.$a->as_no, 'ref' => 'asp:'.$a->as_no.':'.$a->status]);
            $this->notifier->todo('market.aftersale', (int) $a->owner_company_id, null, '售后单 '.$a->as_no.' 待处理', '/partner-center/market-sales?tab=after-sales&no='.$a->as_no, 'as:'.$a->as_no);
        } else {
            $this->notifier->todo('market.aftersale.platform', 0, null, '自营售后单 '.$a->as_no.' 待处理', '/platform-manage/market-after-sales?no='.$a->as_no, 'as:'.$a->as_no);
        }
    }

    private function tellBuyer(object $a, string $title, string $content): void
    {
        $this->notifier->notify('market.aftersale.buyer', [['company_id' => (int) $a->company_id, 'user_id' => (int) $a->user_id]], ['title' => $title.'（'.$a->as_no.'）', 'content' => $content, 'link' => '/app-market/after-sales?no='.$a->as_no, 'ref' => 'asb:'.$a->as_no.':'.$title]);
    }
}
