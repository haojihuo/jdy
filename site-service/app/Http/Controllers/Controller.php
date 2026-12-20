<?php

namespace App\Http\Controllers;

use App\Site\Models\Site;
use App\Site\Support\SiteActor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

abstract class Controller
{
    protected function ok(mixed $data = null, int $status = 200): JsonResponse
    {
        return response()->json(['code' => 'OK', 'message' => 'ok', 'data' => $data], $status, [], JSON_UNESCAPED_UNICODE);
    }

    protected function site(Request $request): Site
    {
        return $request->attributes->get('site');
    }

    protected function actor(Request $request): SiteActor
    {
        return SiteActor::fromRequest($request);
    }

    protected function revision(Request $request): ?int
    {
        $r = $request->input('revision');

        return is_int($r) || (is_string($r) && ctype_digit($r)) ? (int) $r : null;
    }
}
