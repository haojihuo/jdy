<?php

namespace App\Domain\Companies;

use App\Models\Company;
use Illuminate\Database\Eloquent\Collection;

class CompanyInfoService
{
    /**
     * SQL-scoped company list. unrestricted is only for a verified platform super admin.
     *
     * @param  list<int>  $companyIds
     * @return Collection<int, Company>
     */
    public function listVisible(
        bool $unrestricted,
        array $companyIds,
        int $page,
        int $perPage,
        ?string $code,
        ?string $keyword,
        ?int $companyId,
    ): Collection {
        $page = max(1, $page);
        $perPage = max(1, min(100, $perPage));
        $companyIds = array_values(array_unique(array_filter(
            array_map(static fn ($id) => (int) $id, $companyIds),
            static fn (int $id) => $id > 0
        )));

        if (! $unrestricted) {
            if ($companyId !== null && $companyId > 0 && ! in_array($companyId, $companyIds, true)) {
                return new Collection();
            }
            if ($companyIds === []) {
                return new Collection();
            }
        }

        $query = Company::query()->orderByDesc('id');
        if (! $unrestricted) {
            $query->whereIn('id', $companyIds);
        }
        if ($companyId !== null && $companyId > 0) {
            $query->where('id', $companyId);
        }
        if (is_string($code) && $code !== '') {
            $query->where('code', $code);
        }
        if (is_string($keyword) && $keyword !== '') {
            $like = '%'.addcslashes($keyword, '%_\\').'%';
            $query->where(function ($inner) use ($like) {
                $inner->where('name', 'like', $like)
                    ->orWhere('code', 'like', $like);
            });
        }

        return $query->forPage($page, $perPage)->get();
    }

    public function getById(int $id): ?Company
    {
        return Company::query()->find($id);
    }

    public function create(array $data): Company
    {
        /** @var Company $company */
        $company = Company::query()->create($data);

        return $company->refresh();
    }

    public function update(Company $company, array $data): Company
    {
        $company->fill($data);
        $company->save();

        return $company->refresh();
    }

    public function delete(Company $company): bool
    {
        return (bool) $company->delete();
    }
}
