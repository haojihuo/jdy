<?php

namespace App\Domain\PlatformContent\Http;

use App\Acl\AclService;
use App\Domain\PlatformContent\ContentAudit;
use App\Domain\PlatformContent\ContentException;
use Illuminate\Http\Request;

/**
 * 平台后台 X4：AI 内容库只给「平台企业 + AI 管理员」（契约 product/23 X4：平台企业 + requireAiCapability）。
 *
 * 网关已按 need platform_admin 挡过一层（Jdy2PlatformRouteGuard：ai-generator/platform-content*），这里再判一次：
 * AiAccessControl 写在请求上的 ai_is_platform（company 服务判定的平台企业）+ ai_role 能做 experts（企业超管天然 AI 管理员）。
 * atomic.acl_enabled=false（仅 phpunit）时与其它平台接口一样认 X-Platform-Company: 1。
 */
trait PlatformAdminGate
{
    protected function assertPlatformAdmin(Request $request): void
    {
        if (! (bool) config('atomic.acl_enabled', true)) {
            if ($request->headers->get('X-Platform-Company') === '1' && (int) $request->headers->get('X-Company-Id', 0) > 0) {
                return;
            }
            throw $this->platformOnly();
        }

        // jdy2-admin: FD4 安全修复：双审的「谁提交 / 谁复核」取自 X-User-Id，必须确认请求来自网关（不看 GATEWAY_TOKEN_ENFORCE，
        // 同 survey 的 RequirePlatformAdmin）：本服务没配网关口令或口令不对一律 403，本机其它进程伪造 X-User-Id 不能自审自批。
        $gw = (string) config('atomic.gateway_token', '');
        $given = (string) $request->headers->get('X-Gateway-Internal-Token', '');
        if ($gw === '' || $given === '' || ! hash_equals($gw, $given)) {
            throw $this->platformOnly();
        }
        $isPlatform = (bool) $request->attributes->get('ai_is_platform', false);
        $role = (string) $request->attributes->get('ai_role', AclService::ROLE_NONE);
        if (! $isPlatform || ! AclService::allows($role, 'experts')) {
            throw $this->platformOnly();
        }
    }

    protected function actorId(Request $request): int
    {
        return max(0, (int) $request->headers->get('X-User-Id', 0));
    }

    protected function actorName(Request $request): ?string
    {
        return ContentAudit::userName($request);
    }

    private function platformOnly(): ContentException
    {
        return new ContentException(403, 'AI_FORBIDDEN', '只有平台管理员可以管理 AI 内容库。');
    }
}
