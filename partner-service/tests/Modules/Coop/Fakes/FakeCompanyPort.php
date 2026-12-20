<?php

namespace Tests\Modules\Coop\Fakes;

use App\Modules\Coop\Ports\CompanyPort;

final class FakeCompanyPort implements CompanyPort
{
    /** @var array<int, array> */
    public array $rows = [];

    public function add(int $id, string $name, ?string $mobile = null, string $registeredAt = '2026-12-01 09:00:00'): void
    {
        $this->rows[$id] = ['id' => $id, 'name' => $name, 'contact' => null, 'contact_name' => '张三', 'contact_mobile' => $mobile, 'address' => '浙江省杭州市西湖区某路 1 号',
            'registered_at' => $registeredAt, 'status' => 'active'];
    }

    public function newCompaniesAfter(int $afterId, string $since, int $limit = 200): array
    {
        return array_values(array_filter($this->rows, fn ($r) => $r['id'] > $afterId && $r['registered_at'] >= $since));
    }

    public function companies(array $ids): array
    {
        return array_intersect_key($this->rows, array_flip($ids));
    }

    public function searchIds(string $keyword, int $limit = 500): array
    {
        return array_keys(array_filter($this->rows, fn ($r) => str_contains($r['name'], $keyword)));
    }

    public function recentActiveIds(int $limit = 500): array
    {
        return array_keys($this->rows);
    }
}
