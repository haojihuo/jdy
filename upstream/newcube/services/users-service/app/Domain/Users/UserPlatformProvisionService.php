<?php

namespace App\Domain\Users;

use App\Domain\Auth\AuthConstants;
use App\Models\User;
use App\Models\UserCompany;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Newcube\Nacos\Api\ApiError;

/**
 * 企业管理员代开户：按手机号创建平台用户并绑定企业。
 */
class UserPlatformProvisionService
{
    public function __construct(
        private readonly UserCompanyMembershipService $memberships
    ) {}

    /**
     * @return array{
     *   id: int,
     *   mobile: string|null,
     *   wechat_bound: bool,
     *   member_status: string|null,
     *   created: bool
     * }
     *
     * @throws ValidationException
     */
    public function provisionForCompany(
        string $mobile,
        int $companyId,
        string $displayName,
        ?int $operatorUserId = null
    ): array {
        $mobile = trim($mobile);
        if ($mobile === '') {
            ApiError::field('USER_MOBILE_REQUIRED', 'mobile', 'users.mobile_required');
        }

        if ($companyId <= 0) {
            ApiError::field('USER_COMPANY_ID_INVALID', 'company_id', 'users.company_id_invalid');
        }

        $displayName = trim($displayName);
        if ($displayName === '') {
            ApiError::field('USER_DISPLAY_NAME_REQUIRED', 'display_name', 'users.display_name_required');
        }

        /** @var User|null $existing */
        $existing = User::query()->where('mobile', $mobile)->first();
        if ($existing !== null) {
            $membership = $this->memberships->ensureActiveMembership((int) $existing->id, $companyId);

            return [
                'id' => (int) $existing->id,
                'mobile' => $existing->mobile !== null ? (string) $existing->mobile : null,
                'wechat_bound' => is_string($existing->wechat_unionid) && $existing->wechat_unionid !== ''
                || is_string($existing->wechat_openid) && $existing->wechat_openid !== '',
                'member_status' => (string) $membership->member_status,
                'created' => false,
            ];
        }

        $defaultPassword = \App\Support\Jdy2\ProvisionPassword::require() /* jdy2-audit: Z-070 require configured password */;

        try {
            /** @var User $user */
            $user = DB::transaction(function () use ($mobile, $displayName, $defaultPassword, $companyId, $operatorUserId): User {
                $user = User::query()->create([
                    'username' => $this->buildProvisionUsername($mobile, $displayName),
                    'mobile' => $mobile,
                    'name' => $displayName,
                    'email' => $mobile.'@provision.newcube.local',
                    'password' => $defaultPassword,
                    'must_change_password' => true,
                    'status' => AuthConstants::USER_ACCOUNT_NORMAL,
                ]);

                $this->memberships->ensureActiveMembership((int) $user->id, $companyId);

                return $user;
            });
        } catch (QueryException $e) {
            if (! $this->isDuplicateKey($e)) {
                throw $e;
            }

            /** @var User|null $raced */
            $raced = User::query()->where('mobile', $mobile)->first();
            if ($raced === null) {
                throw $e;
            }

            $membership = $this->memberships->ensureActiveMembership((int) $raced->id, $companyId);

            return [
                'id' => (int) $raced->id,
                'mobile' => $raced->mobile !== null ? (string) $raced->mobile : null,
                'wechat_bound' => is_string($raced->wechat_unionid) && $raced->wechat_unionid !== ''
                    || is_string($raced->wechat_openid) && $raced->wechat_openid !== '',
                'member_status' => (string) $membership->member_status,
                'created' => false,
            ];
        }

        $membership = $user->userCompanies()
            ->where('company_id', $companyId)
            ->first();

        return [
            'id' => (int) $user->id,
            'mobile' => (string) $user->mobile,
            'wechat_bound' => false,
            'member_status' => $membership !== null ? (string) $membership->member_status : AuthConstants::MEMBERSHIP_ACTIVE,
            'created' => true,
        ];
    }

