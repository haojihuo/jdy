<?php

namespace App\Domain\Forms;

use App\Domain\Menus\AdminPermService;
use App\Models\Company;
use App\Models\Tenant\IamUser;
use Illuminate\Support\Facades\Log;

/**
 * Form designer maintain/publish permission (perm key formDesignerMaintain).
 * super_admin is always edit. An admin is edit only when the checkbox is saved as edit.
 */
class FormDesignerMaintainAccessService
{
    public const PERM_KEY = 'formDesignerMaintain';

    public const ACCESS_EDIT = 'edit';

    public const ACCESS_NONE = 'none';

    public function __construct(
        private readonly AdminPermService $adminPerm,
    ) {}

    /**
     * @return self::ACCESS_EDIT|self::ACCESS_NONE
     */
    public function resolve(int $companyId, int $userId): string
    {
        if ($companyId <= 0 || $userId <= 0) {
            return self::ACCESS_NONE;
        }

        try {
            $company = Company::query()->find($companyId);
            if ($company === null || (string) ($company->provision_status ?? '') !== 'ready') {
                return self::ACCESS_NONE;
            }

            $level = $this->adminPerm->getPermissionLevel($companyId, $userId);
            if ($level === IamUser::PERMISSION_SUPER_ADMIN) {
                return self::ACCESS_EDIT;
            }
            if ($level !== IamUser::PERMISSION_ADMIN) {
                return self::ACCESS_NONE;
            }

            $access = $this->adminPerm->getEffectiveAccessLevel($companyId, $userId, self::PERM_KEY);

            return $access === self::ACCESS_EDIT ? self::ACCESS_EDIT : self::ACCESS_NONE;
        } catch (\Throwable $e) {
            Log::warning('form_designer.maintain.lookup_failed', [
                'company_id' => $companyId,
                'user_id' => $userId,
                'error' => $e->getMessage(),
            ]);

            return self::ACCESS_NONE;
        }
    }

    public function canEdit(int $companyId, int $userId): bool
    {
        return $this->resolve($companyId, $userId) === self::ACCESS_EDIT;
    }
}
