<?php

namespace App\Modules\Catalog\Services;

use App\Modules\Core\Services\MarketEvents;
use App\Support\Clock;
use App\Support\MarketException;
use Illuminate\Support\Facades\DB;

/**
 * 商品 / 版本状态机（M2 §2.5，契约 §4.2）：**只有它**改 mkt_products.status 与 mkt_product_versions.review_status，
 * MB、MS2 调它，不直接 update。每次跳转记 mkt_product_status_log，并发 MarketEvents：
 *   catalog.product.status   {product_id, from, to, reason, operator_id, ctx}
 *   catalog.version.status   {product_id, version_id, from, to, ...}
 * MB 订阅它们去发评分事件（listed / delisted / force_delisted / version.released）。
 *
 * 副作用（MA 负责）：子商品离开在售（下架、强制下架、锁定）→ 含它的在售组合 PAUSED（M1 §2.8）；
 * 版本 RELEASED → 商品 current_version_id 指向它、旧 RELEASED 版本转 SUPERSEDED。
 */
final class ProductStateMachine
{
    /** 商品：from => [允许的 to] */
    public const PRODUCT = [
        'DRAFT' => ['IN_REVIEW', 'LOCKED'],
        'IN_REVIEW' => ['APPROVED', 'REJECTED', 'DRAFT', 'LOCKED'],
        'REJECTED' => ['DRAFT', 'IN_REVIEW', 'LOCKED'],
        'APPROVED' => ['ON_SALE', 'DRAFT', 'LOCKED'],
        'ON_SALE' => ['OFF_SHELF', 'PAUSED', 'FORCE_DELISTED', 'LOCKED'],
        'PAUSED' => ['ON_SALE', 'OFF_SHELF', 'FORCE_DELISTED', 'LOCKED'],
        'OFF_SHELF' => ['ON_SALE', 'IN_REVIEW', 'ARCHIVED', 'FORCE_DELISTED', 'LOCKED'],
        'FORCE_DELISTED' => ['OFF_SHELF', 'DRAFT', 'LOCKED'], // → OFF_SHELF：申诉成立、双人找回 / 恢复上架（契约 61 §1.1）
        'LOCKED' => ['OFF_SHELF', 'DRAFT'],
        'ARCHIVED' => [],
    ];

    public const VERSION = [
        'DRAFT' => ['PACKAGING', 'MACHINE_REVIEW', 'WITHDRAWN'],
        'PACKAGING' => ['MACHINE_REVIEW', 'REJECTED', 'DRAFT', 'WITHDRAWN'],
        'MACHINE_REVIEW' => ['SMOKE_INSTALL', 'REJECTED', 'WITHDRAWN'],
        'SMOKE_INSTALL' => ['UPGRADE_DRILL', 'MANUAL_REVIEW', 'REJECTED', 'WITHDRAWN'],
        'UPGRADE_DRILL' => ['MANUAL_REVIEW', 'REJECTED', 'WITHDRAWN'],
        'MANUAL_REVIEW' => ['APPROVED', 'REJECTED', 'WITHDRAWN'],
        'APPROVED' => ['RELEASED', 'WITHDRAWN'],
        'RELEASED' => ['SUPERSEDED', 'YANKED'],
        'SUPERSEDED' => ['YANKED'],
        'REJECTED' => ['DRAFT'],
        'WITHDRAWN' => ['DRAFT'],
        'YANKED' => [],
    ];

    /** 买家可以下单的商品状态 */
    public const BUYABLE = ['ON_SALE'];

    /** 买家能看到详情的状态（PAUSED 可见不可买） */
    public const VISIBLE = ['ON_SALE', 'PAUSED'];

