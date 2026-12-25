<?php

namespace App\Domain\Auth;

use App\Models\User;
use App\Models\UserCompany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\NewAccessToken;
use Newcube\Nacos\Api\ApiError;

class AuthService
{
    private const MOBILE_ACCOUNT_REGEX = '/^1((3[0-9])|(4[01456789])|(5[012356789])|(6[2567])|(7[0-8])|(8[0-9])|(9[012356789]))[0-9]{8}$/';

    public function __construct(
        private CompanyServiceClient $companyService,
        private SmsVerificationService $smsVerification,
        private WechatBindService $wechatBind,
    ) {
    }

    /**
     * @return array{user_id: int, companies: list<array{company_id: int, company_name: string|null}>, suspended_companies: list<array{company_id: int, company_name: string|null}>}
     *
     * @throws ValidationException
     */
    public function companiesForCredentials(string $account, string $password): array
    {
        $user = $this->authenticateUser($account, $password);

        return $this->companiesForUser($user);
    }

    /**
     * @return array{user_id: int, companies: list<array{company_id: int, company_name: string|null}>, suspended_companies: list<array{company_id: int, company_name: string|null}>}
     *
     * @throws ValidationException
     */
    public function companiesForUser(User $user): array
    {
        $this->assertUserAccountLoginable($user);

        $memberships = $this->activeMembershipsQuery($user)->get(['company_id']);
        $ids = $memberships->pluck('company_id')->map(fn ($id) => (int) $id)->all();
        $infoById = $this->companyService->infoByIds($ids);

        $companies = $memberships
            ->filter(fn ($row) => ($infoById[(int) $row->company_id]['status'] ?? 'active') === 'active')
            ->map(fn ($row) => [
                'company_id' => (int) $row->company_id,
                'company_name' => $infoById[(int) $row->company_id]['name'] ?? null,
            ])->values()->all();

        $suspendedCompanies = $memberships
            ->filter(fn ($row) => ($infoById[(int) $row->company_id]['status'] ?? 'active') === 'suspended')
            ->map(fn ($row) => [
                'company_id' => (int) $row->company_id,
                'company_name' => $infoById[(int) $row->company_id]['name'] ?? null,
            ])->values()->all();

        return [
            'user_id' => (int) $user->id,
            'companies' => $companies,
            'suspended_companies' => $suspendedCompanies,
        ];
    }

    /**
     * @return array{user_id: int, company_id: int, token: string, token_type: string, must_change_password: bool}
     *
     * @throws ValidationException
     */
    public function login(string $account, string $password, int $companyId, string $client = AuthConstants::AUTH_CLIENT_PC): array
    {
        $user = $this->authenticateUser($account, $password);
        $membership = $this->resolveLoginMembership($user, $companyId);

        return $this->issueCompanySessionToken($user, $companyId, $membership, $client);
    }

    /**
     * 建企前会话：校验账号密码后签发 company_id=null 的 Bearer Token。
     *
     * @return array{user_id: int, token: string, token_type: string}
     *
     * @throws ValidationException
     */
    public function preloginSession(string $account, string $password, string $client = AuthConstants::AUTH_CLIENT_PC): array
    {
        $user = $this->authenticateUser($account, $password);

        $newToken = $this->createSessionToken(
            $user,
            AuthConstants::sessionTokenName($client, true),
            null,
        );

        $user->forceFill(['last_login_at' => now()])->save();

        return [
            'user_id' => (int) $user->id,
            'token' => $newToken->plainTextToken,
            'token_type' => 'Bearer',
        ];
    }

    /**
     * @return array{user_id: int, company_id: int, token: string, token_type: string, must_change_password: bool}
     */
    public function issueCompanySessionToken(
        User $user,
        int $companyId,
        ?UserCompany $membership = null,
        string $client = AuthConstants::AUTH_CLIENT_PC,
    ): array {
        if ($membership === null) {
            $membership = $this->resolveLoginMembership($user, $companyId);
        }

        // Concurrent sessions: do not delete other clients' tokens.
        $newToken = $this->createSessionToken(
            $user,
            AuthConstants::sessionTokenName($client),
            $companyId,
        );

        $now = now();
        $user->forceFill(['last_login_at' => $now])->save();
        $membership->forceFill(['last_entered_at' => $now])->save();

        return [
            'user_id' => (int) $user->id,
            'company_id' => $companyId,
            'token' => $newToken->plainTextToken,
            'token_type' => 'Bearer',
            'must_change_password' => (bool) $user->must_change_password,
        ];
    }

