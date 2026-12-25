<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\ForwardsServiceAuthorization;
use App\Http\Controllers\Controller;
use App\Models\PlatformMenuTemplate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

/**
 * 员工菜单授权：catalog 读平台主库；其余透传 company-service。
 */
class MemberMenuGrantEngineController extends Controller
{
    use ForwardsServiceAuthorization;

    /**
     * GET /api/v1/member-menu-grants/catalog
     * 可授给员工的菜单（平台模板 assignable_to_employee=1）。
     */
    public function catalog(): JsonResponse
    {
        $items = PlatformMenuTemplate::query()
            ->where('status', 1)
            ->where('assignable_to_employee', 1)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get(['route_key', 'title', 'perm_key', 'domain', 'i18n_key', 'icon']);

        return response()->json([
            'items' => $items->map(static fn (PlatformMenuTemplate $row) => [
                'route_key' => (string) $row->route_key,
                'title' => (string) $row->title,
                'perm_key' => $row->perm_key !== null && $row->perm_key !== ''
                    ? (string) $row->perm_key
                    : null,
                'domain' => $row->domain !== null && $row->domain !== ''
                    ? (string) $row->domain
                    : null,
                'i18n_key' => $row->i18n_key,
                'icon' => $row->icon,
            ])->values()->all(),
        ]);
    }

    /**
     * 透传 /api/v1/member-menu-grants/{path} → company-service
     */
    public function proxy(Request $request, ?string $path = null): \Illuminate\Http\Response|\Illuminate\Http\JsonResponse
    {
        if (config('atomic.mode') !== 'remote') {
            return response()->json([
                'message' => 'Member menu grant API requires atomic.mode=remote.',
            ], 501);
        }

        $context = $this->authContext($request);
        if ($context['company_id'] <= 0 || $context['user_id'] <= 0) {
            return response()->json([
                'code' => 'MISSING_AUTH_CONTEXT',
                'message' => __('api.missing_auth_context'),
            ], 401);
        }

        $path = $path === null || $path === '' ? '' : '/'.trim($path, '/');
        $url = rtrim((string) config('atomic.company_url'), '/').'/api/v1/member-menu-grants'.$path;
        $qs = $request->getQueryString();
        if (is_string($qs) && $qs !== '') {
            $url .= '?'.$qs;
        }

        $headers = array_merge(
            $this->authorizationHeaders($request),
            $this->tenantContextHeaders($request),
            ['Accept' => 'application/json'],
        );

        $method = strtoupper($request->method());
        $client = Http::withHeaders($headers)->timeout(30)->acceptJson();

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

        return $out;
    }
}
