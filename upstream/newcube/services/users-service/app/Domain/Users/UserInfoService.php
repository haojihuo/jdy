<?php

namespace App\Domain\Users;

use App\Models\User;
use Illuminate\Database\Eloquent\Collection;

class UserInfoService
{
    /**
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

    public function getById(int $id): ?User
    {
        return User::query()->find($id);
    }

    public function getByEmail(string $email): ?User
    {
        return User::query()->where('email', $email)->first();
    }

    public function getByUsername(string $username): ?User
    {
        return User::query()->where('username', $username)->first();
    }

    /**
     * @return list<int>
     */
    public function listIdsByUsernameLike(string $keyword, int $limit = 100): array
    {
        $keyword = trim($keyword);
        if ($keyword === '') {
            return [];
        }

        $limit = max(1, min(100, $limit));
        $like = '%'.addcslashes($keyword, '%_\\').'%';

        return User::query()
            ->where('username', 'like', $like)
            ->orderByDesc('id')
            ->limit($limit)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();
    }

    public function create(array $data): User
    {
        /** @var User $user */
        $user = User::query()->create($data);

        return $user->refresh();
    }

    public function update(User $user, array $data): User
    {
        if (array_key_exists('password', $data) && ($data['password'] === null || $data['password'] === '')) {
            unset($data['password']);
        }

        $user->fill($data);
        $user->save();

        return $user->refresh();
    }

    public function delete(User $user): bool
    {
        return (bool) $user->delete();
    }
}

