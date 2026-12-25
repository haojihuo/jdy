<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\ForwardsServiceAuthorization;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

/**
 * WeChat service gateway: proxy /api/v1/weixin/* to company-service.
 */
class WeixinEngineController extends Controller
{
    use ForwardsServiceAuthorization;

    /**
     * Authenticated admin APIs (config, later menus/articles/...).
     */
    public function proxy(Request $request, ?string $path = null): \Illuminate\Http\Response|\Illuminate\Http\JsonResponse
    {
        if (config('atomic.mode') !== 'remote') {
            return response()->json([
                'message' => '微信功能现在用不了，请联系平台客服。',
            ], 501);
        }

        $context = $this->authContext($request);
        if ($context['company_id'] <= 0 || $context['user_id'] <= 0) {
            return response()->json(['message' => "\u{7f3a}\u{5c11}\u{767b}\u{5f55}\u{4fe1}\u{606f}"], 401);
        }

        $path = $path === null || $path === '' ? '' : '/'.trim($path, '/');

        // Callback / member-bind confirm are public; do not expose via authenticated proxy.
        if ($path === '/callback' || str_starts_with($path, '/callback/')) {
            return response()->json(['message' => '这个地址不存在'], 404);
        }
        if ($path === '/member-bind/confirm') {
            return response()->json(['message' => '这个地址不存在'], 404);
        }
        if (str_starts_with($path, '/domain-verify/file/')) {
            return response()->json(['message' => '这个地址不存在'], 404);
        }

        $url = rtrim((string) config('atomic.company_url'), '/').'/api/v1/weixin'.$path;
        $qs = $request->getQueryString();
        if (is_string($qs) && $qs !== '') {
            $url .= '?'.$qs;
        }

        $headers = array_merge(
            $this->authorizationHeaders($request),
            $this->tenantContextHeaders($request),
        );

        $method = strtoupper($request->method());
        $client = Http::withHeaders($headers)
            ->acceptJson()
            ->timeout((int) config('atomic.company_timeout', 15));

        try {
            $response = match ($method) {
                'GET' => $client->get($url),
                'DELETE' => $client->delete($url),
                'POST' => $client->asJson()->post($url, $request->all()),
                'PUT' => $client->asJson()->put($url, $request->all()),
                'PATCH' => $client->asJson()->patch($url, $request->all()),
                default => $client->send($method, $url),
            };
        } catch (\Illuminate\Http\Client\ConnectionException $e) {
            report($e);

            return response()->json(['code' => 'WEIXIN_SERVICE_UNREACHABLE', 'message' => '微信服务暂时连不上，请稍后再试。'], 502);
        }
        if ($plain = \App\Support\Jdy2\PlainUpstreamError::of($response, 'WEIXIN_SERVICE_ERROR', '微信服务出了点问题，请稍后再试。')) {
            return $plain;
        }

        $out = response($response->body(), $response->status());
        $contentType = $response->header('Content-Type');
        if (is_string($contentType) && $contentType !== '') {
            $out->header('Content-Type', $contentType);
        }

        return $out;
    }

    /**
     * Public OA member-bind confirm (no Bearer). Validated by OAuth state ticket in company-service.
     */
    public function memberBindConfirm(Request $request): \Illuminate\Http\Response|\Illuminate\Http\JsonResponse
    {
        if (config('atomic.mode') !== 'remote') {
            return response()->json([
                'message' => '微信功能现在用不了，请联系平台客服。',
            ], 501);
        }

        $url = rtrim((string) config('atomic.company_url'), '/').'/api/v1/weixin/member-bind/confirm';
        try {
            $response = Http::acceptJson()
                ->timeout((int) config('atomic.company_timeout', 15))
                ->asJson()
                ->post($url, $request->all());
        } catch (\Illuminate\Http\Client\ConnectionException $e) {
            report($e);

            return response()->json(['code' => 'WEIXIN_SERVICE_UNREACHABLE', 'message' => '微信服务暂时连不上，请稍后再试。'], 502);
        }
        if ($plain = \App\Support\Jdy2\PlainUpstreamError::of($response, 'WEIXIN_SERVICE_ERROR', '微信服务出了点问题，请稍后再试。')) {
            return $plain;
        }

        $out = response($response->body(), $response->status());
        $contentType = $response->header('Content-Type');
        if (is_string($contentType) && $contentType !== '') {
            $out->header('Content-Type', $contentType);
        }

        return $out;
    }

    /**
     * Public domain-verify file (no Bearer). WeChat fetches it as plain text
     * while adding a JS-safe / webpage-auth domain.
     */
    public function domainVerifyFile(string $filename): \Illuminate\Http\Response
    {
        if (config('atomic.mode') !== 'remote') {
            return response('Not Found', 404, ['Content-Type' => 'text/plain; charset=utf-8']);
        }

        $url = rtrim((string) config('atomic.company_url'), '/')
            .'/api/v1/weixin/domain-verify/file/'.rawurlencode($filename);

        $response = Http::timeout((int) config('atomic.company_timeout', 15))->get($url);

        return response($response->body(), $response->status())
            ->header('Content-Type', 'text/plain; charset=utf-8');
    }

    /**
     * Public WeChat server callback (no Bearer). Forwards query + raw body.
     */
    public function callback(Request $request): \Illuminate\Http\Response|\Illuminate\Http\JsonResponse
    {
        if (config('atomic.mode') !== 'remote') {
            return response()->json([
                'message' => "\u{5fae}\u{4fe1}\u{56de}\u{8c03}\u{4ec5}\u{5728}\u{8fdc}\u{7a0b}\u{6a21}\u{5f0f}\u{4e0b}\u{53ef}\u{7528}",
            ], 501);
        }

        $url = rtrim((string) config('atomic.company_url'), '/').'/api/v1/weixin/callback';
        $qs = $request->getQueryString();
        if (is_string($qs) && $qs !== '') {
            $url .= '?'.$qs;
        }

        $method = strtoupper($request->method());
        $client = Http::timeout((int) config('atomic.company_timeout', 15));

        if ($method === 'GET') {
            $response = $client->get($url);
        } else {
            $contentType = (string) $request->header('Content-Type', 'text/xml');
            $response = $client
                ->withBody($request->getContent(), $contentType)
                ->send($method, $url);
        }

        $out = response($response->body(), $response->status());
        $responseContentType = $response->header('Content-Type');
        if (is_string($responseContentType) && $responseContentType !== '') {
            $out->header('Content-Type', $responseContentType);
        }

        return $out;
    }
}
