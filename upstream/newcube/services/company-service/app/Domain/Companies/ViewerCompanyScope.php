<?php

namespace App\Domain\Companies;

use App\Support\PlatformCompany;

/**
 * Visible companies for the Bearer token holder.
 * unrestricted is only an active super_admin of PLATFORM_COMPANY_ID.
 */
final class ViewerCompanyScope
{
    public function __construct(private readonly UsersBearerClient $users) {}

    /**
     * @return array{unrestricted: bool, company_ids: list<int>}
     */
    public function resolve(string $authorization): array
    {
        $this->users->assertCurrentUser($authorization);
        $memberships = $this->users->memberships($authorization);
        $platformId = PlatformCompany::configuredId();
        $activeIds = [];
        $platformSuperAdmin = false;

        foreach ($memberships as $row) {
            $companyId = (int) ($row['company_id'] ?? 0);
            $status = (string) ($row['member_status'] ?? '');
            $level = (string) ($row['permission_level'] ?? '');
            if ($companyId <= 0 || $status !== 'active') {
                continue;
            }

            $activeIds[] = $companyId;
            if ($platformId > 0 && $companyId === $platformId && $level === 'super_admin') {
                $platformSuperAdmin = true;
            }
        }

        $activeIds = array_values(array_unique($activeIds));
        if ($platformSuperAdmin) {
            return [
                'unrestricted' => true,
                'company_ids' => [],
            ];
        }

        return [
            'unrestricted' => false,
            'company_ids' => $activeIds,
        ];
    }
}
