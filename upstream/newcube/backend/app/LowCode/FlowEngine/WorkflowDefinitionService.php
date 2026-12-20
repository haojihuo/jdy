<?php

namespace App\LowCode\FlowEngine;

use Illuminate\Support\Str;

/**
 * 流程定义服务（local 模式）。
 * 提供流程定义列表、保存定义与启动实例的演示实现。
 */
class WorkflowDefinitionService
{
    /**
     * 获取流程定义列表。
     *
     * @return array<int, array<string, mixed>>
     */
    public function listDefinitions(): array
    {
        return [
            [
                'id' => 'order_approval_v1',
                'name' => '订单审批',
                'version' => 1,
                'start' => 'draft',
                'transitions' => [
                    ['from' => 'draft', 'to' => 'submitted', 'event' => 'submit'],
                    ['from' => 'submitted', 'to' => 'approved', 'event' => 'approve'],
                ],
            ],
        ];
    }

    /**
     * 保存流程定义并返回存储结果。
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function saveDefinition(array $payload): array
    {
        return array_merge([
            'id' => $payload['id'] ?? (string) Str::uuid(),
            'stored' => true,
        ], $payload);
    }

    /**
     * 启动流程实例并返回实例上下文。
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function startInstance(array $payload): array
    {
        return [
            'instance_id' => (string) Str::uuid(),
            'definition_id' => $payload['definition_id'] ?? 'order_approval_v1',
            'state' => 'draft',
            'context' => $payload['context'] ?? [],
        ];
    }
}
