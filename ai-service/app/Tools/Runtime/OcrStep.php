<?php

namespace App\Tools\Runtime;

use App\Billing\QuotaService;
use App\Billing\UsageContext;
use App\Models\AiToolRun;
use App\Models\AiUsageLedger;
use App\Tools\Capabilities\TencentOcr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 一次标准证照识别：调腾讯云 OCR，成功后按固定点数记一行账。
 * 单步处理的 OCR 工具和工作流里的「标准证照识别」节点共用。
 */
class OcrStep
{
    public function __construct(
        private readonly TencentOcr $ocr,
        private readonly \App\Support\Billing\BillingClient $billing,
    ) {}

    /**
     * @param  array{mime: string, base64: string}  $image
     * @return array{values: array<string, mixed>, model: string, warnings: list<string>}
     *
     * @throws ToolException
     */
    public function recognize(string $template, array $image, RunContext $ctx, AiToolRun $run): array
    {
        /*
         * 文字识别按次计（ocr_calls，契约 §3）：先预留一次（不够 402 原样透传），识别成功才提交；
         * OCR 没配置 / 调用失败时预留被释放，等于「只预留不计」。billing 不可用时放行，用量记待补账。
         */
        $r = $ctx->companyId > 0
            ? \App\Billing\ChargeScope::metered($this->billing, $ctx->companyId, 'ocr_calls', 1.0, 'ocr:'.$run->id.':'.bin2hex(random_bytes(8)),
                fn (): array => $this->ocr->recognize($template, ['mime' => $image['mime'], 'base64' => $image['base64']]),
                false, $ctx->userId, ['ref_type' => 'tool_run', 'ref_id' => $run->id, 'detail' => ['template' => $template]])
            : $this->ocr->recognize($template, ['mime' => $image['mime'], 'base64' => $image['base64']]);
        $model = 'tencent-ocr:'.$template;
        $this->charge($ctx, $run, $model);

        if (ResultChecks::on() && array_filter($r['values'], static fn ($v): bool => ! ResultChecks::empty($v)) === []) {
            // 一项都没认出来 = 没做成，刚记的账由 ChargeScope 冲回
            throw ToolException::photo('照片上没有认出内容，请重拍一张清楚的');
        }

        return ['values' => $r['values'], 'model' => $model, 'warnings' => $r['warnings'] ?? []];
    }

    private function charge(RunContext $ctx, AiToolRun $run, string $model): void
    {
        $points = max(0.0, (float) config('tools.ocr.points', 0.5));
        if ($ctx->companyId <= 0 || $points <= 0) {
            return;
        }
        try {
            $now = now();
            AiUsageLedger::query()->create([
                'company_id' => $ctx->companyId,
                'user_id' => $ctx->userId > 0 ? $ctx->userId : null,
                'period' => QuotaService::period($now),
                'scene' => UsageContext::SCENE_TOOL,
                'ref_type' => 'tool_run',
                'ref_id' => $run->id,
                'model' => mb_substr($model, 0, 64),
                'prompt_tokens' => 0,
                'completion_tokens' => 0,
                'total_tokens' => 0,
                'cache_hit_tokens' => 0,
                'multiplier' => 1,
                'points' => $points,
                'created_at' => $now,
            ]);
            Cache::forget(QuotaService::usedCacheKey($ctx->companyId, QuotaService::period($now)));
        } catch (Throwable $e) {
            Log::error('ai_tool.ocr_charge_failed', ['run_id' => $run->id, 'error' => ErrorText::log($e)]);
        }
    }
}
