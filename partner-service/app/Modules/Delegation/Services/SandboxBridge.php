<?php

namespace App\Modules\Delegation\Services;

use App\Support\PartnerException;

/**
 * F 调 G 只经过契约 §7 的 App\Modules\Sandbox\Contracts\SandboxGateway。G 的模块没部署 / 没绑定实现时：
 * 搭建类委托一律按「沙箱未开放」拒绝（FEATURE_DISABLED sandbox），不会退化成在生产里搭。
 */
class SandboxBridge
{
    public const CONTRACT = 'App\\Modules\\Sandbox\\Contracts\\SandboxGateway';

    public function available(): bool
    {
        return (bool) config('partner.sandbox_enabled', false) && interface_exists(self::CONTRACT) && app()->bound(self::CONTRACT);
    }

    public function gateway(): object
    {
        if (! (bool) config('partner.sandbox_enabled', false)) {
            throw PartnerException::featureDisabled('sandbox');
        }
        if (! interface_exists(self::CONTRACT) || ! app()->bound(self::CONTRACT)) {
            throw PartnerException::upstream('sandbox', '沙箱服务还没有就绪');
        }

        return app(self::CONTRACT);
    }
}
