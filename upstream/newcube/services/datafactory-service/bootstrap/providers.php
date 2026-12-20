<?php

return [
    App\Providers\AppServiceProvider::class,
    App\Providers\Jdy2CustomerStatsServiceProvider::class, // jdy2-admin: W3 customer stats
    App\Providers\MarketDataFactoryServiceProvider::class, // jdy2-market: MG datafactory market provider
    App\Providers\Jdy2BillingServiceProvider::class, // jdy2-billing: C provider
    App\Providers\Jdy2DataFactoryGuardServiceProvider::class, // jdy2-audit: D datafactory guard
];
