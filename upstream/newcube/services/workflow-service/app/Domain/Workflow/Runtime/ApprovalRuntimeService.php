<?php

namespace App\Domain\Workflow\Runtime;

use App\Domain\Workflow\ApprovalFlowService;
use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 审批运行时对外服务：启流、查实例/待办、同意/拒绝。
 */
class ApprovalRuntimeService
{
    /** 列表单次返回上限；跨系统聚合时对合并后的结果再截一次 */
    private const LIST_LIMIT = 200;

    use \App\Jdy2\ViewerScope; // jdy2-xb: viewer scope

    use \App\Jdy2\FlowKindRuntime; // jdy2-r4: flow kinds

    use \App\Jdy2\StuckInstances; // jdy2-p4: stuck instances

    public function __construct(
        private readonly TenantConnectionManager $connections,
        private readonly ApprovalFlowService $templates,
        private readonly ApprovalRuntimeEngine $engine,
        private readonly ApprovalFieldVisibility $fieldVisibility = new ApprovalFieldVisibility,
        private readonly ApprovalSignaturePolicy $signaturePolicy = new ApprovalSignaturePolicy,
    ) {}

    /**
     * 启动审批：读取栏目 active 模板快照，创建实例并推进到首个待办节点。
     *
     * @param  array<string, mixed>  $formData
     * @return array{skipped?: bool, reason?: string, instance?: array}
     */
    public function start(
        int $companyId,
        int $userId,
        int $systemId,
        int $columnId,
        string $formInstanceId,
        array $formData = [],
        array $fieldMap = [],
        int $formDefinitionId = 0,
    ): array {
        // 先取模板（自身会切租户连接并 purge），再进入运行时事务，避免连接被提前释放
        $template = $this->templates->getCurrentVersion($companyId, $systemId, $columnId);

        $readiness = $this->readinessOf($template);
        if (! $readiness['ready']) {
            return ['skipped' => true, 'reason' => $readiness['reason']];
        }

        /** @var array<string, mixed> $template 上面的 ready 判定已排除 null */
        $flow = $this->flowOf($template);

        return $this->withTenant($companyId, $systemId, function (string $conn) use (
            $userId,
            $systemId,
            $columnId,
            $formInstanceId,
            $formData,
            $fieldMap,
            $formDefinitionId,
            $template,
            $flow
        ): array {
            \App\Jdy2\RuntimeGuard::lockStart($conn, $systemId, $formInstanceId); // jdy2-audit: Z-087 start lock
            $existing = DB::connection($conn)->table(ApprovalRuntimeSchema::instancesTable($systemId))
                ->where('form_instance_id', $formInstanceId)
                ->where('status', 'running')
                ->orderByDesc('id')
                ->first();
            if ($existing) {
                return ['instance' => $this->mapInstance($conn, $systemId, $existing, true)];
            }

            // jdy2-p4: start in transaction
            $instanceId = (int) DB::connection($conn)->transaction(function () use ($conn, $systemId, $columnId, $formInstanceId, $formDefinitionId, $template, $flow, $formData, $fieldMap, $userId): int {
            $instanceId = (int) DB::connection($conn)->table(ApprovalRuntimeSchema::instancesTable($systemId))->insertGetId([
                'system_id' => $systemId,
                'column_id' => $columnId,
                'form_instance_id' => $formInstanceId,
                'form_definition_id' => $formDefinitionId > 0 ? $formDefinitionId : null,
                'flow_version_id' => (int) ($template['id'] ?? 0),
                'flow_snapshot' => json_encode($flow, JSON_UNESCAPED_UNICODE),
                'form_data' => json_encode($formData, JSON_UNESCAPED_UNICODE),
                'field_map' => $fieldMap === [] ? null : json_encode($fieldMap, JSON_UNESCAPED_UNICODE),
                'status' => 'running',
                'current_node_id' => null,
                'current_path' => null,
                'initiator_id' => $userId,
                'started_at' => now(),
                'ended_at' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $instance = DB::connection($conn)->table(ApprovalRuntimeSchema::instancesTable($systemId))
                ->where('id', $instanceId)
                ->first();

            $this->engine->advanceMain($conn, $systemId, $instance, 0); // jdy2-p4: start no branch
            $this->engine->jdy2FailIfNoBranch($conn, $systemId, $instanceId);

            return $instanceId;
            });

            $fresh = DB::connection($conn)->table(ApprovalRuntimeSchema::instancesTable($systemId))
                ->where('id', $instanceId)
                ->first();

            return ['instance' => $this->mapInstance($conn, $systemId, $fresh, true)];
        });
    }

    /**
     * 表单实例最近一条审批实例的状态，以及指定操作人在其上的写入授权。
     *
     * 供 forms-service 判断「这条数据现在能不能改、能改哪些字段」：
     * 退回给发起人的单子必须能改，否则退回就成了死路；在办审批人则按节点上配的可编辑字段放行。
     * 其余已提交数据仍然锁死。
     *
     * @param  int  $viewerId  操作人平台 user_id；为 0 时不计算写入授权
     * @return array{status: string|null, instance_id: int, initiator_id: int, resume_mode: string|null, editable_field_ids: list<string>, hidden_field_ids: list<string>}
     */
    public function instanceStateByForm(
        int $companyId,
        int $systemId,
        string $formInstanceId,
        int $viewerId = 0,
    ): array {
        return $this->withTenant($companyId, $systemId, function (string $conn) use ($systemId, $formInstanceId, $viewerId): array {
            $row = DB::connection($conn)->table(ApprovalRuntimeSchema::instancesTable($systemId))
                ->where('form_instance_id', $formInstanceId)
                ->orderByDesc('id')
                ->first();

            if (! $row) {
                return [
                    'status' => null,
                    'instance_id' => 0,
                    'initiator_id' => 0,
                    'resume_mode' => null,
                    'editable_field_ids' => [],
                    'hidden_field_ids' => [],
                ];
            }

            $perms = $this->writePermissionsFor($conn, $systemId, $row, $viewerId);

            return [
                'status' => (string) $row->status,
                'instance_id' => (int) $row->id,
                'initiator_id' => (int) $row->initiator_id,
                'resume_mode' => isset($row->resume_mode) && $row->resume_mode !== null ? (string) $row->resume_mode : null,
                'editable_field_ids' => $perms['editable'],
                'hidden_field_ids' => $perms['hidden'],
            ];
        });
    }

    /**
     * 一批表单实例各自最近一条审批实例的状态、当前节点和当前审批人，供数据列表按页展示。
     *
     * 只回答「这几张单子走到哪了」，不带表单数据和字段权限；没起过审批的表单不出现在结果里。
     *
     * @param  list<string>  $formInstanceIds
     * @return list<array{form_instance_id: string, instance_id: int, status: string, current_node_id: string|null, current_node_name: string|null, pending_assignee_ids: list<int>}>
     */
    public function listStatesByForms(int $companyId, int $systemId, array $formInstanceIds, int $viewerId = 0): array // jdy2-xb: states viewer
    {
        if ($formInstanceIds === []) {
            return [];
        }

        return $this->withTenant($companyId, $systemId, function (string $conn) use ($systemId, $formInstanceIds, $viewerId): array { // jdy2-xb: states closure
            $rows = DB::connection($conn)->table(ApprovalRuntimeSchema::instancesTable($systemId))
                ->whereIn('form_instance_id', $formInstanceIds)
                ->get(['id', 'form_instance_id', 'status', 'current_node_id']);

            $latest = array_values(ApprovalInitiatedRows::latestByForm($rows));
            if ($latest === []) {
                return [];
            }

            $assigneesByInstance = $this->pendingAssigneesOf($conn, $systemId, $latest);
            $nodeNameByInstance = $this->currentNodeNamesOf($conn, $systemId, $latest);

            return $this->jdy2WithViewer($conn, $systemId, array_map(static function (object $r) use ($assigneesByInstance, $nodeNameByInstance): array { // jdy2-xb: states participant
                $id = (int) $r->id;

                return [
                    'form_instance_id' => (string) $r->form_instance_id,
                    'instance_id' => $id,
                    'status' => (string) $r->status,
                    'current_node_id' => $r->current_node_id !== null ? (string) $r->current_node_id : null,
                    'current_node_name' => $nodeNameByInstance[$id]
                        ?? ApprovalInitiatedRows::nodeNameByStatus((string) $r->status),
                    'pending_assignee_ids' => $assigneesByInstance[$id] ?? [],
                ];
            }, $latest), $viewerId); // jdy2-xb: states participant end
        });
    }

    /**
     * 操作人在该实例上可改哪些字段、看不到哪些字段。
     *
     * 只认在办的审批任务：任务已完成或实例已结束的，都不该再改数据。
     * 隐藏清单一并给出，是因为写入侧要用它兜一个数据安全问题——
     * 子表整表可替换时，审批人提交的行里没有他看不到的列，直接重写会把那些列的值抹掉。
     *
     * @return array{editable: list<string>, hidden: list<string>}
     */
    private function writePermissionsFor(string $conn, int $systemId, object $row, int $viewerId): array
    {
        $none = ['editable' => [], 'hidden' => []];

        if ($viewerId <= 0 || (string) $row->status !== 'running') {
            return $none;
        }

        $myTasks = DB::connection($conn)->table(ApprovalRuntimeSchema::tasksTable($systemId))
            ->where('instance_id', (int) $row->id)
            ->where('assignee_id', $viewerId)
            ->where('task_type', 'approve')
            ->where('status', 'pending')
            ->get()
            ->map(static fn ($t): array => ['id' => (int) $t->id, 'node_id' => (string) $t->node_id])
            ->all();

        if ($myTasks === []) {
            return $none;
        }

        $snapshot = json_decode((string) $row->flow_snapshot, true);
        $snapshot = is_array($snapshot) ? $snapshot : [];

        return [
            'editable' => $this->fieldVisibility->editableFieldIds($snapshot, $myTasks),
            'hidden' => $this->fieldVisibility->hiddenFieldIds($snapshot, $myTasks),
        ];
    }

    /**
     * 被退回的单子重新提交：刷新表单数据快照后让流程继续。
     *
     * 走的是同一条实例，不是重新启流——重新启流会另起一条审批，
     * 退回前那些审批记录就跟这张单子失联了。
     *
     * @param  array<string, mixed>  $formData
     * @param  array{codes?: array<string, string>, subforms?: array<string, string>}  $fieldMap
     * @return array{skipped?: bool, reason?: string, instance?: array}
     */
    public function resubmit(
        int $companyId,
        int $userId,
        int $systemId,
        string $formInstanceId,
        array $formData = [],
        array $fieldMap = [],
        int $formDefinitionId = 0,
    ): array {
        return $this->withTenant($companyId, $systemId, function (string $conn) use (
            $userId,
            $systemId,
            $formInstanceId,
            $formData,
            $fieldMap,
            $formDefinitionId
        ): array {
            return $this->jdy2Transaction($conn, function () use (
                $conn,
                $userId,
                $systemId,
                $formInstanceId,
                $formData,
                $fieldMap,
                $formDefinitionId
            ): array {
                $table = ApprovalRuntimeSchema::instancesTable($systemId);
                $instance = DB::connection($conn)->table($table)
                    ->where('form_instance_id', $formInstanceId)
                    ->where('status', 'returned')
                    ->orderByDesc('id')
                    ->lockForUpdate()
                    ->first();
                if (! $instance) {
                    return ['skipped' => true, 'reason' => 'no_returned_instance'];
                }

                // 发起人改过数据，审批人要看到的是新的这一份
                $update = [
                    'form_data' => json_encode($formData, JSON_UNESCAPED_UNICODE),
                    'updated_at' => now(),
                ];
                if ($fieldMap !== []) {
                    $update['field_map'] = json_encode($fieldMap, JSON_UNESCAPED_UNICODE);
                }
                if ($formDefinitionId > 0) {
                    $update['form_definition_id'] = $formDefinitionId;
                }
                DB::connection($conn)->table($table)->where('id', (int) $instance->id)->update($update);

                $this->engine->resubmit(
                    $conn,
                    $systemId,
                    DB::connection($conn)->table($table)->where('id', (int) $instance->id)->first(),
                    $userId
                );
                $this->engine->jdy2FailIfNoBranch($conn, $systemId, (int) $instance->id); // jdy2-p4: resubmit no branch

                $fresh = DB::connection($conn)->table($table)->where('id', (int) $instance->id)->first();

                return ['instance' => $this->mapInstance($conn, $systemId, $fresh, true)];
            });
        });
    }

    /**
     * 审批人在审批过程中改了表单，把改动同步进实例快照。
     *
     * 只接受该审批人被授权改的字段，来件里的其余键一律丢弃：授权判定必须在服务端做完，
     * 否则前端置灰就成了唯一防线。改动逐条写进 _approval_actions 留痕。
     *
     * @param  array<string, mixed>  $formData  审批人提交的整份表单数据
     * @return array{skipped?: bool, reason?: string, changed?: int, form_data?: array<string, mixed>}
     */
    public function syncFormData(
        int $companyId,
        int $actorId,
        int $systemId,
        string $formInstanceId,
        array $formData,
        bool $resync = false, // jdy2-xb: resync —— 不是这个人改的，只是把审批里的旧值补成单子上的
        array $serverFields = [], // jdy2-auto: server fields —— 由表单服务算出来的公式字段，他没有权限也要跟着单子更新
    ): array {
        return $this->withTenant($companyId, $systemId, function (string $conn) use (
            $actorId,
            $systemId,
            $formInstanceId,
            $formData,
            $resync,
            $serverFields
        ): array {
            return $this->jdy2Transaction($conn, function () use (
                $conn,
                $actorId,
                $systemId,
                $formInstanceId,
                $formData,
                $resync,
                $serverFields
            ): array {
                $table = ApprovalRuntimeSchema::instancesTable($systemId);
                $instance = DB::connection($conn)->table($table)
                    ->where('form_instance_id', $formInstanceId)
                    ->where('status', 'running')
                    ->orderByDesc('id')
                    ->lockForUpdate()
                    ->first();
                if (! $instance) {
                    return ['skipped' => true, 'reason' => 'no_running_instance'];
                }

                $editable = $this->writePermissionsFor($conn, $systemId, $instance, $actorId)['editable'];
                if ($editable === []) {
                    return ['skipped' => true, 'reason' => 'no_editable_fields'];
                }

                $map = json_decode((string) ($instance->field_map ?? ''), true);
                $map = is_array($map) ? $map : [];
                // jdy2-xi: sync values
                $jdy2Map = \App\Jdy2\FormulaValues::fromSync($map, $formData);
                if ($jdy2Map !== $map) {
                    $map = $jdy2Map;
                    DB::connection($conn)->table($table)->where('id', (int) $instance->id)->update(['field_map' => json_encode($map, JSON_UNESCAPED_UNICODE)]);
                }
                $stored = json_decode((string) $instance->form_data, true);
                // jdy2-xb: resync whole —— 补旧值时照单子整份补：没授权的字段、明细的行数也要一致，不然只授权一列的人会一直对不上。
                // 只有表单服务会带 resync，内容是它刚从库里读的
                $granted = $editable;
                $editable = array_values(array_unique(array_map('strval', [...$editable, ...$serverFields]))); // jdy2-auto: server fields
                if ($resync) {
                    $columns = is_array($map['subforms'] ?? null) ? $map['subforms'] : [];
                    $editable = array_values(array_unique(array_map('strval', [
                        ...array_keys(array_diff_key(is_array($map['codes'] ?? null) ? $map['codes'] : [], $columns)),
                        ...array_values($columns),
                        ...array_filter($granted, static fn ($id): bool => ! isset($columns[$id])),
                    ])));
                }

                $patched = (new ApprovalFormPatch)->apply(
                    is_array($stored) ? $stored : [],
                    $formData,
                    $editable,
                    is_array($map['codes'] ?? null) ? $map['codes'] : [],
                    is_array($map['subforms'] ?? null) ? $map['subforms'] : [],
                );

                if ($patched['changes'] === []) {
                    return ['changed' => 0]; // jdy2-xb: sync without data (none)
                }

                DB::connection($conn)->table($table)->where('id', (int) $instance->id)->update([
                    'form_data' => json_encode($patched['data'], JSON_UNESCAPED_UNICODE),
                    'updated_at' => now(),
                ]);
                if ($resync || $serverFields !== []) { // 他没有权限的字段（补旧值时还有整张明细，里面可能有隐藏列）只记改了哪个，不记值
                    $sheets = $resync ? array_map('strval', array_values(is_array($map['subforms'] ?? null) ? $map['subforms'] : [])) : [];
                    $patched['changes'] = array_map(static fn (array $c): array => in_array($c['field_id'], $granted, true) && ! in_array($c['field_id'], $sheets, true)
                        ? $c : array_diff_key($c, ['before' => 1, 'after' => 1]), $patched['changes']);
                }

                DB::connection($conn)->table(ApprovalRuntimeSchema::actionsTable($systemId))->insert([
                    'instance_id' => (int) $instance->id,
                    'task_id' => null,
                    'actor_id' => $actorId,
                    'action' => 'form_updated',
                    'from_node_id' => $instance->current_node_id !== null ? (string) $instance->current_node_id : null,
                    'to_node_id' => null,
                    'payload' => json_encode(['changes' => $patched['changes']] + ($resync ? ['resync' => true] : []), JSON_UNESCAPED_UNICODE),
                    'created_at' => now(),
                ]);

                return ['changed' => count($patched['changes'])]; // jdy2-xb: sync without data (some)
            });
        });
    }

    /**
     * 栏目当前能否发起审批。供 forms-service 在流程表单正式提交前预检，
     * 与 start() 共用同一套判定，避免出现「提交放行但启流被跳过」的错配。
     *
     * @return array{ready: bool, reason: string|null}
     */
    public function checkStartReadiness(int $companyId, int $systemId, int $columnId): array
    {
        return $this->readinessOf($this->templates->getCurrentVersion($companyId, $systemId, $columnId));
    }

    /**
     * 判定模板是否可用于启流：必须有启用中的版本，且流程至少有一个节点。
     *
     * @param  array<string, mixed>|null  $template
     * @return array{ready: bool, reason: string|null}
     */
    private function readinessOf(?array $template): array
    {
        if ($template === null || ($template['status'] ?? '') !== ApprovalFlowService::STATUS_ACTIVE) {
            return ['ready' => false, 'reason' => 'no_active_approval_flow'];
        }

        $nodes = $this->flowOf($template)['nodes'] ?? [];
        if (! is_array($nodes) || $nodes === []) {
            return ['ready' => false, 'reason' => 'empty_flow'];
        }

        return ['ready' => true, 'reason' => null];
    }

    /**
     * @param  array<string, mixed>  $template
     * @return array<string, mixed>
     */
    private function flowOf(array $template): array
    {
        return is_array($template['flow'] ?? null) ? $template['flow'] : ['nodes' => []];
    }

    /**
     * 实例详情。只有参与人可见，且按查看人所在节点的字段权限裁剪表单数据。
     *
     * @param  int  $viewerId  查看人平台 user_id
     * @param  int  $taskId  查看人正在查看的任务；用于在其有多个任务时定位节点
     */
    public function getInstance(int $companyId, int $systemId, int $instanceId, int $viewerId, int $taskId = 0): ?array
    {
        return $this->withTenant($companyId, $systemId, function (string $conn) use ($systemId, $instanceId, $viewerId, $taskId): ?array {
            $row = DB::connection($conn)->table(ApprovalRuntimeSchema::instancesTable($systemId))
                ->where('id', $instanceId)
                ->first();
            if (! $row) {
                return null;
            }

            $data = $this->scopeToViewer($this->mapInstance($conn, $systemId, $row, true), $row, $viewerId, $taskId);
            if ($data === null) {
                return null;
            }

            $nodeId = $this->myPendingApproveNode($row, $data, $viewerId, $taskId);
            $data['rollback_targets'] = $nodeId === null
                ? []
                : $this->engine->rollbackTargets($conn, $systemId, $row, $nodeId);
            $data['transfer_candidates'] = $nodeId === null
                ? []
                : $this->engine->transferCandidatesFor($conn, $systemId, $row, $nodeId, $viewerId);
            $addSign = $nodeId === null
                ? ['candidates' => [], 'modes' => []]
                : $this->engine->addSignOptionsFor($conn, $systemId, $row, $nodeId, $viewerId);
            $data['add_sign_candidates'] = $addSign['candidates'];
            // 加签方式由节点的多人审批策略决定：会签只有「新增负责人」，或签与依次给前/后加签
            $data['add_sign_modes'] = $addSign['modes'];
            $data['can_revoke'] = $this->engine->canRevoke($conn, $systemId, $row, $viewerId);

            return $data;
        });
    }

    /**
     * 查看人当前在办的审批节点；没有在办的审批任务时为 null。
     *
     * 退回目标、转交候选人都只对「他自己手上那条待办」有意义，抄送人和已办不算。
     *
     * @param  array<string, mixed>  $data
     */
    private function myPendingApproveNode(object $row, array $data, int $viewerId, int $taskId): ?string
    {
        if ((string) $row->status !== 'running') {
            return null;
        }

        $tasks = is_array($data['tasks'] ?? null) ? $data['tasks'] : [];
        $mine = array_values(array_filter($tasks, static function ($t) use ($viewerId, $taskId): bool {
            if (! is_array($t) || (int) ($t['assignee_id'] ?? 0) !== $viewerId) {
                return false;
            }
            if (($t['task_type'] ?? 'approve') !== 'approve' || ($t['status'] ?? '') !== 'pending') {
                return false;
            }

            return $taskId <= 0 || (int) ($t['id'] ?? 0) === $taskId;
        }));

        if ($mine === []) {
            return null;
        }

        // 加签人是被临时请进来的一环，只对本次审批表态，不参与节点级的流程调度。
        // 这里返回 null，退回目标、转交候选、加签候选就一起不下发，前端也就不出这三个按钮
        if (($mine[0]['sign_mode'] ?? null) !== null) {
            return null;
        }

        return (string) $mine[0]['node_id'];
    }

    /**
     * 按查看人裁剪实例详情。
     *
     * 非参与人（既不是发起人也没有任务）当作查不到；审批人 / 抄送人还要按其所在节点的
     * 字段权限剪掉隐藏字段的值——不只是前端不渲染，接口里也不返回。
     * 发起人看的是自己提交的数据，不做裁剪。
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>|null
     */
    private function scopeToViewer(array $data, object $row, int $viewerId, int $taskId): ?array
    {
        $isInitiator = (int) $row->initiator_id === $viewerId;
        // queued 是后加签还没轮到的人：他和依次审批里排在后面的人处境一样，
        // 轮到之前不该看到这条单子，更不该提前拿到本节点的字段可见范围
        $myTasks = array_values(array_filter(
            is_array($data['tasks'] ?? null) ? $data['tasks'] : [],
            static fn ($t): bool => is_array($t)
                && (int) ($t['assignee_id'] ?? 0) === $viewerId
                && ($t['status'] ?? '') !== 'queued'
        ));

        if (! $isInitiator && $myTasks === []) {
            return null;
        }

        // jdy2-overlay: initiator editable fields
        if ($isInitiator && $myTasks !== []) {
            $data['editable_field_ids'] = $this->fieldVisibility->editableFieldIds(
                is_array($data['flow_snapshot'] ?? null) ? $data['flow_snapshot'] : [],
                array_values(array_filter(
                    $myTasks,
                    static fn (array $t): bool => ($t['task_type'] ?? '') === 'approve' && ($t['status'] ?? '') === 'pending'
                )),
                $taskId
            );
        }

        if ($isInitiator) {
            return $data;
        }

        $snapshot = is_array($data['flow_snapshot'] ?? null) ? $data['flow_snapshot'] : [];

        // 可编辑字段要下发给前端渲染成可输入控件。抄送人和已办完的审批人不该再改数据，
        // 所以只按在办的审批任务算，跟写入时的授权判定保持同一口径
        $data['editable_field_ids'] = $this->fieldVisibility->editableFieldIds(
            $snapshot,
            array_values(array_filter(
                $myTasks,
                static fn (array $t): bool => ($t['task_type'] ?? '') === 'approve' && ($t['status'] ?? '') === 'pending'
            )),
            $taskId
        );

        $hidden = $this->fieldVisibility->hiddenFieldIds($snapshot, $myTasks, $taskId);
        if ($hidden === []) {
            return $data;
        }

        $data['form_data'] = $this->fieldVisibility->strip(
            is_array($data['form_data'] ?? null) ? $data['form_data'] : [],
            $hidden,
            ApprovalFormValues::codesFromJson((string) ($row->field_map ?? ''))
        );
        $data['hidden_field_ids'] = $hidden;

        return $data;
    }

    /**
     * @return list<array>
     */
    public function listMyTasks(
        int $companyId,
        int $systemId,
        int $userId,
        string $status = 'pending',
        string $taskType = 'approve',
    ): array {
        return $this->withTenant(
            $companyId,
            $systemId,
            fn (string $conn): array => $this->queryMyTasks($conn, $systemId, $userId, $status, $taskType)
        );
    }

    /**
     * 跨系统的任务列表：待办 / 抄送 / 已处理都按这条路取，浏览器只发一次请求。
     *
     * 表按 system_id 分开，缺表的系统直接跳过（不像单系统那条路会懒建表）——
     * 聚合查询是只读的，为了凑一次列表去建一堆空表不合适。
     *
     * @param  list<int>  $systemIds  为空时扫描租户库里已建的审批系统
     * @return list<array>
     */
    public function listMyTasksAcross(
        int $companyId,
        int $userId,
        array $systemIds = [],
        string $status = 'pending',
        string $taskType = 'approve',
    ): array {
        $rows = $this->acrossSystems(
            $companyId,
            $userId,
            $systemIds,
            ApprovalRuntimeSchema::tasksTable(...),
            fn (string $conn, int $systemId): array => $this->queryMyTasks($conn, $systemId, $userId, $status, $taskType)
        );

        usort($rows, static function (array $a, array $b): int {
            return strcmp((string) ($b['created_at'] ?? ''), (string) ($a['created_at'] ?? ''));
        });

        return array_slice($rows, 0, self::LIST_LIMIT);
    }

    /**
     * @return list<array>
     */
    private function queryMyTasks(
        string $conn,
        int $systemId,
        int $userId,
        string $status,
        string $taskType,
    ): array {
        $q = DB::connection($conn)->table(ApprovalRuntimeSchema::tasksTable($systemId).' as t')
            ->join(ApprovalRuntimeSchema::instancesTable($systemId).' as i', 'i.id', '=', 't.instance_id')
            ->where('t.assignee_id', $userId)
            ->where('t.task_type', $taskType)
            ->orderByDesc('t.id')
            ->select([
                't.id',
                't.instance_id',
                't.node_id',
                't.node_name',
                't.assignee_id',
                't.task_type',
                't.status',
                't.action',
                't.comment',
                't.seq',
                // 待办列表按来源分标签，光看任务行分不出「轮到我审」和「被人打回来了」
                't.sign_mode',
                't.source',
                't.read_at',
                't.created_at',
                't.completed_at',
                'i.form_instance_id',
                'i.column_id',
                'i.system_id',
                'i.status as instance_status',
                'i.initiator_id',
                'i.form_data',
                'i.flow_snapshot', // jdy2-xb: task list columns
                'i.field_map',
                'i.flow_version_id',
            ])
            ->where('t.status', '!=', 'queued'); // 还没轮到的加签人：详情打不开，列表里也不该有

        if (($flows = $this->flowsTableIfExists($conn, $systemId)) !== null) {
            $q->leftJoin($flows.' as f', 'f.id', '=', 'i.flow_version_id')
                ->addSelect('f.version as flow_version');
        }

        if ($status !== '' && $status !== 'all') {
            $q->where('t.status', $status);
        }

        return $q->limit(self::LIST_LIMIT)->get()->map(function ($r) use ($systemId, $userId) {
            $formData = $this->jdy2TaskFormData($r, $userId); // jdy2-xb: task list values

            return [
                'id' => (int) $r->id,
                'instance_id' => (int) $r->instance_id,
                'system_id' => (int) ($r->system_id ?: $systemId),
                'node_id' => (string) $r->node_id,
                'node_name' => (string) ($r->node_name ?? ''),
                'assignee_id' => (int) $r->assignee_id,
                'task_type' => (string) ($r->task_type ?? 'approve'),
                'status' => (string) $r->status,
                'action' => $r->action,
                'comment' => $r->comment,
                'seq' => (int) $r->seq,
                'sign_mode' => $r->sign_mode,
                'source' => $r->source,
                'read_at' => $r->read_at,
                'created_at' => $r->created_at,
                'completed_at' => $r->completed_at,
                'form_instance_id' => (string) $r->form_instance_id,
                'column_id' => (int) $r->column_id,
                'instance_status' => (string) $r->instance_status,
                'initiator_id' => (int) $r->initiator_id,
                'form_data' => is_array($formData) ? $formData : [],
                'flow_version_id' => $r->flow_version_id !== null ? (int) $r->flow_version_id : null,
                'flow_version' => isset($r->flow_version) ? (int) $r->flow_version : null,
            ];
        })->all();
    }

    /**
     * 当前登录人待办条数：待审 + 退回重提。
     *
     * 任务按系统分表，这里在租户库里扫一遍已有审批表再 COUNT，避免浏览器按系统打 N 次。
     * 不传 systemIds 时按 information_schema 发现已建表的系统；表不存在的系统直接跳过，不懒建表。
     *
     * @param  list<int>  $systemIds
     */
    public function countMyPendingTodos(int $companyId, int $userId, array $systemIds = []): int
    {
        $counts = $this->acrossSystems(
            $companyId,
            $userId,
            $systemIds,
            ApprovalRuntimeSchema::tasksTable(...),
            static fn (string $conn, int $systemId): array => [
                (int) DB::connection($conn)->table(ApprovalRuntimeSchema::tasksTable($systemId))
                    ->where('assignee_id', $userId)
                    ->where('status', 'pending')
                    ->whereIn('task_type', ['approve', 'resubmit'])
                    ->count(),
            ]
        );

        return array_sum($counts);
    }

    /**
     * 在一条租户连接上遍历多个系统，把每个系统的结果拼起来。
     *
     * 表按 system_id 分开，逐系统建连接就是浏览器那套 N 次请求换个地方发生；
     * 这里只开一次连接。缺表的系统跳过，聚合是只读的，不该顺手建表。
     *
     * @param  list<int>  $systemIds  为空时扫描租户库里已建的审批系统
     * @param  \Closure(int): string  $tableOf  该系统必须已存在的表
     * @param  \Closure(string, int): list<mixed>  $fn
     * @return list<mixed>
     */
    private function acrossSystems(
        int $companyId,
        int $userId,
        array $systemIds,
        \Closure $tableOf,
        \Closure $fn,
    ): array {
        if (! config('tenant.enabled')) {
            throw new \RuntimeException('tenant mode disabled for this service');
        }
        if ($companyId <= 0) {
            throw new \InvalidArgumentException('company_id is required');
        }
        if ($userId <= 0) {
            throw new \InvalidArgumentException('user_id is required');
        }

        $this->connections->configureMysql($companyId);
        $conn = TenantConnectionManager::MYSQL_CONNECTION;

        try {
            $ids = $systemIds !== []
                ? array_values(array_unique(array_filter(
                    array_map(static fn ($id): int => (int) $id, $systemIds),
                    static fn (int $id): bool => $id > 0
                )))
                : $this->discoverApprovalSystemIds($conn, $companyId);
            $ids = \App\Support\Jdy2\SystemState::open($conn, $ids); // jdy2-close: across

            $out = [];
            foreach ($ids as $systemId) {
                if (! Schema::connection($conn)->hasTable($tableOf($systemId))) {
                    continue;
                }
                foreach ($fn($conn, $systemId) as $row) {
                    $out[] = $row;
                }
            }

            return $out;
        } finally {
            DB::purge($conn);
        }
    }

    /**
     * @return list<int>
     */
    private function discoverApprovalSystemIds(string $conn, int $companyId): array
    {
        $prefix = ApprovalRuntimeSchema::tablePrefix();
        $dbName = $this->connections->tenantMysqlDatabaseName($companyId);
        $rows = DB::connection($conn)->select(
            'select TABLE_NAME as name from information_schema.TABLES where TABLE_SCHEMA = ? and TABLE_NAME like ?',
            [$dbName, $prefix.'%_approval_tasks']
        );

        $ids = [];
        $pattern = '/^'.preg_quote($prefix, '/').'(\d+)_approval_tasks$/';
        foreach ($rows as $row) {
            if (preg_match($pattern, (string) ($row->name ?? ''), $m) === 1) {
                $ids[] = (int) $m[1];
            }
        }
        sort($ids);

        return $ids;
    }

    /**
     * @return list<array>
     */
    public function listMyInitiated(int $companyId, int $systemId, int $userId, string $status = 'all'): array
    {
        return $this->withTenant(
            $companyId,
            $systemId,
            fn (string $conn): array => $this->queryMyInitiated($conn, $systemId, $userId, $status)
        );
    }

    /**
     * 跨系统的「我发起的」，语义同 {@see listMyTasksAcross}。
     *
     * @param  list<int>  $systemIds
     * @return list<array>
     */
    public function listMyInitiatedAcross(
        int $companyId,
        int $userId,
        array $systemIds = [],
        string $status = 'all',
    ): array {
        $rows = $this->acrossSystems(
            $companyId,
            $userId,
            $systemIds,
            ApprovalRuntimeSchema::instancesTable(...),
            fn (string $conn, int $systemId): array => $this->queryMyInitiated($conn, $systemId, $userId, $status)
        );

        usort($rows, static function (array $a, array $b): int {
            $ta = (string) ($a['started_at'] ?? $a['created_at'] ?? '');
            $tb = (string) ($b['started_at'] ?? $b['created_at'] ?? '');

            return strcmp($tb, $ta);
        });

        return array_slice($rows, 0, self::LIST_LIMIT);
    }

    /**
     * @return list<array>
     */
    private function queryMyInitiated(string $conn, int $systemId, int $userId, string $status): array
    {
        $q = DB::connection($conn)->table(ApprovalRuntimeSchema::instancesTable($systemId).' as i')
            ->where('i.initiator_id', $userId)
            ->orderByDesc('i.id')
            ->select(['i.*']);

        if (($flows = $this->flowsTableIfExists($conn, $systemId)) !== null) {
            $q->leftJoin($flows.' as f', 'f.id', '=', 'i.flow_version_id')
                ->addSelect('f.version as flow_version');
        }

        if ($status !== '' && $status !== 'all') {
            $q->where('i.status', $status);
        }

        $rows = $q->limit(self::LIST_LIMIT)->get()->all();
        if ($rows === []) {
            return [];
        }

        // 当前审批人和节点名逐行去查，一页 200 条就是 400 多次查询；两处都批量取回再分发
        $assigneesByInstance = $this->pendingAssigneesOf($conn, $systemId, $rows);
        $nodeNameByInstance = $this->currentNodeNamesOf($conn, $systemId, $rows);

        $out = [];
        foreach ($rows as $r) {
            $id = (int) $r->id;
            $formData = json_decode((string) ($r->form_data ?? ''), true);

            $out[] = [
                'id' => $id,
                'system_id' => (int) ($r->system_id ?: $systemId),
                'column_id' => (int) $r->column_id,
                'form_instance_id' => (string) $r->form_instance_id,
                'status' => (string) $r->status,
                'current_node_id' => $r->current_node_id,
                'initiator_id' => (int) $r->initiator_id,
                'started_at' => $r->started_at,
                'ended_at' => $r->ended_at,
                'created_at' => $r->created_at,
                'pending_assignee_ids' => $assigneesByInstance[$id] ?? [],
                'current_node_name' => $nodeNameByInstance[$id]
                    ?? ApprovalInitiatedRows::nodeNameByStatus((string) $r->status),
                'form_data' => is_array($formData) ? $formData : [],
                'flow_version_id' => $r->flow_version_id !== null ? (int) $r->flow_version_id : null,
                'flow_version' => isset($r->flow_version) ? (int) $r->flow_version : null,
            ];
        }

        return $out;
    }

    /**
     * 这一页实例各自还挂在谁手上。
     *
     * @param  list<object>  $rows
     * @return array<int, list<int>>
     */
    private function pendingAssigneesOf(string $conn, int $systemId, array $rows): array
    {
        $tasks = DB::connection($conn)->table(ApprovalRuntimeSchema::tasksTable($systemId))
            ->whereIn('instance_id', array_map(static fn ($r): int => (int) $r->id, $rows))
            ->where('task_type', 'approve')
            ->where('status', 'pending')
            ->get(['instance_id', 'assignee_id']);

        return ApprovalInitiatedRows::assigneeIdsByInstance($tasks);
    }

    /**
     * 这一页实例当前所在节点的名字；节点运行记录里没名字的不返回，由调用方按状态兜底。
     *
     * @param  list<object>  $rows
     * @return array<int, string>
     */
    private function currentNodeNamesOf(string $conn, int $systemId, array $rows): array
    {
        $nodeIdByInstance = ApprovalInitiatedRows::currentNodeIdByInstance($rows);
        if ($nodeIdByInstance === []) {
            return [];
        }

        // node_runs 上 (instance_id, node_id) 是唯一键，一个实例在一个节点上只会有一行
        $runs = DB::connection($conn)->table(ApprovalRuntimeSchema::nodeRunsTable($systemId))
            ->whereIn('instance_id', array_keys($nodeIdByInstance))
            ->whereIn('node_id', array_values(array_unique($nodeIdByInstance)))
            ->get(['instance_id', 'node_id', 'node_name']);

        return ApprovalInitiatedRows::nodeNamesByInstance($runs, $nodeIdByInstance);
    }

    /**
     * 流程模板表；该系统还没配过审批流时表尚未建，返回 null 以跳过关联。
     */
    private function flowsTableIfExists(string $conn, int $systemId): ?string
    {
        $table = ApprovalFlowService::flowsTable($systemId);

        return Schema::connection($conn)->hasTable($table) ? $table : null;
    }

    /**
     * 取实例所用流程版本的版本号（V1/V2…），版本已被删除时返回 null。
     */
    private function flowVersionNo(string $conn, int $systemId, ?int $flowVersionId): ?int
    {
        if ($flowVersionId === null || $flowVersionId <= 0) {
            return null;
        }

        $flows = $this->flowsTableIfExists($conn, $systemId);
        if ($flows === null) {
            return null;
        }

        $version = DB::connection($conn)->table($flows)->where('id', $flowVersionId)->value('version');

        return $version !== null ? (int) $version : null;
    }

    /**
     * 发起人撤回自己发起的实例。
     *
     * 不走 actOnTask：撤回的操作人没有待办，他不站在任何节点上，拿 task 当入口就得
     * 给发起人凭空造一条任务。锁的是实例行本身，挡住「发起人点撤回的同一秒审批人点同意」。
     *
     * @return array{instance_status: string}
     */
    public function revokeInstance(
        int $companyId,
        int $systemId,
        int $instanceId,
        int $actorId,
        ?string $comment = null,
    ): array {
        return $this->withTenant($companyId, $systemId, function (string $conn) use (
            $systemId,
            $instanceId,
            $actorId,
            $comment
        ): array {
            return $this->jdy2Transaction($conn, function () use (
                $conn,
                $systemId,
                $instanceId,
                $actorId,
                $comment
            ): array {
                $instance = DB::connection($conn)->table(ApprovalRuntimeSchema::instancesTable($systemId))
                    ->where('id', $instanceId)
                    ->lockForUpdate()
                    ->first();
                if (! $instance) {
                    throw new \InvalidArgumentException('instance not found');
                }

                return $this->engine->revoke($conn, $systemId, $instance, $actorId, $comment);
            });
        });
    }

    /**
     * 抄送知会标为已读：打开详情即算看过。
     *
     * 不走 actOnTask：那条路专管推动流程，抄送人在那里会被「cc tasks cannot be acted on」
     * 挡下来——挡得对，读没读跟流程一点关系都没有，它不该有能力改变任何进度。
     *
     * 只认第一次：whereNull 之后再重读，重复打开不会把最初看到的时刻覆盖掉。
     *
     * @return array{read_at: ?string}
     */
    public function markTaskRead(int $companyId, int $systemId, int $taskId, int $actorId): array
    {
        return $this->withTenant($companyId, $systemId, function (string $conn) use (
            $systemId,
            $taskId,
            $actorId
        ): array {
            $tasks = ApprovalRuntimeSchema::tasksTable($systemId);
            $task = DB::connection($conn)->table($tasks)->where('id', $taskId)->first();
            if (! $task) {
                throw new \InvalidArgumentException('task not found');
            }
            if ((string) ($task->task_type ?? '') !== 'cc') {
                throw new \InvalidArgumentException('only cc tasks can be marked as read');
            }
            if ((int) $task->assignee_id !== $actorId) {
                throw new \InvalidArgumentException('only assignee can mark this task as read');
            }

            DB::connection($conn)->table($tasks)
                ->where('id', $taskId)
                ->whereNull('read_at')
                ->update(['read_at' => now(), 'updated_at' => now()]);

            $read = DB::connection($conn)->table($tasks)->where('id', $taskId)->value('read_at');

            return ['read_at' => $read !== null ? (string) $read : null];
        });
    }

    /**
     * @return array{task: array, instance_status: string, node_status: ?string}
     */
    public function actOnTask(
        int $companyId,
        int $systemId,
        int $taskId,
        int $actorId,
        string $action,
        ?string $comment = null,
        ?string $targetNodeId = null,
        ?string $resumeMode = null,
        int $assigneeId = 0,
        array $assigneeIds = [],
        string $signMode = '',
        int $signatureFileId = 0,
    ): array {
        return $this->withTenant($companyId, $systemId, function (string $conn) use (
            $systemId,
            $taskId,
            $actorId,
            $action,
            $comment,
            $assigneeId,
            $assigneeIds,
            $signMode,
            $targetNodeId,
            $resumeMode,
            $signatureFileId
        ): array {
            return $this->jdy2Transaction($conn, function () use (
                $conn,
                $systemId,
                $taskId,
                $actorId,
                $action,
                $comment,
                $assigneeId,
                $assigneeIds,
                $signMode,
                $targetNodeId,
                $resumeMode,
                $signatureFileId
            ): array {
                // jdy2-r4: lock instance first —— 同一单据上几个人同时确认，各自先锁自己的任务再等单据，
                // 引擎又要改别人的任务（任一确认时取消其余），会互相等成死锁；统一先锁单据
                $peekTask = DB::connection($conn)->table(ApprovalRuntimeSchema::tasksTable($systemId))
                    ->where('id', $taskId)
                    ->first(['instance_id']);
                if (! $peekTask) {
                    throw new \InvalidArgumentException('task not found');
                }
                $instance = DB::connection($conn)->table(ApprovalRuntimeSchema::instancesTable($systemId))
                    ->where('id', (int) $peekTask->instance_id)
                    ->lockForUpdate()
                    ->first();
                $task = DB::connection($conn)->table(ApprovalRuntimeSchema::tasksTable($systemId))
                    ->where('id', $taskId)
                    ->lockForUpdate()
                    ->first();
                if (! $task || (int) $task->instance_id !== (int) $peekTask->instance_id) {
                    throw new \InvalidArgumentException('task not found');
                }
                if (! $instance) {
                    throw new \InvalidArgumentException('instance not found');
                }

                $snapshot = json_decode((string) $instance->flow_snapshot, true);
                $node = FlowTreeNavigator::findNode(
                    is_array($snapshot['nodes'] ?? null) ? $snapshot['nodes'] : [],
                    (string) $task->node_id
                );
                $signature = $this->signaturePolicy->resolve($node, $signatureFileId);
                \App\Jdy2\FlowNodeKinds::assertAction($node, $action, $comment); // jdy2-r4: node kind action

                // 转交、加签都不走审批汇聚：两者都没有产生审批结论，
                // 前者是把待办换个人拿着，后者是往本节点里临时插人
                $result = match ($action) {
                    'transfer' => $this->engine->transfer(
                        $conn, $systemId, $task, $instance, $actorId, $assigneeId, $comment
                    ),
                    'addsign' => $this->engine->addSign(
                        $conn, $systemId, $task, $instance, $actorId, $assigneeIds, $signMode, $comment
                    ),
                    default => $this->engine->handleTaskAction(
                        $conn,
                        $systemId,
                        $task,
                        $instance,
                        $actorId,
                        $action,
                        $comment,
                        $targetNodeId,
                        $resumeMode
                    ),
                };

                if ($signature !== null) {
                    $this->recordSignature($conn, $systemId, $taskId, $action, $signature);
                }

                $freshTask = DB::connection($conn)->table(ApprovalRuntimeSchema::tasksTable($systemId))
                    ->where('id', $taskId)
                    ->first();

                return [
                    'task' => [
                        'id' => (int) $freshTask->id,
                        'instance_id' => (int) $freshTask->instance_id,
                        'node_id' => (string) $freshTask->node_id,
                        'status' => (string) $freshTask->status,
                        'action' => $freshTask->action,
                        'comment' => $freshTask->comment,
                        'signature_file_id' => self::nullableId($freshTask->signature_file_id ?? null),
                    ],
                    'instance_status' => $result['instance_status'],
                    'node_status' => $result['node_status'],
                ];
            }, 3); // jdy2-r4: deadlock retry（Laravel 遇死锁会整段重试）
        });
    }

    /**
     * 签名记到两处：任务上（轨迹按任务展示）和这次操作的日志 payload 上（完整留痕）。
     *
     * 加签只记日志：发起加签的任务还挂着没办完，等他回来同意时那一下另有自己的签名。
     */
    private function recordSignature(string $conn, int $systemId, int $taskId, string $action, int $fileId): void
    {
        if ($action !== 'addsign') {
            DB::connection($conn)->table(ApprovalRuntimeSchema::tasksTable($systemId))
                ->where('id', $taskId)
                ->update(['signature_file_id' => $fileId, 'updated_at' => now()]);
        }

        $actions = ApprovalRuntimeSchema::actionsTable($systemId);
        $log = DB::connection($conn)->table($actions)
            ->where('task_id', $taskId)
            ->where('action', $action)
            ->orderByDesc('id')
            ->first(['id', 'payload']);
        if (! $log) {
            return;
        }

        $payload = is_string($log->payload) ? json_decode($log->payload, true) : null;
        $payload = is_array($payload) ? $payload : [];
        $payload['signature_file_id'] = $fileId;
        DB::connection($conn)->table($actions)
            ->where('id', (int) $log->id)
            ->update(['payload' => json_encode($payload, JSON_UNESCAPED_UNICODE)]);
    }

    private static function nullableId(mixed $raw): ?int
    {
        return is_numeric($raw) && (int) $raw > 0 ? (int) $raw : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function mapInstance(string $conn, int $systemId, object $row, bool $withDetails): array
    {
        $data = [
            'id' => (int) $row->id,
            'system_id' => (int) $row->system_id,
            'column_id' => (int) $row->column_id,
            'form_instance_id' => (string) $row->form_instance_id,
            // 提交时的表单结构版本；详情页据此加载当时那版结构，缺失（旧实例）时前端回退最新版
            'form_definition_id' => isset($row->form_definition_id) && $row->form_definition_id !== null
                ? (int) $row->form_definition_id
                : null,
            'flow_version_id' => $row->flow_version_id !== null ? (int) $row->flow_version_id : null,
            'flow_version' => $this->flowVersionNo($conn, $systemId, $row->flow_version_id !== null ? (int) $row->flow_version_id : null),
            'status' => (string) $row->status,
            'current_node_id' => $row->current_node_id,
            // 退回态下发起人重新提交后的走向，供前端提示「重新提交后将重走全流程 / 回到退回节点」
            'resume_mode' => isset($row->resume_mode) && $row->resume_mode !== null ? (string) $row->resume_mode : null,
            'initiator_id' => (int) $row->initiator_id,
            'started_at' => $row->started_at,
            'ended_at' => $row->ended_at,
            'result_comment' => $row->result_comment,
            'created_at' => $row->created_at,
            'updated_at' => $row->updated_at,
        ];

        if ($withDetails) {
            $snapshot = json_decode((string) $row->flow_snapshot, true);
            $data['flow_snapshot'] = is_array($snapshot) ? $snapshot : ['nodes' => []];
            $formData = json_decode((string) ($row->form_data ?? ''), true);
            $data['form_data'] = is_array($formData) ? $formData : [];

            $data['node_runs'] = DB::connection($conn)
                ->table(ApprovalRuntimeSchema::nodeRunsTable($systemId))
                ->where('instance_id', (int) $row->id)
                ->orderBy('id')
                ->get()
                ->map(static function ($r) {
                    return [
                        'node_id' => (string) $r->node_id,
                        'node_type' => (string) $r->node_type,
                        'node_name' => $r->node_name,
                        'status' => (string) $r->status,
                        'strategy' => $r->strategy,
                        'assignee_ids' => json_decode((string) ($r->assignee_ids ?? '[]'), true) ?: [],
                        'matched_branch_id' => $r->matched_branch_id,
                        'result_action' => $r->result_action,
                        'started_at' => $r->started_at,
                        'ended_at' => $r->ended_at,
                    ];
                })->all();

            $transferredTo = $this->transferTargetsByTask($conn, $systemId, (int) $row->id);

            $data['tasks'] = DB::connection($conn)
                ->table(ApprovalRuntimeSchema::tasksTable($systemId))
                ->where('instance_id', (int) $row->id)
                ->orderBy('id')
                ->get()
                ->map(static function ($r) use ($transferredTo) {
                    return [
                        'id' => (int) $r->id,
                        'node_id' => (string) $r->node_id,
                        'node_name' => $r->node_name,
                        'assignee_id' => (int) $r->assignee_id,
                        'task_type' => (string) ($r->task_type ?? 'approve'),
                        'status' => (string) $r->status,
                        'action' => $r->action,
                        'seq' => (int) $r->seq,
                        'comment' => $r->comment,
                        'signature_file_id' => self::nullableId($r->signature_file_id ?? null),
                        // 加签这一环靠任务的建立时刻定位：发起加签的人那条待办还挂着，
                        // 没有任何已办任务能代表「他在这一刻请了人」
                        'created_at' => $r->created_at,
                        'completed_at' => $r->completed_at,
                        'transferred_to' => $transferredTo[(int) $r->id] ?? null,
                        // 非空说明这条待办是加签来的，轨迹上要标出方式和请他来的人
                        'sign_mode' => isset($r->sign_mode) && $r->sign_mode !== null ? (string) $r->sign_mode : null,
                        'parent_task_id' => isset($r->parent_task_id) && $r->parent_task_id !== null
                            ? (int) $r->parent_task_id
                            : null,
                    ];
                })->all();

            $data['add_signs'] = $this->addSignRecords($conn, $systemId, (int) $row->id);
        }

        return $data;
    }

    /**
     * 每一次加签操作本身：谁、在哪条待办上、请了谁、留了什么意见和签名。
     *
     * 加签人的任务只说明「有人被加进来了」，加签时写的意见和签名只在动作流水里，
     * 不单独列出来轨迹上就看不到。
     *
     * @return list<array<string, mixed>>
     */
    private function addSignRecords(string $conn, int $systemId, int $instanceId): array
    {
        return DB::connection($conn)->table(ApprovalRuntimeSchema::actionsTable($systemId))
            ->where('instance_id', $instanceId)
            ->where('action', 'addsign')
            ->whereNotNull('task_id')
            ->orderBy('id')
            ->get(['task_id', 'actor_id', 'from_node_id', 'payload', 'created_at'])
            ->map(static function ($r) {
                $payload = json_decode((string) ($r->payload ?? ''), true);
                $payload = is_array($payload) ? $payload : [];
                $toUserIds = is_array($payload['to_user_ids'] ?? null) ? $payload['to_user_ids'] : [];

                return [
                    'task_id' => (int) $r->task_id,
                    'actor_id' => (int) $r->actor_id,
                    'node_id' => (string) ($r->from_node_id ?? ''),
                    'mode' => is_string($payload['mode'] ?? null) ? $payload['mode'] : null,
                    'to_user_ids' => array_values(array_map(intval(...), $toUserIds)),
                    'comment' => is_string($payload['comment'] ?? null) ? $payload['comment'] : null,
                    'signature_file_id' => self::nullableId($payload['signature_file_id'] ?? null),
                    'created_at' => $r->created_at,
                ];
            })->all();
    }

    /**
     * 转出任务 id → 受让人 user_id。
     *
     * 任务表只记得「这条待办被转交了」，转给谁在动作流水里。少了这一步，
     * 轨迹上只剩一句「已转交」，接手的人要等他处理完才露面。
     *
     * @return array<int, int>
     */
    private function transferTargetsByTask(string $conn, int $systemId, int $instanceId): array
    {
        $rows = DB::connection($conn)->table(ApprovalRuntimeSchema::actionsTable($systemId))
            ->where('instance_id', $instanceId)
            ->where('action', 'transfer')
            ->whereNotNull('task_id')
            ->get(['task_id', 'payload']);

        $map = [];
        foreach ($rows as $r) {
            $payload = json_decode((string) ($r->payload ?? ''), true);
            $to = is_array($payload) ? (int) ($payload['to_user_id'] ?? 0) : 0;
            if ($to > 0) {
                $map[(int) $r->task_id] = $to;
            }
        }

        return $map;
    }

    private function withTenant(int $companyId, int $systemId, \Closure $fn): mixed
    {
        if (! config('tenant.enabled')) {
            throw new \RuntimeException('tenant mode disabled for this service');
        }
        if ($companyId <= 0) {
            throw new \InvalidArgumentException('company_id is required');
        }
        if ($systemId <= 0) {
            throw new \InvalidArgumentException('system_id is required');
        }
        \App\Release\CompanyFrozen::check($companyId); // jdy2-freeze: runtime —— 查看、发起、办理、催办都走这里
        $this->connections->configureMysql($companyId);
        $conn = TenantConnectionManager::MYSQL_CONNECTION;

        try {
            \App\Jdy2\RuntimeGuard::assertSystemExists($conn, $systemId); // jdy2-audit: Z-087 system exists
            ApprovalRuntimeSchema::ensureAll($conn, $systemId);

            return $fn($conn);
        } finally {
            \App\Jdy2\RuntimeGuard::releaseLocks($conn); // jdy2-audit: Z-087 release start lock
            DB::purge($conn);
        }
    }
}
