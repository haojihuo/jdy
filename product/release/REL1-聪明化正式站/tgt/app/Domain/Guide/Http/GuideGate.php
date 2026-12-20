<?php

namespace App\Domain\Guide\Http;

use App\Domain\PlatformContent\ContentException;
use App\Domain\PlatformContent\Http\PlatformAdminGate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** 教程问答只给平台管理员：每个动作都先过 assertPlatformAdmin（网关之外的第二道）。 */
trait GuideGate
{
    use PlatformAdminGate;

    /** @param callable(): mixed $fn */
    private function guard(Request $request, callable $fn, int $status = 200): JsonResponse
    {
        try {
            $this->assertPlatformAdmin($request);

            return response()->json(['data' => $fn()], $status);
        } catch (ContentException $e) {
            return $e->toResponse();
        }
    }

    private function missing(string $message): ContentException
    {
        return new ContentException(404, 'GUIDE_NOT_FOUND', $message);
    }
}
