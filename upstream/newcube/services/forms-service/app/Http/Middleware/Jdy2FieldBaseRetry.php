<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * jdy2 overlay 新增文件：带了「改之前看到的值」的保存，碰上别人同时在存同一张单（409 INSTANCE_STALE，什么都没写），
 * 整个请求从头再来一遍：校验规则、授权、逐字段比对都按最新的单子重做。改的是不同字段就两边都留下，同一个字段就回 INSTANCE_FIELD_CONFLICT。
 * 没带的、带了 expected_updated_at 的（那是要求整张单都没变过），和以前一样直接返回。
 */
final class Jdy2FieldBaseRetry
{
    private const TIMES = 8;

    public function handle(Request $request, Closure $next): Response
    {
        $r = $next($request);
        if (! $request->isMethod('PATCH') || ! $request->is('api/v1/forms/instances') || (string) $request->input('expected_updated_at', '') !== ''
            || (! is_array($request->input('base_values')) && ! is_array($request->input('base_subform_values')))) {
            return $r;
        }
        for ($i = 1; $i < self::TIMES && $r instanceof JsonResponse && $r->getStatusCode() === 409 && ($r->getData(true)['code'] ?? '') === 'INSTANCE_STALE'; $i++) {
            usleep(random_int(10000, 40000) * $i);
            $r = $next($request);
        }

        return $r;
    }
}
