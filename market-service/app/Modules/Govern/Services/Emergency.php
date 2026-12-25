<?php

namespace App\Modules\Govern\Services;

use App\Http\Middleware\MarketContext;
use App\Modules\Catalog\Services\ProductStateMachine;
use App\Modules\Core\Services\DualReview;
use App\Modules\Listing\Services\Listings;
use App\Support\AuditLogger;
use App\Support\Clock;
use App\Support\MarketException;
use App\Support\Text;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * 紧急暂停销售（契约 61 §5）：平台企业超级管理员一个人就能停新购买，最多 24 小时；没人批准就自动恢复。
 * 只停新购买和新试用，已经买的照常安装。同一商品 7 天内用过、又没被批准的，任何人都不能再用。
 */
final class Emergency
{
    public const HOURS = 24;

    public const COOL_DAYS = 7;

    public const FOLLOW = [Actions::PAUSE, Actions::OFF_SHELF, Actions::FORCE_DELETE];

    public function __construct(private readonly ProductStateMachine $sm, private readonly ProductHolds $holds, private readonly GovernNotifier $notify, private readonly AuditLogger $audit) {}

    public function start(Request $r, int $id, array $in): array
    {
        $me = MarketContext::userId($r);
        if (! $r->attributes->get('platform_admin') || $r->attributes->get('delegate_id') || ! MarketContext::isSuper($r)) {
            throw MarketException::staffForbidden('只有平台超级管理员能紧急暂停');
        }
        $action = (string) ($in['follow_action'] ?? '');
        if (! in_array($action, self::FOLLOW, true)) {
            throw MarketException::validation(['follow_action' => ['请选择之后要怎么处理']], '请选择之后要怎么处理');
        }
        $n = Actions::normalize($action, ['urgent' => true] + $in);

        return DB::transaction(function () use ($r, $id, $in, $me, $action, $n) {
            $p = ProductDeletion::lock($id);
            if ($why = self::whyNot($p, $this->used([$id])[$id] ?? false)) {
                throw $why;
            }
            $until = Clock::ts(Clock::now()->addHours(self::HOURS));
            $this->sm->transition($id, 'PAUSED', '紧急暂停：'.$n['reason'], $me, ['by' => 'emergency']);

            $req = app(ProductRequests::class);
            $o = $req->openRow($id);
            // 已经有的「上架 / 找回」单在商品在售时没有意义，作废后另开；其他的单沿用，只改成紧急
            if ($o !== null && (in_array($o->action, Actions::LOOSEN, true) || $o->expires_at <= Clock::ts())) {
                $end = $o->expires_at <= Clock::ts() ? 'EXPIRED' : 'STALE';
                DualReview::finish($o, $end, null, $end === 'STALE' ? '商品已被紧急暂停' : null) && $req->tellRequester($o, $end, $end === 'STALE' ? '商品已被紧急暂停' : null);
                $o = null;
            }
            $exp = $until;
            if ($o !== null) {
                $reviewId = (int) $o->id;
                $exp = min((string) $o->expires_at, $until);
                DB::table('mkt_dual_reviews')->where('id', $reviewId)->update(['urgent' => 1, 'expires_at' => $exp, 'updated_at' => now()]);
            } else {
                $payload = ['product_id' => $id] + ($action === Actions::FORCE_DELETE ? ['immediate' => true] : []);
                $reviewId = $req->open($r, $action, 'product', (string) $id, $payload, $n['reason'], $n + ['evidence' => $in['evidence'] ?? null, 'internal_note' => $in['internal_note'] ?? null, 'checked' => true]);
                DB::table('mkt_dual_reviews')->where('id', $reviewId)->update(['expires_at' => $until]);
            }
            $this->holds->put($id, 'EMERGENCY', ['review_id' => $reviewId, 'reason_code' => $n['reason_code'], 'reason' => $n['reason'], 'level' => 'NONE', 'until_at' => $until, 'prev_status' => 'ON_SALE', 'created_by' => $me]);
            if ($o === null) { // 单子是和紧急暂停一起开的：快照要含上这条限制，不然批准时会被当成「发起之后有变化」
                $snap = Clock::decode(DB::table('mkt_dual_reviews')->where('id', $reviewId)->value('snapshot'));
                DB::table('mkt_dual_reviews')->where('id', $reviewId)->update(['snapshot' => Clock::json(['holds' => ProductHolds::kinds($id)] + $snap)]);
            }
            $this->audit->log($r, 'govern.product.emergency_pause', 'product', $id, ['status' => 'ON_SALE'], ['status' => 'PAUSED', 'until_at' => $until, 'review_id' => $reviewId], reason: $n['reason']);
            $why = '原因：'.Actions::REASONS[$n['reason_code']].'。说明：'.Text::rtrim($n['reason'], '。 ').'。';
            $this->notify->owner($p, 'govern.product.emergency', '您的商品「'.$p->title.'」已被平台紧急暂停销售', $why.'暂时不能有新的购买，已购买的客户不受影响。平台会在 24 小时内给出结果，没有结论会自动恢复。', 'gem:'.$reviewId);
            $this->notify->platform('govern.product.emergency', '【紧急】商品「'.$p->title.'」已紧急暂停，等待审批', $why.'请在 '.Disposals::day($exp).' 前审批，过期自动恢复销售。', 'gem:'.$reviewId, GovernNotifier::ADMIN_TODO.'?id='.$reviewId);

            return ['product_id' => $id, 'status' => 'PAUSED', 'review_id' => $reviewId, 'until_at' => $until, 'expires_at' => $exp, 'reused_request' => $o !== null];
        }, 3);
    }

