<?php

namespace App\Tools\Runtime;

use App\Infrastructure\DeepSeek\DeepSeekClient;
use App\Tools\Definition\ToolDefinition;
use Illuminate\Support\Facades\Log;

/**
 * 一次「大模型理解」：选模型 → 组提示词 → 调用 → 解析 → 不合约定就回灌修正。
 *
 * 单步处理的工具整个就是这一步；工作流里每个大模型节点也是这一步——
 * 节点被当成一个小工具（节点选进来的变量当入参、节点自己的输出项当出参），所以提示词、宽松解析、修正轮只有这一套。
 */
class PromptStep
{
    public function __construct(
        private readonly DeepSeekClient $client,
        private readonly PromptBuilder $prompts,
        private readonly OutputSchema $schema,
        private readonly ModelRouter $router,
        private readonly VisionProvider $vision,
        private readonly KnowledgeRefs $knowledgeRefs,
        private readonly \App\Support\Billing\BillingClient $billing,
    ) {}

    /**
     * @param  list<array{name: string, text: string, source: string}>  $extraKnowledge  工作流里「知识检索」节点取来的资料
     * @return array{outputs: array, confidence: array, evidence: array, sources: list<array{name: string, source: string}>, notes: string, model: string, warnings: list<string>, repair_rounds: int}
     *
     * @throws ToolException
     */
    public function run(ToolDefinition $def, ResolvedInputs $resolved, RunContext $ctx, array $extraKnowledge = []): array
    {
        $route = $this->router->route($def, $resolved->hasImages());
        if (($route['vision'] ?? false) && $resolved->hasImages() && $ctx->companyId > 0) {
            /*
             * 看图按张计（ai_vision_images，契约 §3）：先向 billing 预留这几张，不够 402 原样透传；
             * 模型调用失败就释放，成功了提交。billing 不可用时放行（小操作），用量记待补账。
             */
            return \App\Billing\ChargeScope::metered(
                $this->billing, $ctx->companyId, 'ai_vision_images', (float) count($resolved->images), 'vision:'.bin2hex(random_bytes(12)),
                fn (): array => $this->runRoute($def, $resolved, $ctx, $extraKnowledge, $route),
                false, $ctx->userId, ['ref_type' => 'tool_'.$ctx->kind, 'detail' => ['images' => count($resolved->images), 'model' => $route['model'] ?? null]],
            );
        }

        return $this->runRoute($def, $resolved, $ctx, $extraKnowledge, $route);
    }

    /**
     * @param  list<array{name: string, text: string, source: string}>  $extraKnowledge
     * @param  array<string, mixed>  $route
     * @return array{outputs: array, confidence: array, evidence: array, sources: list<array{name: string, source: string}>, notes: string, model: string, warnings: list<string>, repair_rounds: int}
     *
     * @throws ToolException
     */
    private function runRoute(ToolDefinition $def, ResolvedInputs $resolved, RunContext $ctx, array $extraKnowledge, array $route): array
    {
        $client = ($route['vision'] ?? false) ? $this->vision->client() : $this->client;
        $refs = $this->knowledgeRefs->resolve($def, $ctx->companyId);
        $knowledge = [...$refs['items'], ...$extraKnowledge];
        $messages = $this->prompts->build($def, $resolved, $ctx->form, $knowledge);
        $maxRepair = max(0, (int) config('tools.max_repair_rounds', 1));
        $warnings = $refs['warnings'];
        $rounds = 0;
        $parsed = null;
        $violations = [];

        for ($attempt = 0; $attempt <= $maxRepair; $attempt++) {
            $result = $route['json']
                ? $client->chatJson($messages, $route['options'])
                : $client->chat($messages, $route['options']);

            $parsed = OutputNormalizer::extractJson($result->content);
            if ($parsed === null) {
                if ($result->wasTruncated()) {
                    throw ToolException::own('模型输出被截断，请减少图片张数或拆分资料');
                }
                Log::warning('ai.tool.unparsable', [
                    'company_id' => $ctx->companyId,
                    'model' => $route['model'] ?? null,
                    'attempt' => $attempt,
                    'content' => ErrorText::log($result->content, 2000),
                ]);
                $violations = ['返回的不是合法 JSON，请只输出一个 JSON 对象'];
            } else {
                $outputs = is_array($parsed['outputs'] ?? null) ? $parsed['outputs'] : $parsed;
                $violations = $this->schema->violations($def, $outputs);
            }

            if ($violations === [] || $attempt === $maxRepair) {
                break;
            }
            $messages = $this->prompts->repair($messages, $result->content, $violations);
            $rounds++;
        }

        if ($parsed === null) {
            throw ToolException::unavailable('模型没有返回可解析的结果，请重试');
        }
        if ($violations !== []) {
            // 修不好的交给 normalizer 兜底（枚举外 → null），只留提示
            $warnings[] = '部分结果未完全符合约定，已按规则收口';
        }

        $outputs = is_array($parsed['outputs'] ?? null) ? $parsed['outputs'] : $parsed;

        return [
            'outputs' => $outputs,
            'confidence' => is_array($parsed['confidence'] ?? null) ? $parsed['confidence'] : [],
            'evidence' => is_array($parsed['evidence'] ?? null) ? $parsed['evidence'] : [],
            'sources' => array_map(static fn (array $i): array => ['name' => $i['name'], 'source' => $i['source']], $knowledge),
            'notes' => is_string($parsed['notes'] ?? null) ? trim($parsed['notes']) : '',
            'model' => $route['model'],
            'warnings' => $warnings,
            'repair_rounds' => $rounds,
        ];
    }
}
