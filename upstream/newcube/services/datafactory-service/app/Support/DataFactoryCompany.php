<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * 从网关透传的请求头解析企业/组织 ID，用于 df_flow_schedules / df_flow_runs 等表隔离。
 */
final class DataFactoryCompany
{
    public static function idFromRequest(Request $request): ?int
    {
        $fromAttr = $request->attributes->get('company_id');
        if (is_int($fromAttr) && $fromAttr > 0) {
            return $fromAttr;
        }

        $raw = trim((string) $request->headers->get('X-Company-Id', ''));
        if ($raw === '') {
            return null;
        }
        $n = (int) $raw;

        return $n > 0 ? $n : null;
    }

    public static function idOrFail(Request $request): int
    {
        $id = self::idFromRequest($request);
        if ($id !== null) {
            return $id;
        }

        abort(\Newcube\Nacos\Api\ApiError::json('MISSING_COMPANY_ID', 'api.missing_company_id', 400));
    }
}
