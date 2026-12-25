<?php

return [
    App\Providers\AppServiceProvider::class,
    App\Providers\Jdy2CustomerStatsServiceProvider::class, // jdy2-admin: W3 customer stats
    App\Providers\Jdy2SmsAuthServiceProvider::class, // jdy2-sl: sms auth provider
    App\Providers\Jdy2NotifySmsServiceProvider::class, // jdy2-partner: I notify-sms provider
    App\Providers\Jdy2BillingServiceProvider::class, // jdy2-billing: C provider
    App\Providers\Jdy2IdentityServiceProvider::class, // jdy2-audit: identity provider
    App\Providers\Jdy2DelegationServiceProvider::class, // jdy2-partner-F: users delegation provider
    App\Providers\BridgeTokenServiceProvider::class,
    App\Providers\Jdy2ReleaseExportServiceProvider::class, // 整包导出：短信验证（契约 67 §18.9）
];
