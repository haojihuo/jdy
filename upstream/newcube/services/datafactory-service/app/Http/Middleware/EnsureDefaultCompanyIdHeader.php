<?php

namespace App\Http\Middleware;

use App\Services\Tenant\TenantDataPlane;
use Closure;
use Illuminate\Http\Request;
use Newcube\Nacos\Api\ApiError;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class EnsureDefaultCompanyIdHeader
{
    public function __construct(
        private readonly TenantDataPlane $dataPlane,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $current = trim((string) $request->headers->get('X-Company-Id', ''));
        if ($current === '' || (int) $current < 1) {
            try {
                $this->dataPlane->configureForCompany(null);
            } catch (Throwable) {
                // configureForCompany(null) clears tenant_mysql before throwing.
            }

            return ApiError::json('MISSING_COMPANY_ID', 'api.missing_company_id', 400);
        }

        return $next($request);
    }
}

