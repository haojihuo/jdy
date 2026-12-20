<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\ForwardsServiceAuthorization;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Http;

/**
 * 打印模板网关：将 /api/v1/print-templates/* 与
 * /api/v1/print-template-presets/* 原路径透传至 print-service。
 * 透传 Authorization 与租户上下文（X-Company-Id / X-User-Id）请求头，
 * 以及应用隔离标识 X-System-Id（仅本控制器透传，不改公共 Trait）；
 * 导出类路径透传 Content-Disposition，并使用更长超时以覆盖批量 PDF。
 * 打印业务接口由 print-service 侧实现，本控制器不承载业务逻辑。
 */
class PrintEngineController extends Controller
{
    use ForwardsServiceAuthorization;

    public function templates(Request $request, ?string $path = null): Response
    {
        return $this->proxyResource($request, 'print-templates', $path);
    }

    public function presets(Request $request, ?string $path = null): Response
    {
        return $this->proxyResource($request, 'print-template-presets', $path);
    }

    private function proxyResource(Request $request, string $resource, ?string $path): Response
    {
        $path = $path === null || $path === '' ? '' : '/'.trim($path, '/');
        $baseUrl = rtrim((string) config('atomic.print_url'), '/');
        $url = $baseUrl.'/api/v1/'.$resource.$path;
        $qs = $request->getQueryString();
        if (is_string($qs) && $qs !== '') {
            $url .= '?'.$qs;
        }

        $headers = array_merge(
            $this->authorizationHeaders($request),
            $this->tenantContextHeaders($request),
        );

        // 方案 B1：仅打印网关透传 X-System-Id（不改 ForwardsServiceAuthorization）。
        $systemId = (int) $request->headers->get('X-System-Id', 0);
        if ($systemId > 0) {
            $headers['X-System-Id'] = (string) $systemId;
        }

        $method = strtoupper($request->method());
        $acceptsFile = $this->isExportPath($path);

        if (! $acceptsFile) {
            $headers['Accept'] = 'application/json';
        }

        $client = Http::withHeaders($headers)->timeout($this->resolveProxyTimeout($path));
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
        } else {
            $out->header('Content-Type', 'application/json');
        }

        $disposition = $response->header('Content-Disposition');
        if (is_string($disposition) && $disposition !== '') {
            $out->header('Content-Disposition', $disposition);
        }

        return $out;
    }

    /**
     * 单条/批量导出可能走 Gotenberg，批量上限约 60+50*5=310s。
     * 超时写在控制器内（与其它 EngineController 一致），不进 atomic.php。
     */
    private function resolveProxyTimeout(string $path): int
    {
        if ($this->isExportPath($path)) {
            return 320;
        }

        return 120;
    }

    private function isExportPath(string $path): bool
    {
        return str_ends_with($path, '/export')
            || str_ends_with($path, '/export-batch');
    }
}
