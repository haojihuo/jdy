<?php

namespace App\Billing\Cost;

/**
 * 把各账本里的一条记录认成「哪个动作的哪一次」。
 *
 * run_base：同一次动作的明细共用的前缀；gap 不为 null 时，同一个 run_base 下相隔超过 gap 分钟的调用算新的一次
 * （对话改系统 5 分钟、页面助手 15 分钟），为 null 时整个 run_base 就是一次（搭一套系统 = 一个生成会话）。
 */
final class Classifier
{
    /** 看图模型：小工具里用它跑一次算「AI 看一张图」 */
    private const VISION_MODELS = ['glm-4.6v'];

    /** billing 计量项 → 动作。null = 不收进成本明细（成本在模型账本里已经算过，再收就重复了） */
    public const METERS = [
        'ocr_calls' => ['action' => 'ocr', 'rate' => 'api:ocr_tencent', 'cost_qty' => 'qty', 'agg' => false],
        'asr_minutes' => ['action' => 'asr_minute', 'rate' => 'api:asr_tencent', 'cost_qty' => 'one', 'agg' => false],
        'sms' => ['action' => 'sms', 'rate' => 'api:sms', 'cost_qty' => 'qty', 'agg' => false],
        'wps_sessions' => ['action' => 'wps_open', 'rate' => 'api:wps_open', 'cost_qty' => 'qty', 'agg' => false],
        'docgen_docs' => ['action' => 'docgen', 'rate' => 'self:server', 'cost_qty' => 'qty', 'agg' => true],
        'page_builds' => ['action' => 'page_build', 'rate' => 'self:server', 'cost_qty' => 'qty', 'agg' => true],
        'screenshots' => ['action' => 'screenshot', 'rate' => 'self:server', 'cost_qty' => 'qty', 'agg' => true],
        'df_runs' => ['action' => 'df_run', 'rate' => 'self:server', 'cost_qty' => 'qty', 'agg' => true],
        'messages' => ['action' => 'message', 'rate' => 'self:server', 'cost_qty' => 'qty', 'agg' => true],
        'survey_responses' => ['action' => 'survey', 'rate' => 'self:server', 'cost_qty' => 'qty', 'agg' => true],
        'form_import_rows' => ['action' => 'form_import', 'rate' => 'self:server', 'cost_qty' => 'qty', 'agg' => true],
        // 下面三个只是「次数」，真实花费是模型调用，已经从 AI 账本算了
        'ai_points' => null,
        'page_assist_runs' => null,
        'ai_vision_images' => null,
    ];

    /**
     * AI 账本的一行 → 动作。
     *
     * @return array{action: string, run_base: string, gap: ?int, unit_rate: ?string}
     */
    public static function aiRow(object $r): array
    {
        $scene = (string) ($r->scene ?? '');
        $refType = (string) ($r->ref_type ?? '');
        $refId = (string) ($r->ref_id ?? '');
        $model = (string) ($r->model ?? '');
        $cid = (int) $r->company_id;
        $day = substr((string) $r->created_at, 0, 10);
        $perRef = static fn (string $action, ?int $gap = null, ?string $unitRate = null): array => [
            'action' => $action,
            'run_base' => $refId !== '' && $refId !== '0' ? "{$action}:{$refType}:{$refId}" : "{$action}:c{$cid}:{$day}",
            'gap' => $gap,
            'unit_rate' => $unitRate,
        ];
        $perDay = static fn (string $action, ?string $unitRate = null): array => ['action' => $action, 'run_base' => "{$action}:c{$cid}:{$day}", 'gap' => null, 'unit_rate' => $unitRate];

        if ($model === 'kimi-web-search') {
            return $perDay('web_search', 'model:kimi-web-search');
        }
        if ($model === 'hazard-api') {
            return $perRef('hazard', null, 'api:hazard');
        }
        if ($model === 'site-ai-flat') {
            return $refType === 'site_ai_rewrite' ? $perDay('site_rewrite', 'api:site_ai_rewrite') : $perDay('site_draft', 'api:site_ai_draft');
        }
        if (str_starts_with($scene, 'hardsys')) {
            return $perDay('hardsys_ai');
        }
        if (in_array($scene, ['other', 'guide'], true) || $refType === 'ai_model_probe') {
            return $perDay('platform_ai');
        }

        return match ($scene) {
            'generate', 'demo' => $refType === 'gen_session' && $refId !== '' ? $perRef('ai_build') : $perDay('ai_other'),
            'chat' => $refType === 'gen_session' ? $perRef('ai_modify', 5) : $perDay('ai_other'),
            'insight' => $perRef('ai_ask'),
            'report' => $perRef('ai_report'),
            'custom_page' => $perRef('page_assist', 15),
            'tool' => match (true) {
                $refType === 'tool_run' && in_array($model, self::VISION_MODELS, true) => $perRef('ai_vision'),
                $refType === 'tool_run' => $perRef('ai_ask'),
                $refType === 'tool_draft' => $perRef('ai_modify', 5),
                default => $perDay('ai_other'),
            },
            default => $perDay('ai_other'),
        };
    }

    /** 每家企业每天的「平台承担 / 不扣点」动作合成一次，免得一天几千条数据工厂运行把动作表撑大 */
    public static function meterRunBase(string $action, int $cid, string $day, string $refType, string $refId, bool $agg): string
    {
        return $agg || $refId === '' ? "{$action}:c{$cid}:{$day}" : "{$action}:{$refType}:{$refId}";
    }
}
