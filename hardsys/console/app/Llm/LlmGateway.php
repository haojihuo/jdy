<?php

namespace App\Llm;

use App\Billing\QuotaClient;
use App\Billing\UsageReporter;
use App\Models\HsModelCall;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 控制面唯一的模型出口。
 *   chat($stage, $req, role: primary|reviewer|arbiter) —— 按路由表选模型，失败切备选，记 hs_model_calls。
 *   chatWith($model, $req)                            —— 指定模型（评测 / 冒烟用）。
 */
final class LlmGateway
{
    public function __construct(
        private readonly ModelRegistry $registry,
        private readonly OpenAiCompatibleClient $client,
        private readonly ?UsageReporter $reporter = null,
        private readonly ?QuotaClient $quota = null,
    ) {}

    public function registry(): ModelRegistry
    {
        return $this->registry;
    }

    /**
     * @param  array{purpose?:string, system_id?:int, run_id?:int, step?:string, exclude_models?:list<string>, exclude_providers?:list<string>}  $ctx
     */
    public function chat(string $stage, ChatRequest $req, string $role = 'primary', array $ctx = []): ChatResponse
    {
        // 兜底判额放在候选循环之外：额度不够不是「这家模型失败」，不能被切备选的逻辑吞掉（审计 Z-050）
        $this->quota?->guardCall((int) ($ctx['company_id'] ?? 0));
        $stageCfg = $this->registry->stage($stage);
        $req = $this->applyStageDefaults($stageCfg, $req);
        $candidates = $this->registry->candidates($stage, $role, $req->needsVision());

        $excludeModels = (array) ($ctx['exclude_models'] ?? []);
        $excludeProviders = (array) ($ctx['exclude_providers'] ?? []);
        $candidates = array_values(array_filter($candidates, function (string $m) use ($excludeModels, $excludeProviders): bool {
            if (in_array($m, $excludeModels, true)) {
                return false;
            }

            return ! in_array($this->registry->spec($m)->provider, $excludeProviders, true);
        }));

        if ($candidates === []) {
            throw new LlmException("阶段 {$stage}/{$role} 没有可用模型（检查 config/models.php 与密钥）", '-', '-', false);
        }

        $errors = [];
        foreach ($candidates as $i => $model) {
            try {
                $resp = $this->callAndLog($stage, $role, $model, $req, $ctx, $i + 1);
                if ($i > 0) {
                    Log::warning('llm.fallback_used', ['stage' => $stage, 'role' => $role, 'model' => $model, 'skipped' => array_slice($candidates, 0, $i), 'errors' => $errors]);
                }

                return $resp;
            } catch (LlmException $e) {
                $errors[$model] = $e->getMessage();
                if (! $e->retryable && $e->httpStatus !== null && $e->httpStatus < 500 && ! in_array($e->httpStatus, [401, 402, 403, 404, 429], true)) {
                    // 带 tools 的 400：经常是这家厂商不吃这套参数（智谱 1210 + function calling），换一家值得试
                    if ($req->tools && $e->httpStatus === 400) {
                        continue;
                    }
                    // 400 类参数错误：换模型大概率也错；但账号类错误（401 密钥失效 / 402、403 欠费或未开通 / 404 模型不存在）是这一家的事，切下一家
                    throw $e;
                }
                if (in_array($e->httpStatus, [401, 402, 403], true)) {
                    Log::warning('llm.account_error', ['stage' => $stage, 'model' => $model, 'status' => $e->httpStatus, 'error' => mb_substr($e->getMessage(), 0, 200)]);
                }
            }
        }

        throw new LlmException("阶段 {$stage}/{$role} 全部候选失败：".json_encode($errors, JSON_UNESCAPED_UNICODE), '-', '-', true);
    }

    /** 指定模型直连（不走阶段路由，但同样记账）。 */
    public function chatWith(string $model, ChatRequest $req, array $ctx = []): ChatResponse
    {
        $this->quota?->guardCall((int) ($ctx['company_id'] ?? 0));

        return $this->callAndLog((string) ($ctx['stage'] ?? 'direct'), 'direct', $model, $req, $ctx, 1);
    }

    /**
     * 同一阶段用「另一家厂商」再答一次（reviewer 没配时的兜底）。
     */
    public function chatDifferentProvider(string $stage, ChatRequest $req, string $avoidProvider, array $ctx = []): ChatResponse
    {
        $ctx['exclude_providers'] = array_merge((array) ($ctx['exclude_providers'] ?? []), [$avoidProvider]);

        return $this->chat($stage, $req, 'reviewer', $ctx);
    }

    /** @param array<string, mixed> $stageCfg */
    private function applyStageDefaults(array $stageCfg, ChatRequest $req): ChatRequest
    {
        $changes = [];
        if ($req->maxTokens === null && isset($stageCfg['max_tokens'])) {
            $changes['maxTokens'] = (int) $stageCfg['max_tokens'];
        }
        if ($req->effort === null && isset($stageCfg['effort'])) {
            $changes['effort'] = (string) $stageCfg['effort'];
        }
        if ($req->thinking === null && array_key_exists('thinking', $stageCfg)) {
            $changes['thinking'] = (bool) $stageCfg['thinking'];
        }

        return $changes === [] ? $req : $req->with($changes);
    }

    private function callAndLog(string $stage, string $role, string $model, ChatRequest $req, array $ctx, int $candidateIndex): ChatResponse
    {
        $spec = $this->registry->spec($model);
        $purpose = (string) ($ctx['purpose'] ?? 'pipeline');
        $row = [
            'stage' => $stage,
            'role' => $role,
            'provider' => $spec->provider,
            'model' => $model,
            'purpose' => $purpose,
            'candidate_index' => $candidateIndex,
            'system_id' => $ctx['system_id'] ?? null,
            'run_id' => $ctx['run_id'] ?? null,
            'company_id' => $ctx['company_id'] ?? null,
            'user_id' => $ctx['user_id'] ?? null,
            'step' => $ctx['step'] ?? null,
        ];
        $t0 = hrtime(true);
        try {
            $resp = $this->client->chat($model, $req, $purpose);
            $this->record($row + [
                'status' => 'ok',
                'http_status' => 200,
                'prompt_tokens' => $resp->usage['prompt_tokens'],
                'completion_tokens' => $resp->usage['completion_tokens'],
                'reasoning_tokens' => $resp->usage['reasoning_tokens'],
                'cached_tokens' => $resp->usage['cached_tokens'],
                'duration_ms' => $resp->durationMs,
                'attempts' => $resp->attempts,
                'finish_reason' => $resp->finishReason,
            ]);

            return $resp;
        } catch (LlmException $e) {
            $this->record($row + [
                'status' => 'error',
                'http_status' => $e->httpStatus,
                'duration_ms' => (int) ((hrtime(true) - $t0) / 1e6),
                'error' => mb_substr($e->getMessage(), 0, 500),
            ]);
            throw $e;
        }
    }

    /** @param array<string, mixed> $row */
    private function record(array $row): void
    {
        try {
            $call = HsModelCall::query()->create($row);
        } catch (Throwable $e) {
            // 记账失败不能影响主流程（比如评测时没有库）
            Log::debug('llm.call_log_failed', ['error' => $e->getMessage()]);

            return;
        }
        // 企业 AI 额度账本（ai-service）：有 company_id 的成功调用才记；失败只记日志
        if ($this->reporter !== null && ($row['status'] ?? '') === 'ok' && (int) ($row['company_id'] ?? 0) > 0) {
            $this->reporter->report($call);
        }
    }
}