    private function buildProvisionUsername(string $mobile, string $displayName): string
    {
        $candidate = preg_replace('/\s+/u', '', $displayName) ?: $mobile;
        $candidate = mb_substr($candidate, 0, 16);
        if ($candidate === '') {
            return $mobile;
        }

        if (! User::query()->where('username', $candidate)->exists()) {
            return $candidate;
        }

        $suffix = substr($mobile, -4);

        return mb_substr($candidate, 0, max(1, 16 - strlen($suffix))).$suffix;
    }

    /**
     * One item failure does not fail the other mobiles.
     * Existing mobiles are loaded once. New users share one password hash and one insert.
     *
     * @param  list<array{mobile: string, display_name: string}>  $items
     * @return list<array{mobile: string, ok: bool, profile: array{id: int, mobile: string|null, wechat_bound: bool, member_status: string|null, created: bool}|null, message: string|null}>
     */
    public function provisionMany(int $companyId, array $items, ?int $operatorUserId = null): array
    {
        $order = [];
        $pending = [];
        $failed = [];
        $seen = [];

        foreach ($items as $item) {
            $mobile = trim((string) ($item['mobile'] ?? ''));
            if ($mobile === '' || isset($seen[$mobile])) {
                continue;
            }
            $seen[$mobile] = true;
            $order[] = $mobile;
            $displayName = trim((string) ($item['display_name'] ?? ''));
            if ($companyId <= 0 || $displayName === '') {
                $failed[$mobile] = "\u{624B}\u{673A}\u{53F7}\u{6216}\u{59D3}\u{540D}\u{65E0}\u{6548}";

                continue;
            }
            $pending[$mobile] = $displayName;
        }

        $profiles = [];
        if ($pending !== []) {
            $existing = User::query()
                ->whereIn('mobile', array_keys($pending))
                ->get()
                ->keyBy(fn (User $user): string => (string) $user->mobile);

            $existingIds = [];
            $toCreate = [];
            foreach ($pending as $mobile => $displayName) {
                $user = $existing->get($mobile);
                if ($user === null) {
                    $toCreate[$mobile] = $displayName;

                    continue;
                }
                $existingIds[] = (int) $user->id;
            }

            if ($existingIds !== []) {
                $ensured = $this->memberships->ensureMany($companyId, array_map(
                    static fn (int $userId): array => ['user_id' => $userId],
                    $existingIds
                ));
                $ensuredById = [];
                foreach ($ensured as $result) {
                    $ensuredById[(int) $result['user_id']] = $result;
                }
                $statuses = UserCompany::query()
                    ->where('company_id', $companyId)
                    ->whereIn('user_id', $existingIds)
                    ->pluck('member_status', 'user_id');

                foreach ($pending as $mobile => $displayName) {
                    $user = $existing->get($mobile);
                    if ($user === null) {
                        continue;
                    }
                    $result = $ensuredById[(int) $user->id] ?? null;
                    if (! is_array($result) || empty($result['ok'])) {
                        $failed[$mobile] = is_array($result) && isset($result['message']) && $result['message'] !== ''
                            ? (string) $result['message']
                            : 'membership failed';

                        continue;
                    }
                    $profiles[$mobile] = $this->profileFromUser(
                        $user,
                        false,
                        isset($statuses[(int) $user->id]) ? (string) $statuses[(int) $user->id] : AuthConstants::MEMBERSHIP_ACTIVE
                    );
                }
            }

            if ($toCreate !== []) {
                $created = $this->createMissingUsers($companyId, $toCreate);
                foreach ($created as $mobile => $result) {
                    if ($result['ok']) {
                        $profiles[$mobile] = $result['profile'];
                    } else {
                        $failed[$mobile] = $result['message'] ?? 'create failed';
                    }
                }
            }
        }

        $results = [];
        foreach ($order as $mobile) {
            if (isset($failed[$mobile])) {
                $results[] = [
                    'mobile' => $mobile,
                    'ok' => false,
                    'profile' => null,
                    'message' => $failed[$mobile],
                ];

                continue;
            }
            $results[] = [
                'mobile' => $mobile,
                'ok' => true,
                'profile' => $profiles[$mobile],
                'message' => null,
            ];
        }

        return $results;
    }

