<?php

namespace App\Http\Middleware;

use App\Support\Jdy2\AuthMeCache;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 整包导出的几个口不用登录身份的缓存（平时最多 15 秒），每次都重新问（overlay 新增文件；契约 product/67 §18.9）。
 * 这样下载到一半被撤掉超级管理员、冻结账号、退出登录，下一段就会被拒绝。排在鉴权前面；只清「有效」的那种缓存。
 */
class Jdy2ReleaseExportFreshIdentity
{
    public function handle(Request $request, Closure $next): Response
    {
        $auth = (string) $request->header('Authorization', '');
        if ($auth !== '' && (AuthMeCache::get($auth)['ok'] ?? false) === true) {
            AuthMeCache::forget($auth);
        }

        return $next($request);
    }
}
