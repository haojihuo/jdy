<?php

namespace Tests\Modules\Referral;

use App\Modules\Referral\Binding\Ports\CentralPort;
use App\Modules\Referral\Binding\Ports\CentralUnavailable;

/** 中心只读库的内存假实现：users / companies / user_companies */
final class FakeCentral implements CentralPort
{
    /** @var array<int, array<string, mixed>> */
    public array $users = [];

    /** @var array<int, array<string, mixed>> */
    public array $companies = [];

    /** @var array<int, list<int>> user_id => company_ids */
    public array $members = [];

    public bool $down = false;

    public function addUser(int $id, string $createdAt, ?string $mobile = null, string $name = '张三'): void
    {
        $this->users[$id] = ['id' => $id, 'mobile' => $mobile ?? ('139'.str_pad((string) $id, 8, '0', STR_PAD_LEFT)), 'name' => $name, 'created_at' => $createdAt, 'status' => 1];
    }

    public function addCompany(int $id, int $creator, string $createdAt, string $name = '新企业'): void
    {
        $this->companies[$id] = ['id' => $id, 'name' => $name.$id, 'creator_user_id' => $creator, 'created_at' => $createdAt, 'status' => 'active'];
        $this->members[$creator][] = $id;
    }

    public function addMember(int $userId, int $companyId): void
    {
        $this->members[$userId][] = $companyId;
    }

    private function guard(): void
    {
        if ($this->down) {
            throw new CentralUnavailable('down');
        }
    }

    public function user(int $userId): ?array
    {
        $this->guard();

        return $this->users[$userId] ?? null;
    }

    public function users(array $userIds): array
    {
        $this->guard();

        return array_intersect_key($this->users, array_flip(array_map('intval', $userIds)));
    }

    public function company(int $companyId): ?array
    {
        $this->guard();

        return $this->companies[$companyId] ?? null;
    }

    public function companies(array $companyIds): array
    {
        $this->guard();

        return array_intersect_key($this->companies, array_flip(array_map('intval', $companyIds)));
    }

    public function companiesCreatedBy(int $userId): array
    {
        $this->guard();
        $out = [];
        foreach ($this->companies as $c) {
            if ((int) $c['creator_user_id'] === $userId) {
                $out[] = ['id' => (int) $c['id'], 'created_at' => $c['created_at']];
            }
        }
        usort($out, fn ($a, $b) => $a['id'] <=> $b['id']);

        return $out;
    }

    public function memberCompanyIds(int $userId): array
    {
        $this->guard();

        return array_values(array_unique($this->members[$userId] ?? []));
    }

    public function companyMemberUserIds(int $companyId): array
    {
        $this->guard();
        $out = [];
        foreach ($this->members as $uid => $cids) {
            if (in_array($companyId, $cids, true)) {
                $out[] = (int) $uid;
            }
        }

        return $out;
    }
}
