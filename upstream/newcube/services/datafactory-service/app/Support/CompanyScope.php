<?php

namespace App\Support;

use App\Models\DfDataSource;
use App\Models\DfFlow;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Newcube\Nacos\Api\ApiError;

/**
 * 控制面查询按 company_id + app_id 隔离。company_id 无效时拒绝，不执行查询。
 */
final class CompanyScope
{
    /**
     * @param  Builder<\Illuminate\Database\Eloquent\Model>  $query
     */
    public static function applyCompany(Builder $query, ?int $companyId, string $column = 'company_id'): void
    {
        self::assertCompanyId($companyId);
        $query->where($column, $companyId);
    }

    public static function findFlow(int $appId, int $flowId, ?int $companyId): ?DfFlow
    {
        self::assertCompanyId($companyId);
        $q = DfFlow::query()->where('id', $flowId)->where('app_id', $appId);
        self::applyCompany($q, $companyId);

        return $q->first();
    }

    public static function findFlowOrFail(int $appId, int $flowId, ?int $companyId): DfFlow
    {
        $flow = self::findFlow($appId, $flowId, $companyId);
        if (! $flow) {
            throw (new ModelNotFoundException)->setModel(DfFlow::class, [$flowId]);
        }

        return $flow;
    }

    public static function flowExists(int $appId, int $flowId, ?int $companyId): bool
    {
        return self::findFlow($appId, $flowId, $companyId) !== null;
    }

    public static function findDataSource(int $appId, string $sourceCode, ?int $companyId): ?DfDataSource
    {
        self::assertCompanyId($companyId);
        $code = trim($sourceCode);
        if ($code === '') {
            return null;
        }
        $q = DfDataSource::query()->where('app_id', $appId)->where('source_code', $code);
        self::applyCompany($q, $companyId);

        return $q->first();
    }

    private static function assertCompanyId(?int $companyId): void
    {
        if ($companyId === null || $companyId < 1) {
            abort(ApiError::json('MISSING_COMPANY_ID', 'api.missing_company_id', 400));
        }
    }

    public static function findDataSourceOrFail(int $appId, string $sourceCode, ?int $companyId): DfDataSource
    {
        $source = self::findDataSource($appId, $sourceCode, $companyId);
        if (! $source) {
            throw (new ModelNotFoundException)->setModel(DfDataSource::class, [$sourceCode]);
        }

        return $source;
    }
}
