<?php

namespace App\Http\Middleware;

use App\Services\Tenant\TenantDataPlane;
use App\Support\DataFactoryCompany;
use Closure;
use Illuminate\Http\Request;
use Newcube\Nacos\Api\ApiError;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * 解析 X-Company-Id，写入 request attributes，并按需配置 tenant_mysql 连接。
 */
class ConfigureTenantDataPlane
{
    public function __construct(
        private readonly TenantDataPlane $dataPlane,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $companyId = DataFactoryCompany::idFromRequest($request);
        if ($companyId === null) {
            try {
                $this->dataPlane->configureForCompany(null);
            } catch (Throwable) {
                // Tenant connection is cleared before the exception.
            }

            return ApiError::json('MISSING_COMPANY_ID', 'api.missing_company_id', 400);
        }

        $request->attributes->set('company_id', $companyId);
        $this->dataPlane->configureForCompany($companyId);

        return $next($request);
    }
}
