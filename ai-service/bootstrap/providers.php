<?php

return array_values(array_filter([
    App\Providers\AppServiceProvider::class,
    App\Providers\Jdy2DelegateBillingServiceProvider::class,
    App\Infrastructure\Llm\LlmServiceProvider::class, // AG1（契约 17）：模型层
    // X4（契约 23 E1）：jdy-log-client（composer autoload 指向 ../packages/jdy-log-client/src，同 log-service）。
    // 包没同步到 /opt/jdy2/packages 时跳过：审计退回本地日志（ContentAudit），服务照常
    class_exists(Jdy2\LogClient\LogClientServiceProvider::class) ? Jdy2\LogClient\LogClientServiceProvider::class : null,
    // 内部口令检查（XH，共用包 packages/jdy-internal-guard）：请求必须来自网关或合法的内部服务。
    // 档位 INTERNAL_GUARD_MODE=off|log|enforce，默认 log（只记日志，不拦）。类由 bootstrap/app.php 加载；包没同步过来时跳过。
    ...(class_exists(\Jdy2\InternalGuard\InternalGuardServiceProvider::class) ? [\Jdy2\InternalGuard\InternalGuardServiceProvider::class] : []),
]));
