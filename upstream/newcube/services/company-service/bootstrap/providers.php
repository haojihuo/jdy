<?php

return [
    App\Providers\AppServiceProvider::class,
    App\Providers\Jdy2MobileHomeServiceProvider::class, // jdy2-mobile-home: company
    App\Providers\Jdy2SystemCloseServiceProvider::class, // jdy2-close: provider
    App\Providers\Jdy2ColumnOwnerServiceProvider::class, // jdy2-p4: design scope
    App\Providers\Jdy2WeixinBindServiceProvider::class, // jdy2-wxbind: provider
    App\Providers\Jdy2CustomerOpsServiceProvider::class, // jdy2-admin: Y2 customer ops
    App\Providers\Jdy2CustomerStatsServiceProvider::class, // jdy2-admin: W3 customer stats
    App\Providers\Jdy2SandboxUndoCompanyServiceProvider::class, // jdy2-W1: company sandbox undo provider
    App\Providers\Jdy2BillingServiceProvider::class, // jdy2-billing: C provider
    App\Providers\Jdy2IdentityServiceProvider::class, // jdy2-audit: identity provider
    App\Providers\Jdy2SandboxServiceProvider::class, // jdy2-partner-G: company sandbox provider
    App\Providers\Jdy2DelegationCompanyServiceProvider::class, // jdy2-partner-F: company delegation provider
    App\Providers\DocgenCompanyServiceProvider::class,
    App\Providers\BridgeCompanyServiceProvider::class,
];
