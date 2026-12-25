<?php

use App\Providers\AppServiceProvider;

return [
    AppServiceProvider::class,
    // 到期与数据释放（契约 67）：计费来问的只读接口；共用包不在就不登记，服务照常启动
    ...(is_file(dirname(__DIR__, 2).'/packages/jdy-release/load.php') ? [\App\Release\ReleaseHoldsServiceProvider::class] : []),
];
