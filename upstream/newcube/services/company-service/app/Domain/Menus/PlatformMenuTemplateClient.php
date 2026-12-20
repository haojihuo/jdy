<?php

namespace App\Domain\Menus;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * 从平台主库（backend / newcube）拉取 platform_menu_template。
 */
final class PlatformMenuTemplateClient
{
    /**
     * @return list<array{route_key: string, audience: string, status: int, menu_type?: string, ui_placement?: string}>
     */
    public function listActiveTemplates(): array
    {
        $items = $this->fetchRawItems();
        $out = [];
        foreach ($items as $item) {
            $routeKey = (string) ($item['route_key'] ?? '');
            if ($routeKey === '') {
                continue;
            }
            $out[] = [
                'route_key' => $routeKey,
                'audience' => (string) ($item['audience'] ?? 'all'),
                'status' => (int) ($item['status'] ?? 1),
                'menu_type' => (string) ($item['menu_type'] ?? 'sidebar'),
                'ui_placement' => (string) ($item['ui_placement'] ?? 'sidebar'),
            ];
        }

        return $out !== [] ? $out : PlatformMenuTemplateFallback::activeItems();
    }

    /**
     * 可授给员工的菜单项（assignable_to_employee=1）。
     *
     * @return list<array{route_key: string, title: string, perm_key: ?string, domain: ?string}>
     */
    public function listAssignableToEmployee(): array
    {
        $items = $this->fetchRawItems();
        if ($items === []) {
            return PlatformMenuTemplateFallback::assignableToEmployeeItems();
        }

        $out = [];
        foreach ($items as $item) {
            if ((int) ($item['assignable_to_employee'] ?? 0) !== 1) {
                continue;
            }
            $routeKey = (string) ($item['route_key'] ?? '');
            if ($routeKey === '') {
                continue;
            }
            $permKey = $item['perm_key'] ?? null;
            $domain = $item['domain'] ?? null;
            $out[] = [
                'route_key' => $routeKey,
                'title' => (string) ($item['title'] ?? $routeKey),
                'perm_key' => is_string($permKey) && $permKey !== '' ? $permKey : null,
                'domain' => is_string($domain) && $domain !== '' ? $domain : null,
            ];
        }

        return $out !== [] ? $out : PlatformMenuTemplateFallback::assignableToEmployeeItems();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function fetchRawItems(): array
    {
        $baseUrl = rtrim((string) config('services.platform.url', ''), '/');
        if ($baseUrl === '') {
            Log::warning('platform_menu_template.missing_platform_url_use_fallback');

            return [];
        }

        try {
            $response = Http::timeout((int) config('services.platform.timeout', 5))
                ->acceptJson()
                ->get($baseUrl.'/api/v1/internal/platform-menu-templates');
        } catch (\Throwable $e) {
            Log::warning('platform_menu_template.fetch_exception_use_fallback', [
                'error' => $e->getMessage(),
            ]);

            return [];
        }

        if (! $response->successful()) {
            Log::warning('platform_menu_template.fetch_failed_use_fallback', [
                'status' => $response->status(),
            ]);

            return [];
        }

        $payload = $response->json();
        $items = is_array($payload) ? ($payload['items'] ?? []) : [];
        if (! is_array($items) || $items === []) {
            return [];
        }

        $out = [];
        foreach ($items as $item) {
            if (is_array($item)) {
                $out[] = $item;
            }
        }

        return $out;
    }
}
