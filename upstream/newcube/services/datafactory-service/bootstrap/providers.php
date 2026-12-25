<?php

return [
    App\Providers\AppServiceProvider::class,
    App\Providers\TryRunServiceProvider::class, // jdy2-tryrun: 拆试用间时清公共表（开关默认关）
    App\Providers\Jdy2SystemCloseDataFactoryServiceProvider::class, // jdy2-close: provider
    ...(class_exists(\Jdy2\InternalGuard\InternalGuardServiceProvider::class) ? [\Jdy2\InternalGuard\InternalGuardServiceProvider::class] : []), // jdy2-xh: internal guard
    App\Providers\Jdy2CustomerStatsServiceProvider::class, // jdy2-admin: W3 customer stats
    App\Providers\MarketDataFactoryServiceProvider::class, // jdy2-market: MG datafactory market provider
    App\Providers\Jdy2BillingServiceProvider::class, // jdy2-billing: C provider
    App\Providers\Jdy2DataFactoryGuardServiceProvider::class, // jdy2-audit: D datafactory guard
];