    /**
     * @param  array<string, string>  $toCreate  mobile => display name
     * @return array<string, array{ok: bool, profile: array{id: int, mobile: string|null, wechat_bound: bool, member_status: string|null, created: bool}|null, message: string|null}>
     */
    private function createMissingUsers(int $companyId, array $toCreate): array
    {
        $hash = Hash::make(\App\Support\Jdy2\ProvisionPassword::require() /* jdy2-audit: Z-070 require configured password */);

        try {
            return $this->insertNewUsers($companyId, $toCreate, $hash);
        } catch (QueryException $e) {
            if (! $this->isDuplicateKey($e)) {
                return $this->failedCreates($toCreate, 'create failed');
            }
        }

        $found = User::query()
            ->whereIn('mobile', array_keys($toCreate))
            ->get()
            ->keyBy(fn (User $user): string => (string) $user->mobile);

        $results = [];
        $stillMissing = [];
        $racedIds = [];
        foreach ($toCreate as $mobile => $displayName) {
            $user = $found->get($mobile);
            if ($user === null) {
                $stillMissing[$mobile] = $displayName;

                continue;
            }
            $racedIds[] = (int) $user->id;
            $results[$mobile] = [
                'ok' => true,
                'profile' => null,
                'message' => null,
                'user' => $user,
            ];
        }

        if ($stillMissing !== []) {
            try {
                $results = array_replace($results, $this->insertNewUsers($companyId, $stillMissing, $hash));
            } catch (QueryException $e) {
                $results = array_replace($results, $this->failedCreates($stillMissing, 'create failed'));
            }
        }

        if ($racedIds !== []) {
            $this->memberships->ensureMany($companyId, array_map(
                static fn (int $userId): array => ['user_id' => $userId],
                $racedIds
            ));
            $statuses = UserCompany::query()
                ->where('company_id', $companyId)
                ->whereIn('user_id', $racedIds)
                ->pluck('member_status', 'user_id');
            foreach ($results as $mobile => $result) {
                if (! isset($result['user']) || ! $result['user'] instanceof User) {
                    continue;
                }
                $user = $result['user'];
                $results[$mobile] = [
                    'ok' => true,
                    'profile' => $this->profileFromUser(
                        $user,
                        false,
                        isset($statuses[(int) $user->id]) ? (string) $statuses[(int) $user->id] : AuthConstants::MEMBERSHIP_ACTIVE
                    ),
                    'message' => null,
                ];
            }
        }

        return $results;
    }

