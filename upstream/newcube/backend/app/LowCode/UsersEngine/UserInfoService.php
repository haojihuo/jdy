<?php

namespace App\LowCode\UsersEngine;

use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Hash;

/**
 * 用户领域服务（local 模式）。
 * 封装用户查询与增删改，供网关控制器调用。
 */
class UserInfoService
{
    /**
     * 获取用户列表（按 id 倒序，限制返回数量）。
     *
     * @return Collection<int, User>
     */
    public function list(int $limit = 50): Collection
    {
        $limit = max(1, min(100, $limit));

        return User::query()
            ->orderByDesc('id')
            ->limit($limit)
            ->get();
    }

    /**
     * 按主键查询用户。
     */
    public function getById(int $id): ?User
    {
        return User::query()->find($id);
    }

    /**
     * 按邮箱查询单个用户。
     */
    public function getByEmail(string $email): ?User
    {
        return User::query()->where('email', $email)->first();
    }

    /**
     * 按用户名查询单个用户。
     */
    public function getByUsername(string $username): ?User
    {
        return User::query()->where('username', $username)->first();
    }

    /**
     * 创建用户并对密码进行哈希处理。
     */
    public function create(array $data): User
    {
        $data['password'] = Hash::make($data['password']);

        /** @var User $user */
        $user = User::query()->create($data);

        return $user->refresh();
    }

    /**
     * 更新用户信息；当传入密码时执行重新哈希。
     */
    public function update(User $user, array $data): User
    {
        if (array_key_exists('password', $data) && $data['password'] !== null) {
            $data['password'] = Hash::make($data['password']);
        } else {
            unset($data['password']);
        }

        $user->fill($data);
        $user->save();

        return $user->refresh();
    }

    /**
     * 删除用户。
     */
    public function delete(User $user): bool
    {
        return (bool) $user->delete();
    }
}

