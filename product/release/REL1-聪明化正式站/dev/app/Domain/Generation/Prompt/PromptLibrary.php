<?php

namespace App\Domain\Generation\Prompt;

use App\Domain\Generation\Stage;
use App\Models\AiPromptTemplate;
use RuntimeException;

/**
 * 提示词装配。代码内置默认值 + 数据库可覆盖。
 *
 * 之所以要数据库覆盖：提示词是这套系统里最需要反复调参的部分，
 * 每改一句话就发一次版不现实。ai_prompt_templates 里有生效版本就用它，
 * 没有就回退到代码里的内置版本 —— 部署时零配置也能跑。
 */
class PromptLibrary
{
    /** @var array<string, StagePrompt> 键是 stage，或 stage:variant */
    private array $prompts = [];

    public function __construct()
    {
        foreach ([new ClarifyPrompt, new OutlinePrompt, new FieldsPrompt, new ArtifactsPrompt] as $prompt) {
            $this->prompts[$prompt->stage()->value] = $prompt;
        }

        // 有专家承接时换一套提示词：模块清单从知识包来，不让模型现编；
        // 栏目树改成一个模块一次调用，模型的注意力不再被二十个模块摊薄
        $this->prompts[Stage::Clarify->value.':expert'] = new ExpertClarifyPrompt;
        $this->prompts[Stage::Outline->value.':module'] = new ExpertModuleOutlinePrompt;
    }

    /**
     * @param  array<string, mixed>  $context  可含 variant 键，选用该阶段的变体提示词
     * @return array{system: string, user: string, options: array<string, mixed>}
     */
    public function build(Stage $stage, array $context = []): array
    {
        $variant = trim((string) ($context['variant'] ?? ''));

        $variantPrompt = $variant !== '' ? ($this->prompts[$stage->value.':'.$variant] ?? null) : null;
        $prompt = $variantPrompt ?? $this->prompts[$stage->value] ?? null;

        if ($prompt === null) {
            throw new RuntimeException("阶段「{$stage->label()}」没有注册提示词。");
        }

        $built = [
            'system' => $prompt->system($context),
            'user' => $prompt->user($context),
            'options' => $prompt->options($context),
        ];

        // 契约 17 · A6 / A7：生成规则与通用模式的参考材料，追加在数据库覆盖之后（AG2）
        return PromptAugment::apply($stage->value, $this->applyOverride($stage, $built, $context, $variantPrompt !== null ? $variant : ''), $context);
    }

    /**
     * @param  array{system: string, user: string, options: array<string, mixed>}  $built
     * @return array{system: string, user: string, options: array<string, mixed>}
     */
    private function applyOverride(Stage $stage, array $built, array $context, string $variant = ''): array
    {
        /*
         * 平台后台 X4：库版本优先 + 灰度命中（按阶段 + 变体；灰度名单含本企业的版本先于全量版本）。
         * 库读不到（表 / 列还没迁移、库抖动）就用内置版：提示词库出问题不能拖垮生成。
         */
        try {
            $template = AiPromptTemplate::effectiveFor($stage, $variant, self::companyOf($context));
        } catch (\Throwable) {
            $template = null;
        }

        if ($template === null) {
            return $built;
        }

        if (is_string($template->system_prompt) && trim($template->system_prompt) !== '') {
            // 系统提示词也支持 {{key}}（只替换上下文里有的键，其余原样保留），否则从内置版复制出来的动态段（审批菜单、人设）会变成死文本
            $built['system'] = self::renderTemplate($template->system_prompt, $context, true);
        }

        if (is_string($template->user_prompt_tpl) && trim($template->user_prompt_tpl) !== '') {
            $built['user'] = self::renderTemplate($template->user_prompt_tpl, $context);
        }

        if ($template->use_reasoner) {
            $built['options']['reasoner'] = true;
        }

        if (is_string($template->model) && trim($template->model) !== '') {
            $built['options']['model'] = $template->model;
        }

        return $built;
    }

    /** 生成上下文里的企业：会话所属企业，其次显式的 company_id，再次本次请求 / 任务的记账上下文 */
    private static function companyOf(array $context): ?int
    {
        $session = $context['session'] ?? null;
        if (is_object($session) && (int) ($session->company_id ?? 0) > 0) {
            return (int) $session->company_id;
        }
        if ((int) ($context['company_id'] ?? 0) > 0) {
            return (int) $context['company_id'];
        }
        try {
            $usage = app(\App\Billing\UsageContext::class);

            return $usage->hasCompany() ? $usage->companyId() : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * 极简 {{ key }} 替换。故意不引 Blade —— 提示词模板由运维在后台粘贴，
     * 用 Blade 渲染等于把任意 PHP 执行权交出去。
     */
    public static function renderTemplate(string $template, array $context, bool $knownOnly = false): string
    {
        return (string) preg_replace_callback(
            '/\{\{\s*([a-zA-Z0-9_.]+)\s*\}\}/',
            static function (array $m) use ($context, $knownOnly): string {
                if ($knownOnly && data_get($context, $m[1]) === null) {
                    return $m[0];
                }
                $value = data_get($context, $m[1], '');

                return is_scalar($value) ? (string) $value : json_encode($value, JSON_UNESCAPED_UNICODE);
            },
            $template,
        );
    }
}
