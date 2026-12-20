<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * 把 AI 托管的系统从「CUBE 系统设置」的可搭建列表里拿掉（overlay 新增文件，由 AiBridgeServiceProvider 挂到 api 组）。
 *
 * AI 生成的系统不允许手工搭建，只能回到「AI 系统设置」里改。只过滤 GET /api/v1/system-apps/designable 的响应，
 * 运行态列表（/system-apps/accessible）、菜单、表单渲染一概不碰。
 *
 * 托管清单来自 ai-service 的内部接口（带内部令牌），每企业缓存 20 秒；ai-service 不可达时不过滤，宁可多显示也不误伤。
 */
class HideAiManagedSystemApps
{
    private const PATHS = ['api/v1/system-apps/designable'];

    private const TTL = 20;

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (! $request->isMethod('GET') || ! in_array($request->path(), self::PATHS, true)) {
            return $response;
        }

        if (! $response instanceof JsonResponse || $response->getStatusCode() !== 200) {
            return $response;
        }

        $companyId = (int) $request->attributes->get('company_id', 0);
        if ($companyId <= 0) {
            return $response;
        }

        $hidden = $this->managedIds($companyId);
        if ($hidden === []) {
            return $response;
        }

        $data = $response->getData(true);
        $keep = static fn ($item): bool => ! (is_array($item) && in_array((int) ($item['id'] ?? 0), $hidden, true));

        if (is_array($data) && array_is_list($data)) {
            $response->setData(array_values(array_filter($data, $keep)));
        } elseif (is_array($data) && isset($data['data']) && is_array($data['data']) && array_is_list($data['data'])) {
            $data['data'] = array_values(array_filter($data['data'], $keep));
            $response->setData($data);
        }

        return $response;
    }

    /** @return list<int> */
    private function managedIds(int $companyId): array
    {
        return Cache::remember("ai_bridge:managed_ids:{$companyId}", self::TTL, function () use ($companyId): array {
            $base = rtrim((string) config('atomic.ai_url'), '/');
            $token = (string) config('atomic.ai_internal_token');
            if ($base === '' || $token === '') {
                return [];
            }

            try {
                $r = Http::timeout(3)
                    ->acceptJson()
                    ->withHeaders(['X-Company-Id' => (string) $companyId, 'X-Ai-Internal-Token' => $token])
                    ->get($base.'/api/v1/ai/internal/managed-system-ids');

                $ids = $r->successful() ? $r->json('data') : null;

                return is_array($ids) ? array_values(array_map('intval', $ids)) : [];
            } catch (Throwable $e) {
                Log::warning('ai_bridge.managed_ids_failed', ['company_id' => $companyId, 'error' => $e->getMessage()]);

                return [];
            }
        });
    }
}
