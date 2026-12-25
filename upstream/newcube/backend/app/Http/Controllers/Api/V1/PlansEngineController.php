<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Menus\MenuAssemblyService;
use App\Http\Controllers\Controller;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * 套餐配置网关控制器：转发至 rules-service（套餐表落在 newcube_rules）。
 *
 * 套餐为平台级配置、不分租户，因此不经过租户库中间件；仅在 remote 模式下做 HTTP 透传，
 * 套餐无 local LowCode 实现，故 local 模式返回 501。
 */
class PlansEngineController extends Controller
{
    public function __construct(
        private readonly MenuAssemblyService $menus,
    ) {}

    /**
     * Forward GET /api/v1/plans (query passthrough: status, confirmed, compact, limit).
     * Customer-manage tabs: status=1&confirmed=1&compact=1&limit=200
     *
     * Always returns a JSON array on success (never {} / null), so the admin UI can .filter safely.
     */
    public function index(Request $request): JsonResponse
    {
        return $this->forward($request, 'get', '/api/v1/plans', $request->query(), expectList: true);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        return $this->forward($request, 'get', '/api/v1/plans/'.$id);
    }

    public function store(Request $request): JsonResponse
    {
        return $this->forward($request, 'post', '/api/v1/plans', $request->all());
    }

    public function update(Request $request, int $id): JsonResponse
    {
        return $this->forward($request, 'put', '/api/v1/plans/'.$id, $request->all());
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        return $this->forward($request, 'delete', '/api/v1/plans/'.$id);
    }

    /**
     * 统一转发到 rules-service 的套餐接口，原样回传状态码与响应体。
     *
     * @param  string  $method  HTTP 方法（get/post/put/delete）
     * @param  string  $path    rules-service 上的路径
     * @param  array<string, mixed>  $payload  query（GET）或 body（POST/PUT）
     */
    private function forward(Request $request, string $method, string $path, array $payload = [], bool $expectList = false): JsonResponse
    {
        $companyId = (int) $request->attributes->get('company_id', 0);
        $userId = (int) $request->attributes->get('user_id', 0);
        if (! $this->menus->isCurrentCompanySuperAdmin($companyId, $userId)) {
            return response()->json([
                'message' => '无权访问套餐配置',
            ], 403);
        }
        // jdy2: plan write second check —— 套餐是全平台共用的，增删改再查一次是不是平台企业（第一道在 RestrictPlatformPlanWrites）
        if (strtolower($method) !== 'get' && ($platform = \App\Support\Jdy2\GatewayIdentity::isPlatformCompany($companyId, $userId)) !== true) {
            return response()->json($platform === null
                ? ['code' => 'PLAN_GUARD_UNAVAILABLE', 'message' => '套餐服务暂不可用，请稍后重试']
                : ['code' => 'PLATFORM_ONLY', 'message' => '套餐配置仅平台管理员可操作'], $platform === null ? 503 : 403);
        }

        if (config('atomic.mode') !== 'remote') {
            return response()->json([
                'message' => 'Plans API requires atomic.mode=remote.',
            ], 501);
        }

        $base = rtrim((string) config('atomic.rules_url'), '/');
        if ($base === '') {
            return response()->json([
                'message' => '未配置套餐服务地址（ATOMIC_RULES_URL）',
            ], 503);
        }

        $url = $base.$path;

        try {
            $http = Http::timeout(20)->acceptJson();
            $r = match (strtolower($method)) {
                'get' => $http->get($url, $payload),
                'post' => $http->post($url, $payload),
                'put' => $http->put($url, $payload),
                'delete' => $http->delete($url, $payload),
                default => throw new \InvalidArgumentException('Unsupported HTTP method: '.$method),
            };
        } catch (ConnectionException $e) {
            Log::warning('plans_gateway.rules_unreachable', [
                'url' => $url,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'message' => '无法连接套餐服务，请稍后重试',
            ], 503);
        } catch (\Throwable $e) {
            Log::warning('plans_gateway.rules_exception', [
                'url' => $url,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'message' => '无法获取套餐配置，请稍后重试',
            ], 503);
        }

        $raw = trim((string) $r->body());
        $body = $r->json();

        if ($expectList) {
            return $this->respondPlanList($r->status(), $raw, $body, $url);
        }

        if ($body === null && $raw !== '' && $raw !== 'null') {
            Log::warning('plans_gateway.invalid_json', [
                'url' => $url,
                'status' => $r->status(),
                'body_preview' => mb_substr($raw, 0, 200),
            ]);

            return response()->json([
                'message' => '套餐服务返回无法解析',
            ], 502);
        }

        return response()->json($body, $r->status());
    }

    /**
     * Ensure GET /plans always yields a JSON array for the admin UI.
     *
     * Note: json_decode('{}', true) === [] in PHP, so empty object must be detected via raw body.
     *
     * @param  mixed  $body
     */
    private function respondPlanList(int $status, string $raw, mixed $body, string $url): JsonResponse
    {
        if ($status < 200 || $status >= 300) {
            if (is_array($body) && ! array_is_list($body) && isset($body['message'])) {
                return response()->json($body, $status >= 400 ? $status : 502);
            }

            return response()->json([
                'message' => '无法获取套餐列表，请稍后重试',
            ], $status >= 400 ? $status : 502);
        }

        // Empty / null / {} → treat as empty list. Some proxies encode empty list as {}.
        if ($raw === '{}' || $raw === 'null' || $raw === '') {
            Log::warning('plans_gateway.plans_list_empty_object_normalized', [
                'url' => $url,
                'status' => $status,
                'body' => $raw,
            ]);

            return response()->json([], 200);
        }

        // Unwrap common envelopes: { data: [...] } / { items: [...] } / { list: [...] }
        if (is_array($body) && ! array_is_list($body)) {
            foreach (['data', 'items', 'list', 'plans'] as $key) {
                if (isset($body[$key]) && is_array($body[$key]) && array_is_list($body[$key])) {
                    return response()->json(array_values($body[$key]), 200);
                }
            }

            if (isset($body['message']) && is_string($body['message']) && $body['message'] !== '') {
                return response()->json($body, 502);
            }

            Log::warning('plans_gateway.plans_list_not_array', [
                'url' => $url,
                'status' => $status,
                'body_preview' => mb_substr($raw, 0, 200),
            ]);

            return response()->json([
                'message' => '套餐服务返回格式异常，请检查 rules-service 与 ATOMIC_RULES_URL',
            ], 502);
        }

        if (! is_array($body) || ! array_is_list($body)) {
            Log::warning('plans_gateway.plans_list_not_array', [
                'url' => $url,
                'status' => $status,
                'body_preview' => mb_substr($raw, 0, 200),
            ]);

            return response()->json([
                'message' => '套餐服务返回格式异常，请检查 rules-service 与 ATOMIC_RULES_URL',
            ], 502);
        }

        return response()->json(array_values($body), 200);
    }
}
