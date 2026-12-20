<?php

namespace App\LowCode\CompanysEngine;

use App\Models\Company;
use Illuminate\Database\Eloquent\Collection;

/**
 * 企业领域服务（local 模式）。
 * 负责企业主数据的查询、创建、更新与删除。
 */
class CompanyInfoService
{
    /**
     * 获取企业列表，支持按企业编码筛选。
     *
     * @return Collection<int, Company>
     */
    public function list(int $limit = 50, ?string $code = null): Collection
    {
        $limit = max(1, min(100, $limit));

        $q = Company::query()->orderByDesc('id')->limit($limit);

        if (is_string($code) && $code !== '') {
            $q->where('code', $code);
        }

        return $q->get();
    }

    /**
     * 按主键查询企业。
     */
    public function getById(int $id): ?Company
    {
        return Company::query()->find($id);
    }

    /**
     * 创建企业记录。
     */
    public function create(array $data): Company
    {
        /** @var Company $company */
        $company = Company::query()->create($data);

        return $company->refresh();
    }

    /**
     * 更新企业记录。
     */
    public function update(Company $company, array $data): Company
    {
        $company->fill($data);
        $company->save();

        return $company->refresh();
    }

    /**
     * 删除企业记录。
     */
    public function delete(Company $company): bool
    {
        return (bool) $company->delete();
    }
}
