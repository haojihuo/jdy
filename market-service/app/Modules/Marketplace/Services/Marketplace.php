<?php

namespace App\Modules\Marketplace\Services;

use App\Modules\Core\Services\Notifier;
use App\Modules\Core\Services\Sequence;
use App\Support\MarketException;
use Illuminate\Support\Facades\DB;

/**
 * 撮合制（MZ3）：伙伴进件（主体、开票能力）→ 平台审核；商品 sale_mode 切换 → 伙伴申请、平台发起双人审核 MARKETPLACE_SWITCH、复核后执行。
 * 切成 MARKETPLACE 的商品，新订单行应按撮合制收款 / 开票（MA Orders 现在固定 RESALE；见 MS2 交接单），本轮不接分账通道。
 */
final class Marketplace
{
    public const MODES = ['RESALE', 'MARKETPLACE'];

    public function __construct(private readonly Sequence $seq, private readonly Notifier $notifier) {}

    public function onboard(array $seller, int $companyId, array $in): object
    {
        $sid = (int) $seller['subject_id'];
        $cur = DB::table('mkx_onboardings')->where('subject_id', $sid)->first();
        if ($cur !== null && $cur->status === 'APPROVED') {
            throw MarketException::duplicate('进件已通过');
        }
        DB::table('mkx_onboardings')->updateOrInsert(['subject_id' => $sid], ['company_id' => $companyId, 'entity_name' => $in['entity_name'], 'credit_code' => strtoupper($in['credit_code']),
            'invoice_kind' => $in['invoice_kind'], 'contact_name' => $in['contact_name'], 'contact_phone' => $in['contact_phone'], 'status' => 'SUBMITTED',
            'review_note' => null, 'created_at' => $cur->created_at ?? now(), 'updated_at' => now()]);
        $this->notifier->notify('market.marketplace.onboard', [['company_id' => 0, 'role' => 'PLATFORM_ADMIN']], ['title' => '撮合制进件待审核', 'content' => $in['entity_name'],
            'link' => '/platform-manage/market-marketplace', 'ref' => 'mxo:'.$sid.':'.time()]);

        return DB::table('mkx_onboardings')->where('subject_id', $sid)->first();
    }

    public function reviewOnboarding(int $subjectId, int $adminId, string $decision, ?string $note, ?string $channelRef): object
    {
        $o = DB::table('mkx_onboardings')->where('subject_id', $subjectId)->first() ?? throw MarketException::notFound('进件不存在');
        if ($o->status !== 'SUBMITTED') {
            throw MarketException::stateConflict((string) $o->status, ['SUBMITTED'], '进件已处理');
        }
        DB::table('mkx_onboardings')->where('id', $o->id)->update(['status' => $decision === 'approve' ? 'APPROVED' : 'REJECTED', 'reviewed_by' => $adminId,
            'review_note' => $note ? mb_substr($note, 0, 500) : null, 'channel_ref' => $channelRef, 'updated_at' => now()]);

        return DB::table('mkx_onboardings')->where('id', $o->id)->first();
    }

    public function requestSwitch(array $seller, int $productId, string $to, string $reason): object
    {
        $p = DB::table('mkt_products')->where('id', $productId)->first();
        if ($p === null || (int) $p->owner_partner_id !== (int) $seller['subject_id']) {
            throw MarketException::productNotFound();
        }
        if (! in_array($to, self::MODES, true) || $p->sale_mode === $to) {
            throw MarketException::validation(['to_mode' => ['目标模式不对']]);
        }
        if ($to === 'MARKETPLACE' && DB::table('mkx_onboardings')->where('subject_id', (int) $seller['subject_id'])->value('status') !== 'APPROVED') {
            throw MarketException::stateConflict('NOT_ONBOARDED', ['APPROVED'], '撮合制要先完成进件');
        }
        if (DB::table('mkx_switch_requests')->where('product_id', $productId)->whereIn('status', ['SUBMITTED', 'IN_REVIEW'])->exists()) {
            throw MarketException::duplicate('这个商品已有待处理的切换申请');
        }
        $id = DB::table('mkx_switch_requests')->insertGetId(['request_no' => $this->seq->next('MX'), 'product_id' => $productId, 'subject_id' => (int) $seller['subject_id'],
            'from_mode' => (string) $p->sale_mode, 'to_mode' => $to, 'reason' => mb_substr($reason, 0, 500), 'status' => 'SUBMITTED', 'created_at' => now(), 'updated_at' => now()]);

        return DB::table('mkx_switch_requests')->where('id', $id)->first();
    }

    public function markInReview(object $req, int $dualId): void
    {
        if (DB::table('mkx_switch_requests')->where('id', $req->id)->where('status', 'SUBMITTED')->update(['status' => 'IN_REVIEW', 'dual_review_id' => $dualId, 'updated_at' => now()]) !== 1) {
            throw MarketException::stateConflict((string) $req->status, ['SUBMITTED'], '申请已处理');
        }
    }

    public function rejectSwitch(object $req, string $note): object
    {
        if (DB::table('mkx_switch_requests')->where('id', $req->id)->where('status', 'SUBMITTED')->update(['status' => 'REJECTED', 'review_note' => mb_substr($note, 0, 500), 'updated_at' => now()]) !== 1) {
            throw MarketException::stateConflict((string) $req->status, ['SUBMITTED'], '申请已处理');
        }

        return DB::table('mkx_switch_requests')->where('id', $req->id)->first();
    }

    /** 双人审核执行器 MARKETPLACE_SWITCH */
    public function executeSwitch(string $requestNo): array
    {
        $req = DB::table('mkx_switch_requests')->where('request_no', $requestNo)->first() ?? throw MarketException::notFound('切换申请不存在');
        if ($req->status !== 'IN_REVIEW') {
            throw MarketException::stateConflict((string) $req->status, ['IN_REVIEW'], '申请不在审核中');
        }
        DB::transaction(function () use ($req) {
            DB::table('mkt_products')->where('id', $req->product_id)->update(['sale_mode' => $req->to_mode, 'cas' => DB::raw('cas + 1'), 'updated_at' => now()]);
            DB::table('mkx_switch_requests')->where('id', $req->id)->update(['status' => 'APPROVED', 'updated_at' => now()]);
        });

        return ['product_id' => (int) $req->product_id, 'sale_mode' => $req->to_mode];
    }

    /** 撮合制商品的订单行（伙伴直接开票用）。MA 目前所有行都是 RESALE，所以撮合制开关打开、MA 按 sale_mode 落行之前这里是空的 */
    public function invoiceLines(int $subjectId): array
    {
        return DB::table('mkt_order_lines')->where('owner_partner_id', $subjectId)->where('settle_mode', 'MARKETPLACE')->orderByDesc('id')->limit(200)
            ->get(['order_no', 'line_no', 'title', 'qty', 'pay_cents', 'tax_code', 'status', 'created_at'])->all();
    }
}
