<?php

namespace App\Modules\Coop\Ports;

use Illuminate\Support\Facades\Log;

/** 转调 A 的 PartnerEvents::emit（契约 §4）。A 把类放在 Events 或 Services 命名空间都能找到。 */
final class CoreEventPort implements EventPort
{
    public function emit(string $type, array $payload, ?string $uid = null): void
    {
        foreach (['App\\Modules\\Core\\Events\\PartnerEvents', 'App\\Modules\\Core\\Services\\PartnerEvents'] as $cls) {
            if (class_exists($cls)) {
                $cls::emit($type, $payload, $uid);

                return;
            }
        }
        Log::warning('coop.event.no_bus', ['type' => $type, 'uid' => $uid]);
    }
}
