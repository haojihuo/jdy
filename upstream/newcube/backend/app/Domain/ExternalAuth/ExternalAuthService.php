<?php

namespace App\Domain\ExternalAuth;

use App\Domain\Menus\MenuAssemblyService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * 为 iframe 和独立部署的外部系统提供统一的登录上下文与应用入口权限判断。
 *
 * 该服务不创建新 Token、不调用登录接口，也不撤销津点云当前 Token；
 * 它只复用当前 Bearer 对应的用户、企业和现有菜单权限。
 */
class ExternalAuthService
{
    public function __construct(private readonly MenuAssemblyService $menuAssemblyService)
    {
    }

    /**
     * 校验当前 Bearer，并解析出外部系统需要的登录身份。
     *
     * 无效 Token、401、403，以及正文含 Unauthenticated 的响应，统一按 401 返回。
     *
     * @return array{
     *   ok: true,
     *   user_id: int,
     *   company_id: int,
     *   username: string,
     *   company_name: string,
     *   company_status: string
     * }|array{ok: false, status: int, body: array<string, mixed>}
     */
    public function authenticate(?string $authorization): array
    {
        if (config('atomic.mode') !== 'remote') {
            return [
                'ok' => false,
                'status' => 501,
                'body' => ['message' => "\u{8ba4}\u{8bc1}\u{4ec5}\u{5728}\u{8fdc}\u{7a0b}\u{6a21}\u{5f0f}\u{4e0b}\u{53ef}\u{7528}\uff0c\u{8bf7}\u{8bbe}\u{7f6e} ATOMIC_MODE=remote\u{3002}"],
            ];
        }

        $authorization = trim((string) $authorization);
        if ($authorization === '' || ! str_starts_with($authorization, 'Bearer ')) {
            return [
                'ok' => false,
                'status' => 401,
                'body' => ['message' => "\u{7f3a}\u{5c11}\u{6216}\u{65e0}\u{6548}\u{7684}\u{767b}\u{5f55}\u{51ed}\u{8bc1}"],
            ];
        }

        $usersUrl = rtrim((string) config('atomic.users_url'), '/');
        if ($usersUrl === '') {
            return [
                'ok' => false,
                'status' => 502,
                'body' => ['message' => "\u{8ba4}\u{8bc1}\u{670d}\u{52a1}\u{6682}\u{65f6}\u{4e0d}\u{53ef}\u{7528}"],
            ];
        }

        try {
            $response = Http::acceptJson()
                ->timeout(15)
                ->withHeaders(['Authorization' => $authorization])
                ->get($usersUrl.'/api/v1/auth/me');
        } catch (\Throwable $e) {
            Log::warning('external_auth.me_failed', ['error' => $e->getMessage()]);

            return [
                'ok' => false,
                'status' => 502,
                'body' => ['message' => "\u{8ba4}\u{8bc1}\u{670d}\u{52a1}\u{6682}\u{65f6}\u{4e0d}\u{53ef}\u{7528}"],
            ];
        }

        $status = $response->status();
        $body = $response->json();
        if ($this->isUnauthenticatedPayload($status, $body)) {
            return [
                'ok' => false,
                'status' => 401,
                'body' => $this->unauthenticatedBody($body),
            ];
        }

        if ($status !== 200 || ! is_array($body)) {
            return [
                'ok' => false,
                'status' => 502,
                'body' => ['message' => "\u{8ba4}\u{8bc1}\u{4fe1}\u{606f}\u{8fd4}\u{56de}\u{5f02}\u{5e38}"],
            ];
        }

        $userId = (int) ($body['user_id'] ?? 0);
        $companyId = isset($body['company_id']) ? (int) $body['company_id'] : 0;
        if ($userId <= 0 || $companyId <= 0) {
            return [
                'ok' => false,
                'status' => 401,
                'body' => ['message' => "\u{672a}\u{767b}\u{5f55}"],
            ];
        }

        $companyStatus = isset($body['company_status']) ? (string) $body['company_status'] : 'active';
        if ($companyStatus !== 'active') {
            return [
                'ok' => false,
                'status' => 403,
                'body' => [
                    'message' => '该企业已被平台暂停服务，请联系平台管理员。',
                    'error_code' => 'COMPANY_SUSPENDED',
                ],
            ];
        }

        return [
            'ok' => true,
            'user_id' => $userId,
            'company_id' => $companyId,
            'username' => trim((string) ($body['username'] ?? '')),
            'company_name' => trim((string) ($body['company_name'] ?? '')),
            'company_status' => $companyStatus,
        ];
    }

    /**
     * 根据应用编码返回当前用户能否进入该外部系统。
     *
     * @return array{app_code: string, route_key: string, permission_key: string, allowed: bool}|null
     */
    public function resolve(string $appCode, int $companyId, int $userId): ?array
    {
        $app = config('external-auth.apps.'.$appCode);
        if (! is_array($app)) {
            return null;
        }

        $routeKey = trim((string) ($app['route_key'] ?? ''));
        $permissionKey = trim((string) ($app['permission_key'] ?? ''));
        if ($routeKey === '' || $companyId <= 0 || $userId <= 0) {
            return null;
        }

        $menus = $this->menuAssemblyService->assembleForCompany($companyId, $userId);

        return [
            'app_code' => $appCode,
            'route_key' => $routeKey,
            'permission_key' => $permissionKey,
            'allowed' => $this->containsRoute($menus, $routeKey),
        ];
    }

    private function isUnauthenticatedPayload(int $status, mixed $body): bool
    {
        if ($status === 200) {
            return false;
        }

        if ($status === 401 || $status === 403) {
            return true;
        }

        $message = is_array($body) ? (string) ($body['message'] ?? '') : '';
        $normalized = strtolower($message);

        return str_contains($normalized, 'unauthenticated')
            || str_contains($message, "\u{672a}\u{767b}\u{5f55}");
    }

    /**
     * @return array<string, mixed>
     */
    private function unauthenticatedBody(mixed $body): array
    {
        if (is_array($body) && isset($body['message']) && is_string($body['message']) && $body['message'] !== '') {
            return ['message' => $body['message']];
        }

        return ['message' => "\u{672a}\u{767b}\u{5f55}"];
    }

    /**
     * 菜单树是嵌套结构，统一递归查找应用对应的 route_key。
     *
     * @param  list<array<string, mixed>>  $menus
     */
    private function containsRoute(array $menus, string $routeKey): bool
    {
        foreach ($menus as $menu) {
            if (($menu['routeKey'] ?? null) === $routeKey) {
                return true;
            }

            $children = $menu['children'] ?? [];
            if (is_array($children) && $this->containsRoute($children, $routeKey)) {
                return true;
            }
        }

        return false;
    }
}
