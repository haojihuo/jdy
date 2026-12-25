<?php

namespace App\Modules\Catalog\Services;

use App\Support\MarketException;
use Illuminate\Support\Facades\DB;

/**
 * 安装关口（契约 61 §6.2）：凡是要「拿一个版本去卖、去装」的地方都经过这里，被召回的版本一律拿不到。
 * 已经装好的修复、回滚、卸载、续费不经过这里，不受召回影响。
 * 商品已删除、平台停止安装（契约 61 §1）也在这里挡：它的每个版本都当作装不了。
 */
final class InstallGate
{
    public function __construct(private readonly Catalog $catalog) {}

    /** 这个版本不能再装：版本已召回，或商品已删除、被平台停止安装 */
    public static function recalled(int|string|null $versionId): bool
    {
        $v = (int) $versionId > 0 ? DB::table('mkt_product_versions')->where('id', (int) $versionId)->first(['review_status', 'product_id']) : null;

        return $v !== null && ($v->review_status === 'YANKED' || self::stopped((int) $v->product_id));
    }

    /** 商品已删除，或平台停止安装（契约 61 §1）。处理单那部分程序和表还没上时，两样都没有，返回 false */
    public static function stopped(int $productId): bool
    {
        $p = DB::table('mkt_products')->where('id', $productId)->first();
        if ($p !== null && ! empty($p->deleted_at)) {
            return true;
        }
        $holds = 'App\\Modules\\Govern\\Services\\ProductHolds';

        return class_exists($holds) && $holds::installStopped($productId);
    }

    /** 有召回的就拒绝；没有版本的（服务、组合）不管 */
    public static function assertUsable(int|string|null $versionId, string $title = ''): void
    {
        if (self::recalled($versionId)) {
            throw self::error($title);
        }
    }

    public static function error(string $title = '', string $next = '请刷新后再试'): MarketException
    {
        return new MarketException('VERSION_RECALLED', ($title !== '' ? '「'.$title.'」的' : '').'这个版本已召回或停止安装，'.$next, 409);
    }

    /** 这个订单行现在装不了：商品已删除 / 停止安装，或买的版本已召回、又没有别的版本可装。退款规则也按这个判断 */
    public static function blocked(object $line): bool
    {
        return in_array($line->fulfill_type, ['INSTALL', 'SITE_ITEM'], true) && (self::recalled($line->version_id) || self::stopped((int) $line->product_id))
            && app(self::class)->current((int) $line->product_id) === null;
    }

    /** 订单行：下单时的版本已召回、又没有别的版本可装，就不收钱、不开通（付款提交、付款后开通都查） */
    public function assertLine(object $line): void
    {
        if (self::blocked($line)) {
            throw self::error((string) $line->title, '暂时没有可安装的版本');
        }
    }

    /** 商品当前能卖能装的版本；没有或已召回 → null */
    public function current(int $productId): ?array
    {
        return self::usable($this->catalog->currentVersion($productId));
    }

    /** 指定的某个版本，已召回 → null */
    public function version(int $versionId): ?array
    {
        return self::usable($this->catalog->version($versionId));
    }

    private static function usable(?array $v): ?array
    {
        return $v !== null && $v['review_status'] !== 'YANKED' && ! self::stopped((int) $v['product_id']) ? $v : null;
    }
}