    /** @param bool $used 7 天内用过且没被批准 */
    public static function whyNot(object $p, bool $used): ?MarketException
    {
        return match (true) {
            (int) $p->owner_partner_id === 0 => MarketException::stateConflict((string) $p->status, [], '平台自己的商品直接暂停就行'),
            $p->deleted_at !== null || $p->status !== 'ON_SALE' => MarketException::stateConflict((string) $p->status, ['ON_SALE'], '只有在售的商品能紧急暂停'),
            $used => new MarketException('EMERGENCY_USED', '7 天内已紧急暂停过，请走双人审批', 409),
            default => null,
        };
    }

    /** @param list<int> $ids @return array<int, true> */
    public function used(array $ids): array
    {
        return DB::table('mkt_product_holds as h')->leftJoin('mkt_dual_reviews as v', 'v.id', '=', 'h.review_id')->whereIn('h.product_id', $ids)->where('h.kind', 'EMERGENCY')
            ->where('h.created_at', '>', Clock::ts(Clock::now()->subDays(self::COOL_DAYS)))->where(fn ($w) => $w->whereNull('v.status')->orWhere('v.status', '<>', 'EXECUTED'))
            ->distinct()->pluck('h.product_id')->mapWithKeys(fn ($x) => [(int) $x => true])->all();
    }

    /** 审批单有结果以后马上试一次；配额服务连不上等临时问题留给定时任务，不影响这次操作 */
    public function settle(int $productId): void
    {
        try {
            $this->release($productId);
        } catch (\Throwable $e) {
            Log::warning('govern.emergency_settle_failed', ['product_id' => $productId, 'error' => $e->getMessage()]);
        }
    }

    /**
     * 该结束的紧急暂停：到期，或随附的单子已经驳回 / 撤回 / 过期 / 失效 / 批准（召回、终止协议这类批准后不会换成正式限制）。
     * 执行失败的不提前放开，等到期。期间商品被别的原因下架、冻结、删除、另有限制的，只解除紧急暂停，不恢复销售。
     *
     * @return ?string null = 没有该结束的；RESUMED / KEPT
     */
    public function release(int $productId): ?string
    {
        return DB::transaction(function () use ($productId) {
            $p = ProductDeletion::lock($productId);
            $h = $this->holds->active($productId)['EMERGENCY'] ?? null;
            if ($h === null) {
                return null;
            }
            $st = DB::table('mkt_dual_reviews')->where('id', $h->review_id)->value('status');
            if ($h->until_at > Clock::ts() && ! in_array($st, ['REJECTED', 'WITHDRAWN', 'EXPIRED', 'STALE', 'EXECUTED'], true)) {
                return null;
            }
            $why = in_array($st, ['REJECTED', 'WITHDRAWN', 'EXECUTED'], true) ? '审批单'.Actions::REQUEST_STATUS[$st] : '24 小时内没有批准';
            $this->holds->lift($productId, ['EMERGENCY'], $why, null);
            $ref = 'ger:'.$h->id;
            if ($p->status !== 'PAUSED' || $p->deleted_at !== null || $this->holds->active($productId) !== []) {
                return 'KEPT'; // 期间另有处理：以那一次为准
            }
            $no = SaleCheck::blocker($p);
            if ($no === null) {
                try {
                    DB::transaction(fn () => app(Listings::class)->goLive((array) DB::table('mkt_products')->where('id', $productId)->first(), null, '紧急暂停结束，自动恢复销售（'.$why.'）'));
                    $this->notify->owner($p, 'govern.product.resumed', '您的商品「'.$p->title.'」已恢复销售', '紧急暂停已结束，不需要您操作。', $ref);
                    $this->notify->platform('govern.product.resumed', '商品「'.$p->title.'」已自动恢复销售', $why.'，紧急暂停已结束。', $ref);

                    return 'RESUMED';
                } catch (MarketException $e) {
                    if ($e->status >= 500) {
                        throw $e; // 上游暂时不可用：连同解除一起回滚，下一分钟再试
                    }
                    $no = $e->getMessage();
                }
            }
            $this->notify->owner($p, 'govern.product.resumed', '您的商品「'.$p->title.'」的紧急暂停已结束，但还没恢复销售', '原因：'.$no.'。请处理后自己重新上架。', $ref);
            $this->notify->platform('govern.product.resumed', '商品「'.$p->title.'」的紧急暂停已结束，但没能恢复销售', '原因：'.$no.'。', $ref);

            return 'KEPT';
        }, 3);
    }
}