    public function transition(int $productId, string $to, string $reason, ?int $operatorId = null, array $ctx = []): void
    {
        $from = null;
        DB::transaction(function () use ($productId, $to, $reason, $operatorId, $ctx, &$from) {
            $p = DB::table('mkt_products')->where('id', $productId)->lockForUpdate()->first() ?? throw MarketException::productNotFound();
            $from = (string) $p->status;
            if ($from === $to) {
                $from = null; // 幂等：已在目标状态

                return;
            }
            // 已删除的商品只跟着伙伴退出 / 恢复走（续费规则靠 LOCKED 判断），别的一律不动（契约 61 §1.2）
            if (($p->deleted_at ?? null) !== null && $to !== 'LOCKED' && ! ($from === 'LOCKED' && in_array($to, ['OFF_SHELF', 'DRAFT'], true))) {
                throw new MarketException('PRODUCT_DELETED', '商品已删除，请先找回', 409, ['state' => $from]);
            }
            $allowed = self::PRODUCT[$from] ?? [];
            if (! in_array($to, $allowed, true)) {
                throw MarketException::stateConflict($from, $allowed, '商品当前状态「'.$from.'」不能变成「'.$to.'」');
            }
            if ($to === 'ON_SALE' && ! $p->current_version_id && $p->product_type !== 'BUNDLE' && $p->product_type !== 'SERVICE' && $p->product_type !== 'ADDON') {
                throw MarketException::stateConflict($from, $allowed, '商品还没有发布过的版本，不能上架');
            }
            // 违规下架只有平台的决定（处理单、申诉、找回）能改回已下架；伙伴下架、定时下架撞上刚批准的违规下架时不能把它冲掉
            if ($from === 'FORCE_DELISTED' && $to === 'OFF_SHELF' && empty($ctx['review_id']) && empty($ctx['appeal_id']) && ($ctx['by'] ?? '') !== 'restore') {
                throw MarketException::stateConflict($from, [], '商品已被平台违规下架');
            }
            // 平台限制的唯一关口：伙伴上架、定时上架、价格恢复、联合协议恢复都要过这里（契约 61 §1.3）
            if ($to === 'ON_SALE' && DB::table('mkt_product_holds')->where('product_id', $productId)->where('status', 'ACTIVE')->exists()) {
                throw new MarketException('SALE_HOLD', '平台已限制这个商品销售，不能上架', 409, ['product_id' => $productId]);
            }
            $upd = ['status' => $to, 'cas' => DB::raw('cas + 1'), 'updated_at' => now()];
            if ($to === 'LOCKED') {
                $upd['prev_status'] = $from;
            }
            if ($to === 'OFF_SHELF') {
                $upd['off_shelf_at'] = Clock::ts();
            }
            if ($to === 'ON_SALE' && $p->first_listed_at === null) {
                $upd['first_listed_at'] = Clock::ts();
            }
            DB::table('mkt_products')->where('id', $productId)->update($upd);
            DB::table('mkt_product_status_log')->insert(['product_id' => $productId, 'from' => $from, 'to' => $to, 'reason' => mb_substr($reason, 0, 500),
                'operator_id' => $operatorId, 'ctx' => Clock::json($ctx ?: null), 'created_at' => now()]);
        });
        if ($from === null) {
            return;
        }
        // 外层还有事务（处理单批准、删除、定时任务）时等它提交再发；外层回滚就不发。没有外层事务时和原来一样马上发
        DB::afterCommit(function () use ($productId, $from, $to, $reason, $operatorId, $ctx) {
            MarketEvents::emit('catalog.product.status', ['product_id' => $productId, 'from' => $from, 'to' => $to, 'reason' => $reason, 'operator_id' => $operatorId, 'ctx' => $ctx],
                'cps:'.$productId.':'.$from.':'.$to.':'.bin2hex(random_bytes(4)));
            if ($from === 'ON_SALE' && in_array($to, ['OFF_SHELF', 'FORCE_DELISTED', 'LOCKED', 'PAUSED'], true)) {
                $this->pauseBundlesContaining($productId, $to);
            }
        });
    }

    /** 解锁（伙伴恢复）：LOCKED → 锁定前状态（在售的回到 OFF_SHELF，需要主人重新上架） */
    public function unlock(int $productId, string $reason, ?int $operatorId = null): void
    {
        $p = DB::table('mkt_products')->where('id', $productId)->first() ?? throw MarketException::productNotFound();
        if ($p->status !== 'LOCKED') {
            return;
        }
        $to = in_array($p->prev_status, ['DRAFT', 'REJECTED', 'IN_REVIEW', 'APPROVED'], true) ? 'DRAFT' : 'OFF_SHELF';
        $this->transition($productId, $to, $reason, $operatorId, ['unlock' => true]);
    }

