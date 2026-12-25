<?php

namespace App\Modules\Core\Services;

use Illuminate\Support\Facades\DB;

/**
 * 「应用市场管理」新页面有没有上线（契约 61 §15）。和 GovernSwitch 的 use_product_requests 是同一行，没有这一行 = 关。
 * 关着：旧页面用到的接口，参数、返回、能做的事都和原来一样。
 * 新页面上线后用 market:govern-switch use_product_requests on 打开，下面这些才开始拦：
 *   平台改伙伴商品、平台自营商品跳过审核、上架缺资料或价格不对、终止联合协议一个人就生效。
 * 召回、安装关口、审核批准时的重新核对不看这个开关，一直生效。
 */
final class NewPages
{
    public static function live(): bool
    {
        return DB::table('mkt_settings')->where('key', 'govern.use_product_requests')->value('value') === '1';
    }
}
