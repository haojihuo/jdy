<?php

namespace App\Domain\Users;

use App\Models\User;
use App\Models\UserCompany;
use Illuminate\Support\Collection;

/**
 * 平台用户摘要：供 company-service 聚合手机号、微信绑定与成员状态。
 */
class UserPlatformProfileService
{
    /**
     * @return array{id: int, mobile: string|null, wechat_bound: bool, member_status: string|null}|null
     */
    public function lookupByMobile(string $mobile, ?int $companyId = null): ?array
    {
        $mobile = trim($mobile);
        if ($mobile === '') {
            return null;
        }

        /** @var User|null $user */
        $user = User::query()->where('mobile', $mobile)->first();
        if ($user === null) {
            return null;
        }

        return $this->toProfile($user, $companyId);
    }

    /**
     * @param  list<int>  $userIds
     * @return list<array{id: int, mobile: string|null, wechat_bound: bool, member_status: string|null}>
     */
    public function batchProfiles(array $userIds, ?int $companyId = null): array
    {
        $ids = array_values(array_unique(array_filter(
            array_map(static fn ($id) => (int) $id, $userIds),
            static fn (int $id) => $id > 0
        )));

        if ($ids === []) {
            return [];
        }

        /** @var Collection<int, User> $users */
        $users = User::query()
            ->whereIn('id', $ids)
            ->get()
            ->keyBy('id');

        $memberships = $this->membershipsByUserId($ids, $companyId);

        $items = [];
        foreach ($ids as $id) {
            $user = $users->get($id);
            if ($user === null) {
                continue;
            }
            $items[] = $this->toProfile($user, $companyId, $memberships, true);
        }

        return $items;
    }

    /**
     * @param  list<string>  $mobiles
     * @return array<string, array{id: int, mobile: string|null, wechat_bound: bool, member_status: string|null}>
     */
    public function lookupByMobiles(array $mobiles, ?int $companyId = null): array
    {
        $requested = [];
        foreach ($mobiles as $mobile) {
            $mobile = trim((string) $mobile);
            if ($mobile !== '') {
                $requested[$mobile] = $mobile;
            }
        }

        if ($requested === []) {
            return [];
        }

        /** @var Collection<int, User> $users */
        $users = User::query()
            ->whereIn('mobile', array_values($requested))
            ->get();

        $ids = $users->map(static fn (User $user) => (int) $user->id)->all();
        $memberships = $this->membershipsByUserId($ids, $companyId);

        $found = [];
        foreach ($users as $user) {
            if ($user->mobile === null || $user->mobile === '') {
                continue;
            }
            $found[(string) $user->mobile] = $this->toProfile($user, $companyId, $memberships, true);
        }

        return $found;
    }

    /**
     * @return list<int>
     */
    public function searchUserIdsByMobileKeyword(int $companyId, string $keyword, int $limit = 100): array
    {
        if ($companyId <= 0) {
            return [];
        }

        $digits = preg_replace('/\D+/', '', trim($keyword)) ?? '';
        if ($digits === '' || strlen($digits) < 3) {
            return [];
        }

        $limit = max(1, min(100, $limit));

        return User::query()
            ->select('users.id')
            ->join('user_companies', 'user_companies.user_id', '=', 'users.id')
            ->where('user_companies.company_id', $companyId)
            ->whereNotNull('users.mobile')
            ->where('users.mobile', 'like', '%'.$digits.'%')
            ->orderBy('users.id')
            ->limit($limit)
            ->pluck('users.id')
            ->map(static fn ($id) => (int) $id)
            ->values()
            ->all();
    }

    /**
     * @param  list<int>  $userIds
     * @return array<int, UserCompany>
     */
    private function membershipsByUserId(array $userIds, ?int $companyId): array
    {
        if ($companyId === null || $companyId <= 0 || $userIds === []) {
            return [];
        }

        return UserCompany::query()
            ->where('company_id', $companyId)
            ->whereIn('user_id', $userIds)
            ->get()
            ->keyBy('user_id')
            ->all();
    }

    /**
     * @param  array<int, UserCompany>  $memberships
     * @return array{id: int, mobile: string|null, wechat_bound: bool, member_status: string|null}
     */
    private function toProfile(User $user, ?int $companyId, array $memberships = [], bool $membershipsLoaded = false): array
    {
        $memberStatus = null;
        if ($companyId !== null && $companyId > 0) {
            if ($membershipsLoaded || $memberships !== []) {
                $membership = $memberships[$user->id] ?? null;
            } else {
                $membership = UserCompany::query()
                    ->where('user_id', $user->id)
                    ->where('company_id', $companyId)
                    ->first();
            }

            if ($membership !== null) {
                $memberStatus = (string) $membership->member_status;
            }
        }

        return [
            'id' => (int) $user->id,
            'mobile' => $user->mobile !== null ? (string) $user->mobile : null,
            'wechat_bound' => is_string($user->wechat_unionid) && $user->wechat_unionid !== ''
                || is_string($user->wechat_openid) && $user->wechat_openid !== '',
            'member_status' => $memberStatus,
        ];
    }
}
