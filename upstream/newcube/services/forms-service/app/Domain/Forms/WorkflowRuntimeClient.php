<?php

namespace App\Domain\Forms;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * forms-service → workflow-service：表单正式提交后同步启流。
 */
class WorkflowRuntimeClient
{
    /**
     * 预检栏目当前能否发起审批（流程表单提交前用）。
     *
     * 判定逻辑在 workflow-service 一侧，这里只透传结果；
     * 拿不到结论时返回 ok=false，由调用方决定是否放行。
     *
     * @return array{ok: bool, ready?: bool, reason?: string|null, error?: string}
     */
    public function checkStartReadiness(int $companyId, int $systemId, int $columnId): array
    {
        $baseUrl = rtrim((string) config('services.workflow.url', ''), '/');
        if ($baseUrl === '') {
            return [
                'ok' => false,
                'error' => 'WORKFLOW_SERVICE_URL 未配置（forms-service）',
            ];
        }

        $url = $baseUrl.'/api/v1/approval-runtime/readiness';

        try {
            $response = Http::timeout((int) config('services.workflow.timeout', 15))
                ->acceptJson()
                ->withHeaders(['X-Company-Id' => (string) $companyId])
                ->get($url, [
                    'system_id' => $systemId,
                    'column_id' => $columnId,
                ]);

            if (! $response->successful()) {
                Log::warning('workflow_runtime.readiness_failed', [
                    'url' => $url,
                    'company_id' => $companyId,
                    'system_id' => $systemId,
                    'column_id' => $columnId,
                    'status' => $response->status(),
                    'body' => $response->json() ?? $response->body(),
                ]);

                return [
                    'ok' => false,
                    'error' => 'workflow-service 预检接口返回 HTTP '.$response->status(),
                ];
            }

            $body = $response->json();
            if (! is_array($body) || ! array_key_exists('ready', $body)) {
                return [
                    'ok' => false,
                    'error' => 'workflow-service 预检接口返回了非预期结构',
                ];
            }

            return [
                'ok' => true,
                'ready' => (bool) $body['ready'],
                'reason' => isset($body['reason']) ? (string) $body['reason'] : null,
            ];
        } catch (\Throwable $e) {
            Log::warning('workflow_runtime.readiness_exception', [
                'url' => $url,
                'company_id' => $companyId,
                'system_id' => $systemId,
                'column_id' => $columnId,
                'error' => $e->getMessage(),
            ]);

            return [
                'ok' => false,
                'error' => $e->getMessage(),
            ];
        }
    }

