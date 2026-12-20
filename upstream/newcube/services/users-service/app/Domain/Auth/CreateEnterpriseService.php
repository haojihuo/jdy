<?php

namespace App\Domain\Auth;

use App\Models\Company;
use App\Models\User;
use App\Models\UserCompany;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Newcube\Nacos\Api\ApiError;

class CreateEnterpriseService
{
    public function __construct(
        private AuthService $auth,
        private CompanyServiceClient $companyService,
    ) {
    }

    /**
     * @param  array{
     *   name: string,
     *   code: string,
     *   contact?: string|null,
     *   address?: string|null,
     *   identity_type?: string|null,
     *   plan_id?: int|null
     * }  $companyInput
     * @return array{
     *   user_id: int,
     *   company_id: int,
     *   company_name: string,
     *   company_code: string,
     *   token: string,
     *   token_type: string,
     *   provision_status: string|null,
     *   provision_message: string|null
     * }
     *
     * @throws ValidationException
     */
    public function create(User $user, array $companyInput): array
    {
        $companyPayload = [
            'name' => $companyInput['name'],
            'code' => $companyInput['code'],
            'contact' => $companyInput['contact'] ?? null,
            'address' => $companyInput['address'] ?? null,
            'identity_type' => $companyInput['identity_type'] ?? null,
            'creator_user_id' => (int) $user->id,
        ];

        if (isset($companyInput['plan_id']) && $companyInput['plan_id'] !== null) {
            $companyPayload['plan_id'] = (int) $companyInput['plan_id'];
        }

        $company = $this->companyService->createCompany($companyPayload);
        $companyId = (int) $company['id'];
        $companyName = (string) ($company['name'] ?? $companyInput['name']);
        $companyCode = (string) ($company['code'] ?? $companyInput['code']);

        try {
            DB::transaction(function () use ($user, $companyId, $companyName): void {
                UserCompany::query()->create([
                    'user_id' => $user->id,
                    'company_id' => $companyId,
                    'member_status' => AuthConstants::MEMBERSHIP_ACTIVE,
                    'is_owner' => true,
                    'permission_level' => AuthConstants::PERMISSION_SUPER_ADMIN,
                    'joined_at' => now(),
                ]);

                Company::query()->updateOrCreate(
                    ['id' => $companyId],
                    ['name' => $companyName]
                );
            });
        } catch (\Throwable $e) {
            $this->companyService->deleteCompany($companyId);

            if ($e instanceof ValidationException) {
                throw $e;
            }

            ApiError::field('AUTH_CREATE_ENTERPRISE_FAILED', 'company', 'auth.create_enterprise_bind_failed');
        }

        $provision = \App\Support\Jdy2\ProvisionCall::run($this->companyService, $companyId); // jdy2-audit: Z-121 provision pending

        /** @var UserCompany $membership */
        $membership = $user->userCompanies()
            ->where('company_id', $companyId)
            ->firstOrFail();

        $session = $this->auth->issueCompanySessionToken(
            $user,
            $companyId,
            $membership,
            AuthConstants::clientFromSessionTokenName($user->currentAccessToken()?->name),
        );

        return [
            'user_id' => (int) $user->id,
            'company_id' => $companyId,
            'company_name' => $companyName,
            'company_code' => $companyCode,
            'token' => $session['token'],
            'token_type' => $session['token_type'],
            'provision_status' => isset($provision['status']) ? (string) $provision['status'] : null,
            'provision_message' => isset($provision['message']) ? (string) $provision['message'] : null,
        ];
    }
}
