<?php

return [
    App\Providers\AppServiceProvider::class,
    ...(class_exists(\Jdy2\InternalGuard\InternalGuardServiceProvider::class) ? [\Jdy2\InternalGuard\InternalGuardServiceProvider::class] : []), // jdy2-xh: internal guard
    App\Providers\Jdy2CustomerStatsServiceProvider::class, // jdy2-admin: W3 customer stats
    App\Providers\Jdy2SandboxUndoPrintServiceProvider::class, // jdy2-W1: print sandbox undo provider
    App\Providers\Jdy2PrintGuardServiceProvider::class, // jdy2-audit: D print guard
];
