<?php

return [
    App\Providers\AppServiceProvider::class,
    App\Providers\Jdy2MobileHomeServiceProvider::class, // jdy2-mobile-home: gateway
    App\Providers\Jdy2AdminRightsServiceProvider::class, // jdy2-xc: admin rights
    App\Providers\Jdy2FileAccessServiceProvider::class, // jdy2-xd: file access
    App\Providers\Jdy2AggregatePageServiceProvider::class, // jdy2-g5: aggregate published
    App\Providers\Jdy2FormShareServiceProvider::class, // jdy2-g5: form share links
    App\Providers\Jdy2FlowRemindServiceProvider::class, // jdy2-r4: flow remind
    App\Providers\Jdy2ApprovalStuckServiceProvider::class, // jdy2-p4: approval otherwise
    App\Providers\Jdy2DesignScopeServiceProvider::class, // jdy2-p4: design scope
    App\Providers\Jdy2WeixinBindServiceProvider::class, // jdy2-wxbind: provider
    App\Providers\WebsiteBridgeServiceProvider::class, // jdy2-s1: website bridge
    App\Providers\Jdy2FormHistoryServiceProvider::class, // jdy2-z3: form history (gateway)
    App\Providers\Jdy2FormRulesServiceProvider::class, // jdy2-z2: form rules (gateway)
    App\Providers\Jdy2FormsIoServiceProvider::class, // jdy2-z1: forms import export (gateway)
    App\Providers\Jdy2AuditTapServiceProvider::class, // jdy2-admin: W1 audit tap
    App\Providers\Jdy2ReferralServiceProvider::class, // jdy2-pr2: referral provider
    App\Providers\Jdy2SmsAuthServiceProvider::class, // jdy2-sl: sms auth provider
    App\Providers\Jdy2DataPlaneGuardServiceProvider::class, // jdy2-audit: D dataplane guard
    App\Providers\Jdy2FormsGuardServiceProvider::class, // jdy2-audit: C forms guard (gateway)
    App\Providers\Jdy2GatewayGuardServiceProvider::class, // jdy2-audit: A gateway guard
    App\Providers\MarketBridgeServiceProvider::class, // jdy2-market: MG gateway provider
    App\Providers\Jdy2DelegationServiceProvider::class, // jdy2-partner-F: delegation gateway provider
    App\Providers\HardsysBridgeServiceProvider::class,
    App\Providers\AiBridgeServiceProvider::class,
    App\Providers\Jdy2CountersServiceProvider::class, // jdy2-counter: gateway
    App\Providers\Jdy2SystemCloseGatewayServiceProvider::class, // jdy2-close: gateway
];
