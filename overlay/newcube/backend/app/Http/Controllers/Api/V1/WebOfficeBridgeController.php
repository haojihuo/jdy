<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;

/**
 * WebOffice 微服务透传（overlay 新增文件）：/api/v1/weboffice/* → weboffice-service /api/v1/weboffice/*。
 *
 * 和 AiBridgeController 一样：鉴权交给上游中间件，这里只把企业 / 用户上下文盖到请求头、搬字节。
 * 额外支持 multipart（登记文档时直接把 .docx / .xlsx 文件带上来），以及把下载响应的
 * Content-Disposition 原样带回。WPS 集群的回调不经网关（走 5174 前端 nginx 的 /wps/ 直通）。
 */
class WebOfficeBridgeController extends Controller
{
    private const TIMEOUT = 120;

    public function proxy(Request $request, ?string $path = null): Response|JsonResponse
    {
        // FD3 安全：路径里不许有 ..、反斜杠、% 或控制字符（防止拼到上游的 /api/v1/internal/* 上，网关会自动带内部口令）
        if ($path !== null && preg_match('#(^|/)\.\.(/|$)|\\\\|%|[\x00-\x1f]#', $path)) {
            return response((string) json_encode(['code' => 'BAD_PATH', 'message' => '请求路径不合法'], JSON_UNESCAPED_UNICODE), 404, ['Content-Type' => 'application/json']);
        }
        $path = $path === null || $path === '' ? '' : '/'.trim($path, '/');
        $url = $this->upstream($request, $path);
        $method = strtoupper($request->method());

        $client = Http::withHeaders($this->headers($request))
            ->acceptJson()
            ->timeout(self::TIMEOUT);

        try {
            if (in_array($method, ['POST', 'PUT', 'PATCH'], true) && $this->hasUploads($request)) {
                foreach ($request->allFiles() as $field => $file) {
                    if ($file instanceof UploadedFile) {
                        $client = $client->attach($field, fopen($file->getRealPath(), 'rb'), $file->getClientOriginalName());
                    }
                }
                $response = $client->send($method, $url, ['multipart' => $this->multipartFields($request)]);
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
            return response()->json(['code' => 'WEBOFFICE_SERVICE_UNREACHABLE', 'message' => 'WebOffice 服务不可达。'], 502);
        }

        $out = response($response->body(), $response->status())
            ->header('Content-Type', $response->header('Content-Type') ?: 'application/json');

        $disposition = $response->header('Content-Disposition');
        if (is_string($disposition) && $disposition !== '') {
            $out->header('Content-Disposition', $disposition);
        }

        return $out;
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

    /**
     * 非文件字段按 multipart 一并带过去（Http::attach 之后 send 的 multipart 选项只能放标量字段）。
     *
     * @return array<int, array{name: string, contents: string}>
     */
    private function multipartFields(Request $request): array
    {
        $fields = [];
        foreach ($request->except(array_keys($request->allFiles())) as $name => $value) {
            if (is_scalar($value) || $value === null) {
                $fields[] = ['name' => (string) $name, 'contents' => (string) $value];
            }
        }

        return $fields;
    }

    private function upstream(Request $request, string $path): string
    {
        $url = rtrim((string) config('atomic.weboffice_url'), '/').'/api/v1/weboffice'.$path;
        $qs = $request->getQueryString();

        return is_string($qs) && $qs !== '' ? $url.'?'.$qs : $url;
    }

    /** @return array<string, string> */
    private function headers(Request $request): array
    {
        $headers = ['Accept' => 'application/json'];

        $authorization = $request->header('Authorization', '');
        if ($authorization !== '' && str_starts_with($authorization, 'Bearer ')) {
            $headers['Authorization'] = $authorization;
        }

        $acceptLanguage = $request->header('Accept-Language');
        if (is_string($acceptLanguage) && $acceptLanguage !== '') {
            $headers['Accept-Language'] = $acceptLanguage;
        }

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

        // 管理员标记（E 包：weboffice 删除文档限创建者或企业管理员）。只由网关按登录身份盖：
        // 这里的头是白名单式重建的，客户端自己传的 X-User-Is-Admin 不会被带过去；不是管理员就不带这个头。
        // weboffice 只在网关口令（X-Gateway-Internal-Token）校验通过时才认它。
        if (\App\Support\Jdy2\GatewayIdentity::isCompanyAdmin($request)) {
            $headers['X-User-Is-Admin'] = '1';
        }
        // 企业超管（S06-3）：能看能改本企业全部在线文档的只有创建人、被授权的人和超管，普通管理员不算
        if (\App\Support\Jdy2\GatewayIdentity::isSuperAdmin($companyId, $userId)) {
            $headers['X-User-Is-Super-Admin'] = '1';
        }

        return $headers;
    }
}
