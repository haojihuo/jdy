<?php

namespace App\Domain\Companies;

use App\Models\CompanyFollowUp;
use App\Support\PlatformCompany;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Platform customer follow-up: portrait + follower name snapshots (JSON).
 */
class CompanyFollowUpService
{
    public function __construct(
        private readonly CompanyInfoService $companies,
    ) {}

    /**
     * @return array{
     *     company_id: int,
     *     customer_portrait: string,
     *     followers: list<array{id: string, name: string}>,
     *     updated_by_user_id: int|null,
     *     updated_at: string|null
     * }
     */
    public function get(int $companyId): array
    {
        $this->assertTargetCompany($companyId);

        /** @var CompanyFollowUp|null $row */
        $row = CompanyFollowUp::query()->where('company_id', $companyId)->first();

        return $this->toPayload($companyId, $row);
    }

    /**
     * Upsert follow-up for a company (full replace of followers snapshot).
     *
     * @param  array{
     *     customer_portrait?: string|null,
     *     followers?: list<array{id?: mixed, name?: mixed}>|null,
     *     updated_by_user_id?: int|null
     * }  $input
     * @return array{
     *     company_id: int,
     *     customer_portrait: string,
     *     followers: list<array{id: string, name: string}>,
     *     updated_by_user_id: int|null,
     *     updated_at: string|null
     * }
     */
    public function save(int $companyId, array $input): array
    {
        $this->assertTargetCompany($companyId);

        $portrait = isset($input['customer_portrait'])
            ? trim((string) $input['customer_portrait'])
            : '';
        $followers = $this->normalizeFollowers($input['followers'] ?? []);

        $updatedBy = isset($input['updated_by_user_id']) ? (int) $input['updated_by_user_id'] : null;
        if ($updatedBy !== null && $updatedBy <= 0) {
            $updatedBy = null;
        }

        /** @var CompanyFollowUp $row */
        $row = DB::transaction(function () use ($companyId, $portrait, $followers, $updatedBy): CompanyFollowUp {
            /** @var CompanyFollowUp $model */
            $model = CompanyFollowUp::query()->updateOrCreate(
                ['company_id' => $companyId],
                [
                    'customer_portrait' => $portrait !== '' ? $portrait : null,
                    'followers_json' => $followers,
                    'updated_by_user_id' => $updatedBy,
                ]
            );

            return $model->refresh();
        });

        return $this->toPayload($companyId, $row);
    }

    /**
     * Batch load follow-ups for customer list injection.
     *
     * @param  list<int>  $companyIds
     * @return array<int, array{customer_portrait: string|null, followers: list<array{id: string, name: string}>}>
     */
    public function byCompanyIds(array $companyIds): array
    {
        $ids = array_values(array_unique(array_filter(
            array_map(static fn ($id) => (int) $id, $companyIds),
            static fn (int $id) => $id > 0
        )));
        if ($ids === []) {
            return [];
        }

        $out = [];
        /** @var \Illuminate\Support\Collection<int, CompanyFollowUp> $rows */
        $rows = CompanyFollowUp::query()->whereIn('company_id', $ids)->get();
        foreach ($rows as $row) {
            $companyId = (int) $row->company_id;
            $portrait = $row->customer_portrait !== null ? trim((string) $row->customer_portrait) : '';
            $out[$companyId] = [
                'customer_portrait' => $portrait !== '' ? $portrait : null,
                'followers' => $this->normalizeFollowers($row->followers_json ?? []),
            ];
        }

        return $out;
    }

    private function assertTargetCompany(int $companyId): void
    {
        if ($companyId <= 0) {
            throw new InvalidArgumentException('company_id is required');
        }
        if (PlatformCompany::matches($companyId)) {
            throw new InvalidArgumentException('platform company cannot be followed up');
        }
        if ($this->companies->getById($companyId) === null) {
            throw new InvalidArgumentException('company not found');
        }
    }

    /**
     * @param  mixed  $raw
     * @return list<array{id: string, name: string}>
     */
    private function normalizeFollowers(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }

        $seen = [];
        $out = [];
        foreach ($raw as $item) {
            if (! is_array($item)) {
                continue;
            }
            $id = trim((string) ($item['id'] ?? ''));
            $name = trim((string) ($item['name'] ?? ''));
            if ($id === '' || $name === '') {
                continue;
            }
            if (isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            $out[] = ['id' => $id, 'name' => $name];
        }

        return $out;
    }

    /**
     * @return array{
     *     company_id: int,
     *     customer_portrait: string,
     *     followers: list<array{id: string, name: string}>,
     *     updated_by_user_id: int|null,
     *     updated_at: string|null
     * }
     */
    private function toPayload(int $companyId, ?CompanyFollowUp $row): array
    {
        if ($row === null) {
            return [
                'company_id' => $companyId,
                'customer_portrait' => '',
                'followers' => [],
                'updated_by_user_id' => null,
                'updated_at' => null,
            ];
        }

        $portrait = $row->customer_portrait !== null ? trim((string) $row->customer_portrait) : '';

        return [
            'company_id' => $companyId,
            'customer_portrait' => $portrait,
            'followers' => $this->normalizeFollowers($row->followers_json ?? []),
            'updated_by_user_id' => $row->updated_by_user_id !== null ? (int) $row->updated_by_user_id : null,
            'updated_at' => optional($row->updated_at)->toIso8601String(),
        ];
    }
}
