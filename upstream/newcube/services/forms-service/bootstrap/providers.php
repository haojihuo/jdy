<?php

return [
    App\Providers\AppServiceProvider::class,
    App\Providers\Jdy2MobileHomeServiceProvider::class, // jdy2-mobile-home: forms
    App\Providers\Jdy2SystemCloseFormsServiceProvider::class, // jdy2-close: provider
    App\Providers\Jdy2FormHistoryServiceProvider::class, // jdy2-z3: form history (forms)
    App\Providers\Jdy2FormRulesServiceProvider::class, // jdy2-z2: form rules (forms)
    App\Providers\Jdy2FormsIoServiceProvider::class, // jdy2-z1: forms import export (forms)
    App\Providers\Jdy2CustomerStatsServiceProvider::class, // jdy2-admin: W3 customer stats
    App\Providers\MarketFormsServiceProvider::class, // jdy2-market: MG forms market provider
    App\Providers\Jdy2SandboxUndoFormsServiceProvider::class, // jdy2-W1: forms sandbox undo provider
    App\Providers\Jdy2DelegationFormsServiceProvider::class, // jdy2-partner-F: forms delegation provider
    App\Providers\Jdy2BillingServiceProvider::class, // jdy2-billing: C provider
    App\Providers\Jdy2FormsGuardServiceProvider::class, // jdy2-audit: C forms guard (forms-service)
    App\Providers\DocgenFormsServiceProvider::class,
];