    public function versionTransition(int $versionId, string $to, string $reason, ?int $operatorId = null, array $ctx = []): void
    {
        $from = null;
        $productId = 0;
        DB::transaction(function () use ($versionId, $to, $reason, $operatorId, $ctx, &$from, &$productId) {
            $v = DB::table('mkt_product_versions')->where('id', $versionId)->lockForUpdate()->first() ?? throw MarketException::notFound('版本不存在');
            $productId = (int) $v->product_id;
            $from = (string) $v->review_status;
            if ($from === $to) {
                $from = null;

                return;
            }
            $allowed = self::VERSION[$from] ?? [];
            if (! in_array($to, $allowed, true)) {
                throw MarketException::stateConflict($from, $allowed, '版本当前状态「'.$from.'」不能变成「'.$to.'」');
            }
            $upd = ['review_status' => $to, 'updated_at' => now()];
            if ($to === 'RELEASED') {
                $upd['released_at'] = Clock::ts();
                // 同一商品同一版本档只有一个在售版本：旧的转 SUPERSEDED
                DB::table('mkt_product_versions')->where('product_id', $v->product_id)->where('id', '<>', $versionId)->where('review_status', 'RELEASED')
                    ->where(fn ($q) => $v->edition === null ? $q->whereNull('edition') : $q->where('edition', $v->edition))
                    ->update(['review_status' => 'SUPERSEDED', 'updated_at' => now()]);
                DB::table('mkt_products')->where('id', $v->product_id)->update(['current_version_id' => $versionId, 'updated_at' => now()]);
            }
            if ($to === 'YANKED') {
                $upd['yanked_at'] = Clock::ts();
            }
            DB::table('mkt_product_versions')->where('id', $versionId)->update($upd);
            DB::table('mkt_product_status_log')->insert(['product_id' => $v->product_id, 'version_id' => $versionId, 'from' => $from, 'to' => $to,
                'reason' => mb_substr($reason, 0, 500), 'operator_id' => $operatorId, 'ctx' => Clock::json($ctx ?: null), 'created_at' => now()]);
        });
        if ($from !== null) {
            DB::afterCommit(static fn () => MarketEvents::emit('catalog.version.status', ['product_id' => $productId, 'version_id' => $versionId, 'from' => $from, 'to' => $to, 'reason' => $reason, 'operator_id' => $operatorId, 'ctx' => $ctx],
                'cvs:'.$versionId.':'.$from.':'.$to.':'.bin2hex(random_bytes(4))));
        }
    }

    /** M1 §2.8：子项离开在售 → 含它的在售组合立即暂停销售，通知组合主人 */
    private function pauseBundlesContaining(int $productId, string $why): void
    {
        $bundleIds = DB::table('mkt_bundle_items')->where('child_product_id', $productId)->pluck('bundle_product_id')->all();
        foreach (DB::table('mkt_products')->whereIn('id', $bundleIds)->where('status', 'ON_SALE')->get() as $b) {
            try { // 组合刚被别人下架也不能连累本次操作（这里已经在提交之后）
                $this->transition((int) $b->id, 'PAUSED', '子商品 #'.$productId.' 已'.($why === 'PAUSED' ? '暂停' : '下架').'，组合暂停销售', null, ['child_product_id' => $productId]);
            } catch (MarketException) {
                continue;
            }
            app(\App\Modules\Core\Services\Notifier::class)->notify('market.bundle.paused', [['company_id' => (int) $b->owner_company_id, 'role' => 'SUPER_ADMIN']],
                ['title' => '组合「'.$b->title.'」已暂停销售', 'content' => '组合里有子商品下架或暂停，请替换子项或下架组合', 'link' => '/partner-center/market-products', 'ref' => 'bundle-paused:'.$b->id]);
        }
    }
}
