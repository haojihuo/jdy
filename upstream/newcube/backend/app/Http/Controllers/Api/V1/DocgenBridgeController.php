<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Support\Jdy2\PlainUpstreamError;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Http;

/**
 * 单据生成微服务转发（overlay 新增文件）。
 *
 *   /api/v1/docgen/* → docgen-service /api/v1/docgen/*
 *
 * 转发时请求头是这里重新拼的，浏览器发来的头一个都不原样带过去：
 *   - X-Company-Id / X-User-Id 取网关鉴权中间件算出来的登录状态（浏览器自己写的同名头不起作用）；
 *   - X-Docgen-Gateway-Token 取网关 .env 里的内部口令（浏览器拿不到，也带不进来）；
 *   - 不带 Authorization：docgen-service 用不着用户的登录令牌，少传一处就少一处泄露。
 * 只转 JSON，不收文件。
 */
class DocgenBridgeController extends Controller
{
    private const TIMEOUT = 60;

    public function proxy(Request $request, ?string $path = null): Response|JsonResponse
    {
        // 入站口令：优先网关 .env 的 DOCGEN_GATEWAY_TOKEN，没配回退 DOCGEN_INTERNAL_TOKEN（config/jdy2_guard.php 里已做回退）；
        // 再退一步读旧的 atomic.docgen_internal_token，是防 jdy2_guard.php 没叠上时整块不可用。
        $token = (string) config('jdy2_guard.docgen_gateway_token', '');
        if ($token === '') {
            $token = (string) config('atomic.docgen_internal_token');
        }
        $companyId = (int) $request->attributes->get('company_id', 0);
        $userId = (int) $request->attributes->get('user_id', 0);
        if ($token === '') {
            return response()->json(['code' => 'DOCGEN_NOT_CONFIGURED', 'message' => '单据生成服务还没有配置好。'], 503);
        }
        if ($companyId <= 0 || $userId <= 0) {
            return response()->json(['code' => 'MISSING_AUTH_CONTEXT', 'message' => '未登录或没有选择企业。'], 401);
        }

        $path = $path === null || $path === '' ? '' : '/'.trim($path, '/');
        // 路径里不允许回到上一级（转发目标只能是 /api/v1/docgen/ 下面）
        if (str_contains($path, '..')) {
            return response()->json(['code' => 'HTTP_404', 'message' => '资源不存在'], 404);
        }
        $url = rtrim((string) config('atomic.docgen_url'), '/').'/api/v1/docgen'.$path;
        $qs = $request->getQueryString();
        if (is_string($qs) && $qs !== '') {
            $url .= '?'.$qs;
        }

        $client = Http::withHeaders([
            'Accept' => 'application/json',
            'X-Docgen-Gateway-Token' => $token,
            'X-Company-Id' => (string) $companyId,
            'X-User-Id' => (string) $userId,
            'X-Forwarded-For' => (string) $request->ip(),
        ])->acceptJson()->timeout(self::TIMEOUT);

        $method = strtoupper($request->method());
        try {
            $response = match ($method) {
                'GET' => $client->get($url),
                'DELETE' => $client->delete($url),
                'POST' => $client->asJson()->post($url, $request->json()->all()),
                'PUT' => $client->asJson()->put($url, $request->json()->all()),
                'PATCH' => $client->asJson()->patch($url, $request->json()->all()),
                default => null,
            };
        } catch (ConnectionException) {
            return response()->json(['code' => 'DOCGEN_SERVICE_UNREACHABLE', 'message' => '单据生成服务暂时连不上，请稍后再试。'], 502);
        }
        if ($response === null) {
            return response()->json(['code' => 'HTTP_405', 'message' => '不支持的请求方式'], 405);
        }

        if ($plain = PlainUpstreamError::of($response, 'DOCGEN_SERVICE_ERROR', '单据生成服务出了点问题，请稍后再试。')) {
            return $plain;
        }

        $out = response($response->body(), $response->status())->header('Content-Type', 'application/json');
        $retry = $response->header('Retry-After');
        if (is_string($retry) && $retry !== '') {
            $out->header('Retry-After', $retry);
        }

        return $out;
    }
}
