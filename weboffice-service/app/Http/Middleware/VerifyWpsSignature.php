<?php

namespace App\Http\Middleware;

use App\WebOffice\WpsSignature;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * 校验 WebOffice 集群打过来的回调请求（WPS-2 签名 + X-App-Id + Date 新鲜度）。
 */
class VerifyWpsSignature
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! (bool) config('weboffice.signature_enabled')) {
            return $next($request);
        }

        $signer = new WpsSignature((string) config('weboffice.app_id'), (string) config('weboffice.app_secret'));
        $date = (string) $request->headers->get('Date', '');
        $pathWithQuery = '/'.ltrim($request->getRequestUri(), '/');
        $path = '/'.ltrim((string) parse_url($pathWithQuery, PHP_URL_PATH), '/');

        // WPS 按它请求的完整 URI 算 md5，含回调地址里的前缀（5174 的 /wps）。前缀来自反代头或 public_base 的路径部分
        $paths = [$path];
        $pathsWithQuery = [$pathWithQuery];
        foreach ($this->prefixes($request) as $prefix) {
            $paths[] = $prefix.$path;
            $pathsWithQuery[] = $prefix.$pathWithQuery;
        }

        $error = $signer->verify(
            (string) $request->headers->get('Authorization', ''),
            (string) $request->headers->get('Content-Md5', ''),
            (string) $request->headers->get('Content-Type', ''),
            $date,
            (string) $request->getContent(),
            $paths,
            $pathsWithQuery,
        );

        if ($error === null && ! WpsSignature::dateFresh($date, (int) config('weboffice.signature_skew'))) {
            $error = 'date_stale';
        }
        // X-App-Id 为空不再跳过（Z-161）。WPS 文档里这个头每条回调都带；
        // 万一线上某类回调确实不带，把 WPS_REQUIRE_APP_ID_HEADER 设为 false 即可退回「有才比」
        $appIdHeader = (string) $request->headers->get('X-App-Id', '');
        if ($error === null && $appIdHeader === '' && (bool) config('weboffice.require_app_id_header')) {
            $error = 'x_app_id_missing';
        }
        if ($error === null && $appIdHeader !== '' && $appIdHeader !== $signer->appId()) {
            $error = 'x_app_id_mismatch';
        }
        if ($error === null && $this->isReplay($request, $date)) {
            $error = 'replayed';
        }

        if ($error !== null) {
            Log::warning('weboffice.callback.rejected', [
                'reason' => $error,
                'path' => $path,
                'date' => $date,
                'server_now' => gmdate('D, d M Y H:i:s').' GMT',
                'request_id' => $request->headers->get('X-Request-Id'),
            ]);

            return response()->json(['code' => 40100, 'message' => 'signature invalid: '.$error], 401);
        }

        return $next($request);
    }

    /**
     * 重放去重（Z-161）：带 Body 的回调，签名只覆盖 Body 的 md5 + 类型 + 日期，不含路径和文档 token，
     * 截到一条就能在时间窗内挪到别的文档上重放。所以对「签名 + 日期」记一次，窗口内第二次出现就拒绝。
     *
     * 默认只管写请求（WPS_REPLAY_GUARD=write）：GET 没有 Body，Date 精确到秒，
     * 编辑器打开文档时同一秒内对同一地址连发两次是正常的，签名会一模一样，去重会误伤；
     * 而 GET 的签名本来就绑着路径（空串候选已去掉），挪不到别的文档上。all = 连 GET 也去重，off = 关。
     */
    private function isReplay(Request $request, string $date): bool
    {
        $mode = (string) config('weboffice.replay_guard');
        if ($mode === 'off' || ($mode !== 'all' && in_array($request->getMethod(), ['GET', 'HEAD'], true))) {
            return false;
        }
        $ttl = max(60, (int) config('weboffice.signature_skew')) + 60;
        $key = 'wps-replay:'.sha1((string) $request->headers->get('Authorization', '')."\n".$date);

        // add 只在键不存在时写入并返回 true；返回 false 说明窗口内见过这条签名
        return ! Cache::add($key, 1, $ttl);
    }

    /** @return string[] 可能的 URI 前缀（不带尾斜杠），如 ['/wps'] */
    private function prefixes(Request $request): array
    {
        $out = [];
        $forwarded = trim((string) $request->headers->get('X-Forwarded-Prefix', ''));
        if ($forwarded !== '' && $forwarded !== '/') {
            $out[] = '/'.trim($forwarded, '/');
        }
        $basePath = (string) parse_url((string) config('weboffice.public_base'), PHP_URL_PATH);
        $basePath = rtrim($basePath, '/');
        if ($basePath !== '' && $basePath !== '/') {
            $out[] = $basePath;
        }

        return array_values(array_unique($out));
    }
}
