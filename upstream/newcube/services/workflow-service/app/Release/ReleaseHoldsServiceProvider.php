<?php

namespace App\Release;

use Jdy2\Release\HoldsServiceProvider;

// 在这里加载而不是 bootstrap/providers.php：开了配置缓存时那个文件不执行
require_once dirname(__DIR__, 5).'/packages/jdy-release/load.php';

/** 到期与数据释放（契约 product/67 §6）：挂计费来问的只读接口。共用包不在时 bootstrap/providers.php 不登记它。 */
class ReleaseHoldsServiceProvider extends HoldsServiceProvider
{
    protected function endpoint(): string
    {
        return ReleaseHoldsController::class;
    }
}
