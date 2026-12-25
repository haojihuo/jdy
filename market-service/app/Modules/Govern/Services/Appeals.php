<?php

namespace App\Modules\Govern\Services;

use App\Http\Middleware\MarketContext;
use App\Modules\Catalog\Services\ProductStateMachine;
use App\Support\Api;
use App\Support\AuditLogger;
use App\Support\Clock;
use App\Support\MarketException;
use App\Support\Text;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** 伙伴申诉（契约 61 §1.5、§4.7、§4.8）。成立只解除限制，停在「已下架」，上架由伙伴自己来 */
final class Appeals
{
    public const APPEALABLE = ['OFF', 'PAUSE', 'DELETE'];

    public const KIND_TEXT = ['APPEAL' => '申诉', 'RECTIFY' => '已整改，申请恢复'];

    public const STATUS_TEXT = ['OPEN' => '待处理', 'ACCEPTED' => '成立', 'REJECTED' => '不成立', 'WITHDRAWN' => '已撤回'];

    public function __construct(private readonly ProductHolds $holds, private readonly ProductStateMachine $sm, private readonly ProductDeletion $deletion, private readonly GovernNotifier $notify, private readonly AuditLogger $audit) {}

    // ───────────── 伙伴端 ─────────────

    public function submit(Request $r, int $holdId, array $in): array
    {
        $h = DB::table('mkt_product_holds')->where('id', $holdId)->first() ?? throw MarketException::productNotFound();
        $p = $this->ownedBy($r, (int) $h->product_id);
        $kind = (string) $in['kind'];
        $content = trim((string) $in['content']);
        if (mb_strlen($content) < 10) {
            throw MarketException::validation(['content' => ['至少写 10 个字']], '至少写 10 个字');
        }
        $evidence = Actions::evidence($in['evidence'] ?? null);
        try {
            return DB::transaction(function () use ($r, $p, $holdId, $kind, $content, $evidence) {
                ProductDeletion::lock((int) $p->id); // 和到期删除、解除限制排队
                $h = DB::table('mkt_product_holds')->where('id', $holdId)->lockForUpdate()->first();
                if ($why = self::cannot($h, $kind)) {
                    throw $why;
                }
                $id = (int) DB::table('mkt_product_appeals')->insertGetId(['hold_id' => $holdId, 'product_id' => $p->id, 'owner_company_id' => $p->owner_company_id, 'kind' => $kind, 'content' => mb_substr($content, 0, 2000),
                    'evidence' => Clock::json($evidence), 'submitted_by' => MarketContext::userId($r), 'status' => 'OPEN', 'open_key' => 1, 'created_at' => now(), 'updated_at' => now()]);
                $this->notify->platform('govern.appeal.created', '伙伴对「'.$p->title.'」提交了'.self::KIND_TEXT[$kind], mb_substr($content, 0, 200), 'gap:'.$id, GovernNotifier::ADMIN_TODO.'?tab=appeals&id='.$id);

                return self::partnerShape(DB::table('mkt_product_appeals')->where('id', $id)->first());
            }, 3);
        } catch (UniqueConstraintViolationException) {
            throw new MarketException('APPEAL_EXISTS', '已有申诉在处理', 409);
        }
    }

    public function withdraw(Request $r, int $id): array
    {
        $a = DB::table('mkt_product_appeals')->where('id', $id)->first() ?? throw MarketException::notFound('申诉不存在');
        $this->ownedBy($r, (int) $a->product_id);
        $n = DB::table('mkt_product_appeals')->where('id', $id)->where('status', 'OPEN')->update(['status' => 'WITHDRAWN', 'open_key' => null, 'updated_at' => now()]);
        if ($n !== 1) {
            throw MarketException::stateConflict((string) DB::table('mkt_product_appeals')->where('id', $id)->value('status'), ['OPEN'], '这条申诉已经处理了');
        }

        return ['id' => $id, 'status' => 'WITHDRAWN'];
    }

