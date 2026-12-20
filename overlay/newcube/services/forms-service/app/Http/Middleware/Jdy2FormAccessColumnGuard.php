<?php

namespace App\Http\Middleware;

use App\Jdy2\DefinitionScopeResolver;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * jdy2 overlay 新增文件（审计 Z-018，服务这一层）：数据权限是给哪个栏目算的，就只能用在哪个栏目的数据上。
 *
 * 网关把栏目发布权限算好后用 X-Form-* 头带过来，同时把它据以计算的 system_id / column_id 放在请求参数里。
 * 本服务原来只看头、按 definition_id 自己去找数据，从不核对「权限是按哪个栏目算的」，
 * 所以拿栏目 A 的权限头配栏目 B 的 definition_id 就能读写 B 的数据。
 *
 * 这里核对的是「请求自己声明的栏目」：带了 X-Form-Access-Enforce: 1 的请求，参数里**只要带了** system_id 或 column_id，
 * 就必须和 definition_id 真正所属的应用、栏目一致，否则 403。网关那一层（Jdy2FormsInstanceScope）会把这两个参数
 * 改成真实值，这里是第二道——网关被绕过或者以后有人改坏了，也不至于越权。
 *
 * 两个参数都没带的请求不拒绝（第二轮复核 R3-01）。这样的请求来自直连本服务的内部调用方——AI 问数、单据生成、
 * AI 演示数据清理——它们只带 definition_id，权限头是自己按这张定义算出来的，没有「声明的栏目」可核对，
 * 也就不存在「拿 A 栏目的权限配 B 的定义」。它们是谁，由 Jdy2InternalCallerGuard 按服务间口令管
 * （INTERNAL_TOKEN_ENFORCE 打开后，没有有效口令的请求根本到不了这里）；企业来自它们显式给的 X-Company-Id。
 * 第一版要求这类请求也必须带栏目参数，把这三个功能全部 403 了，而且没有开关。
 *
 * 开关：.env 的 JDY2_FORM_ACCESS_COLUMN_GUARD = enforce（缺省，拒绝）| log（只记日志不拒绝）| off（不检查）。
 *
 * 不带权限头的请求不归这里管（数据工厂等，同样由 Jdy2InternalCallerGuard 按口令管）。
 */
class Jdy2FormAccessColumnGuard
{
    public function __construct(private readonly DefinitionScopeResolver $scopes) {}

    public function handle(Request $request, Closure $next): Response
    {
        $mode = (string) config('jdy2_audit.access_column_guard', 'enforce');
        if ($mode === 'off' || (string) $request->headers->get('X-Form-Access-Enforce', '') !== '1') {
            return $next($request);
        }

        $givenSystemId = (int) $request->input('system_id', 0);
        $givenColumnId = (int) $request->input('column_id', 0);
        if ($givenSystemId <= 0 && $givenColumnId <= 0) {
            // 没有声明栏目：内部调用方按 definition 自己算的权限，没有可核对的东西
            return $next($request);
        }

        $companyId = (int) $request->headers->get('X-Company-Id', 0);
        $definitionId = (int) $request->input('definition_id', 0);
        if ($companyId <= 0 || $definitionId <= 0) {
            // 缺参数由控制器自己报 422
            return $next($request);
        }

        $scope = $this->scopes->resolve($companyId, (int) $request->headers->get('X-System-Id', 0), $definitionId);
        if ($scope === null) {
            // 定义不存在或租户库不可用：控制器用同一张表查，会给出它自己的错误
            return $next($request);
        }

        // 只核对带了的那一个 / 两个
        $mismatch = ($givenSystemId > 0 && $givenSystemId !== $scope['system_id'])
            || ($givenColumnId > 0 && $givenColumnId !== $scope['column_id']);
        if (! $mismatch) {
            return $next($request);
        }

        Log::warning('forms.access_scope_mismatch', [
            'company_id' => $companyId,
            'user_id' => (int) $request->headers->get('X-User-Id', 0),
            'definition_id' => $definitionId,
            'given_system_id' => $givenSystemId,
            'given_column_id' => $givenColumnId,
            'path' => $request->path(),
            'enforce' => $mode === 'enforce',
        ]);

        if ($mode !== 'enforce') {
            return $next($request);
        }

        return response()->json([
            'code' => 'FORM_ACCESS_SCOPE_MISMATCH',
            'message' => 'instance access denied',
        ], 403);
    }
}
