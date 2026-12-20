<?php

namespace App\Http\Controllers;

use App\Support\Api;
use App\SupportView\SupportViewService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Y3 代查看·网关内部口（/api/v1/internal/support；support.gate:internal = 只认网关口令，没有用户身份）。
 *   POST /introspect {token_hash}   网关逐请求校验只读 token（网关只发 sha256，不发 token 原文）
 *   POST /exit {token_hash}         support 标签页「结束代查看」
 */
class SupportViewInternalController extends Controller
{
    public function __construct(private readonly SupportViewService $svc)
    {
    }

    public function introspect(Request $request): JsonResponse
    {
        return Api::ok($this->svc->introspect($this->hash($request)));
    }

    public function exit(Request $request): JsonResponse
    {
        $out = $this->svc->exitByToken($this->hash($request));

        return $out === null ? Api::fail('SUPPORT_SESSION_NOT_FOUND', '没有这个代查看会话', 404) : Api::ok($out);
    }

    private function hash(Request $request): string
    {
        $h = $request->input('token_hash');

        return is_string($h) && preg_match('/^[a-f0-9]{64}$/', $h) === 1 ? $h : '';
    }
}
