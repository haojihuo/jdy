<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

class OrchestrationController extends Controller
{
    /**
     * 编排示例：元数据查询 → 规则校验 → 启动流程实例（仅演示链式编排，不含事务）。
     */
    public function demoOrderPipeline(Request $request)
    {
        $data = $request->validate([
            'context' => 'required|array',
            'rules' => 'required|array',
            'definition_id' => 'sometimes|string',
        ]);

        $atomic = config('atomic');

        $metadata = Http::timeout(10)->get($atomic['metadata_url'].'/api/v1/metadata/entities');
        $rules = Http::timeout(10)->post($atomic['rules_url'].'/api/v1/rules/evaluate', [
            'context' => $data['context'],
            'rules' => $data['rules'],
        ]);
        $flow = Http::timeout(10)->post($atomic['workflow_url'].'/api/v1/flows/instances', [
            'definition_id' => $data['definition_id'] ?? 'order_approval_v1',
            'context' => $data['context'],
        ]);

        return response()->json([
            'orchestration' => 'demo-order-pipeline',
            'steps' => [
                'metadata' => ['ok' => $metadata->successful(), 'status' => $metadata->status()],
                'rules' => $rules->successful() ? $rules->json() : ['error' => $rules->body()],
                'workflow' => $flow->successful() ? $flow->json() : ['error' => $flow->body()],
            ],
        ]);
    }
}