    /**
     * @return array{
     *   user_id: int,
     *   company_id: int|null,
     *   username: string|null,
     *   display_name: string|null,
     *   mobile: string|null,
     *   company_name: string|null,
     *   company_status: string,
     *   identity: string|null,
     *   is_owner: bool|null,
     *   must_change_password: bool,
     *   wechat_bound: bool,
     *   wechat_bound_at: string|null,
     *   avatar_file_id: int|null
     * }
     */
    public function buildMePayload(User $user, ?int $companyId): array
    {
        $membership = null;
        $companyName = null;
        $companyStatus = 'active';
        $avatarFileId = null;
        $orgPermissionLevel = null;
        $displayName = null;

        if ($companyId !== null && $companyId > 0) {
            $membership = $user->userCompanies()
                ->where('company_id', $companyId)
                ->first();
            $info = \App\Support\Jdy2\MeContextCache::companyInfo($this->companyService, $companyId); // jdy2-audit: Z-067 company info cache
            $companyName = $info[$companyId]['name'] ?? null;
            $companyStatus = $info[$companyId]['status'] ?? 'active';

            $orgProfile = \App\Support\Jdy2\MeContextCache::orgProfile($this->companyService, $companyId, (int) $user->id); // jdy2-audit: Z-067 org profile cache
            if ($orgProfile !== null) {
                $avatarFileId = $orgProfile['avatar_file_id'] ?? null;
                $level = $orgProfile['permission_level'] ?? null;
                $orgPermissionLevel = is_string($level) && $level !== '' ? $level : null;
                $rawName = trim((string) ($orgProfile['display_name'] ?? ''));
                $displayName = $rawName !== '' ? $rawName : null;
            }
        }

        return [
            'user_id' => (int) $user->id,
            'company_id' => $companyId,
            'username' => $user->username,
            'display_name' => $displayName,
            'mobile' => $user->mobile,
            'company_name' => $companyName,
            'company_status' => $companyStatus,
            'identity' => self::membershipIdentityLabel($membership, $orgPermissionLevel),
            'is_owner' => $membership?->is_owner,
            'must_change_password' => (bool) $user->must_change_password,
            'wechat_bound' => $this->wechatBind->isWechatBound($user),
            'wechat_bound_at' => $user->wechat_bound_at?->toIso8601String(),
            'avatar_file_id' => $avatarFileId,
        ];
    }

    /**
     * @return array{user_id: int, username: string, mobile: string}
     *
     * @throws ValidationException
     */
    public function register(string $username, string $mobile, string $password, string $code): array
    {
        $this->smsVerification->verifyAndConsume($mobile, AuthConstants::SMS_SCENE_REGISTER, $code);

        $user = User::query()->create([
            'username' => $username,
            'mobile' => $mobile,
            'name' => $username,
            'email' => $mobile.'@register.newcube.local',
            'password' => $password,
            'status' => AuthConstants::USER_ACCOUNT_NORMAL,
        ]);

        return [
            'user_id' => (int) $user->id,
            'username' => (string) $user->username,
            'mobile' => (string) $user->mobile,
        ];
    }

    /**
     * @throws ValidationException
     */
    public function resetPassword(string $mobile, string $code, string $password): void
    {
        $this->smsVerification->verifyAndConsume($mobile, AuthConstants::SMS_SCENE_RESET_PASSWORD, $code);

        $user = User::query()->where('mobile', $mobile)->first();
        if ($user === null) {
            ApiError::field('AUTH_MOBILE_UNREGISTERED', 'mobile', 'auth.mobile_unregistered');
        }

        $user->forceFill([
            'password' => $password,
            'must_change_password' => false,
        ])->save();
        $user->tokens()->delete();
    }

