<?php

use App\Providers\AppServiceProvider;
use App\Providers\Jdy2InternalTokenServiceProvider;

return [
    AppServiceProvider::class,
    // W5：发往平台 company / forms / datafactory 的请求补服务间口令（强制开关打开后必需）
    Jdy2InternalTokenServiceProvider::class,
    // 平台后台 X5（契约 23 E1）：平台写操作审计走 jdy-log-client（composer autoload 指向 ../packages/jdy-log-client/src）。
    // 服务器上没有 packages/ 时不登记，审计退到本地日志（App\Support\Audit\PlatformAudit），服务照常启动。
    ...(class_exists(\Jdy2\LogClient\LogClientServiceProvider::class) ? [\Jdy2\LogClient\LogClientServiceProvider::class] : []),
    // 内部口令检查（S19 M2，共用包 packages/jdy-internal-guard）：请求必须来自网关或合法的内部服务。
    // 档位 INTERNAL_GUARD_MODE=off|log|enforce，默认 log（只记录）。类由 bootstrap/app.php 加载；包没同步过来时跳过。
    ...(class_exists(\Jdy2\InternalGuard\InternalGuardServiceProvider::class) ? [\Jdy2\InternalGuard\InternalGuardServiceProvider::class] : []),
];
