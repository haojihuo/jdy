<?php

namespace App\Domain\Companies;

use App\Models\Company;

final class CompanyPublicView
{
    /**
     * Explicit whitelist for company list and authenticated detail.
     *
     * @return array<string, mixed>
     */
    public static function from(Company $company): array
    {
        return [
            'id' => (int) $company->id,
            'name' => $company->name,
            'code' => $company->code,
            'status' => $company->status,
            'contact' => $company->contact,
            'address' => $company->address,
            'plan_id' => $company->plan_id !== null ? (int) $company->plan_id : null,
            'identity_type' => $company->identity_type,
            'registered_at' => $company->registered_at,
            'creator_user_id' => $company->creator_user_id !== null ? (int) $company->creator_user_id : null,
            'created_at' => $company->created_at,
            'updated_at' => $company->updated_at,
        ];
    }

    /**
     * Login company picker only needs identity and whether the company is active.
     *
     * @return array{id: int, name: mixed, status: mixed}
     */
    public static function summary(Company $company): array
    {
        return [
            'id' => (int) $company->id,
            'name' => $company->name,
            'status' => $company->status,
        ];
    }
}
