<?php

namespace App\Domain\PlatformContent;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 平台后台 X4：AI 内容库的平台写操作审计（契约 product/23 E1：统一走 jdy-log-client → log-service）。
 *
 * 客户端只写本地 outbox（jdy_log_outbox），由 jdy-log:flush 每分钟投递；包没装上（packages/ 没同步）时退回本地日志，绝不影响业务请求。
 * 只记摘要（版本号、名单、字数、哈希），不记提示词正文。
 */
final class ContentAudit
{
    public const MODULE = 'ai_content';

    /**
     * 平台写内置专家（company_id 为 null，全租户共享）时记一条（X4：专家与知识包的平台入口）。企业改自己的专家不记。
     *
     * @param  array<string, mixed>  $diff
     */
    public static function builtinExpert(Request $request, \App\Models\AiExpert $expert, string $action, array $diff = []): void
    {
        if (! $expert->isBuiltin()) {
            return;
        }
        self::record($request, $action, array_filter([
            'target_type' => 'ai_expert',
            'target_id' => (string) $expert->id,
            'target_name' => mb_substr((string) $expert->name, 0, 100),
            'diff' => $diff === [] ? null : $diff,
        ]));
    }

    /** 网关透传的 X-User-Name 是 rawurlencode 过的（AiBridgeController） */
    public static function userName(Request $request): ?string
    {
        $raw = trim((string) $request->headers->get('X-User-Name', ''));
        if ($raw === '') {
            return null;
        }
        $name = trim(rawurldecode($raw));
        if ($name === '' || ! mb_check_encoding($name, 'UTF-8')) {
            return null;
        }

        return mb_substr((string) preg_replace('/[\x00-\x1F\x7F]/u', '', $name), 0, 64);
    }

    /** @param array<string, mixed> $fields  target_type / target_id / target_name / reason / approval_id / diff / level / result */
    public static function record(Request $request, string $action, array $fields = []): void
    {
        $base = [
            'side' => 'platform',
            'module' => self::MODULE,
            'action' => $action,
            'level' => 3,
            'actor_name' => self::userName($request),
        ];
        $record = array_filter($fields + $base, static fn ($v): bool => $v !== null && $v !== '');

        try {
            if (class_exists(\Jdy2\LogClient\LogClient::class)) {
                \Jdy2\LogClient\LogClient::auditRequest($request, $record);

                return;
            }
            Log::info('ai_content.audit', $record + [
                'actor_user_id' => (int) $request->headers->get('X-User-Id', 0),
                'actor_company_id' => (int) $request->headers->get('X-Company-Id', 0),
            ]);
        } catch (Throwable) {
            // 审计失败不影响业务
        }
    }
}