    /** null = 可以 */
    public static function cannot(object $h, string $kind): ?MarketException
    {
        if ($h->status !== 'ACTIVE' || ! in_array($h->kind, self::APPEALABLE, true)) {
            return MarketException::stateConflict((string) $h->status, ['ACTIVE'], $h->kind === 'EMERGENCY' && $h->status === 'ACTIVE' ? '紧急暂停 24 小时内会有结果，暂时不用申诉' : '平台限制已经结束，不用申诉');
        }
        if (DB::table('mkt_product_appeals')->where('hold_id', $h->id)->where('status', 'OPEN')->exists()) {
            return new MarketException('APPEAL_EXISTS', '已有申诉在处理', 409);
        }
        if ($kind === 'RECTIFY') {
            return $h->kind === 'DELETE' ? MarketException::stateConflict($h->kind, ['OFF', 'PAUSE'], '等待删除的商品请用「申诉」') : null;
        }
        if ($h->appeal_due_at === null || $h->appeal_due_at <= Clock::ts()) {
            return new MarketException('APPEAL_EXPIRED', '申诉时间已过', 409);
        }

        return DB::table('mkt_product_appeals')->where('hold_id', $h->id)->where('kind', 'APPEAL')->where('status', 'REJECTED')->exists()
            ? new MarketException('APPEAL_EXISTS', '这次处理已经申诉过，结果是不成立', 409) : null;
    }

    /**
     * 只认本企业的商品，别人的一律 404。不挂 partner_listing 开关、不看市场资格：伙伴被冻结、退出后仍要能申诉。
     * 查不到伙伴身份（全部退出）时，按商品登记的企业 + 企业超级管理员判断。
     */
    private function ownedBy(Request $r, int $productId): object
    {
        $p = DB::table('mkt_products')->where('id', $productId)->first();
        $s = MarketContext::seller($r);
        $ok = false;
        if ($p !== null && (int) $p->owner_partner_id > 0) {
            if ((int) ($s['subject_id'] ?? 0) > 0) {
                $ok = (int) $s['subject_id'] === (int) $p->owner_partner_id;
                $ok && MarketContext::requireSeller($r, 'owner', 'partner_admin', 'product_ops');
            } elseif (empty($s['platform'])) {
                $ok = (int) $p->owner_company_id === MarketContext::companyId($r);
                $ok && MarketContext::requireSuper($r);
            }
        }

        return $ok ? $p : throw MarketException::productNotFound();
    }

    // ───────────── 平台端 ─────────────

    public function list(Request $r): array
    {
        $st = strtoupper((string) $r->query('status', 'OPEN'));
        if ($st !== 'ALL' && ! isset(self::STATUS_TEXT[$st])) {
            throw MarketException::validation(['status' => ['状态不对']], '状态不对');
        }
        $q = DB::table('mkt_product_appeals')->when($st !== 'ALL', fn ($q) => $q->where('status', $st))->when($r->filled('product_id'), fn ($q) => $q->where('product_id', (int) $r->query('product_id')));
        $st === 'OPEN' ? $q->orderBy('id') : $q->orderByDesc('id');
        $me = MarketContext::userId($r);

        return Api::page($q, $r, fn ($a) => $this->shape($a, $me));
    }

