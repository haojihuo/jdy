<?php

namespace App\Domain\Generation\Prompt;

use App\Domain\Expert\GenericMode;
use App\Domain\Rules\RulePrompt;
use App\Domain\Rules\RuleService;
use App\Models\AiGenSession;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 各阶段提示词的追加（契约 17 · A6 / A7）：
 *   系统提示词末尾：1. 生成规则（平台 + 企业，按阶段过滤）；2. 通用模式的质量门槛（GenericMode::contextBlock）。
 *   user 消息开头：调研笔记 + 附件摘要（GenericMode::dataBlock，XA · RA P2-5）——外来内容带「不可信数据」声明、包在
 *   <reference_data> 里，不拿系统提示的权重。
 *
 * 只有调用方在上下文里带了 session 才追加；没带（老向导的某些路径、单元测试）行为与以前一致。
 * 追加在数据库覆盖（ai_prompt_templates）之后：运维改了提示词正文，规则照样生效。
 */
final class PromptAugment
{
    /**
     * @param  array{system: string, user: string, options: array<string, mixed>}  $built
     * @param  array<string, mixed>  $context
     * @return array{system: string, user: string, options: array<string, mixed>}
     */
    public static function apply(string $stage, array $built, array $context): array
    {
        $session = $context['session'] ?? null;
        if (! $session instanceof AiGenSession) {
            return $built;
        }

        $extra = self::extra($session, $stage);
        if ($extra !== '') {
            $built['system'] = rtrim($built['system'])."\n\n".$extra;
        }
        $data = self::data($session, $stage);
        if ($data !== '') {
            $built['user'] = self::withData($data, (string) $built['user']);
        }

        return $built;
    }

    /** 调研笔记 + 附件摘要（不可信数据块）；放进 user 消息，用 withData() 拼 */
    public static function data(AiGenSession $session, string $stage): string
    {
        try {
            return GenericMode::dataBlock($session, $stage);
        } catch (Throwable $e) {
            Log::warning('ai.prompt.augment_data_failed', ['session_id' => $session->id, 'stage' => $stage, 'error' => mb_substr($e->getMessage(), 0, 300)]);

            return '';
        }
    }

    /** 参考数据放在前面，本次真正的任务放在后面（以任务为准） */
    public static function withData(string $data, string $user): string
    {
        return $data === '' ? $user : $data."\n\n—— 以上是参考数据；下面是本次任务 ——\n\n".$user;
    }

    /** 给不走 PromptLibrary 的新阶段（能力匹配、需求书）直接用：只含可信的系统提示部分；参考数据用 data() 拼进 user 消息 */
    public static function extra(AiGenSession $session, string $stage): string
    {
        $parts = [];
        try {
            $rules = RulePrompt::text(app(RuleService::class)->forStage((int) $session->company_id, $stage));
            if ($rules !== '') {
                $parts[] = $rules;
            }
            $generic = GenericMode::contextBlock($session, $stage);
            if ($generic !== '') {
                $parts[] = $generic;
            }
        } catch (Throwable $e) {
            Log::warning('ai.prompt.augment_failed', ['session_id' => $session->id, 'stage' => $stage, 'error' => mb_substr($e->getMessage(), 0, 300)]);
        }

        return implode("\n\n", $parts);
    }
}
