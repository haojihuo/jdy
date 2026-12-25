<?php

use App\Providers\AppServiceProvider;

return [
    AppServiceProvider::class,
    App\Providers\ReleaseServiceProvider::class, // 到期缓冲与数据释放（契约 67）
    // 内部口令检查（XH，共用包 packages/jdy-internal-guard）：请求必须来自网关或合法的内部服务。
    // 档位 INTERNAL_GUARD_MODE=off|log|enforce，默认 log（只记日志，不拦）。类由 bootstrap/app.php 加载；包没同步过来时跳过。
    ...(class_exists(\Jdy2\InternalGuard\InternalGuardServiceProvider::class) ? [\Jdy2\InternalGuard\InternalGuardServiceProvider::class] : []),
];
