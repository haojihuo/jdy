<?php

namespace App\Http\Middleware;

use App\Models\OssFile;
use App\Support\Jdy2OssUploadPolicy;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * jdy2 审计修复 Z-017 / Z-009 / Z-037 / Z-129（overlay 新增文件，由 Jdy2OssGuardServiceProvider 挂到 api 组）。
 *
 * 上游 oss-service 的接口全部只按自增 id 操作，谁打过来都照做。这里补上：
 *   - 带 X-Company-Id 的请求（代表某个企业的用户在操作）：文件必须属于这家企业，否则按不存在处理；
 *   - 不带 X-Company-Id 的请求（服务间内部调用）：要求内部口令（先带后验，开关默认关，只记日志）；
 *   - 上传：类型、大小、容量。
 */
class Jdy2OssServiceGuard
{
    public function handle(Request $request, Closure $next): Response
    {
        $uri = (string) ($request->route()?->uri() ?? '');
        if (! str_starts_with($uri, 'api/v1/')) {
            return $next($request);
        }
        $uri = substr($uri, strlen('api/v1/'));
        $companyId = (int) $request->headers->get('X-Company-Id', 0);

        if (str_starts_with($uri, 'internal/')) {
            return $this->requireInternalToken($request, $uri) ?? $next($request);
        }

        if ($uri === 'oss/files' && $request->isMethod('POST')) {
            // 网关已经用 token 里的企业覆盖了 enterprise_id；带了企业头还对不上，说明调用方拼错了，不落盘
            if ($companyId > 0 && (int) $request->input('enterprise_id', 0) !== $companyId) {
                return response()->json(['message' => 'enterprise_id 与当前企业不一致'], 403);
            }
            if ($companyId <= 0 && ($denied = $this->requireInternalToken($request, $uri)) !== null) {
                return $denied;
            }
            $file = $request->file('file');
            if ($file instanceof UploadedFile) {
                $denied = Jdy2OssUploadPolicy::check($file, (int) $request->input('enterprise_id', 0), is_string($d = $request->input('biz_domain')) ? $d : null);
                if ($denied !== null) {
                    return $denied;
                }
            }

            return $next($request);
        }

        if ($uri === 'oss/recycle-bin') {
            if ($companyId > 0 && (int) $request->query('enterprise_id', 0) !== $companyId) {
                return response()->json([]);
            }

            return $companyId > 0 ? $next($request) : ($this->requireInternalToken($request, $uri) ?? $next($request));
        }

        if (str_starts_with($uri, 'oss/files/{id}')) {
            if (preg_match('/^\d{1,18}$/', (string) $request->route('id')) !== 1) {
                return response()->json(['message' => 'File not found'], 404); // 1abc 会让控制器报 500
            }
            if ($companyId <= 0) {
                return $this->requireInternalToken($request, $uri) ?? $next($request);
            }

            $id = (int) $request->route('id');
            $owner = $id > 0
                ? OssFile::query()->withTrashed()->where('id', $id)->value('enterprise_id')
                : null;
            if ($owner === null || (int) $owner !== $companyId) {
                if ($owner !== null) {
                    Log::warning('jdy2.oss_service_guard.ownership_mismatch', [
                        'company_id' => $companyId,
                        'file_id' => $id,
                        'owner_enterprise_id' => (int) $owner,
                        'uri' => $uri,
                    ]);
                }

                return response()->json(['message' => 'File not found'], 404);
            }
        }

        return $next($request);
    }

    /**
     * 服务间内部调用的口令（契约 2.1：X-Internal-Service-Token，hash_equals 比对）。
     * 开关关：缺口令或口令错只记一条 warning（不含口令值），照常处理；开关开：拒绝，配置为空也拒绝。
     */
    private function requireInternalToken(Request $request, string $uri): ?Response
    {
        $expected = (string) config('jdy2_oss.internal_token', '');
        $given = (string) $request->headers->get('X-Internal-Service-Token', '');
        if ($expected !== '' && $given !== '' && hash_equals($expected, $given)) {
            return null;
        }

        $enforce = (bool) config('jdy2_oss.internal_token_enforce', false);
        Log::warning('jdy2.oss_service_guard.internal_token_missing', [
            'uri' => $uri,
            'method' => $request->method(),
            'has_token' => $given !== '',
            'configured' => $expected !== '',
            'enforce' => $enforce,
            'ip' => $request->ip(),
        ]);

        return $enforce ? response()->json(['message' => 'Forbidden'], 403) : null;
    }
}
