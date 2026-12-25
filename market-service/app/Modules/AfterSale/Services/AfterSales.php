<?php

namespace App\Modules\AfterSale\Services;

use App\Modules\Catalog\Services\Catalog;
use App\Modules\Core\Services\MarketEvents;
use App\Modules\Core\Services\Notifier;
use App\Modules\Core\Services\Outbox;
use App\Modules\Core\Services\Sequence;
use App\Modules\License\Services\InstallProof;
use App\Modules\Refund\Services\FirstInstalls;
use App\Modules\Refund\Services\RefundSwitches;
use App\Modules\Refund\Services\Unavailable;
use App\Modules\SiteItems\Support\SiteTypes;
use App\Modules\Trade\Services\OrderLines;
use App\Modules\Trade\Services\Orders;
use App\Modules\Trade\Services\Settlement;
use App\Support\Clock;
use App\Support\MarketException;
use Illuminate\Support\Facades\DB;

/**
 * 售后单（M1 §5.2 §5.6、§2.7；K3 K4）。状态：
 *   PARTNER_HANDLING 伙伴处理中（自营由平台运营处理）→ REPAIRING 修复中 / PARTNER_REJECTED 伙伴已拒绝 / REFUND_REVIEW
 *   PARTNER_REJECTED → PLATFORM_ARBITRATION（买家 7 天内申请）/ CLOSED（7 天未操作）
 *   PLATFORM_ARBITRATION → REFUND_REVIEW（判买家胜，全部或部分）/ CLOSED（判伙伴胜）
 *   REFUND_REVIEW（已提交 billing，billing 双人审核）→ DONE / REFUND_FAILED → REFUND_REVIEW（重试）
 *   PARTNER_HANDLING / REPAIRING → CANCELLED（买家撤销）
 * 自动判定（提交时同步完成）：UNUSED_REFUND 未安装 7 天内、BUNDLE_PARTIAL 组合未安装子项（K3）、MANAGED_NO_REASON 托管 7 天内一次、
 *   UNAVAILABLE 付了钱没装成过、商品又装不了了（删除 / 召回 / 停止安装）→ 同样逐行核对，通过就 REFUND_REVIEW。
 *   INSTALL_FAILED 安装失败 → 逐行核对安装服务的真实记录（InstallProof），全部属实才 REFUND_REVIEW；QUALITY → 伙伴处理（48h）；SUB_CANCEL 年付中途退订 → 平台审核（PLATFORM_ARBITRATION）。
 * REPAIR 报修：只修不退，不带钱、不占订单行、不冻结结算；超时没人理就催办并告诉平台，平台判买家胜 = 要求继续修。
 * 哪些类型现在能申请看 RefundSwitches（契约 69）；关掉不影响已经建好的单子。
 * K4：副本模式已安装、无质量问题不退。免费 / 赠品不退。售后期间行结算冻结，结束解冻。
 */
final class AfterSales
{
    public const KINDS = ['UNUSED_REFUND', 'BUNDLE_PARTIAL', 'MANAGED_NO_REASON', 'QUALITY', 'SUB_CANCEL', 'INSTALL_FAILED', 'UNAVAILABLE', 'REPAIR'];

    public const KIND_NAMES = ['UNUSED_REFUND' => '未安装退款', 'BUNDLE_PARTIAL' => '组合部分退', 'MANAGED_NO_REASON' => '托管无理由退', 'QUALITY' => '质量问题', 'SUB_CANCEL' => '订阅退订',
        'INSTALL_FAILED' => '安装失败', 'UNAVAILABLE' => '商品装不了', 'REPAIR' => '报修'];

    /** 旧页面不认识新类型，会显示英文代码：kind 给它认得的相近类型，真正的类型看 kind_code、中文名看 kind_name */
    private const OLD_PAGE_KINDS = ['UNAVAILABLE' => 'INSTALL_FAILED', 'REPAIR' => 'QUALITY'];

