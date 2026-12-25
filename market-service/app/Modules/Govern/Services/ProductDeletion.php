<?php

namespace App\Modules\Govern\Services;

use App\Http\Middleware\MarketContext;
use App\Modules\Catalog\Services\ProductStateMachine;
use App\Modules\Listing\Services\Quota;
use App\Modules\Listing\Services\ReviewPipeline;
use App\Support\AuditLogger;
use App\Support\Clock;
use App\Support\MarketException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * 商品删除 / 找回（契约 61 §1.2、§4.2）。删除 = 写 deleted_at，随时能找回；订单、授权、安装、结算、评价、包文件一条不动。
 */
final class ProductDeletion
{
    /** 打包任务超过这么久没动静就不再等它（结果回来也只是把版本放回草稿） */
    private const BUILD_STALE_HOURS = 2;

    public const OFF_SHELF_FIRST = '商品还在卖或暂停销售，请先下架再删除';

    public function __construct(private readonly ProductStateMachine $sm, private readonly ProductHolds $holds, private readonly AuditLogger $audit) {}

    public static function lock(int $id): object
    {
        return DB::table('mkt_products')->where('id', $id)->lockForUpdate()->first() ?? throw MarketException::productNotFound();
    }

    /** 平台自己的商品：先下架才能删（主会话 12-24 定）。伙伴的商品没有直接删，只能走双人的强制删除 */
    public function deleteOwn(Request $r, int $id, string $reason, ?string $confirmTitle): array
    {
        $by = MarketContext::userId($r);

        return DB::transaction(function () use ($r, $id, $reason, $confirmTitle, $by) {
            $p = $this->ownOnly(self::lock($id));
            if ($p->deleted_at !== null) {
                return ['id' => $id, 'deleted' => true, 'already' => true];
            }
            if (in_array($p->status, ProductStateMachine::VISIBLE, true)) { // 页面不给按钮，这里再拦一次：直接调接口也要先下架
                throw new MarketException('OFF_SHELF_FIRST', self::OFF_SHELF_FIRST, 409, ['status' => $p->status]);
            }
            if ($this->needTitle($id) && trim((string) $confirmTitle) !== trim((string) $p->title)) {
                throw new MarketException('CONFIRM_TITLE', '请输入完整的商品名称', 422, ['errors' => ['confirm_title' => ['请输入完整的商品名称']]]);
            }
            $this->perform($p, $reason, $by, null);
            $this->audit->log($r, 'govern.product.delete', 'product', $id, ['status' => $p->status], ['deleted' => true], reason: $reason);

            return ['id' => $id, 'deleted' => true, 'already' => false];
        }, 3);
    }

    public function restoreOwn(Request $r, int $id, string $reason): array
    {
        $by = MarketContext::userId($r);

        return DB::transaction(function () use ($r, $id, $reason, $by) {
            $p = $this->ownOnly(self::lock($id));
            if ($p->deleted_at === null) {
                return ['id' => $id, 'deleted' => false, 'already' => true, 'status' => $p->status];
            }
            $to = $this->restore($p, $reason, $by);
            $this->audit->log($r, 'govern.product.restore', 'product', $id, ['deleted_at' => $p->deleted_at, 'status' => $p->status], ['deleted' => false, 'status' => $to], reason: $reason);

            return ['id' => $id, 'deleted' => false, 'already' => false, 'status' => $to];
        }, 3);
    }

    /** 真正删除；调用方已在事务里锁住商品行。重复执行没有副作用 */
    public function perform(object $p, string $reason, ?int $by, ?int $reviewId): void
    {
        if ($p->deleted_at !== null) {
            return;
        }
        $id = (int) $p->id;
        $review = DB::table('mkl_reviews')->where('product_id', $id)->where('open_key', 1)->lockForUpdate()->first();
        if ($review !== null && ! in_array($review->status, ['RUNNING', 'MANUAL'], true)) {
            throw new MarketException('PRODUCT_BUSY', $review->status === 'SIGN_FAILED' ? '这个商品的新版本签名失败，请先到「上架审核」重试签名' : '商品正在签名，请稍后再试', 409);
        }
        if (DB::table('mkl_builds')->where('product_id', $id)->whereIn('status', ['REQUESTED', 'RUNNING'])->where('updated_at', '>', Clock::ts(Clock::now()->subHours(self::BUILD_STALE_HOURS)))->exists()) {
            throw new MarketException('PRODUCT_BUSY', '商品正在打包，请稍后再试', 409);
        }
        if ($review !== null) {
            app(ReviewPipeline::class)->withdraw($id, (int) $by);
        }
        $status = (string) DB::table('mkt_products')->where('id', $id)->value('status');
        if (in_array($status, ['ON_SALE', 'PAUSED'], true)) {
            $this->sm->transition($id, 'OFF_SHELF', '删除前下架：'.$reason, $by, ['by' => 'delete'] + ($reviewId !== null ? ['review_id' => $reviewId] : []));
        }
        DB::table('mkt_products')->where('id', $id)->update(['deleted_at' => Clock::ts(), 'deleted_by' => $by, 'delete_reason' => mb_substr($reason, 0, 500), 'delete_review_id' => $reviewId,
            'on_sale_from' => null, 'on_sale_to' => null, 'cas' => DB::raw('cas + 1'), 'updated_at' => now()]);
        $this->log($id, $status, 'DELETED', $reason, $by, $reviewId);
        DB::afterCommit(static fn () => app(Quota::class)->release($id, 'deleted')); // partner 那边连不上只记日志，不影响删除
        $rv = $reviewId !== null ? DB::table('mkt_dual_reviews')->where('id', $reviewId)->first() : null;
        $public = $rv !== null ? PaidNotInstalled::publicReason($rv) : '平台已停止提供这个应用';
        DB::afterCommit(static fn () => app(PaidNotInstalled::class)->tell($id, $public));
    }

