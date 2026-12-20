<?php

namespace Tests\Modules\Coop\Fakes;

use App\Modules\Coop\Ports\PartnerPort;

/** 伙伴主体 / 身份的内存假实现（测试不依赖 A 的表结构细节） */
final class FakePartnerPort implements PartnerPort
{
    /** @var array<int, array> subject_id => subject */
    public array $subjects = [];

    /** @var array<int, list<array>> subject_id => memberships */
    public array $memberships = [];

    /** @var array<string, list<string>> "cid:uid" => roles */
    public array $staff = [];

    /** @var array<int, array<string, mixed>> subject_id => [key => value] */
    public array $ent = [];

    public array $flagCalls = [];

    public function addPartner(int $sid, int $companyId, array $caps = ['CAP_RECEIVE_COLLAB', 'CAP_OUTREACH_SEARCH', 'CAP_OUTREACH_POOL'], string $role = 'SERVICE_PROVIDER'): int
    {
        $mid = $sid * 10;
        $this->subjects[$sid] = ['id' => $sid, 'subject_type' => 'COMPANY', 'company_id' => $companyId, 'user_id' => null, 'name' => '伙伴'.$sid.'科技有限公司', 'status_summary' => 'ACTIVE', 'status' => 'ACTIVE'];
        $this->memberships[$sid] = [[
            'id' => $mid, 'subject_id' => $sid, 'role_type_code' => $role, 'plan_code' => 'STD', 'status' => 'ACTIVE', 'flags' => [],
            'expires_at' => null, 'activated_at' => now()->subDays(100)->toIso8601String(), 'capabilities' => $caps, 'effective_capabilities' => $caps,
        ]];

        return $mid;
    }

    public function subjectByCompany(int $companyId): ?array
    {
        foreach ($this->subjects as $s) {
            if ($s['company_id'] === $companyId) {
                return $s;
            }
        }

        return null;
    }

    public function subject(int $subjectId): ?array
    {
        return $this->subjects[$subjectId] ?? null;
    }

    public function memberships(int $subjectId): array
    {
        return $this->memberships[$subjectId] ?? [];
    }

    public function can(int $membershipId, string $capability): bool
    {
        foreach ($this->memberships as $list) {
            foreach ($list as $m) {
                if ($m['id'] === $membershipId) {
                    return in_array($capability, $m['effective_capabilities'], true);
                }
            }
        }

        return false;
    }

    public function pickMembership(int $subjectId, string $capability): ?int
    {
        $ids = array_values(array_map(fn ($m) => $m['id'], array_filter($this->memberships($subjectId), fn ($m) => in_array($capability, $m['effective_capabilities'], true))));

        return count($ids) === 1 ? $ids[0] : null;
    }

    public function staffRoles(int $companyId, int $userId): array
    {
        return $this->staff[$companyId.':'.$userId] ?? [];
    }

    public function entitlement(int $subjectId, string $key): int|bool|string|null
    {
        return $this->ent[$subjectId][$key] ?? null;
    }

    public function setFlag(int $membershipId, string $flag, bool $on, string $reason, ?int $operatorId = null): void
    {
        $this->flagCalls[] = [$membershipId, $flag, $on];
    }

    public function allSubjectIds(): array
    {
        return array_keys($this->subjects);
    }
}
