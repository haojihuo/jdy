<?php

namespace App\Domain\Context;

use App\Domain\Attachments\AiSessionAttachment;
use App\Tools\Access\ExternalAiConsent;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 附件与联网调研受企业「外部 AI 授权」约束（AIK 集成；总控 / 用户拍板：**默认开启**）。配置 ai_models.consent.required。
 *
 * 判定（只读复用 ai_company_consents，{@see ExternalAiConsent}，不改它）：
 *   - 企业没有授权记录 → 允许（不看 tools.consent.default_allow：那是小工具「授权后启用」的口径）；
 *   - 有记录且 allow_external_ai=false（超管在「外部 AI 授权」里明确关闭 / 撤回）→ 禁止附件与联网；
 *   - 有记录且总开关开着：图片附件再看 allow_images、文档附件再看 allow_files（都是超管明确勾选的结果）。
 * 「AI 系统设置」里的企业开关（ai_context_settings，附件 / 联网，默认 true）是另一道明确关闭的入口，由调用方叠加。
 * 授权里的「服务商名单」不在这里核：名单（tools.consent.providers）只列小工具的服务商，没有 kimi。
 * 查不到行按「没有记录」（允许）；读的时候出异常（库异常，**包括表不存在**）按禁止处理（XA · RA P2-13：注释与代码对齐，安全一侧）。
 * 注意：有记录且只开了总开关时，allow_images / allow_files 缺省是 false，两类附件都会被拦——超管要在「外部 AI 授权」里另外勾选。
 */
final class ExternalAiGate
{
    public const CODE = 'EXTERNAL_AI_NOT_ALLOWED';

    private const WHERE = '如需使用，请企业超级管理员在「AI 小工具 → 外部 AI 授权」中开启';

    private static function where(): string
    {
        return \App\Domain\Generation\ExtWords::of(self::WHERE);
    }

    public static function required(): bool
    {
        return (bool) config('ai_models.consent.required', true);
    }

    /** 附件：放行回 null，否则回给用户看的原因。$kind 为 null 时只核总开关（前端能力展示用） */
    public static function attachmentBlock(int $companyId, ?string $kind = null): ?string
    {
        if (! self::required()) {
            return null;
        }
        $c = self::consent($companyId);
        if ($c === []) {
            return null;
        }
        if ($c === null || empty($c['allow_external_ai'])) {
            return '企业已关闭外部 AI，附件不能发给第三方大模型分析。'.self::where().'。';
        }
        if ($kind === AiSessionAttachment::KIND_IMAGE && empty($c['allow_images'])) {
            return '企业未授权「图片外发」，图片附件不能发给第三方大模型识别。'.self::where().'「图片外发」。';
        }
        if ($kind === AiSessionAttachment::KIND_DOCUMENT && empty($c['allow_files'])) {
            return '企业未授权「文件外发」，文档附件不能发给第三方大模型分析。'.self::where().'「文件外发」。';
        }

        return null;
    }

    /** 联网调研：放行回 null，否则回原因 */
    public static function researchBlock(int $companyId): ?string
    {
        if (! self::required()) {
            return null;
        }
        $c = self::consent($companyId);
        if ($c === []) {
            return null;
        }
        if ($c === null || empty($c['allow_external_ai'])) {
            return '企业已关闭外部 AI，本次不联网搜索、按已有知识生成（'.self::where().'）。';
        }

        return null;
    }

    /**
     * 企业的明确授权记录；没有记录回 []（= 默认允许）；读取异常回 null（= 按禁止处理）。
     *
     * @return array<string, mixed>|null
     */
    private static function consent(int $companyId): ?array
    {
        if ($companyId <= 0) {
            return null;
        }
        try {
            $c = app(ExternalAiConsent::class)->get($companyId);
        } catch (Throwable $e) {
            Log::warning('ai.context.consent_lookup_failed', ['company_id' => $companyId, 'error' => mb_substr($e->getMessage(), 0, 200)]);

            return null;
        }

        return empty($c['exists']) ? [] : $c;
    }
}
