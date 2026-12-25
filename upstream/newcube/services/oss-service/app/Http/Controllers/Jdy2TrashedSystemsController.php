<?php

namespace App\Http\Controllers;

use App\Jdy2Billing\TrashedSystems;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** company-service 说「这个系统删了 / 找回了」、问占用（契约 product/60 §2.3）。/internal/ 路由，口令校验见 Jdy2OssServiceGuard，网关不对外。 */
class Jdy2TrashedSystemsController extends Controller
{
    private const RULES = ['company_id' => 'required|integer|min:1', 'system_id' => 'required|integer|min:1'];

    public function show(Request $request): JsonResponse
    {
        $d = $request->validate(self::RULES);

        return response()->json(['used_bytes' => TrashedSystems::usedBytes((int) $d['company_id'])] + TrashedSystems::of((int) $d['company_id'], (int) $d['system_id']));
    }

    public function store(Request $request): JsonResponse
    {
        $d = $request->validate(self::RULES + ['gone' => 'required|boolean']);
        TrashedSystems::mark((int) $d['company_id'], (int) $d['system_id'], $request->boolean('gone'));

        return response()->json(TrashedSystems::of((int) $d['company_id'], (int) $d['system_id']));
    }
}
