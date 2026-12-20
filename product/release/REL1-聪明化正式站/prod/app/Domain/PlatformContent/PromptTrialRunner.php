<?php

namespace App\Domain\PlatformContent;

use App\Billing\Points;
use App\Billing\UsageContext;
use App\Infrastructure\Llm\ModelHealth;
use App\Domain\Generation\Prompt\PromptLibrary;
use App\Infrastructure\DeepSeek\DeepSeekException;
use App\Infrastructure\Llm\ModelGateway;
use App\Models\AiPromptTemplate;
use Throwable;

/**
 * 平台后台 X4：提示词试跑（A4 §2.5「试跑沙箱」）。
 *
 * 只调一次模型，不建会话、不写蓝图、不进生成链路；点数记到发起请求的平台企业（场景「其它」、ref_type=ai_prompt_trial），
 * 不判额（同模型探测 XA 的口径：平台自己的调试不能被额度挡住），由控制器限频。
 * 试跑的装配与 PromptLibrary 读库版本时一致：库版本的系统提示词 / user 模板非空就替换内置版，{{key}} 用试跑变量填。
 * 生成规则（PromptAugment）是按企业追加的参考材料，试跑不追加。
 */
final class PromptTrialRunner
{
    public const MAX_OUTPUT_TOKENS = 4096;

    public function __construct(private readonly ModelGateway $models) {}

    /**
     * @param  array<string, mixed>  $vars  占位变量（只收本槽位登记的键）
     * @return array<string, mixed>
     */
    public function run(string $slot, ?AiPromptTemplate $version, array $vars, ?string $userOverride, int $companyId, int $userId, int $maxTokens): array
    {
        $ctx = PromptSlots::context($slot, $vars);
        $builtin = PromptSlots::builtinWith($slot, array_filter($ctx, 'is_string'));
        if ($builtin['error'] !== null && $version === null) {
            throw new ContentException(422, 'TRIAL_UNAVAILABLE', $builtin['error']);
        }

        $system = $builtin['system'];
        $user = $builtin['user'];
        $options = $builtin['options'];
        if ($version !== null) {
            if (trim((string) $version->system_prompt) !== '') {
                $system = PromptLibrary::renderTemplate((string) $version->system_prompt, $ctx, true);
            }
            if (trim((string) $version->user_prompt_tpl) !== '') {
                $user = PromptLibrary::renderTemplate((string) $version->user_prompt_tpl, $ctx);
            }
            if ($version->use_reasoner) {
                $options['reasoner'] = true;
            }
            if (trim((string) $version->model) !== '') {
                $options['model'] = (string) $version->model;
            }
        }
        if ($userOverride !== null && trim($userOverride) !== '') {
            $user = $userOverride;
        }
        if (trim($system) === '' || trim($user) === '') {
            throw new ContentException(422, 'TRIAL_UNAVAILABLE', '装配出来的系统提示词或 user 消息是空的，请在版本里补上，或在试跑里填「user 消息」。');
        }
        if (! $this->models->isConfigured()) {
            throw new ContentException(503, 'AI_NOT_CONFIGURED', '模型密钥未配置，无法试跑。');
        }

        $options['max_tokens'] = max(256, min(self::MAX_OUTPUT_TOKENS, $maxTokens, (int) ($options['max_tokens'] ?? self::MAX_OUTPUT_TOKENS)));

        $usage = app(UsageContext::class);
        $usage->set($companyId, $userId > 0 ? $userId : null, UsageContext::SCENE_OTHER, 'ai_prompt_trial', $version?->id);
        $usage->admit();
        $started = microtime(true);
        try {
            $r = $this->models->chatJson([
                ['role' => 'system', 'content' => $system],
                ['role' => 'user', 'content' => $user],
            ], $options);
        } catch (DeepSeekException $e) {
            throw new ContentException(502, 'AI_TRIAL_FAILED', '模型调用失败：'.ModelHealth::scrub($e->getMessage()));
        } finally {
            $usage->clear();
        }

        $content = (string) $r->content;
        $json = json_decode(trim($content), true);
        $points = 0.0;
        try {
            $points = app(Points::class)->calculate($r->usage, $r->model);
        } catch (Throwable) {
        }

        return [
            'slot' => $slot,
            'version' => $version?->version,
            'model' => $r->model,
            'content' => mb_substr($content, 0, 40000),
            'truncated' => mb_strlen($content) > 40000,
            'json_ok' => is_array($json),
            'finish_reason' => $r->finishReason,
            'usage' => [
                'prompt_tokens' => $r->usage->promptTokens,
                'completion_tokens' => $r->usage->completionTokens,
                'total_tokens' => $r->usage->totalTokens,
            ],
            'points' => round($points, 2),
            'ms' => (int) round((microtime(true) - $started) * 1000),
            'system_chars' => mb_strlen($system),
            'user_chars' => mb_strlen($user),
        ];
    }
}
