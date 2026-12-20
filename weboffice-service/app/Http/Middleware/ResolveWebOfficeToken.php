<?php

namespace App\Http\Middleware;

use App\Models\WebOfficeToken;
use App\WebOffice\Billing\WebOfficeBilling;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 把回调里的 X-WebOffice-Token 换成「谁、在哪份文档、能不能改」，挂到 request attributes：
 *   wo_token  WebOfficeToken
 * 路径里有 file_id 的接口顺带校验 token 与文档一致，防止拿 A 文档的 token 读 B 文档。
 */
class ResolveWebOfficeToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $raw = (string) $request->headers->get('X-WebOffice-Token', $request->headers->get('X-Weboffice-Token', ''));
        if ($raw === '') {
            return response()->json(['code' => 40101, 'message' => 'missing X-WebOffice-Token'], 401);
        }

        $token = WebOfficeToken::query()->where('token', $raw)->first();
        if ($token === null || $token->isExpired()) {
            return response()->json(['code' => 40102, 'message' => 'token expired'], 401);
        }

        $fileId = $request->route('file_id');
        if (is_string($fileId) && $fileId !== '' && $fileId !== $token->file_id) {
            return response()->json(['code' => 40300, 'message' => 'token not for this file'], 403);
        }

        $request->attributes->set('wo_token', $token);
        // 编辑器还开着：顺带给同时编辑槽位续期（套餐 wps_concurrency，槽位 ttl 很短，靠这里保活；内部吞掉一切异常）
        app(WebOfficeBilling::class)->renewEdit($token);

        return $next($request);
    }
}
