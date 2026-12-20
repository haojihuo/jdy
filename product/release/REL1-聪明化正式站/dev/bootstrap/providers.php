<?php

return array_values(array_filter([
    App\Providers\AppServiceProvider::class,
    App\Providers\Jdy2DelegateBillingServiceProvider::class,
    App\Infrastructure\Llm\LlmServiceProvider::class, // AG1（契约 17）：模型层
    // X4（契约 23 E1）：jdy-log-client（composer autoload 指向 ../packages/jdy-log-client/src，同 log-service）。
    // 包没同步到 /opt/jdy2/packages 时跳过：审计退回本地日志（ContentAudit），服务照常
    class_exists(Jdy2\LogClient\LogClientServiceProvider::class) ? Jdy2\LogClient\LogClientServiceProvider::class : null,
]));
