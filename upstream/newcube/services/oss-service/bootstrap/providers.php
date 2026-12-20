<?php

return [
    App\Providers\AppServiceProvider::class,
    App\Providers\Jdy2CustomerStatsServiceProvider::class, // jdy2-admin: W3 customer stats
    App\Providers\Jdy2BillingServiceProvider::class, // jdy2-billing: C provider
    App\Providers\Jdy2OssGuardServiceProvider::class, // jdy2-audit: D oss guard
];
