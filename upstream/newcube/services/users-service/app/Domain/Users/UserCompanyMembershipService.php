<?php

namespace App\Domain\Users;

use App\Domain\Auth\AuthConstants;
use App\Models\UserCompany;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Newcube\Nacos\Api\ApiError;

class UserCompanyMembershipService
{
    /**
     * 确保用户与企业存在成员关系（幂等）；不存在则创建为 active。
     * 传入 permission_level 时一并写入/校正快照字段。
     */
    public function ensureActiveMembership(
        int $userId,
        int $companyId,
        ?string $permissionLevel = null
    ): UserCompany {
        $normalizedLevel = $this->normalizeOptionalPermissionLevel($permissionLevel);

        /** @var UserCompany $membership */
        $membership = UserCompany::query()->firstOrCreate(
            [
                'user_id' => $userId,
                'company_id' => $companyId,
            ],
            [
                'member_status' => AuthConstants::MEMBERSHIP_ACTIVE,
                'is_owner' => false,
                'permission_level' => $normalizedLevel ?? AuthConstants::PERMISSION_EMPLOYEE,
                'joined_at' => now(),
            ]
        );

        $dirty = false;

        if ($membership->member_status === AuthConstants::MEMBERSHIP_INVITED) {
            $membership->member_status = AuthConstants::MEMBERSHIP_ACTIVE;
            $membership->joined_at = $membership->joined_at ?? now();
            $dirty = true;
        }

        if ($normalizedLevel !== null && (string) $membership->permission_level !== $normalizedLevel) {
            $membership->permission_level = $normalizedLevel;
            $dirty = true;
        }

        if ($dirty) {
            $membership->save();
        }

        return $membership->fresh() ?? $membership;
    }

    /**
     * Missing memberships are inserted together. Invited rows are activated in one update.
     * One invalid permission does not fail the other users.
     *
     * @param  list<array{user_id: int, permission_level?: string|null}>  $items
     * @return list<array{user_id: int, ok: bool, message: string|null}>
     */
    public function ensureMany(int $companyId, array $items): array
    {
        $results = [];
        $pending = [];
        $seen = [];

        foreach ($items as $item) {
            $userId = (int) ($item['user_id'] ?? 0);
            if ($userId <= 0 || isset($seen[$userId])) {
                continue;
            }
            $seen[$userId] = true;
            $permissionLevel = isset($item['permission_level']) ? (string) $item['permission_level'] : null;

            try {
                $pending[$userId] = $this->normalizeOptionalPermissionLevel($permissionLevel);
            } catch (ValidationException $e) {
                $results[] = [
                    'user_id' => $userId,
                    'ok' => false,
                    'message' => $this->firstValidationMessage($e),
                ];
            }
        }

        if ($pending === []) {
            return $results;
        }

        try {
            $this->writeMembershipBatch($companyId, $pending);
        } catch (QueryException $e) {
            foreach ($pending as $userId => $level) {
                try {
                    $this->ensureActiveMembership($userId, $companyId, $level);
                    $results[] = [
                        'user_id' => $userId,
                        'ok' => true,
                        'message' => null,
                    ];
                } catch (ValidationException $validation) {
                    $results[] = [
                        'user_id' => $userId,
                        'ok' => false,
                        'message' => $this->firstValidationMessage($validation),
                    ];
                } catch (QueryException $rowError) {
                    $results[] = [
                        'user_id' => $userId,
                        'ok' => false,
                        'message' => 'membership failed',
                    ];
                }
            }

            return $results;
        }

        foreach (array_keys($pending) as $userId) {
            $results[] = [
                'user_id' => $userId,
                'ok' => true,
                'message' => null,
            ];
        }

        return $results;
    }

    /**
     * @param  array<int, string|null>  $pending  user id => permission level, null keeps the current level
     */
    private function writeMembershipBatch(int $companyId, array $pending): void
    {
        $existing = UserCompany::query()
            ->where('company_id', $companyId)
            ->whereIn('user_id', array_keys($pending))
            ->get()
            ->keyBy(fn (UserCompany $membership): int => (int) $membership->user_id);

        $now = now();
        $inserts = [];
        $invitedIds = [];
        $permissionIds = [];

        foreach ($pending as $userId => $level) {
            $membership = $existing->get($userId);
            if ($membership === null) {
                $inserts[] = [
                    'user_id' => $userId,
                    'company_id' => $companyId,
                    'member_status' => AuthConstants::MEMBERSHIP_ACTIVE,
                    'is_owner' => false,
                    'permission_level' => $level ?? AuthConstants::PERMISSION_EMPLOYEE,
                    'joined_at' => $now,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];

                continue;
            }

            if ($membership->member_status === AuthConstants::MEMBERSHIP_INVITED) {
                $invitedIds[] = (int) $membership->id;
            }

            if ($level !== null && (string) $membership->permission_level !== $level) {
                $permissionIds[$level][] = (int) $membership->id;
            }
        }

        DB::transaction(function () use ($inserts, $invitedIds, $permissionIds, $now): void {
            if ($inserts !== []) {
                DB::table('user_companies')->insert($inserts);
            }
            if ($invitedIds !== []) {
                UserCompany::query()->whereIn('id', $invitedIds)->update([
                    'member_status' => AuthConstants::MEMBERSHIP_ACTIVE,
                    'updated_at' => $now,
                ]);
                UserCompany::query()->whereIn('id', $invitedIds)->whereNull('joined_at')->update([
                    'joined_at' => $now,
                ]);
            }
            foreach ($permissionIds as $level => $ids) {
                UserCompany::query()->whereIn('id', $ids)->update([
                    'permission_level' => $level,
                    'updated_at' => $now,
                ]);
            }
        });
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

    /**
     * 将租户侧角色同步到 user_companies.permission_level（权威写入在 company-service）。
     *
     * @return array{user_id: int, company_id: int, permission_level: string}
     *
     * @throws ValidationException
     */
    public function syncPermissionLevel(int $userId, int $companyId, string $permissionLevel): array
    {
        if ($userId <= 0 || $companyId <= 0) {
            ApiError::field('USER_ID_INVALID', 'user_id', 'users.user_id_invalid');
        }

        $level = $this->normalizeRequiredPermissionLevel($permissionLevel);

        /** @var UserCompany|null $membership */
        $membership = UserCompany::query()
            ->where('user_id', $userId)
            ->where('company_id', $companyId)
            ->first();

        if ($membership === null) {
            ApiError::field('USER_NOT_IN_COMPANY', 'company_id', 'users.not_in_company');
        }

        if ((string) $membership->permission_level !== $level) {
            $membership->forceFill(['permission_level' => $level])->save();
        }

        return [
            'user_id' => $userId,
            'company_id' => $companyId,
            'permission_level' => $level,
        ];
    }

    /**
     * @throws ValidationException
     */
    private function normalizeRequiredPermissionLevel(string $permissionLevel): string
    {
        $level = trim($permissionLevel);
        if (! AuthConstants::isValidPermissionLevel($level)) {
            ApiError::field('MEMBER_PERMISSION_INVALID', 'permission_level', 'users.permission_level_invalid');
        }

        return $level;
    }

    /**
     * @throws ValidationException
     */
    private function normalizeOptionalPermissionLevel(?string $permissionLevel): ?string
    {
        if ($permissionLevel === null) {
            return null;
        }

        $level = trim($permissionLevel);
        if ($level === '') {
            return null;
        }

        return $this->normalizeRequiredPermissionLevel($level);
    }
}
