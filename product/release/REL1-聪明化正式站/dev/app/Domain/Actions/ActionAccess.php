<?php

namespace App\Domain\Actions;

use App\Acl\AclService;
use App\Support\Billing\DelegateAttribution;

/**
 * 操作人的 AI 工作台权限。对话在后台任务里跑，没有请求可看，所以直接问 AclService；
 * 点「确认执行」时再问一次（权限可能在这半小时里被收走）。
 */
class ActionAccess
{
    public function __construct(private readonly AclService $acl) {}

    public function isAdmin(int $companyId, int $userId): bool
    {
        return $this->allows($companyId, $userId, 'experts');
    }

    public function canEdit(int $companyId, int $userId): bool
    {
        return $this->allows($companyId, $userId, 'write');
    }

    /** 合作伙伴代客户操作：客户数据的读写要记在网关的委托台账里，这里直连表单服务会绕过它，所以一律不做 */
    public function isDelegated(): bool
    {
        return DelegateAttribution::current() !== null;
    }

    private function allows(int $companyId, int $userId, string $action): bool
    {
        if ($companyId <= 0 || $userId <= 0) {
            return false;
        }
        // 与 AiAccessControl 同一个开关（只有 phpunit 会关）
        if (! (bool) config('atomic.acl_enabled', true)) {
            return true;
        }

        return AclService::allows($this->acl->resolve($companyId, $userId)['role'], $action);
    }
}
