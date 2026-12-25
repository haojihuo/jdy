<?php

namespace App\Modules\Govern\Services;

use App\Support\Clock;
use Illuminate\Support\Facades\DB;

/**
 * 平台把商品放回在售之前再看一眼：限制期间有没有发生过「本来就该停售」的事。
 * 商品停在「暂停」时，子商品下架、联合协议中断都不会再改它的状态，不查就会被一起恢复掉。
 */
final class SaleCheck
{
    public static function blocker(object $p): ?string
    {
        if ($p->deleted_at !== null) {
            return '商品已删除';
        }
        if (! $p->current_version_id && ! in_array($p->product_type, Actions::PACKAGELESS, true)) {
            return '没有可安装的版本，需要先发布新版本';
        }
        if ($p->current_version_id && DB::table('mkt_product_versions')->where('id', $p->current_version_id)->value('review_status') === 'YANKED') {
            return '当前版本已召回，需要先发布新版本';
        }
        if ($p->on_sale_to !== null && $p->on_sale_to <= Clock::ts()) {
            return '已到定时下架时间';
        }
        if ($p->product_type === 'BUNDLE') {
            $bad = DB::table('mkt_bundle_items as i')->join('mkt_products as c', 'c.id', '=', 'i.child_product_id')->where('i.bundle_product_id', $p->id)->where('c.status', '<>', 'ON_SALE')->value('c.title');
            if ($bad !== null) {
                return '组合里的「'.$bad.'」不在售，需要先替换';
            }
            if (DB::table('mkt_bundle_items as i')->join('mkt_product_versions as v', 'v.id', '=', 'i.pinned_version_id')->where('i.bundle_product_id', $p->id)->where('i.version_policy', 'PINNED')->where('v.review_status', 'YANKED')->exists()) {
                return '组合里锁定的版本已召回，需要先换版本';
            }
            $ag = DB::table('mkj_agreements')->where('bundle_product_id', $p->id)->orderByDesc('id')->value('status');
            if ($ag !== null && $ag !== 'ACTIVE') {
                return '联合组合协议现在没有生效';
            }
        }

        return null;
    }
}