    public function decide(Request $r, int $id, bool $accept, array $in): array
    {
        $me = MarketContext::userId($r);
        if ($me <= 0 || $r->attributes->get('delegate_id') || ! $r->attributes->get('platform_admin')) {
            throw MarketException::platformOnly();
        }
        $reply = trim((string) ($in['reply'] ?? ''));
        if ($reply === '') {
            throw MarketException::validation(['reply' => ['请填写答复']], '请填写答复');
        }
        $a0 = DB::table('mkt_product_appeals')->where('id', $id)->first() ?? throw MarketException::notFound('申诉不存在');

        return DB::transaction(function () use ($r, $a0, $id, $accept, $in, $me, $reply) {
            $p = ProductDeletion::lock((int) $a0->product_id);
            $h = DB::table('mkt_product_holds')->where('id', $a0->hold_id)->lockForUpdate()->first();
            $a = DB::table('mkt_product_appeals')->where('id', $id)->lockForUpdate()->first();
            if ($a->status !== 'OPEN') {
                throw MarketException::stateConflict((string) $a->status, ['OPEN'], '这条申诉已经处理了');
            }
            [$conflict, $byApprover] = $this->conflict($h, $me);
            $short = filter_var($in['short_handed'] ?? false, FILTER_VALIDATE_BOOL);
            $shortWhy = trim((string) ($in['short_handed_reason'] ?? ''));
            if ($conflict !== null && ! ($byApprover && $short)) {
                throw new MarketException('APPEAL_CONFLICT', $conflict, 409, ['can_short_handed' => $byApprover]);
            }
            if ($conflict !== null && $shortWhy === '') {
                throw MarketException::validation(['short_handed_reason' => ['请写明为什么由原批准人处理']], '请写明为什么由原批准人处理');
            }
            $to = $accept ? 'ACCEPTED' : 'REJECTED';
            DB::table('mkt_product_appeals')->where('id', $id)->update(['status' => $to, 'open_key' => null, 'handled_by' => $me, 'handled_at' => Clock::ts(), 'reply' => mb_substr($reply, 0, 500),
                'short_handed' => $conflict !== null ? 1 : 0, 'short_handed_reason' => $conflict !== null ? mb_substr($shortWhy, 0, 500) : null, 'updated_at' => now()]);
            $status = (string) $p->status;
            $lifted = false;
            if ($accept && $a->kind === 'APPEAL' && $h->status === 'ACTIVE') {
                $this->holds->lift((int) $p->id, [$h->kind], '申诉成立', $me);
                $lifted = true;
                if ($p->deleted_at !== null) {
                    $status = $this->deletion->restore($p, '申诉成立', $me, $h->review_id !== null ? (int) $h->review_id : null);
                } elseif (in_array($p->status, ['FORCE_DELISTED', 'PAUSED'], true)) {
                    $this->sm->transition((int) $p->id, $status = 'OFF_SHELF', '申诉成立', $me, ['appeal_id' => $id]);
                }
            } elseif (! $accept && $h->kind === 'DELETE' && $h->status === 'ACTIVE') {
                DB::table('mkt_product_holds')->where('id', $h->id)->update(['delete_due_at' => max((string) $h->delete_due_at, Clock::ts()), 'updated_at' => now()]);
            }
            $this->audit->log($r, 'govern.appeal.'.($accept ? 'accept' : 'reject'), 'product', (int) $p->id, ['appeal' => 'OPEN', 'status' => $p->status],
                ['appeal' => $to, 'appeal_id' => $id, 'status' => $status, 'lifted' => $lifted, 'short_handed' => $conflict !== null, 'short_handed_reason' => $conflict !== null ? $shortWhy : null], reason: $reply);

            $more = $this->holds->active((int) $p->id) !== [];
            $this->notify->owner($p, 'govern.appeal.closed', '「'.$p->title.'」的'.self::KIND_TEXT[$a->kind].($accept ? ($a->kind === 'APPEAL' ? '成立' : '已受理') : '没有通过'), '平台答复：'.Text::rtrim($reply, '。 ').'。'.match (true) {
                ! $accept => '平台限制继续有效。',
                $a->kind === 'RECTIFY' => '平台会安排恢复，恢复后另外通知您。',
                $more => '这一条限制已解除，但还有别的平台限制，暂时不能上架。',
                default => '限制已解除，商品现在是「'.Actions::status($status).'」，您可以自己重新上架。',
            }, 'gapc:'.$id);
            $score = $lifted && in_array($h->level, ['GENERAL', 'SEVERE'], true);
            $score && $this->notify->platform('govern.appeal.score', '申诉成立，请到「伙伴评分」撤销扣分', '商品「'.$p->title.'」的处理已撤销，当时扣的分不会自动退回，需要人工撤销。', 'gaps:'.$id, GovernNotifier::ADMIN_TODO.'?tab=appeals&id='.$id);

            return ['id' => $id, 'status' => $to, 'product_status' => $status, 'lifted' => $lifted, 'next' => $accept && $a->kind === 'RECTIFY' ? Actions::RELIST : null, 'need_revoke_score' => $score];
        }, 3);
    }

