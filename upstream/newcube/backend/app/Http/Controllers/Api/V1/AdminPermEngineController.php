<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Menus\MenuAssemblyService;
use App\Http\Controllers\Concerns\ForwardsServiceAuthorization;
use App\Http\Controllers\Controller;
use App\Models\PlatformMenuTemplate;
use App\Models\PlatformPermDomain;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

/**
 * 管理员权限：domains/catalog 读平台主库；其余透传 company-service。
 */
class AdminPermEngineController extends Controller
{
    use ForwardsServiceAuthorization;

    public function __construct(
        private readonly MenuAssemblyService $menus,
    ) {}

    /**
     * GET /api/v1/admin-perm/domains
     */
    public function domains(Request $request): JsonResponse
    {
        $denied = $this->denyUnlessSuperAdmin($request);
        if ($denied !== null) {
            return $denied;
        }

        $items = PlatformPermDomain::query()
            ->where('status', 1)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get(['domain_key', 'name', 'icon', 'sort_order', 'status']);

        return response()->json([
            'items' => $items->map(static fn (PlatformPermDomain $row) => [
                'domain_key' => (string) $row->domain_key,
                'name' => (string) $row->name,
                'icon' => $row->icon,
                'sort_order' => (int) $row->sort_order,
            ])->values()->all(),
        ]);
    }

    /**
     * GET /api/v1/admin-perm/catalog?domain=cloud|basic
     */
    public function catalog(Request $request): JsonResponse
    {
        $denied = $this->denyUnlessSuperAdmin($request);
        if ($denied !== null) {
            return $denied;
        }

        $domain = (string) $request->query('domain', '');
        if (! in_array($domain, ['cloud', 'basic'], true)) {
            return response()->json(['message' => 'invalid domain'], 422);
        }

        $items = PlatformMenuTemplate::query()
            ->where('status', 1)
            ->where('domain', $domain)
            ->whereNotNull('perm_key')
            ->where('perm_key', '!=', '')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get([
                'perm_key',
                'route_key',
                'title',
                'domain',
                'visibility_rule',
                'ui_placement',
                'i18n_key',
            ]);

        $payload = $items->map(static fn (PlatformMenuTemplate $row) => [
            'perm_key' => (string) $row->perm_key,
            'route_key' => (string) $row->route_key,
            'title' => (string) $row->title,
            'domain' => (string) $row->domain,
            'visibility_rule' => (string) $row->visibility_rule,
            'ui_placement' => (string) $row->ui_placement,
            'i18n_key' => $row->i18n_key,
        ])->values()->all();

        // 基础设置：表单设计器「选择系统」为范围项，不在菜单模板
        if ($domain === 'basic') {
            array_unshift($payload, [
                'perm_key' => 'formDesignerSystem',
                'route_key' => null,
                'title' => '选择系统',
                'domain' => 'basic',
                'visibility_rule' => null,
                'ui_placement' => null,
                'i18n_key' => null,
                'kind' => 'build_scope',
            ]);
        }

        return response()->json(['items' => $payload]);
    }

    /**
     * 透传 /api/v1/admin-perm/{path} → company-service
     */
    public function proxy(Request $request, ?string $path = null): \Symfony\Component\HttpFoundation\Response
    {
        if (config('atomic.mode') !== 'remote') {
            return response()->json([
                'message' => 'Admin perm API requires atomic.mode=remote.',
            ], 501);
        }

        $context = $this->authContext($request);
        if ($context['company_id'] <= 0 || $context['user_id'] <= 0) {
            return response()->json([
                'code' => 'MISSING_AUTH_CONTEXT',
                'message' => __('api.missing_auth_context'),
            ], 401);
        }

        $denied = $this->denyUnlessSuperAdmin($request);
        if ($denied !== null) {
            return $denied;
        }

        $path = $path === null || $path === '' ? '' : '/'.trim($path, '/');
        $url = rtrim((string) config('atomic.company_url'), '/').'/api/v1/admin-perm'.$path;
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

    /**
     * 管理员权限配置只允许当前企业的超级管理员。
     */
    private function denyUnlessSuperAdmin(Request $request): ?JsonResponse
    {
        $context = $this->authContext($request);
        if ($this->menus->isCurrentCompanySuperAdmin($context['company_id'], $context['user_id'])) {
            return null;
        }

        return response()->json([
            'message' => '无权访问管理员权限配置',
        ], 403);
    }
}
