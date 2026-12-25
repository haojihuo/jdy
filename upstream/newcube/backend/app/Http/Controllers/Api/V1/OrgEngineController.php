<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\ForwardsServiceAuthorization;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

/**
 * 内部组织网关：将 /api/v1/org/* 透传至 company-service。
 *
 * 依赖 {@see \App\Http\Middleware\AuthenticateWithUsersServiceToken} 与
 * {@see \App\Http\Middleware\EnsureTenantDatabaseReady}。
 */
class OrgEngineController extends Controller
{
    use ForwardsServiceAuthorization;

    public function proxy(Request $request, ?string $path = null): \Illuminate\Http\Response|\Illuminate\Http\JsonResponse
    {
        if (config('atomic.mode') !== 'remote') {
            return response()->json([
                'message' => "\u{7ec4}\u{7ec7}\u{63a5}\u{53e3}\u{4ec5}\u{5728}\u{8fdc}\u{7a0b}\u{6a21}\u{5f0f}\u{4e0b}\u{53ef}\u{7528}",
            ], 501);
        }

        $context = $this->authContext($request);
        if ($context['company_id'] <= 0 || $context['user_id'] <= 0) {
            return response()->json(['message' => "\u{7f3a}\u{5c11}\u{767b}\u{5f55}\u{4fe1}\u{606f}"], 401);
        }

        $path = $path === null || $path === '' ? '' : '/'.trim($path, '/');
        $url = rtrim((string) config('atomic.company_url'), '/').'/api/v1/org'.$path;
        $qs = $request->getQueryString();
        if (is_string($qs) && $qs !== '') {
            $url .= '?'.$qs;
        }

        $headers = array_merge(
            $this->authorizationHeaders($request),
            $this->tenantContextHeaders($request),
        );

        $method = strtoupper($request->method());
        $acceptsFile = $method === 'GET' && is_string($path) && (
            str_ends_with($path, '/export')
            || str_ends_with($path, '/import-template')
        );

        if (! $acceptsFile) {
            $headers['Accept'] = 'application/json';
        }

        $client = Http::withHeaders($headers)->timeout($this->resolveProxyTimeout($method, $path));
        if (! $acceptsFile) {
            $client = $client->acceptJson();
        }

        $response = match ($method) {
            'GET' => $client->get($url),
            'DELETE' => $client->delete($url),
            'POST' => $client->asJson()->post($url, $request->all()),
            'PUT' => $client->asJson()->put($url, $request->all()),
            'PATCH' => $client->asJson()->patch($url, $request->all()),
            default => $client->send($method, $url),
        };

        $out = response($response->body(), $response->status());
        $contentType = $response->header('Content-Type');
        if (is_string($contentType) && $contentType !== '') {
            $out->header('Content-Type', $contentType);
        }
        $disposition = $response->header('Content-Disposition');
        if (is_string($disposition) && $disposition !== '') {
            $out->header('Content-Disposition', $disposition);
        }

        return $out;
    }

    /**
     * 成员批量导入逐行调 users-service，耗时可能超过默认 60s。
     */
    private function resolveProxyTimeout(string $method, string $path): int
    {
        if ($method === 'POST' && $path === '/members/import') {
            return (int) config('atomic.org_import_timeout', 180);
        }

        return (int) config('atomic.org_proxy_timeout', 60);
    }
}