    /** 找回：清删除标记，停在「已下架」；没上过架的还是原来的状态。返回现在的状态 */
    public function restore(object $p, string $reason, ?int $by, ?int $reviewId = null): string
    {
        $id = (int) $p->id;
        if ($p->deleted_at !== null) {
            DB::table('mkt_products')->where('id', $id)->update(['deleted_at' => null, 'deleted_by' => null, 'delete_reason' => null, 'delete_review_id' => null,
                'cas' => DB::raw('cas + 1'), 'updated_at' => now()]);
            $this->log($id, 'DELETED', (string) $p->status, $reason, $by, $reviewId);
        }
        if (in_array($p->status, ['PAUSED', 'FORCE_DELISTED'], true)) {
            $this->sm->transition($id, 'OFF_SHELF', '找回：'.$reason, $by, ['by' => 'restore'] + ($reviewId !== null ? ['review_id' => $reviewId] : []));

            return 'OFF_SHELF';
        }

        return (string) $p->status;
    }

    public function needTitle(int $id): bool
    {
        return Snapshot::installs($id) > 0 || Snapshot::orders($id) > 0 || DB::table('lic_licenses')->where('product_id', $id)->where('type', '<>', 'TRIAL')->exists();
    }

    /** 删除前说清影响；个别查不到的写 unknown，不挡删除 */
    public function impact(int $id): array
    {
        $try = static function (callable $f): mixed {
            try {
                return $f();
            } catch (\Throwable $e) {
                report($e);

                return 'unknown';
            }
        };
        $title = static fn ($x): array => ['id' => (int) $x->id, 'title' => (string) $x->title];

        return [
            'installs' => $try(fn () => Snapshot::installs($id)),
            'orders' => $try(fn () => Snapshot::orders($id)),
            'bundles' => $try(fn () => DB::table('mkt_bundle_items as i')->join('mkt_products as p', 'p.id', '=', 'i.bundle_product_id')->where('i.child_product_id', $id)->whereNull('p.deleted_at')
                ->whereNotIn('p.status', ['ARCHIVED'])->orderBy('p.id')->limit(50)->get(['p.id', 'p.title', 'p.status'])->map(fn ($x) => $title($x) + ['status' => $x->status])->all()),
            'slots' => $try(fn () => DB::table('mks_slots')->where('product_id', $id)->where('status', 'ACTIVE')->where(fn ($w) => $w->whereNull('ends_at')->orWhere('ends_at', '>', Clock::ts()))
                ->orderBy('id')->limit(50)->get(['id', 'title', 'placement'])->map(fn ($x) => $title($x) + ['placement' => $x->placement])->all()),
            'promos' => $try(fn () => [
                ...DB::table('mkc_campaign_items as i')->join('mkc_campaigns as c', 'c.id', '=', 'i.campaign_id')->where('i.product_id', $id)->where('c.status', 'ACTIVE')
                    ->where(fn ($w) => $w->whereNull('c.ends_at')->orWhere('c.ends_at', '>', Clock::ts()))->distinct()->limit(50)->get(['c.id', 'c.name as title'])->map(fn ($x) => $title($x) + ['kind' => 'CAMPAIGN'])->all(),
                ...DB::table('mkm_campaigns')->where('product_id', $id)->whereIn('status', ['IN_REVIEW', 'APPROVED', 'RUNNING'])->limit(50)->get(['id', 'campaign_no as title'])->map(fn ($x) => $title($x) + ['kind' => 'PAID'])->all(),
            ]),
            'subscriptions' => $try(fn () => DB::table('lic_licenses')->where('product_id', $id)->where('type', 'SUBSCRIPTION')->whereIn('state', ['ACTIVE', 'GRACE', 'READONLY'])->count()),
            'stranded' => $try(fn () => app(PaidNotInstalled::class)->count($id)),
            'need_title' => $this->needTitle($id),
        ];
    }

    private function ownOnly(object $p): object
    {
        if ((int) $p->owner_partner_id !== 0) {
            throw new MarketException('NEED_DUAL_REVIEW', '这是伙伴的商品，请发起申请，由另一位同事批准', 409);
        }

        return $p;
    }

    /** 删除、找回不是状态，但要能在操作记录里看到：to / from 写 DELETED（只是日志里的记号） */
    private function log(int $id, string $from, string $to, string $reason, ?int $by, ?int $reviewId): void
    {
        DB::table('mkt_product_status_log')->insert(['product_id' => $id, 'from' => $from, 'to' => $to, 'reason' => mb_substr($reason, 0, 500), 'operator_id' => $by,
            'ctx' => Clock::json(array_filter(['deletion' => true, 'review_id' => $reviewId])), 'created_at' => now()]);
    }
}
