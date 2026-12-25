<?php

namespace App\Modules\Catalog\Services;

use App\Modules\Core\Services\MarketEvents;
use App\Modules\Core\Services\Notifier;
use App\Modules\License\Services\Stranded;
use App\Support\MarketException;
use App\Support\Text;
use Illuminate\Support\Facades\DB;

/**
 * 召回一个版本（契约 61 §6.1）。锁住商品行，一个事务里做完：
 *   1. 版本 → YANKED
 *   2. 召回的是当前版本：换成同版本档、有安装包、版本号最大的过审版本（不改它的状态，也不当新版本发布）；
 *      没有替代，或选了「同时停售」→ 商品没有当前版本，在售 / 暂停的转为已下架
 *   3. 组合里锁定了这个版本的 → 组合暂停
 * 提交后通知装着这个版本的企业（只由这里发），以及付了款还没装、现在装不了的买家（Stranded）。已经装好的照常使用、修复、回滚、卸载、续费。
 */
final class VersionRecall
{
    private const INSTALLED = ['INSTALLING', 'ACTIVE', 'PARTIAL'];

    public function __construct(private readonly ProductStateMachine $sm, private readonly Notifier $notifier) {}

    /**
     * @param  string|null  $publicReason  给客户看的原因；没有就用 $reason
     * @return array{version_id:int, review_status:string, replacement_version_id:?int, product_status:string, notified:int}
     */
    public function run(int $productId, int $versionId, string $reason, ?int $operatorId = null, array $ctx = [], bool $stopSale = false, ?string $publicReason = null): array
    {
        [$v, $replacement] = DB::transaction(function () use ($productId, $versionId, $reason, $operatorId, $ctx, $stopSale): array {
            $p = DB::table('mkt_products')->where('id', $productId)->lockForUpdate()->first() ?? throw MarketException::productNotFound();
            $v = DB::table('mkt_product_versions')->where('id', $versionId)->where('product_id', $productId)->lockForUpdate()->first() ?? throw MarketException::notFound('版本不存在');
            $wasCurrent = (int) $p->current_version_id === $versionId;
            $rep = $wasCurrent && ! $stopSale ? $this->replacement($v) : null;
            $this->sm->versionTransition($versionId, 'YANKED', $reason, $operatorId, $ctx + ['was_current' => $wasCurrent, 'replacement_version_id' => $rep?->id, 'stop_sale' => $stopSale]);
            if ($wasCurrent) {
                DB::table('mkt_products')->where('id', $productId)->update(['current_version_id' => $rep?->id, 'updated_at' => now()]);
            }
            if (($stopSale || ($wasCurrent && $rep === null)) && in_array($p->status, ['ON_SALE', 'PAUSED'], true)) {
                $this->sm->transition($productId, 'OFF_SHELF', '版本 '.$v->version.' 已召回'.($stopSale ? '，同时停售' : '，没有可替代的版本'), $operatorId, ['recalled_version_id' => $versionId]);
            }
            $this->pausePinned($v, $operatorId);

            return [$v, $rep];
        });
        MarketEvents::emit('catalog.product.updated', ['product_id' => $productId], 'cpu:'.$productId.':recall'.$versionId.':'.bin2hex(random_bytes(4)));

        app(Stranded::class)->tell($productId, $publicReason ?: $reason);

        return ['version_id' => $versionId, 'review_status' => 'YANKED', 'replacement_version_id' => $replacement !== null ? (int) $replacement->id : null,
            'product_status' => (string) DB::table('mkt_products')->where('id', $productId)->value('status'), 'notified' => $this->tellCompanies($productId, $v, $publicReason ?: $reason)];
    }

    private function replacement(object $v): ?object
    {
        return DB::table('mkt_product_versions')->where('product_id', $v->product_id)->where('id', '<>', $v->id)->whereIn('review_status', ['RELEASED', 'SUPERSEDED'])
            ->where(fn ($q) => $v->edition === null ? $q->whereNull('edition') : $q->where('edition', $v->edition))
            ->whereNotNull('package_sha256')->where('package_sha256', '<>', '')->orderByDesc('version_no')->orderByDesc('id')->first();
    }

    private function pausePinned(object $v, ?int $operatorId): void
    {
        $ids = DB::table('mkt_bundle_items')->where('version_policy', 'PINNED')->where('pinned_version_id', $v->id)->distinct()->pluck('bundle_product_id')->all();
        foreach (DB::table('mkt_products')->whereIn('id', $ids)->where('status', 'ON_SALE')->get() as $b) {
            $this->sm->transition((int) $b->id, 'PAUSED', '组合里锁定的版本 '.$v->version.' 已召回，组合暂停销售', $operatorId, ['recalled_version_id' => (int) $v->id]);
            $this->notifier->notify('market.bundle.paused', [['company_id' => (int) $b->owner_company_id, 'role' => 'SUPER_ADMIN']], ['title' => '组合「'.$b->title.'」已暂停销售',
                'content' => '组合里锁定的版本 '.$v->version.' 已召回，请换成别的版本后再恢复销售', 'link' => '/partner-center/market-products', 'ref' => 'bundle-recall:'.$b->id.':'.$v->id]);
        }
    }

    /** 装着（或正在装）这个版本的企业，每家一条；内容不带平台人员 */
    private function tellCompanies(int $productId, object $v, string $reason): int
    {
        $p = DB::table('mkt_products')->where('id', $productId)->first(['title', 'current_version_id']);
        $cids = DB::table('lic_installations')->where('product_id', $productId)->where('version_id', $v->id)->whereIn('state', self::INSTALLED)->distinct()->pluck('company_id')
            ->merge(DB::table('lic_tasks as t')->join('lic_install_tokens as k', 'k.license_id', '=', 't.license_id')->where('t.status', 'RUNNING')->where('k.version_id', $v->id)
                ->whereNotNull('k.used_at')->distinct()->pluck('t.company_id'))->map(fn ($c) => (int) $c)->unique()->values()->all();
        $cur = $p->current_version_id ? DB::table('mkt_product_versions')->where('id', $p->current_version_id)->first(['version', 'version_no']) : null;
        $next = $cur !== null && (int) $cur->version_no > (int) $v->version_no ? '现在就可以升级到 '.$cur->version.' 版。' : '修好的新版本发布后可以升级。';
        foreach ($cids as $cid) {
            $this->notifier->notify('govern.version.recalled', [['company_id' => $cid, 'role' => 'SUPER_ADMIN']], ['title' => '您安装的「'.$p->title.'」'.$v->version.' 版已召回',
                'content' => '原因：'.Text::rtrim($reason, '。').'。已经装好的可以继续使用，数据不受影响。'.$next, 'link' => '/app-market/my-apps', 'ref' => 'recall:'.$v->id]);
        }

        return count($cids);
    }
}
