<?php

namespace Tests\Feature;

use App\Domain\Auth\AuthConstants;
use App\Models\User;
use App\Models\UserCompany;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AuthMeIdentityTest extends TestCase
{
    use RefreshDatabase;

    public function test_me_identity_uses_org_admin_role(): void
    {
        $user = $this->member('13800138101', 31, false, AuthConstants::PERMISSION_EMPLOYEE);
        $this->fakeOrg($user->id, [
            31 => AuthConstants::PERMISSION_ADMIN,
        ]);

        $token = $this->login('13800138101', 31);
        $first = $this->me($token);
        $second = $this->me($token);

        $first->assertOk()
            ->assertJsonPath('company_id', 31)
            ->assertJsonPath('identity', AuthConstants::MEMBERSHIP_ADMIN_LABEL);
        $this->assertFalse((bool) $first->json('is_owner'));
        $second->assertOk()
            ->assertJsonPath('identity', AuthConstants::MEMBERSHIP_ADMIN_LABEL);
    }

    public function test_me_identity_keeps_employee_label(): void
    {
        $user = $this->member('13800138102', 32, false, AuthConstants::PERMISSION_EMPLOYEE);
        $this->fakeOrg($user->id, [
            32 => AuthConstants::PERMISSION_EMPLOYEE,
        ]);

        $me = $this->me($this->login('13800138102', 32));
        $me->assertOk()->assertJsonPath('identity', AuthConstants::MEMBERSHIP_MEMBER_LABEL);
        $this->assertFalse((bool) $me->json('is_owner'));
    }

    public function test_me_identity_keeps_owner_label_for_super_admin(): void
    {
        $user = $this->member('13800138103', 33, true, AuthConstants::PERMISSION_SUPER_ADMIN);
        $this->fakeOrg($user->id, [
            33 => AuthConstants::PERMISSION_SUPER_ADMIN,
        ]);

        $me = $this->me($this->login('13800138103', 33));
        $me->assertOk()->assertJsonPath('identity', AuthConstants::MEMBERSHIP_OWNER_LABEL);
        $this->assertTrue((bool) $me->json('is_owner'));
    }

    public function test_me_identity_keeps_owner_label_when_org_profile_fails_and_snapshot_is_employee(): void
    {
        $user = $this->member('13800138104', 34, true, AuthConstants::PERMISSION_EMPLOYEE);
        $this->fakeOrg($user->id, [], [34]);

        $me = $this->me($this->login('13800138104', 34));
        $me->assertOk()->assertJsonPath('identity', AuthConstants::MEMBERSHIP_OWNER_LABEL);
        $this->assertTrue((bool) $me->json('is_owner'));
    }

    public function test_me_identity_uses_membership_admin_when_org_profile_fails(): void
    {
        $user = $this->member('13800138105', 35, false, AuthConstants::PERMISSION_ADMIN);
        $this->fakeOrg($user->id, [], [35]);

        $me = $this->me($this->login('13800138105', 35));
        $me->assertOk()->assertJsonPath('identity', AuthConstants::MEMBERSHIP_ADMIN_LABEL);
        $this->assertFalse((bool) $me->json('is_owner'));
    }

    public function test_me_identity_follows_the_company_on_the_token(): void
    {
        $user = $this->member('13800138106', 41, false, AuthConstants::PERMISSION_ADMIN);
        UserCompany::query()->create([
            'user_id' => $user->id,
            'company_id' => 42,
            'member_status' => AuthConstants::MEMBERSHIP_ACTIVE,
            'is_owner' => false,
            'permission_level' => AuthConstants::PERMISSION_EMPLOYEE,
        ]);
        $this->fakeOrg($user->id, [
            41 => AuthConstants::PERMISSION_ADMIN,
            42 => AuthConstants::PERMISSION_EMPLOYEE,
        ]);

        $adminToken = $this->login('13800138106', 41);
        $employeeToken = $this->login('13800138106', 42);

        $this->me($adminToken)
            ->assertOk()
            ->assertJsonPath('company_id', 41)
            ->assertJsonPath('identity', AuthConstants::MEMBERSHIP_ADMIN_LABEL);
        $this->me($employeeToken)
            ->assertOk()
            ->assertJsonPath('company_id', 42)
            ->assertJsonPath('identity', AuthConstants::MEMBERSHIP_MEMBER_LABEL);
        $this->me($adminToken)
            ->assertOk()
            ->assertJsonPath('identity', AuthConstants::MEMBERSHIP_ADMIN_LABEL);
    }

    public function test_me_returns_display_name_for_the_token_company_only(): void
    {
        $user = User::factory()->create([
            'username' => '020008',
            'mobile' => '18900000008',
            'password' => 'secret123',
            'status' => AuthConstants::USER_ACCOUNT_NORMAL,
        ]);
        foreach ([51, 52] as $companyId) {
            UserCompany::query()->create([
                'user_id' => $user->id,
                'company_id' => $companyId,
                'member_status' => AuthConstants::MEMBERSHIP_ACTIVE,
                'is_owner' => false,
                'permission_level' => AuthConstants::PERMISSION_EMPLOYEE,
            ]);
        }

        Http::fake(function (Request $request) use ($user) {
            $url = $request->url();
            foreach ([51, 52] as $companyId) {
                if ($url === 'http://company.test/api/v1/internal/companies/'.$companyId.'/summary') {
                    return Http::response([
                        'id' => $companyId,
                        'name' => 'Company '.$companyId,
                        'status' => 'active',
                    ]);
                }
            }

            if ($url === 'http://company.test/api/v1/org/internal/platform-users/'.$user->id.'/profile') {
                $companyId = (int) ($request->header('X-Company-Id')[0] ?? 0);
                $names = [51 => '普通员工', 52 => '技术主管'];
                if (! isset($names[$companyId])) {
                    return Http::response(['message' => 'missing'], 404);
                }

                return Http::response([
                    'user_id' => $user->id,
                    'display_name' => $names[$companyId],
                    'permission_level' => AuthConstants::PERMISSION_EMPLOYEE,
                    'avatar_file_id' => null,
                ]);
            }

            return Http::response(['message' => 'not found'], 404);
        });

        $this->me($this->login('18900000008', 51))
            ->assertOk()
            ->assertJsonPath('company_id', 51)
            ->assertJsonPath('username', '020008')
            ->assertJsonPath('display_name', '普通员工')
            ->assertJsonPath('mobile', '18900000008');

        $this->me($this->login('18900000008', 52))
            ->assertOk()
            ->assertJsonPath('company_id', 52)
            ->assertJsonPath('username', '020008')
            ->assertJsonPath('display_name', '技术主管');
    }

    public function test_me_display_name_is_null_when_blank_or_profile_missing(): void
    {
        $blank = $this->member('13800138161', 61, false, AuthConstants::PERMISSION_EMPLOYEE);
        $blank->forceFill(['username' => 'blank-name'])->save();
        $missing = $this->member('13800138162', 62, false, AuthConstants::PERMISSION_EMPLOYEE);

        Http::fake(function (Request $request) use ($blank, $missing) {
            $url = $request->url();
            foreach ([61, 62] as $companyId) {
                if ($url === 'http://company.test/api/v1/internal/companies/'.$companyId.'/summary') {
                    return Http::response([
                        'id' => $companyId,
                        'name' => 'Company '.$companyId,
                        'status' => 'active',
                    ]);
                }
            }

            if ($url === 'http://company.test/api/v1/org/internal/platform-users/'.$blank->id.'/profile') {
                return Http::response([
                    'user_id' => $blank->id,
                    'display_name' => '   ',
                    'permission_level' => AuthConstants::PERMISSION_EMPLOYEE,
                    'avatar_file_id' => null,
                ]);
            }

            if ($url === 'http://company.test/api/v1/org/internal/platform-users/'.$missing->id.'/profile') {
                return Http::response(['message' => 'missing'], 404);
            }

            return Http::response(['message' => 'not found'], 404);
        });

        $this->me($this->login('13800138161', 61))
            ->assertOk()
            ->assertJsonPath('username', 'blank-name')
            ->assertJsonPath('display_name', null);

        $this->me($this->login('13800138162', 62))
            ->assertOk()
            ->assertJsonPath('display_name', null)
            ->assertJsonPath('mobile', '13800138162');
    }

    private function member(string $mobile, int $companyId, bool $isOwner, string $permissionLevel): User
    {
        $user = User::factory()->create([
            'mobile' => $mobile,
            'password' => 'secret123',
            'status' => AuthConstants::USER_ACCOUNT_NORMAL,
        ]);
        UserCompany::query()->create([
            'user_id' => $user->id,
            'company_id' => $companyId,
            'member_status' => AuthConstants::MEMBERSHIP_ACTIVE,
            'is_owner' => $isOwner,
            'permission_level' => $permissionLevel,
        ]);

        return $user;
    }

    /**
     * @param  array<int, string>  $levelsByCompany
     * @param  list<int>  $failedCompanyIds
     */
    private function fakeOrg(int $userId, array $levelsByCompany, array $failedCompanyIds = []): void
    {
        $companyIds = array_values(array_unique(array_merge(
            array_keys($levelsByCompany),
            $failedCompanyIds
        )));

        Http::fake(function (Request $request) use ($userId, $levelsByCompany, $failedCompanyIds, $companyIds) {
            $url = $request->url();
            foreach ($companyIds as $companyId) {
                if ($url === 'http://company.test/api/v1/internal/companies/'.$companyId.'/summary') {
                    return Http::response([
                        'id' => $companyId,
                        'name' => 'Company '.$companyId,
                        'status' => 'active',
                    ]);
                }
            }

            if ($url === 'http://company.test/api/v1/org/internal/platform-users/'.$userId.'/profile') {
                $companyId = (int) ($request->header('X-Company-Id')[0] ?? 0);
                if (in_array($companyId, $failedCompanyIds, true)) {
                    return Http::response(['message' => 'unavailable'], 500);
                }
                $level = $levelsByCompany[$companyId] ?? null;
                if (! is_string($level)) {
                    return Http::response(['message' => 'missing'], 404);
                }

                return Http::response([
                    'user_id' => $userId,
                    'display_name' => 'Member',
                    'permission_level' => $level,
                    'avatar_file_id' => null,
                ]);
            }

            return Http::response(['message' => 'not found'], 404);
        });
    }

    private function login(string $mobile, int $companyId): string
    {
        $login = $this->postJson('/api/v1/auth/login', [
            'username' => $mobile,
            'password' => 'secret123',
            'company_id' => $companyId,
            'client' => 'pc',
        ]);
        $login->assertOk()->assertJsonPath('company_id', $companyId);

        return (string) $login->json('token');
    }

    private function me(string $token): \Illuminate\Testing\TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->getJson('/api/v1/auth/me', [
            'Authorization' => 'Bearer '.$token,
        ]);
    }
}