    /** @return array{0: ?string, 1: bool} 不能处理的原因、是不是因为批准过（人手不够时可以破例） */
    private function conflict(object $h, int $me): array
    {
        $rv = $h->review_id !== null ? DB::table('mkt_dual_reviews')->where('id', $h->review_id)->first(['requested_by', 'reviewed_by']) : null;
        if (ProductRequests::same((int) ($rv->requested_by ?? $h->created_by), $me)) {
            return ['您是发起人，请换一位同事', false];
        }

        return ProductRequests::same((int) ($rv->reviewed_by ?? 0), $me) ? ['您批准过这次处理，请换一位同事', true] : [null, false];
    }

    public function shape(object $a, int $me): array
    {
        $h = DB::table('mkt_product_holds')->where('id', $a->hold_id)->first();
        $p = DB::table('mkt_products')->where('id', $a->product_id)->first();
        [$why, $approver] = $a->status === 'OPEN' ? $this->conflict($h, $me) : ['已处理', false];

        return self::partnerShape($a) + ['product' => ['id' => (int) $p->id, 'title' => $p->title, 'icon' => $p->icon, 'status' => $p->status, 'status_text' => Actions::status($p->status), 'deleted_at' => $p->deleted_at,
            'owner' => ProductBoard::owner((int) $p->owner_partner_id)], 'hold' => ProductHolds::shape($h), 'submitted_by' => (int) $a->submitted_by, 'handled_by' => $a->handled_by !== null ? (int) $a->handled_by : null,
            'short_handed' => (bool) $a->short_handed, 'short_handed_reason' => $a->short_handed_reason, 'can_handle' => $why === null, 'why_not' => $why, 'can_short_handed' => $approver];
    }

    /** 给伙伴看的：没有平台人员编号、内部备注 */
    public static function partnerShape(object $a): array
    {
        return ['id' => (int) $a->id, 'hold_id' => (int) $a->hold_id, 'product_id' => (int) $a->product_id, 'kind' => $a->kind, 'kind_text' => self::KIND_TEXT[$a->kind] ?? $a->kind, 'content' => $a->content,
            'evidence' => Clock::decode($a->evidence), 'status' => $a->status, 'status_text' => self::STATUS_TEXT[$a->status] ?? $a->status, 'reply' => $a->reply, 'created_at' => (string) $a->created_at, 'handled_at' => $a->handled_at];
    }

    /** 伙伴商品行里的 hold：只有已经生效的限制；未批准的申请、内部备注、证据、发起人都不出现 @param list<int> $ids @return array<int, array> */
    public static function forPartner(array $ids): array
    {
        $out = [];
        $rows = DB::table('mkt_product_holds')->whereIn('product_id', $ids)->where('status', 'ACTIVE')->get()->groupBy('product_id');
        foreach ($rows as $pid => $hs) {
            $h = ProductHolds::primary($hs);
            $last = DB::table('mkt_product_appeals')->where('hold_id', $h->id)->orderByDesc('id')->first();
            $out[(int) $pid] = ['id' => (int) $h->id, 'kind' => $h->kind, 'kind_text' => ProductHolds::KIND_TEXT[$h->kind] ?? $h->kind, 'reason_text' => Actions::REASONS[$h->reason_code] ?? '其他', 'reason' => $h->reason,
                'until_at' => $h->until_at, 'appeal_due_at' => $h->appeal_due_at, 'delete_due_at' => $h->delete_due_at, 'created_at' => (string) $h->created_at,
                'can_appeal' => self::cannot($h, 'APPEAL') === null, 'can_rectify' => self::cannot($h, 'RECTIFY') === null, 'appeal' => $last !== null ? self::partnerShape($last) : null];
        }

        return $out;
    }
}
