<?php

return [
    App\Providers\AppServiceProvider::class,
    App\Providers\Jdy2ApprovalStuckServiceProvider::class, // jdy2-p4: approval otherwise
    App\Providers\Jdy2CustomerStatsServiceProvider::class, // jdy2-admin: W3 customer stats
    App\Providers\Jdy2WorkflowGuardServiceProvider::class, // jdy2-audit: C workflow guard
    App\Providers\Jdy2FlowKindsServiceProvider::class, // jdy2-r4: flow kinds
    App\Providers\Jdy2FlowNotifyServiceProvider::class, // jdy2-g7: notify
    App\Providers\DocgenWorkflowServiceProvider::class,
    // 到期与数据释放（契约 67）：计费来问的只读接口；共用包不在就不登记，服务照常启动
    ...(is_file(dirname(__DIR__, 4).'/packages/jdy-release/load.php') ? [\App\Release\ReleaseHoldsServiceProvider::class] : []),
];
