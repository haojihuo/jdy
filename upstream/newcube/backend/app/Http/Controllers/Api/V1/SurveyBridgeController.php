<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;

/**
 * 问卷微服务透传（overlay 新增文件）。
 *
 *   proxy()        /api/v1/survey/*        → survey-service /api/v1/survey/*        （已鉴权，盖 X-Company-Id / X-User-Id / X-User-Name）
 *   proxyPublic()  /api/v1/survey-public/* → survey-service /api/v1/survey-public/* （匿名，只带真实 IP / UA / 设备号）
 *
 * 支持 multipart（填写端上传附件）；把 Content-Disposition（Excel 导出）、Cache-Control（二维码）原样带回。
 */
class SurveyBridgeController extends Controller
{
    private const TIMEOUT = 120;

    public function proxy(Request $request, ?string $path = null): Response|JsonResponse
    {
        return $this->forward($request, '/api/v1/survey', $path, $this->contextHeaders($request));
    }

    public function proxyPublic(Request $request, ?string $path = null): Response|JsonResponse
    {
        return $this->forward($request, '/api/v1/survey-public', $path, []);
    }

    /** @param  array<string, string>  $extra */
    private function forward(Request $request, string $prefix, ?string $path, array $extra): Response|JsonResponse
    {
        // FD3 安全：路径里不许有 ..、反斜杠、% 或控制字符（防止拼到上游的 /api/v1/internal/* 上，网关会自动带内部口令）
        if ($path !== null && preg_match('#(^|/)\.\.(/|$)|\\\\|%|[\x00-\x1f]#', $path)) {
            return response((string) json_encode(['code' => 'BAD_PATH', 'message' => '请求路径不合法'], JSON_UNESCAPED_UNICODE), 404, ['Content-Type' => 'application/json']);
        }
        $path = $path === null || $path === '' ? '' : '/'.trim($path, '/');
        $url = rtrim((string) config('atomic.survey_url'), '/').$prefix.$path;
        $qs = $request->getQueryString();
        if (is_string($qs) && $qs !== '') {
            $url .= '?'.$qs;
        }
        $method = strtoupper($request->method());

        $client = Http::withHeaders($this->commonHeaders($request) + $extra)
            ->acceptJson()
            ->timeout(self::TIMEOUT);

        try {
            if (in_array($method, ['POST', 'PUT', 'PATCH'], true) && $this->hasUploads($request)) {
                $response = $this->sendMultipart($client, $request, $method, $url);
            } else {
                $response = match ($method) {
                    'GET' => $client->get($url),
                    'DELETE' => $client->delete($url),
                    'POST' => $client->asJson()->post($url, $request->all()),
                    'PUT' => $client->asJson()->put($url, $request->all()),
                    'PATCH' => $client->asJson()->patch($url, $request->all()),
                    default => $client->send($method, $url),
                };
            }
        } catch (ConnectionException) {
            return response()->json(['code' => 'SURVEY_SERVICE_UNREACHABLE', 'message' => '问卷服务不可达。'], 502);
        }

        $out = response($response->body(), $response->status())
            ->header('Content-Type', $response->header('Content-Type') ?: 'application/json');
        foreach (['Content-Disposition', 'Cache-Control', 'Retry-After'] as $h) {
            $v = $response->header($h);
            if (is_string($v) && $v !== '') {
                $out->header($h, $v);
            }
        }

        return $out;
    }

    private function sendMultipart(PendingRequest $client, Request $request, string $method, string $url): \Illuminate\Http\Client\Response
    {
        foreach ($request->allFiles() as $field => $file) {
            if ($file instanceof UploadedFile) {
                $client = $client->attach($field, fopen($file->getRealPath(), 'rb'), $file->getClientOriginalName());
            }
        }
        $fields = [];
        foreach ($request->except(array_keys($request->allFiles())) as $name => $value) {
            if (is_scalar($value) || $value === null) {
                $fields[] = ['name' => (string) $name, 'contents' => (string) $value];
            }
        }

        return $client->send($method, $url, ['multipart' => $fields]);
    }

    private function hasUploads(Request $request): bool
    {
        foreach ($request->allFiles() as $file) {
            if ($file instanceof UploadedFile) {
                return true;
            }
        }

        return false;
    }

    /** 两种入口都带：真实 IP / UA / 设备号 / 语言 @return array<string, string> */
    private function commonHeaders(Request $request): array
    {
        $headers = [
            'Accept' => 'application/json',
            'X-Forwarded-For' => (string) $request->ip(),
            'X-Real-IP' => (string) $request->ip(),
            'X-Forwarded-Proto' => $request->getScheme(),
        ];
        $ua = $request->userAgent();
        if (is_string($ua) && $ua !== '') {
            $headers['User-Agent'] = mb_substr($ua, 0, 500);
        }
        $device = $request->header('X-Device-Id');
        if (is_string($device) && $device !== '') {
            $headers['X-Device-Id'] = mb_substr($device, 0, 64);
        }
        $acceptLanguage = $request->header('Accept-Language');
        if (is_string($acceptLanguage) && $acceptLanguage !== '') {
            $headers['Accept-Language'] = $acceptLanguage;
        }

        return $headers;
    }

    /** 已鉴权入口：企业 / 用户上下文 @return array<string, string> */
    private function contextHeaders(Request $request): array
    {
        $headers = [];
        $companyId = (int) $request->attributes->get('company_id', 0);
        $userId = (int) $request->attributes->get('user_id', 0);
        if ($companyId > 0) {
            $headers['X-Company-Id'] = (string) $companyId;
        }
        if ($userId > 0) {
            $headers['X-User-Id'] = (string) $userId;
        }
        $username = $request->attributes->get('username');
        if (is_string($username) && $username !== '') {
            $headers['X-User-Name'] = rawurlencode($username);
        }

        return $headers;
    }
}
