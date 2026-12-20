<?php

return [
    App\Providers\AppServiceProvider::class,
    App\Providers\Jdy2ApprovalStuckServiceProvider::class, // jdy2-p4: approval otherwise
    App\Providers\Jdy2CustomerStatsServiceProvider::class, // jdy2-admin: W3 customer stats
    App\Providers\Jdy2WorkflowGuardServiceProvider::class, // jdy2-audit: C workflow guard
    App\Providers\Jdy2FlowKindsServiceProvider::class, // jdy2-r4: flow kinds
    App\Providers\Jdy2FlowNotifyServiceProvider::class, // jdy2-g7: notify
    App\Providers\DocgenWorkflowServiceProvider::class,
];