    /**
     * 查这条表单数据最近一条审批实例的状态，以及操作人在其上能改哪些字段。
     *
     * 只在「流程表单 + 已提交」这条本来就会被拦下的路径上调用，不会给正常提交增加往返。
     * 拿不到结论时返回 ok=false，由调用方按最保守的方式处理（继续锁死）。
     *
     * @return array{ok: bool, status?: string|null, initiator_id?: int, resume_mode?: string|null, editable_field_ids?: list<string>, hidden_field_ids?: list<string>, error?: string}
     */
    public function instanceState(int $companyId, int $systemId, string $formInstanceId, int $actorId = 0): array
    {
        $baseUrl = rtrim((string) config('services.workflow.url', ''), '/');
        if ($baseUrl === '') {
            return ['ok' => false, 'error' => 'WORKFLOW_SERVICE_URL 未配置（forms-service）'];
        }

        $url = $baseUrl.'/api/v1/approval-runtime/instance-state';

        try {
            $response = Http::timeout((int) config('services.workflow.timeout', 15))
                ->acceptJson()
                ->withHeaders([
                    'X-Company-Id' => (string) $companyId,
                    'X-User-Id' => (string) $actorId,
                ])
                ->get($url, [
                    'system_id' => $systemId,
                    'form_instance_id' => $formInstanceId,
                ]);

            if (! $response->successful()) {
                Log::warning('workflow_runtime.instance_state_failed', [
                    'url' => $url,
                    'company_id' => $companyId,
                    'form_instance_id' => $formInstanceId,
                    'status' => $response->status(),
                ]);

                return ['ok' => false, 'error' => 'workflow-service 状态接口返回 HTTP '.$response->status()];
            }

            $body = $response->json();
            if (! is_array($body) || ! array_key_exists('status', $body)) {
                return ['ok' => false, 'error' => 'workflow-service 状态接口返回了非预期结构'];
            }

            return [
                'ok' => true,
                'status' => $body['status'] !== null ? (string) $body['status'] : null,
                'initiator_id' => (int) ($body['initiator_id'] ?? 0),
                'resume_mode' => isset($body['resume_mode']) && $body['resume_mode'] !== null
                    ? (string) $body['resume_mode']
                    : null,
                'editable_field_ids' => $this->fieldIdList($body['editable_field_ids'] ?? null),
                'hidden_field_ids' => $this->fieldIdList($body['hidden_field_ids'] ?? null),
            ];
        } catch (\Throwable $e) {
            Log::warning('workflow_runtime.instance_state_exception', [
                'url' => $url,
                'company_id' => $companyId,
                'form_instance_id' => $formInstanceId,
                'error' => $e->getMessage(),
            ]);

            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * @return list<string>
     */
    private function fieldIdList(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }

        return array_values(array_filter(
            array_map(static fn ($id): string => is_scalar($id) ? trim((string) $id) : '', $raw),
            static fn (string $id): bool => $id !== ''
        ));
    }

    /**
     * 审批人在审批过程中改了表单，把改动同步进审批实例快照。
     *
     * workflow-service 会按节点上配的可编辑字段再筛一遍，这里传整份数据即可。
     *
     * @param  array<string, mixed>  $formData
     * @return array<string, mixed>
     */
    public function syncFormData(
        int $companyId,
        int $actorId,
        int $systemId,
        string $formInstanceId,
        array $formData,
        bool $resync = false, // jdy2-base: 不是这个人改的，只是把审批里的旧值补成单子上的
        array $serverFields = [], // jdy2-auto: 由服务端算出来的公式字段，审批人没有权限也要同步
    ): array {
        $baseUrl = rtrim((string) config('services.workflow.url', ''), '/');
        if ($baseUrl === '') {
            return ['ok' => false, 'error' => 'WORKFLOW_SERVICE_URL 未配置（forms-service）'];
        }

        $url = $baseUrl.'/api/v1/approval-runtime/sync-form-data';

        try {
            $response = Http::timeout((int) config('services.workflow.timeout', 15))
                ->acceptJson()
                ->withHeaders([
                    'X-Company-Id' => (string) $companyId,
                    'X-User-Id' => (string) $actorId,
                ])
                ->post($url, [
                    'system_id' => $systemId,
                    'form_instance_id' => $formInstanceId,
                    'form_data' => $formData,
                ] + ($resync ? ['resync' => true] : []) + ($serverFields !== [] ? ['server_field_ids' => $serverFields] : []));

            if (! $response->successful()) {
                Log::warning('workflow_runtime.sync_form_data_failed', [
                    'url' => $url,
                    'company_id' => $companyId,
                    'form_instance_id' => $formInstanceId,
                    'status' => $response->status(),
                ]);

                return ['ok' => false, 'error' => 'workflow-service 数据同步接口返回 HTTP '.$response->status()];
            }

            return ['ok' => true] + (is_array($response->json()) ? $response->json() : []);
        } catch (\Throwable $e) {
            Log::warning('workflow_runtime.sync_form_data_exception', [
                'url' => $url,
                'company_id' => $companyId,
                'form_instance_id' => $formInstanceId,
                'error' => $e->getMessage(),
            ]);

            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * 退回后重新提交：沿用原实例继续推进，不是重新启流。
     *
     * @param  array<string, mixed>  $formData
     * @param  array{codes?: array<string, string>, subforms?: array<string, string>}  $fieldMap
     * @return array<string, mixed>
     */
    public function resubmitApproval(
        int $companyId,
        int $userId,
        int $systemId,
        string $formInstanceId,
        array $formData = [],
        array $fieldMap = [],
        int $formDefinitionId = 0,
    ): array {
        $baseUrl = rtrim((string) config('services.workflow.url', ''), '/');
        if ($baseUrl === '') {
            return [
                'ok' => false,
                'reason' => 'workflow_url_empty',
                'error' => 'WORKFLOW_SERVICE_URL 未配置（forms-service）',
            ];
        }

        $url = $baseUrl.'/api/v1/approval-runtime/resubmit';

        try {
            $response = Http::timeout((int) config('services.workflow.timeout', 15))
                ->acceptJson()
                ->withHeaders([
                    'X-Company-Id' => (string) $companyId,
                    'X-User-Id' => (string) $userId,
                ])
                ->post($url, [
                    'system_id' => $systemId,
                    'form_instance_id' => $formInstanceId,
                    'form_data' => $formData,
                    'field_map' => $fieldMap,
                    'form_definition_id' => $formDefinitionId,
                ]);

            if (! $response->successful()) {
                Log::warning('workflow_runtime.resubmit_failed', [
                    'url' => $url,
                    'company_id' => $companyId,
                    'form_instance_id' => $formInstanceId,
                    'status' => $response->status(),
                    'body' => $response->json() ?? $response->body(),
                ]);

                return [
                    'ok' => false,
                    'reason' => 'workflow_http_error',
                    'status' => $response->status(),
                    'body' => $response->json(),
                    'error' => 'workflow-service 重新提交接口返回 HTTP '.$response->status(),
                ];
            }

            $body = $response->json();

            return is_array($body) ? ($body + ['ok' => true]) : ['ok' => true];
        } catch (\Throwable $e) {
            Log::warning('workflow_runtime.resubmit_exception', [
                'url' => $url,
                'company_id' => $companyId,
                'form_instance_id' => $formInstanceId,
                'error' => $e->getMessage(),
            ]);

            return ['ok' => false, 'reason' => 'workflow_exception', 'error' => $e->getMessage()];
        }
    }

    /**
     * @param  array<string, mixed>  $formData
     * @param  array{codes?: array<string, string>, subforms?: array<string, string>}  $fieldMap  字段 id → 存储 code / 所属子表
     * @param  int  $formDefinitionId  提交时的表单结构版本，供审批详情按当时那版渲染
     * @return array<string, mixed>
     */
    public function startApproval(
        int $companyId,
        int $userId,
        int $systemId,
        int $columnId,
        string $formInstanceId,
        array $formData = [],
        array $fieldMap = [],
        int $formDefinitionId = 0,
    ): array {
        $baseUrl = rtrim((string) config('services.workflow.url', ''), '/');
        if ($baseUrl === '') {
            return [
                'ok' => false,
                'reason' => 'workflow_url_empty',
                'error' => 'WORKFLOW_SERVICE_URL 未配置（forms-service）',
            ];
        }

        $startUrl = $baseUrl.'/api/v1/approval-runtime/start';

        try {
            Log::info('workflow_runtime.start_begin', [
                'url' => $startUrl,
                'company_id' => $companyId,
                'system_id' => $systemId,
                'column_id' => $columnId,
                'form_instance_id' => $formInstanceId,
                'user_id' => $userId,
            ]);

            $response = Http::timeout((int) config('services.workflow.timeout', 15))
                ->acceptJson()
                ->withHeaders([
                    'X-Company-Id' => (string) $companyId,
                    'X-User-Id' => (string) $userId,
                ])
                ->post($startUrl, [
                    'system_id' => $systemId,
                    'column_id' => $columnId,
                    'form_instance_id' => $formInstanceId,
                    'form_data' => $formData,
                    'field_map' => $fieldMap,
                    'form_definition_id' => $formDefinitionId,
                    'initiator_id' => $userId,
                ]);

            if (! $response->successful()) {
                Log::warning('workflow_runtime.start_failed', [
                    'url' => $startUrl,
                    'company_id' => $companyId,
                    'system_id' => $systemId,
                    'column_id' => $columnId,
                    'form_instance_id' => $formInstanceId,
                    'status' => $response->status(),
                    'body' => $response->json() ?? $response->body(),
                ]);

                return [
                    'ok' => false,
                    'reason' => 'workflow_http_error',
                    'url' => $startUrl,
                    'status' => $response->status(),
                    'body' => $response->json(),
                    'error' => 'workflow-service 启流接口返回 HTTP '.$response->status(),
                ];
            }

            $body = $response->json();
            $result = is_array($body) ? ($body + ['ok' => true, 'url' => $startUrl]) : ['ok' => true, 'url' => $startUrl];

            Log::info('workflow_runtime.start_ok', [
                'url' => $startUrl,
                'form_instance_id' => $formInstanceId,
                'skipped' => (bool) ($result['skipped'] ?? false),
                'instance_id' => $result['instance']['id'] ?? null,
            ]);

            return $result;
        } catch (\Throwable $e) {
            Log::warning('workflow_runtime.start_exception', [
                'url' => $startUrl,
                'company_id' => $companyId,
                'form_instance_id' => $formInstanceId,
                'error' => $e->getMessage(),
            ]);

            return [
                'ok' => false,
                'reason' => 'workflow_exception',
                'url' => $startUrl,
                'error' => $e->getMessage(),
            ];
        }
    }
}