    /**
     * @throws ValidationException
     */
    public function changePassword(User $user, string $mobile, string $code, string $password): void
    {
        if ($user->mobile !== $mobile) {
            ApiError::field('AUTH_MOBILE_MISMATCH', 'mobile', 'auth.mobile_mismatch');
        }

        $this->smsVerification->verifyAndConsume($mobile, AuthConstants::SMS_SCENE_CHANGE_PASSWORD, $code);

        $currentTokenId = $user->currentAccessToken()?->id;

        $user->forceFill([
            'password' => $password,
            'must_change_password' => false,
        ])->save();

        $user->tokens()
            ->when($currentTokenId !== null, fn ($query) => $query->where('id', '!=', $currentTokenId))
            ->delete();
    }

    /**
     * 代开户用户首次改密：校验当前密码，无需短信验证码。
     *
     * @throws ValidationException
     */
    public function changePasswordWithCurrentPassword(User $user, string $currentPassword, string $newPassword): void
    {
        if (! $user->must_change_password && \App\Support\Jdy2\PasswordChangeFallback::smsReady()) { // jdy2-g3: pwd without sms
            ApiError::field('AUTH_PASSWORD_SMS_REQUIRED', 'current_password', 'auth.password_change_requires_sms');
        }

        \App\Support\Jdy2\PasswordChangeFallback::throttle($user, $currentPassword); // jdy2-g3: pwd throttle

        if (! Hash::check($currentPassword, $user->password)) {
            ApiError::field('AUTH_PASSWORD_WRONG', 'current_password', 'auth.current_password_wrong');
        }

        if (Hash::check($newPassword, $user->password)) {
            ApiError::field('AUTH_PASSWORD_SAME', 'password', 'auth.password_same');
        }

        $currentTokenId = $user->currentAccessToken()?->id;

        $user->forceFill([
            'password' => $newPassword,
            'must_change_password' => false,
        ])->save();

        $user->tokens()
            ->when($currentTokenId !== null, fn ($query) => $query->where('id', '!=', $currentTokenId))
            ->delete();
    }

    /**
     * @throws ValidationException
     */
    private function authenticateUser(string $account, string $password): User
    {
        $user = $this->resolveUserByAccount($account);
        if ($user === null || ! Hash::check($password, $user->password)) {
            ApiError::field('AUTH_INVALID_CREDENTIALS', 'username', 'auth.invalid_credentials');
        }

        $status = (int) ($user->status ?? AuthConstants::USER_ACCOUNT_NORMAL);
        if ($status === AuthConstants::USER_ACCOUNT_PLATFORM_FROZEN) {
            ApiError::field('AUTH_ACCOUNT_FROZEN', 'username', 'auth.account_frozen');
        }
        if ($status === AuthConstants::USER_ACCOUNT_PENDING_ACTIVATION) {
            ApiError::field('AUTH_ACCOUNT_PENDING', 'username', 'auth.account_pending'); // jdy2-xg: stale initial password
        }
        \App\Support\Jdy2\StaleInitialPassword::check($user, $password, 'username');

        return $user;
    }

    /**
     * @throws ValidationException
     */
    public function assertUserAccountLoginable(User $user): void
    {
        $status = (int) ($user->status ?? AuthConstants::USER_ACCOUNT_NORMAL);
        if ($status === AuthConstants::USER_ACCOUNT_PLATFORM_FROZEN) {
            ApiError::field('AUTH_ACCOUNT_FROZEN', 'code', 'auth.account_frozen');
        }
        if ($status === AuthConstants::USER_ACCOUNT_PENDING_ACTIVATION) {
            ApiError::field('AUTH_ACCOUNT_PENDING', 'code', 'auth.account_pending');
        }
    }

    private function resolveUserByAccount(string $account): ?User
    {
        $account = trim($account);
        if ($account === '' || ! self::isMobileAccount($account)) {
            return null;
        }

        return User::query()->where('mobile', $account)->first();
    }

    /**
     * @return HasMany<UserCompany, User>
     */
    private function activeMembershipsQuery(User $user): HasMany
    {
        return $user->userCompanies()
            ->where('member_status', AuthConstants::MEMBERSHIP_ACTIVE)
            ->orderBy('company_id');
    }