    /**
     * @param  array<string, string>  $toCreate
     * @return array<string, array{ok: bool, profile: array{id: int, mobile: string|null, wechat_bound: bool, member_status: string|null, created: bool}, message: null}>
     */
    private function insertNewUsers(int $companyId, array $toCreate, string $passwordHash): array
    {
        $usernames = $this->assignUsernames($toCreate);
        $now = now();
        $userRows = [];
        foreach ($toCreate as $mobile => $displayName) {
            $userRows[] = [
                'username' => $usernames[$mobile],
                'mobile' => $mobile,
                'name' => $displayName,
                'email' => $mobile.'@provision.newcube.local',
                'password' => $passwordHash,
                'must_change_password' => true,
                'status' => AuthConstants::USER_ACCOUNT_NORMAL,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        DB::transaction(function () use ($companyId, $userRows, $now): void {
            DB::table('users')->insert($userRows);
            $ids = User::query()
                ->whereIn('mobile', array_column($userRows, 'mobile'))
                ->pluck('id', 'mobile');
            $memberships = [];
            foreach ($ids as $mobile => $id) {
                $memberships[] = [
                    'user_id' => (int) $id,
                    'company_id' => $companyId,
                    'member_status' => AuthConstants::MEMBERSHIP_ACTIVE,
                    'is_owner' => false,
                    'permission_level' => AuthConstants::PERMISSION_EMPLOYEE,
                    'joined_at' => $now,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
            if ($memberships !== []) {
                DB::table('user_companies')->insert($memberships);
            }
        });

        $created = User::query()
            ->whereIn('mobile', array_keys($toCreate))
            ->get()
            ->keyBy(fn (User $user): string => (string) $user->mobile);

        $results = [];
        foreach ($toCreate as $mobile => $displayName) {
            $user = $created->get($mobile);
            if ($user === null) {
                $results[$mobile] = [
                    'ok' => false,
                    'profile' => null,
                    'message' => 'create failed',
                ];

                continue;
            }
            $results[$mobile] = [
                'ok' => true,
                'profile' => $this->profileFromUser($user, true, AuthConstants::MEMBERSHIP_ACTIVE),
                'message' => null,
            ];
        }

        return $results;
    }

    /**
     * @param  array<string, string>  $toCreate
     * @return array<string, string>
     */
    private function assignUsernames(array $toCreate): array
    {
        $preferred = [];
        foreach ($toCreate as $mobile => $displayName) {
            $preferred[$mobile] = $this->preferredUsername((string) $mobile, $displayName);
        }

        $taken = array_fill_keys(
            User::query()->whereIn('username', array_values(array_unique($preferred)))->pluck('username')->all(),
            true
        );
        $assigned = [];
        foreach ($preferred as $mobile => $candidate) {
            if (! isset($taken[$candidate])) {
                $assigned[$mobile] = $candidate;
                $taken[$candidate] = true;

                continue;
            }
            $suffix = substr((string) $mobile, -4);
            $alt = mb_substr($candidate, 0, max(1, 16 - strlen($suffix))).$suffix;
            if (isset($taken[$alt])) {
                $alt = mb_substr((string) $mobile, 0, 16);
            }
            $assigned[$mobile] = $alt;
            $taken[$alt] = true;
        }

        return $assigned;
    }

    private function preferredUsername(string $mobile, string $displayName): string
    {
        $candidate = preg_replace('/\s+/u', '', $displayName) ?: $mobile;
        $candidate = mb_substr((string) $candidate, 0, 16);

        return $candidate === '' ? $mobile : $candidate;
    }

    /**
     * @return array{id: int, mobile: string|null, wechat_bound: bool, member_status: string|null, created: bool}
     */
    private function profileFromUser(User $user, bool $created, ?string $memberStatus): array
    {
        return [
            'id' => (int) $user->id,
            'mobile' => $user->mobile !== null ? (string) $user->mobile : null,
            'wechat_bound' => is_string($user->wechat_unionid) && $user->wechat_unionid !== ''
                || is_string($user->wechat_openid) && $user->wechat_openid !== '',
            'member_status' => $memberStatus,
            'created' => $created,
        ];
    }

    /**
     * @param  array<string, string>  $toCreate
     * @return array<string, array{ok: bool, profile: null, message: string}>
     */
    private function failedCreates(array $toCreate, string $message): array
    {
        $results = [];
        foreach ($toCreate as $mobile => $displayName) {
            $results[$mobile] = [
                'ok' => false,
                'profile' => null,
                'message' => $message,
            ];
        }

        return $results;
    }

    private function isDuplicateKey(QueryException $e): bool
    {
        $state = (string) ($e->errorInfo[0] ?? '');

        return $state === '23000' || str_contains($e->getMessage(), 'UNIQUE');
    }

    private function firstValidationMessage(ValidationException $e): string
    {
        foreach ($e->errors() as $messages) {
            if (is_array($messages) && isset($messages[0]) && is_string($messages[0]) && $messages[0] !== '') {
                return $messages[0];
            }
        }

        $message = $e->getMessage();

        return $message !== '' ? $message : 'validation failed';
    }
}
