<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * ?????????????????
 *
 * ?? AuthenticateWithUsersServiceToken ?? company_status
 * ?? request attributes?????? active ??????
 */
class EnsureCompanyActive
{
    public function handle(Request $request, Closure $next): Response
    {
        $status = $request->attributes->get('company_status', 'active');

        if ($status !== 'active') {
            return response()->json([
                'message' => "\u{8be5}\u{4f01}\u{4e1a}\u{5df2}\u{88ab}\u{5e73}\u{53f0}\u{6682}\u{505c}\u{670d}\u{52a1}\u{ff0c}\u{8bf7}\u{8054}\u{7cfb}\u{5e73}\u{53f0}\u{7ba1}\u{7406}\u{5458}\u{3002}",
                'error_code' => 'COMPANY_SUSPENDED',
            ], 403);
        }

        return $next($request);
    }
}