    /**
     * @throws ValidationException
     */
    private function resolveLoginMembership(User $user, int $companyId): UserCompany
    {
        /** @var UserCompany|null $membership */
        $membership = $user->userCompanies()
            ->where('company_id', $companyId)
            ->first();

        if ($membership === null) {
            ApiError::field('AUTH_NOT_IN_COMPANY', 'company_id', 'auth.not_in_company');
        }

        if ($membership->member_status !== AuthConstants::MEMBERSHIP_ACTIVE) {
            ApiError::field('AUTH_MEMBER_STATUS_BLOCKED', 'company_id', 'auth.member_status_blocked');
        }

        $lookup = $this->companyService->lookupCompany($companyId);
        if ($lookup['state'] === 'missing') {
            ApiError::field('AUTH_COMPANY_NOT_FOUND', 'company_id', 'auth.company_not_found');
        }
        $companyInfo = $lookup['company'];
        if ($companyInfo !== null && ($companyInfo['status'] ?? 'active') !== 'active') {
            ApiError::field('AUTH_COMPANY_SUSPENDED', 'company_id', 'auth.company_suspended');
        }

        return $membership;
    }

    private function createSessionToken(User $user, string $name, ?int $companyId): NewAccessToken
    {
        $ttlMinutes = (int) config('sanctum.expiration', 0);
        $expiresAt = $ttlMinutes > 0 ? now()->addMinutes($ttlMinutes) : null;
        $newToken = $user->createToken($name, \App\Support\Jdy2\OaLogin::abilitiesFor($name), $expiresAt); // jdy2-xg: token abilities
        $accessToken = $newToken->accessToken;
        $accessToken->company_id = $companyId;
        $accessToken->save();
        $this->pruneUserTokens($user);

        return $newToken;
    }

    private function pruneUserTokens(User $user): void
    {
        $now = now();
        $expirationMinutes = (int) config('sanctum.expiration', 0);

        $user->tokens()
            ->where(function ($query) use ($now, $expirationMinutes): void {
                $query->where(function ($expiredAt) use ($now): void {
                    $expiredAt->whereNotNull('expires_at')->where('expires_at', '<=', $now);
                });
                if ($expirationMinutes > 0) {
                    $query->orWhere('created_at', '<=', $now->copy()->subMinutes($expirationMinutes));
                }
            })
            ->delete();

        $limit = (int) config('sanctum.token_limit_per_user', 20);
        if ($limit < 1) {
            return;
        }

        $keepIds = $user->tokens()->orderByDesc('id')->limit($limit)->pluck('id');
        if ($keepIds->isEmpty()) {
            return;
        }

        $user->tokens()->whereNotIn('id', $keepIds)->delete();
    }

    private static function isMobileAccount(string $account): bool
    {
        return (bool) preg_match(self::MOBILE_ACCOUNT_REGEX, trim($account));
    }

    /**
     * 右上角身份：优先租户 iam_user.permission_level，其次成员表里已同步的管理员角色。
     * 都不可用时仍按 is_owner 区分创建人与企业成员，避免历史创建人被默认 employee 覆盖。
     */
    private static function membershipIdentityLabel(?UserCompany $membership, ?string $orgPermissionLevel = null): ?string
    {
        if ($membership === null) {
            return null;
        }

        $fromOrg = self::labelForPermissionLevel($orgPermissionLevel);
        if ($fromOrg !== null) {
            return $fromOrg;
        }

        $snapshot = (string) ($membership->permission_level ?? '');
        if ($snapshot === AuthConstants::PERMISSION_ADMIN || $snapshot === AuthConstants::PERMISSION_SUPER_ADMIN) {
            $fromSnapshot = self::labelForPermissionLevel($snapshot);
            if ($fromSnapshot !== null) {
                return $fromSnapshot;
            }
        }

        return $membership->is_owner
            ? AuthConstants::MEMBERSHIP_OWNER_LABEL
            : AuthConstants::MEMBERSHIP_MEMBER_LABEL;
    }

    private static function labelForPermissionLevel(?string $level): ?string
    {
        return match ($level) {
            AuthConstants::PERMISSION_SUPER_ADMIN => AuthConstants::MEMBERSHIP_OWNER_LABEL,
            AuthConstants::PERMISSION_ADMIN => AuthConstants::MEMBERSHIP_ADMIN_LABEL,
            AuthConstants::PERMISSION_EMPLOYEE => AuthConstants::MEMBERSHIP_MEMBER_LABEL,
            default => null,
        };
    }
}
