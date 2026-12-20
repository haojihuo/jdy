<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\LowCode\FlowEngine\WorkflowDefinitionService;
use App\LowCode\Metadata\EntityMetadataService;
use App\LowCode\RulesEngine\RuleEvaluationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

/**
 * 编排网关控制器。
 * remote 模式下转发 orchestration-service，local 模式演示编排链路。
 */
class OrchestrationProxyController extends Controller
{
    /**
     * 注入编排链路依赖服务。
     */
    public function __construct(
        private readonly EntityMetadataService $metadata,
        private readonly RuleEvaluationService $rules,
        private readonly WorkflowDefinitionService $workflows
    ) {}

    /**
     * 执行 demo-order 编排流程。
     */
    public function demoOrder(Request $request)
    {
        // 入参约束编排上下文，保证后续步骤有稳定的输入结构。
        $data = $request->validate([
            'context' => 'required|array',
            'rules' => 'required|array',
            'definition_id' => 'sometimes|string',
        ]);

        if (config('atomic.mode') === 'remote') {
            // remote: 网关只做代理，实际跨域编排在独立服务执行。
            $r = Http::timeout(30)->post(
                config('atomic.orchestration_url').'/api/v1/orchestrate/demo-order',
                $data
            );

            return response()->json($r->json(), $r->status());
        }

        // local: 按固定顺序串联元数据、规则、流程，便于单体调试与演示。
        $metadata = $this->metadata->listEntities();
        $ruleResult = $this->rules->evaluate($data['context'], $data['rules']);
        $flow = $this->workflows->startInstance([
            'definition_id' => $data['definition_id'] ?? 'order_approval_v1',
            'context' => $data['context'],
        ]);

        return response()->json([
            'orchestration' => 'demo-order-pipeline',
            'mode' => 'local',
            'steps' => [
                'metadata' => ['data' => $metadata],
                'rules' => $ruleResult,
                'workflow' => $flow,
            ],
        ]);
    }
}
