<?php

namespace App\Domain\Guide\Http;

use App\Domain\PlatformContent\ContentException;
use App\Domain\PlatformContent\Http\PlatformAdminGate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 教程问答只给平台企业里有「教程问答」权限的人（R1：管理员权限配置 → AI 应用权限 → 教程问答；企业超管天然有）：
 * 每个动作都先过 assertPlatformAdmin（网关之外的第二道）。AI 配置助手真正执行改动时，CardService 另要发起人是 AI 管理员。
 */
trait GuideGate
{
    use PlatformAdminGate {
        assertPlatformAdmin as private assertPlatformContentAdmin;
    }

    /** 覆盖 PlatformAdminGate 的同名方法：教程问答看 ai_apps.guide，不看专家库权限 */
    protected function assertPlatformAdmin(Request $request): void
    {
        if (! (bool) config('atomic.acl_enabled', true)) {
            $this->assertPlatformContentAdmin($request);

            return;
        }
        $gw = (string) config('atomic.gateway_token', '');
        $given = (string) $request->headers->get('X-Gateway-Internal-Token', '');
        $apps = $request->attributes->get('ai_apps');
        if ($gw === '' || $given === '' || ! hash_equals($gw, $given)
            || ! (bool) $request->attributes->get('ai_is_platform', false)
            || ! is_array($apps) || ($apps['guide'] ?? false) !== true) {
            throw new ContentException(403, 'AI_FORBIDDEN', '只有平台企业里有「教程问答」权限的人可以使用。');
        }
    }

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
