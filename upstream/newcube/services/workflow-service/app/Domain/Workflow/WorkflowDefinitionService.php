<?php

namespace App\Domain\Workflow;

use Illuminate\Support\Str;

class WorkflowDefinitionService
{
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

    public function saveDefinition(array $payload): array
    {
        return array_merge([
            'id' => $payload['id'] ?? (string) Str::uuid(),
            'stored' => true,
        ], $payload);
    }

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