    public const TRANSITIONS = [
        'PARTNER_HANDLING' => ['REPAIRING', 'PARTNER_REJECTED', 'PLATFORM_ARBITRATION', 'REFUND_REVIEW', 'CANCELLED'],
        'REPAIRING' => ['CLOSED', 'PARTNER_HANDLING', 'CANCELLED'],
        'PARTNER_REJECTED' => ['PLATFORM_ARBITRATION', 'CLOSED'],
        'PLATFORM_ARBITRATION' => ['REFUND_REVIEW', 'REPAIRING', 'CLOSED'],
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
        $kind = $this->unavailableInstead($kind, $order, (array) ($in['line_nos'] ?? []));
        $repair = $kind === 'REPAIR';
        if (! $repair && ! RefundSwitches::allowed(RefundSwitches::KINDS[$kind], $order->paid_at)) {
            throw RefundSwitches::closed(RefundSwitches::KINDS[$kind], $this->closedText($kind, (int) $order->id, (array) ($in['line_nos'] ?? [])));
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
            $l = $all[$no] ?? throw MarketException::validation(['line_nos' => ['订单里没有第 '.$no.' 项']]);
            if (! $repair && (int) $l->pay_cents - (int) $l->refunded_cents <= 0) {
                throw $this->notAllowed('第 '.$no.' 项是免费的、赠送的，或者已经全额退过款，不能退款');
            }
            if ($repair && in_array($l->status, ['REFUNDED', 'CLOSED'], true)) {
                throw $this->notAllowed('第 '.$no.' 项已退款或已关闭，不能报修');
            }
            if ($l->fulfill_type === 'SERVICE') {
                throw $this->notAllowed('服务的售后在「服务工单」里办理');
            }
            if (DB::table('mka_after_sales')->where('order_no', $order->order_no)->whereIn('status', self::OPEN)->get()->contains(fn ($a) => ($a->kind === 'REPAIR') === $repair && in_array($no, Clock::decode($a->line_nos), true))) {
                throw MarketException::duplicate('第 '.$no.' 项已有正在办的'.($repair ? '报修' : '售后单'));
            }
            $sel[$no] = $l;
        }
        $proved = $this->prove($kind, (int) $order->id, array_keys($sel));
        [$status, $refundLines, $responsible] = $this->judge($order, $kind, $sel, $all, $in);
        $ownerPartner = (int) (collect($sel)->first()->owner_partner_id ?? 0);
        $requested = array_sum(array_column($refundLines, 'amount_cents'));
        $id = DB::transaction(function () use ($proved, $companyId, $userId, $order, $kind, $sel, $in, $status, $ownerPartner, $requested, $refundLines, $responsible): int {
            $this->claim($proved);

            return (int) DB::table('mka_after_sales')->insertGetId([
                'as_no' => $this->seq->next('AS'), 'company_id' => $companyId, 'user_id' => $userId, 'order_no' => $order->order_no, 'kind' => $kind,
                'line_nos' => json_encode(array_keys($sel)), 'reason' => mb_substr((string) ($in['reason'] ?? ''), 0, 2000), 'evidence' => Clock::json($in['evidence'] ?? null),
                'status' => $status, 'owner_partner_id' => $ownerPartner, 'owner_company_id' => (int) (DB::table('mkt_products')->where('id', collect($sel)->first()->product_id)->value('owner_company_id') ?? 0),
                'request_cents' => $requested, 'refund_lines' => json_encode($refundLines), 'responsible' => $responsible,
                'partner_deadline_at' => $status === 'PARTNER_HANDLING' ? Clock::now()->addHours(48)->format('Y-m-d H:i:s') : null,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        });
        $this->log($id, null, $status, 'BUYER', $userId, '提交售后：'.self::KIND_NAMES[$kind]);
        $a = $this->get($id);
        foreach ($repair ? [] : $sel as $l) {
            DB::table('mkt_order_lines')->where('id', $l->id)->update(['aftersale_open' => true, 'updated_at' => now()]);
            $this->settlement->hold($l, 'as:'.$a->as_no);
        }
        if ($status === 'REFUND_REVIEW') {
            $this->submit($a, 'SYSTEM', 0);
        } elseif ($status === 'PARTNER_HANDLING') {
            $this->tellOwner($a, $repair ? '有新的报修待处理' : '有新的售后单待处理', '请在 48 小时内处理，'.(! $repair && RefundSwitches::allowed('aftersale_timeout_agree', $a->created_at) ? '超时视为同意退款' : '超时转平台处理'));
        }

        return self::shape($this->get($id));
    }

    /**
     * 客户选了「安装失败」「未安装退款」，其实是商品被删除 / 召回，点不了安装：替他换成 UNAVAILABLE。
     * 只看商品和行状态；装没装成功过，换完照样由 InstallProof 核对。
     */
    private function unavailableInstead(string $kind, object $order, array $nos): string
    {
        $nos = array_map('intval', $nos);
        if (! in_array($kind, ['INSTALL_FAILED', 'UNUSED_REFUND'], true) || $nos === []) {
            return $kind;
        }
        $all = DB::table('mkt_order_lines')->where('order_id', $order->id)->orderBy('line_no')->get();
        $sel = $all->filter(fn ($l) => in_array((int) $l->line_no, $nos, true));
        $fresh = fn ($l) => in_array($l->status, ['PENDING', 'TO_INSTALL', 'BLOCKED', 'INSTALL_FAILED'], true);
        if ($sel->isEmpty() || $sel->every(fn ($l) => $l->status === 'INSTALL_FAILED') || ! $sel->every($fresh)) {
            return $kind;
        }

        return $sel->every(fn ($l) => app(Unavailable::class)->why($l, $all, $fresh) !== null) ? 'UNAVAILABLE' : $kind;
    }

    /** 这类退款关着时怎么跟客户说：看这几项现在装到哪一步，不看他选的是哪一类（选错类型很常见） */
    private function closedText(string $kind, int $orderId, array $nos): string
    {
        $sel = DB::table('mkt_order_lines')->where('order_id', $orderId)->when($nos !== [], fn ($q) => $q->whereIn('line_no', array_map('intval', $nos)))->get();
        // 本来就退不了的先挑出来，剩下的才看装到哪一步
        $never = [];
        foreach ($sel as $k => $l) {
            $why = match (true) {
                $l->fulfill_type === 'SERVICE' => '服务的售后在「服务工单」里办理',
                in_array($l->status, ['REFUNDED', 'CLOSED'], true) || (int) $l->pay_cents > 0 && (int) $l->refunded_cents >= (int) $l->pay_cents => '已退款或已关闭，不能再申请退款',
                $l->status === 'OWNED' => '以前已经买过，这次没有收钱，不能退款',
                (int) $l->pay_cents <= 0 => '免费的、赠送的，不能退款',
                default => null,
            };
            if ($why !== null) {
                $never[$why] = true;
                unset($sel[$k]);
            }
        }
        if ($sel->isEmpty() && $never !== []) {
            return implode('；', array_keys($never));
        }
        if ($kind === 'SUB_CANCEL') {
            return '按年付的应用暂不支持中途退款，请联系平台客服';
        }
        $opened = fn ($l) => $l->fulfill_type !== 'INSTALL' && in_array($l->status, ['ENTITLED', 'DELIVERED', 'COMPLETED'], true); // 续费、官网素材：没有安装这一步
        $done = fn ($l) => $l->installed_at !== null || in_array($l->status, ['DELIVERED', 'COMPLETED'], true) || FirstInstalls::at((int) $l->license_id) !== null;

        return match (true) {
            $sel->contains($opened) => '已经开通，按购买时的约定不支持退款。有问题请联系平台客服',
            $sel->contains($done) => '已经安装成功过，按购买时的约定不支持退款。遇到问题请报修，或联系平台客服',
            $sel->contains('status', 'INSTALLING') => '正在安装，等有了结果再申请',
            $sel->contains('status', 'INSTALL_FAILED') => '安装没有成功的，请选「安装失败」申请退款',
            $kind === 'BUNDLE_PARTIAL' => '组合里的应用不能只退一部分，请联系平台客服',
            default => '还没安装的应用，付款 7 天内可以联系平台客服处理',
        };
    }

    /** 按安装情况退的两类，逐行核对；其他类型不用 */
    private function prove(string $kind, int $orderId, array $nos, bool $submitted = false): array
    {
        return match ($kind) {
            'INSTALL_FAILED' => app(InstallProof::class)->assertFailed($orderId, $nos),
            'UNAVAILABLE' => app(InstallProof::class)->assertUnavailable($orderId, $nos, $submitted),
            default => [],
        };
    }

    /** 核对完到建单之间，这几行不能又变了（开始重装、别人也在提交）：变了就不受理；占上以后重试安装会被拦 */
    private function claim(array $proved): void
    {
        foreach ($proved as $l) {
            $won = DB::table('mkt_order_lines')->where('id', $l->id)->where('status', $l->status)->where('cas', $l->cas)->where('aftersale_open', false)
                ->update(['aftersale_open' => true, 'updated_at' => now()]);
            if ($won !== 1) {
                throw MarketException::stateConflict((string) $l->status, [], '第 '.$l->line_no.' 项的状态刚刚变了，请刷新后再看');
            }
        }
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
                    throw $this->notAllowed('没安装的应用，只能在付款后 '.$cfg['unpaid_install_refund_days'].' 天内申请退款');
                }
                foreach ($sel as $l) {
                    // F3（E07 P1-5，需产品确认）：官网素材（SITE_ITEM）不进安装器，付款即「授权已生效」→ 行 DELIVERED，
                    // 原来被当成「已安装的副本」拒退，和页面「支付后 7 天内可全额退」矛盾。官网素材的授权退款后可收回
                    // （SiteItemFulfiller::onRefund → 授权 REFUNDED，site-service 下次发布前拦），所以 7 天内按未安装处理。
                    if ($l->fulfill_type === SiteTypes::FULFILL && in_array($l->status, ['ENTITLED', 'DELIVERED', 'COMPLETED'], true)) {
                        continue;
                    }
                    if ($installed($l) || ! in_array($l->status, ['PENDING', 'TO_INSTALL', 'BLOCKED', 'INSTALL_FAILED', 'ENTITLED', 'CREATED'], true)) {
                        throw $this->notAllowed($l->status === 'INSTALLING' ? '第 '.$l->line_no.' 项正在安装，等有了结果再申请' : '第 '.$l->line_no.' 项已经安装，'.($mode($l) === 'COPY' ? '没有质量问题不能退款' : '请选「质量问题」或「无理由退」申请'));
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
                    // 组合只退一部分有自己的开关，不能借「没安装」绕过去
                    RefundSwitches::assert('bundle_partial', $order->paid_at, '组合里的应用不能只退一部分，请联系平台客服');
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
                        throw $this->notAllowed('这个应用安装以后，没有质量问题不能退款');
                    }
                    $at = Clock::parse($l->installed_at ?? $l->delivered_at);
                    if ($at === null || $at->addDays((int) $cfg['managed_noreason_days']) < $now) {
                        throw $this->notAllowed('无理由退款只能在安装后 '.$cfg['managed_noreason_days'].' 天内申请');
                    }
                    if (DB::table('mkt_skus')->where('product_id', $l->product_id)->where('trial_days', '>', 0)->exists()) {
                        throw $this->notAllowed('试用过再买的应用，没有质量问题不能退款');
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
                            throw $this->notAllowed('已经录入超过 '.$max.' 条业务数据，不能无理由退款；有质量问题可以选「质量问题」申请');
                        }
                    }
                }

                return ['REFUND_REVIEW', array_values(array_map($full, $sel)), 'PARTNER'];
            case 'INSTALL_FAILED':
                // 是不是真的没装成功，create() 里已经逐行核对过（InstallProof）
                return ['REFUND_REVIEW', array_values(array_map($full, $sel)), 'PARTNER'];
            case 'UNAVAILABLE': // 商品被删除 / 召回 / 停止安装，客户装不了；不算伙伴装失败
                return ['REFUND_REVIEW', array_values(array_map($full, $sel)), 'NONE'];
            case 'REPAIR':
                return ['PARTNER_HANDLING', [], 'NONE'];
            case 'QUALITY':
                foreach ($sel as $l) {
                    $at = Clock::parse($l->delivered_at ?? $l->installed_at ?? $order->paid_at);
                    if ($at !== null && $at->addDays((int) $cfg['quality_days']) < $now) {
                        throw $this->notAllowed('质量问题只能在交付后 '.$cfg['quality_days'].' 天内申请');
                    }
                }

                return ['PARTNER_HANDLING', array_values(array_map($full, $sel)), 'PARTNER'];
            case 'SUB_CANCEL':
                $lines = [];
                foreach ($sel as $l) {
                    if ((int) $l->period_months < 12 || ! $l->license_id) {
                        throw $this->notAllowed('只有按年付的应用能中途退款，按月付的当月不退');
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
                if ($a->kind === 'REPAIR') {
                    throw MarketException::validation(['action' => ['报修单不退款，请选择修复或说明原因']]);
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
            // 退款没退成的也能撤：撤了可以接着安装
            'cancel' => $this->move($a, null, $a->status === 'REFUND_FAILED' ? 'CLOSED' : 'CANCELLED', 'BUYER', $userId, '买家撤销', ['close_reason' => 'CANCELLED']),
            default => throw MarketException::validation(['action' => ['不支持的操作']]),
        };

        return self::shape($this->get((int) $a->id));
    }

    /** 平台裁定：{winner: BUYER|PARTNER, lines?: [{line_no, amount_cents}], responsible?: PARTNER|PLATFORM, note} */
    public function arbitrate(object $a, int $operatorId, array $in): array
    {
        $note = (string) ($in['note'] ?? '');
        if (($in['winner'] ?? '') === 'BUYER' && $a->kind === 'REPAIR') {
            $this->move($a, 'PLATFORM_ARBITRATION', 'REPAIRING', 'PLATFORM', $operatorId, '平台裁定要继续修：'.$note,
                ['buyer_deadline_at' => Clock::now()->addDays(7)->format('Y-m-d H:i:s'), 'arbitration' => Clock::json(['winner' => 'BUYER', 'note' => $note, 'by' => $operatorId])]);
            $this->tellBuyer($a, '平台已要求服务商修复', '修好后请确认');
        } elseif (($in['winner'] ?? '') === 'BUYER') {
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
        if ($a->status === 'REFUND_FAILED') {
            // 财务驳回过的算重新申请：商品恢复了就不能再按「装不了」退；只是没提交成功的，还算原来那次
            $rejected = DB::table('mkt_refunds')->where('refund_key', (string) $a->refund_key)->value('status') === 'REJECTED';
            $this->prove((string) $a->kind, (int) DB::table('mkt_orders')->where('order_no', $a->order_no)->value('id'), array_map('intval', Clock::decode($a->line_nos)), ! $rejected);
        }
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
            $res = $this->orders->refund($order, Clock::decode($a->refund_lines), '售后 '.$a->as_no.'：'.$a->kind, $key, 'AFTERSALE', (int) $a->id, $actorId, $a->responsible === 'PLATFORM' ? 'PLATFORM' : 'PARTNER', 0, RefundSwitches::KINDS[$a->kind]);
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
            $this->tellBuyer($a, '售后退款成功', '钱已退回企业余额');
        } elseif (in_array($p['status'], ['FAILED', 'REJECTED'], true)) {
            $this->move($a, 'REFUND_REVIEW', 'REFUND_FAILED', 'BILLING', 0, '退款失败 / 被驳回');
            if ($p['status'] === 'REJECTED' && $a->kind === 'UNAVAILABLE' && app(Unavailable::class)->restored((string) $a->order_no, Clock::decode($a->line_nos))['all']) { // 商品恢复了：不用客户自己来撤
                $this->move($this->get((int) $a->id), 'REFUND_FAILED', 'CLOSED', 'SYSTEM', 0, '商品又可以安装了，退款申请关闭', ['close_reason' => 'INSTALL_AVAILABLE']);
                $this->tellBuyer($a, '商品又可以安装了', '这次退款没有办理，授权已恢复，请到「我的应用」安装。装不上可以再申请退款');
            }
        }
    }

    /** 超时（每 10 分钟）：伙伴 48h 未处理，看开关是视为同意还是转平台，报修只催办；拒绝后买家 7 天未操作关闭；修复后买家 7 天未确认视为修好 */
    public function sweep(int $limit = 200): array
    {
        $s = ['agreed' => 0, 'urged' => 0, 'closed' => 0, 'errors' => 0];
        $ts = Clock::ts();
        foreach (DB::table('mka_after_sales')->where('status', 'PARTNER_HANDLING')->where('partner_deadline_at', '<=', $ts)->limit($limit)->get() as $a) {
            try {
                if ($a->kind === 'REPAIR') { // 催办，再给 48 小时
                    if (DB::table('mka_after_sales')->where('id', $a->id)->where('status', 'PARTNER_HANDLING')->where('cas', $a->cas)
                        ->update(['partner_deadline_at' => Clock::now()->addHours(48)->format('Y-m-d H:i:s'), 'cas' => (int) $a->cas + 1, 'updated_at' => now()]) === 1) {
                        $this->log((int) $a->id, $a->status, $a->status, 'SYSTEM', 0, '48 小时没有处理，已催办并通知平台');
                        $this->tellOwner($a, '报修超过 48 小时没有处理', '请尽快处理');
                        $this->tellPlatform($a, '报修超过 48 小时没有处理');
                        $s['urged']++;
                    }

                    continue;
                }
                if (! RefundSwitches::allowed('aftersale_timeout_agree', $a->created_at)) {
                    $this->move($a, 'PARTNER_HANDLING', 'PLATFORM_ARBITRATION', 'SYSTEM', 0, '48 小时没有处理，转平台处理');
                    $this->tellPlatform($a, '售后单超过 48 小时没有处理，已转平台');
                    $s['urged']++;

                    continue;
                }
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
            foreach ($a->kind === 'REPAIR' ? [] : DB::table('mkt_order_lines')->where('order_no', $a->order_no)->whereIn('line_no', Clock::decode($a->line_nos))->get() as $l) {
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
        $out = ['id' => (int) $a->id, 'as_no' => $a->as_no, 'order_no' => $a->order_no, 'company_id' => (int) $a->company_id, 'kind' => self::OLD_PAGE_KINDS[$a->kind] ?? $a->kind,
            'kind_code' => $a->kind, 'kind_name' => self::KIND_NAMES[$a->kind] ?? $a->kind, 'status' => $a->status,
            'line_nos' => Clock::decode($a->line_nos), 'reason' => $a->reason, 'evidence' => Clock::decode($a->evidence), 'request_cents' => (int) $a->request_cents,
            'refund_cents' => (int) $a->refund_cents, 'refund_lines' => Clock::decode($a->refund_lines), 'responsible' => $a->responsible,
            'partner_deadline_at' => $a->partner_deadline_at, 'buyer_deadline_at' => $a->buyer_deadline_at, 'partner_reply' => Clock::decode($a->partner_reply),
            'arbitration' => Clock::decode($a->arbitration), 'close_reason' => $a->close_reason, 'self_run' => (int) $a->owner_partner_id === 0, 'created_at' => $a->created_at];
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

    private function tellPlatform(object $a, string $title): void
    {
        $this->notifier->notify('market.aftersale.overdue', [['company_id' => 0, 'role' => 'PLATFORM_ADMIN']], ['title' => $title, 'content' => '售后单 '.$a->as_no.'，订单 '.$a->order_no,
            'link' => '/platform-manage/market-after-sales?no='.$a->as_no, 'ref' => 'aso:'.$a->as_no.':'.$a->cas]);
    }

    private function tellBuyer(object $a, string $title, string $content): void
    {
        $this->notifier->notify('market.aftersale.buyer', [['company_id' => (int) $a->company_id, 'user_id' => (int) $a->user_id]], ['title' => $title.'（'.$a->as_no.'）', 'content' => $content, 'link' => '/app-market/after-sales?no='.$a->as_no, 'ref' => 'asb:'.$a->as_no.':'.$title]);
    }
}
