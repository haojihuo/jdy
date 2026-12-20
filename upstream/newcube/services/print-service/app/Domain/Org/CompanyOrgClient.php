<?php

namespace App\Domain\Org;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * 读取企业组织显示名称，供后续服务端打印渲染使用。
 */
class CompanyOrgClient
{
    private const MEMBER_PAGE_SIZE = 100;

    private const MAX_MEMBER_PAGES = 20;

    /**
     * @param  list<int|string>  $userIds
     * @return array<string, string>
     */
    public function memberNameMap(int $companyId, array $userIds, ?string $authorization = null): array
    {
        $wantedIds = $this->normalizeIds($userIds);
        if ($companyId <= 0 || $wantedIds === []) {
            return [];
        }

        $wanted = array_fill_keys($wantedIds, true);
        $names = [];

        try {
            for ($page = 1; $page <= self::MAX_MEMBER_PAGES; $page++) {
                $response = Http::withHeaders($this->headers($companyId, $authorization))
                    ->timeout(10)
                    ->get($this->baseUrl().'/api/v1/org/members', [
                        'page' => $page,
                        'page_size' => self::MEMBER_PAGE_SIZE,
                    ]);

                if (! $response->ok()) {
                    Log::warning('print-service organization member request failed', [
                        'company_id' => $companyId,
                        'status' => $response->status(),
                    ]);

                    break;
                }

                $items = $response->json('items');
                if (! is_array($items)) {
                    break;
                }

                foreach ($items as $member) {
                    if (! is_array($member)) {
                        continue;
                    }

                    $userId = trim((string) ($member['user_id'] ?? ''));
                    if ($userId === '' || ! isset($wanted[$userId])) {
                        continue;
                    }

                    $names[$userId] = (string) ($member['display_name'] ?? '');
                }

                if (count($names) === count($wanted) || count($items) < self::MEMBER_PAGE_SIZE) {
                    break;
                }
            }
        } catch (\Throwable $exception) {
            Log::warning('print-service failed to read organization members', [
                'company_id' => $companyId,
                'error' => $exception->getMessage(),
            ]);
        }

        return $names;
    }

    /**
     * @param  list<int|string>  $departmentIds
     * @return array<string, string>
     */
    public function departmentNameMap(int $companyId, array $departmentIds, ?string $authorization = null): array
    {
        $wantedIds = $this->normalizeIds($departmentIds);
        if ($companyId <= 0 || $wantedIds === []) {
            return [];
        }

        try {
            $response = Http::withHeaders($this->headers($companyId, $authorization))
                ->timeout(10)
                ->get($this->baseUrl().'/api/v1/org/depts/tree');
        } catch (\Throwable $exception) {
            Log::warning('print-service failed to read organization departments', [
                'company_id' => $companyId,
                'error' => $exception->getMessage(),
            ]);

            return [];
        }

        if (! $response->ok()) {
            Log::warning('print-service organization department request failed', [
                'company_id' => $companyId,
                'status' => $response->status(),
            ]);

            return [];
        }

        $items = $response->json('items');
        if (! is_array($items)) {
            return [];
        }

        return $this->flattenDepartmentTree($items, array_fill_keys($wantedIds, true));
    }

    /**
     * @param  list<int|string>  $ids
     * @return list<string>
     */
    private function normalizeIds(array $ids): array
    {
        $normalized = [];
        foreach ($ids as $id) {
            $value = trim((string) $id);
            if ($value !== '') {
                $normalized[$value] = true;
            }
        }

        return array_keys($normalized);
    }

    /**
     * @param  array<int, mixed>  $nodes
     * @param  array<string, true>  $wantedIds
     * @return array<string, string>
     */
    private function flattenDepartmentTree(array $nodes, array $wantedIds): array
    {
        $names = [];

        foreach ($nodes as $node) {
            if (! is_array($node)) {
                continue;
            }

            $id = trim((string) ($node['id'] ?? ''));
            if ($id !== '' && isset($wantedIds[$id])) {
                $names[$id] = (string) ($node['name'] ?? '');
            }

            $children = $node['children'] ?? [];
            if (is_array($children)) {
                $names += $this->flattenDepartmentTree($children, $wantedIds);
            }
        }

        return $names;
    }

    /**
     * @return array<string, string>
     */
    private function headers(int $companyId, ?string $authorization): array
    {
        $headers = [
            'Accept' => 'application/json',
            'X-Company-Id' => (string) $companyId,
        ];

        if (is_string($authorization) && trim($authorization) !== '') {
            $headers['Authorization'] = $authorization;
        }

        return $headers;
    }

    private function baseUrl(): string
    {
        return rtrim((string) config('services.company.url', 'http://company-nginx'), '/');
    }
}
