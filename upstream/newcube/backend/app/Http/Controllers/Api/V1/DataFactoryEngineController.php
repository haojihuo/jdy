<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\ForwardsServiceAuthorization;
use App\Http\Controllers\Controller;
use App\Support\DataFactoryCronCallbackGuard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Http;

/**
 * 数据工厂网关：将 /api/v1/data-factory/* 透传至 datafactory-service。
 * 始终 HTTP 转发，元数据与执行定义由独立微服务持有。
 */
class DataFactoryEngineController extends Controller
{
    use ForwardsServiceAuthorization;

    public function proxy(Request $request, ?string $path = null): Response
    {
        $path = $path === null || $path === '' ? '' : '/'.trim($path, '/');
        // /internal/* 是可信内部调用面（仪表盘取数等），由各自网关控制器在校验业务权限后直连，
        // 不允许经这条通用透传路由暴露给前端。
        if (str_starts_with($path, '/internal/')) {
            return response('{"message":"Not Found"}', 404)
                ->header('Content-Type', 'application/json');
        }
        $baseUrl = rtrim((string) config('atomic.data_factory_url'), '/');
        $url = $baseUrl.'/api/v1'.$path;
        $qs = $request->getQueryString();
        if (is_string($qs) && $qs !== '') {
            $url .= '?'.$qs;
        }

        $context = $this->authContext($request);
        $headers = array_merge(
            ['Accept' => 'application/json'],
            $this->tenantContextHeaders($request),
            $this->authorizationHeaders($request),
        );
        if ($context['user_id'] > 0) {
            $headers['X-Operator-Id'] = (string) $context['user_id'];
        }

        $method = strtoupper($request->method());
        $client = Http::withHeaders($headers)->timeout(120)->acceptJson();

        $response = match ($method) {
            'GET' => $client->get($url),
            'DELETE' => $client->delete($url),
            'POST' => $client->asJson()->post($url, $request->all()),
            'PUT' => $client->asJson()->put($url, $request->all()),
            'PATCH' => $client->asJson()->patch($url, $request->all()),
            default => $client->send($method, $url),
        };

        return response($response->body(), $response->status())
            ->header('Content-Type', $response->header('Content-Type') ?: 'application/json');
    }

    /**
     * Public GET for the dedicated cron server. Auth is X-Cron-Secret, not user Bearer.
     */
    public function scheduledRun(Request $request, int $flowId): Response|JsonResponse
    {
        $denied = app(DataFactoryCronCallbackGuard::class)->authorize($request);
        if ($denied !== null) {
            return $denied;
        }

        $baseUrl = rtrim((string) config('atomic.data_factory_url'), '/');
        $url = $baseUrl.'/api/v1/flows/'.$flowId.'/scheduled-run';
        $qs = $request->getQueryString();
        if (is_string($qs) && $qs !== '') {
            $url .= '?'.$qs;
        }

        $headers = [
            'Accept' => 'application/json',
            'X-Company-Id' => trim((string) $request->header('X-Company-Id', '')),
            'X-Cron-Secret' => trim((string) $request->header('X-Cron-Secret', '')),
        ];

        $response = Http::withHeaders($headers)->timeout(120)->acceptJson()->get($url);

        return response($response->body(), $response->status())
            ->header('Content-Type', $response->header('Content-Type') ?: 'application/json');
    }
}
