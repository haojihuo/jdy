<?php

namespace App\Domain\Forms;

use App\Domain\Forms\MessagePush\FormMessagePushService;
use App\Infrastructure\Mongo\TenantMongoWriter;
use App\Services\Tenant\AppObjectNames;
use App\Services\Tenant\TenantConnectionManager;
use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use MongoDB\BSON\ObjectId;
use MongoDB\Driver\Manager;

/**
 * 表单实例提交：Mongo 存主单与子表行，MySQL 租户库存索引行（便于列表/联查）。
 *
 * 方案 B1：定义表/索引表/Mongo 集合名按 system_id 解析（开关关闭回退旧单表/集合）。
 * 隔离模式下实例接口必须显式提供 system_id（控制器从 X-System-Id 取），
 * 因为按 definition_id 无法跨应用表定位。
 */
class FormInstanceService
{
    private const STATUS_DELETED = 'deleted';

    /** 流程表单已提交数据只读；控制器按此常量映射状态码，不要改成散落的字面量 */
    public const ERR_FLOW_FORM_LOCKED = '该数据已提交审批，不能直接修改；如需变更请通过审批流程处理';

    /** 不在流程表单的只读约束内，随便改 */
    private const EDIT_FREE = 'free';

    /** 退回给发起人，改完要走重新提交而不是启流 */
    private const EDIT_RETURNED = 'returned';

    /** 在办审批人，只能改节点上标为可编辑的字段 */
    private const EDIT_APPROVER = 'approver';

    /** 发起人撤回了自己的单子，改完重新提交要另起一条审批 */
    private const EDIT_REVOKED = 'revoked';

    /** 流程表单已提交数据仅超管可删；控制器按此常量映射状态码 */
    public const ERR_FLOW_FORM_DELETE_DENIED = '该数据已提交审批，仅超级管理员可以删除';

    /** 审批人改的数据没能同步进审批快照；控制器按此前缀映射状态码，后面会拼上具体原因 */
    public const ERR_APPROVAL_SYNC_FAILED = '表单已保存，但同步到流转失败，请重试';

    /** 编辑期间记录已被别处保存；控制器按此映射 409 */
    public const ERR_INSTANCE_STALE = '记录已被他人修改，请刷新后重试';

    /** 栏目 node_type：流程表单，提交前必须已有启用的审批流 */
    private const NODE_TYPE_FLOW_FORM = 'flow_form';

    /** 栏目数据权限判定不通过时抛的几种消息；审批人写入要能识别出来并另走一条路 */
    private const ACCESS_DENIED_ERRORS = [
        'instance not found',
        'instance access denied',
        'instance mutate denied',
    ];

    public function __construct(
        private readonly TenantConnectionManager $connections,
        private readonly TenantMongoWriter $mongoWriter,
        private readonly AppObjectNames $appObjectNames,
        private readonly FormSerialNumberGenerator $serialGenerator,
        private readonly WorkflowRuntimeClient $workflowRuntime,
        private readonly FormMessagePushService $formMessagePush,
        private readonly FormUploadValueSanitizer $uploadSanitizer,
        private readonly FormReadonlyValueGuard $readonlyGuard,
        private readonly FormNumberValueNormalizer $numberNormalizer,
        private readonly FormSubmittedValueChecker $submittedValueChecker,
    ) {}

    private function defTable(int $systemId): string
    {
        return $this->appObjectNames->formDefinitions($systemId);
    }

    private function indexTable(int $systemId): string
    {
        return $this->appObjectNames->formInstancesIndex($systemId);
    }

    private function instancesColl(int $systemId): string
    {
        return $this->appObjectNames->mongoFormInstances($systemId);
    }

    /**
     * 读取表单定义的扁平字段列表（fieldSchema），供服务端流水号生成使用。
     * 失败或缺失时返回空数组，调用方需容错。
     *
     * @return array<int, array<string, mixed>>
     */
    private function loadDefinitionFieldSchema(string $dbName, int $systemId, string $mongoObjectId): array
    {
        if ($mongoObjectId === '') {
            return [];
        }

        try {
            $doc = $this->mongoWriter->findOneById($dbName, $this->appObjectNames->mongoFormSchemas($systemId), $mongoObjectId);
        } catch (\Throwable $e) {
            return [];
        }

        $schema = is_array($doc) && isset($doc['schema']) && is_array($doc['schema']) ? $doc['schema'] : [];
        $fieldSchema = $schema['fieldSchema'] ?? null;

        return is_array($fieldSchema) ? $fieldSchema : [];
    }

    /**
     * 保存成功后异步判断消息推送；失败不影响单据。草稿不发。
     *
     * @param  array<string, mixed>  $rootValues
     * @param  array<string, mixed>|null  $oldRootValues
     * @param  array<int, array<string, mixed>>  $fieldSchema
     * @param  array{created_by?: int|string|null, created_at?: string|null, updated_at?: string|null}  $instanceMeta
     */
    private function deferFormMessagePush(
        int $companyId,
        int $systemId,
        int $columnId,
        string $instanceId,
        array $rootValues,
        ?array $oldRootValues,
        bool $submitted,
        bool $firstSubmit,
        string $formKey = '',
        array $fieldSchema = [],
        array $instanceMeta = []
    ): void {
        $this->formMessagePush->deferAfterInstanceSaved([
            'company_id' => $companyId,
            'system_id' => $systemId,
            'column_id' => $columnId,
            'instance_id' => $instanceId,
            'root_values' => $rootValues,
            'old_root_values' => $oldRootValues,
            'field_schema' => $fieldSchema,
            'created_by' => $instanceMeta['created_by'] ?? null,
            'created_at' => $instanceMeta['created_at'] ?? null,
            'updated_at' => $instanceMeta['updated_at'] ?? null,
            'submitted' => $submitted,
            'first_submit' => $firstSubmit,
            'form_key' => $formKey,
            'authorization' => $this->formMessagePush->captureAuthorization(),
        ]);
    }

    /**
     * 组装审批启流 form_data：root 字段 code 键 + 子表 code 键行数组，并附带 _subforms[fieldId] 供条件引擎。
     *
     * @param  array<string, mixed>  $rootValues
     * @param  array<string, array<int, array<string, mixed>>>  $subformValues
     * @param  array<int, array<string, mixed>>  $fieldSchema
     * @return array<string, mixed>
     */
    private function buildApprovalFormData(array $rootValues, array $subformValues, array $fieldSchema, bool $withEmpty = false): array
    {
        $formData = $rootValues;
        $subformCodeById = [];

        foreach ($fieldSchema as $field) {
            if (! is_array($field)) {
                continue;
            }
            if ((string) ($field['type'] ?? '') !== 'subform') {
                continue;
            }
            $id = trim((string) ($field['id'] ?? ''));
            if ($id === '') {
                continue;
            }
            $code = trim((string) ($field['code'] ?? ''));
            $subformCodeById[$id] = $code !== '' ? $code : $id;
            if ($withEmpty) { // jdy2-base: 明细删光了也要带过去，不然审批里还是原来的行
                $subformValues += [$id => []];
            }
        }

        $byFieldId = [];
        foreach ($subformValues as $sfId => $rows) {
            if (! is_array($rows)) {
                continue;
            }
            $sfId = (string) $sfId;
            $normalized = [];
            foreach ($rows as $row) {
                if (is_array($row)) {
                    $normalized[] = $row;
                }
            }
            $byFieldId[$sfId] = $normalized;
            $cubeKey = $subformCodeById[$sfId] ?? $sfId;
            $formData[$cubeKey] = $normalized;
        }

        if ($byFieldId !== []) {
            $formData['_subforms'] = $byFieldId;
        }

        return $formData;
    }

    /**
     * 字段定位表，随启流一起交给 workflow-service。
     *
     * 审批侧（字段权限、条件分支、成员字段审批人）配的都是字段 id，而 form_data 以 code 为键，
     * 靠这张表才能把两边对上；子表列还要知道自己属于哪个子表，才能定位到行数据。
     *
     * @param  array<int, array<string, mixed>>  $fieldSchema
     * @return array{codes: array<string, string>, subforms: array<string, string>}
     */
    private function buildFieldMap(array $fieldSchema): array
    {
        $byId = [];
        foreach ($fieldSchema as $field) {
            if (is_array($field)) {
                $id = trim((string) ($field['id'] ?? ''));
                if ($id !== '') {
                    $byId[$id] = $field;
                }
            }
        }

        $codes = [];
        $subforms = [];
        foreach ($byId as $id => $field) {
            $code = trim((string) ($field['code'] ?? ''));
            $codes[$id] = $code !== '' ? $code : $id;

            $subformId = $this->subformAncestorId($field, $byId);
            if ($subformId !== '') {
                $subforms[$id] = $subformId;
            }
        }

        return ['codes' => $codes, 'subforms' => $subforms];
    }

    /**
     * 沿 parentId 上溯，找到字段所属的子表；不在子表内返回空串。
     *
     * @param  array<string, mixed>  $field
     * @param  array<string, array<string, mixed>>  $byId
     */
    private function subformAncestorId(array $field, array $byId): string
    {
        $parentId = trim((string) ($field['parentId'] ?? ''));
        $guard = 0;

        while ($parentId !== '' && isset($byId[$parentId]) && $guard < 32) {
            $guard++;
            $parent = $byId[$parentId];
            if ((string) ($parent['type'] ?? '') === 'subform') {
                return $parentId;
            }
            $parentId = trim((string) ($parent['parentId'] ?? ''));
        }

        return '';
    }

    /**
     * 表单实例写入 Mongo 前的统一预处理，所有写入路径都必须经过这里：
     * 先按设计器只读剔除（审批人编辑与单行子表不剔除），再校验本次提交的长度和数字，最后把数字字段的数字字符串转成数值。
     *
     * @param  array<int, array<string, mixed>>  $fieldSchema
     * @param  array<string, mixed>|null  $rootValues
     * @param  array<string|int, mixed>|null  $subformValues
     * @param  'create'|'update'|'none'  $readonlyMode
     * @return array{0: array<string, mixed>|null, 1: array<string|int, mixed>|null}
     */
    private function prepareWriteValues(array $fieldSchema, ?array $rootValues, ?array $subformValues, string $readonlyMode): array
    {
        \App\Jdy2\InstanceWritePolicy::assertShape($fieldSchema, $rootValues, $subformValues); // jdy2-xb: shape
        if ($readonlyMode === 'create') {
            [$rootValues, $subformValues] = $this->readonlyGuard->stripForCreate($fieldSchema, $rootValues ?? [], $subformValues ?? []);
        } elseif ($readonlyMode === 'update') {
            [$rootValues, $subformValues] = $this->readonlyGuard->strip($fieldSchema, $rootValues, $subformValues);
        }

        $this->submittedValueChecker->assertValid($fieldSchema, $rootValues, $subformValues);

        return \App\Support\FormRichTextValues::clean($fieldSchema, $this->numberNormalizer->normalize($fieldSchema, $rootValues, $subformValues)); // jdy2-xa: rich text values
    }

    /**
     * 单行子表写入用：按该子表的列定义预处理一行值。
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private function prepareSubformLineValues(string $conn, string $dbName, int $systemId, int $definitionId, string $subformFieldId, array $values): array
    {
        $objectId = (string) ($this->resolveDefinitionMongoObjectId($conn, $systemId, $definitionId) ?? '');
        $fieldSchema = $this->loadDefinitionFieldSchema($dbName, $systemId, $objectId);
        [, $subforms] = $this->prepareWriteValues($fieldSchema, null, [$subformFieldId => [$values]], 'none');
        $row = $subforms[$subformFieldId][0] ?? null;

        return is_array($row) ? $row : $values;
    }

    /**
     * 按 definition_id 从定义索引表回查 mongo_object_id（旧实例文档缺该字段时的兜底）。
     */
    private function resolveDefinitionMongoObjectId(string $conn, int $systemId, int $definitionId): ?string
    {
        $def = DB::connection($conn)->table($this->defTable($systemId))->where('id', $definitionId)->first();

        return $def === null ? null : ((string) ($def->mongo_object_id ?? '') ?: null);
    }

    private function linesColl(int $systemId): string
    {
        return $this->appObjectNames->mongoFormInstanceLines($systemId);
    }

    /**
     * 同一栏目每次保存设计器会 insert 新版 definition_id；实例按栏目归属，不按 definition 版本隔离。
     *
     * @return object{system_id: mixed, column_id: mixed, id: mixed}
     */
    private function resolveDefinitionColumnScope(string $conn, int $systemId, int $definitionId): object
    {
        $def = DB::connection($conn)->table($this->defTable($systemId))->where('id', $definitionId)->first();
        if ($def === null) {
            throw new \InvalidArgumentException('definition_id not found');
        }

        $scopeSystemId = (int) ($def->system_id ?? 0);
        $scopeColumnId = (int) ($def->column_id ?? 0);
        if ($scopeSystemId <= 0 || $scopeColumnId <= 0) {
            throw new \InvalidArgumentException('definition scope invalid');
        }

        return $def;
    }

    /**
     * @param  array<string, mixed>  $rootValues
     * @param  array<string, array<int, array<string, mixed>>>  $subformValues
     * @return array{instance_id: string, definition_id: int, mongo_instance_id: string, lines_inserted: int, tenant_mysql: string, tenant_mongodb: string}
     */
    public function store(
        int $companyId,
        int $createdBy,
        int $definitionId,
        string $submitMode,
        array $rootValues,
        array $subformValues,
        int $systemId = 0,
        string $readonlyMode = 'create' // jdy2-overlay: docgen readonly mode (param)
    ): array {
        if (! config('tenant.enabled')) {
            throw new \RuntimeException('tenant mode disabled for this service');
        }

        if ($companyId <= 0) {
            throw new \InvalidArgumentException('company_id is required');
        }

        if (! (bool) config('tenant.mongodb_enabled', true) || ! class_exists(Manager::class)) {
            throw new \RuntimeException('mongodb extension not installed or mongodb disabled');
        }
        \App\Release\CompanyFrozen::check($companyId); // jdy2-freeze: store

        $rootValues = $this->uploadSanitizer->stripUploadingFiles($rootValues);
        $subformValues = $this->uploadSanitizer->stripUploadingFilesInSubforms($subformValues);

        $this->connections->configureMysql($companyId);
        $conn = TenantConnectionManager::MYSQL_CONNECTION;
        $dbName = $this->connections->tenantMysqlDatabaseName($companyId);
        $indexTable = $this->indexTable($systemId);
        $instancesColl = $this->instancesColl($systemId);
        $linesColl = $this->linesColl($systemId);

        try {
            $this->ensureMysqlIndexTable($conn, $indexTable, $systemId);

            $def = DB::connection($conn)->table($this->defTable($systemId))->where('id', $definitionId)->first();
            if ($def === null) {
                throw new \InvalidArgumentException('definition_id not found');
            }

            $systemId = (int) ($def->system_id ?? 0);
            $columnId = (int) ($def->column_id ?? 0);
            $formKey = $def->form_key ?? null;
            \App\Support\Jdy2\SystemShut::assertWritable($conn, $systemId); // jdy2-close: store

            $status = $submitMode === 'draft' ? 'draft' : 'submitted';

            $approvalRequired = $status === 'submitted'
                && $this->resolveApprovalRequired($conn, $companyId, $systemId, $columnId);

            $definitionFieldSchema = \App\Jdy2\InstanceWritePolicy::schema($companyId, $systemId, $columnId, $this->loadDefinitionFieldSchema($dbName, $systemId, (string) ($def->mongo_object_id ?? ''))); // jdy2-xb: latest schema (store)
            [$rootValues, $subformValues] = \App\Jdy2\SubformRows::create($companyId, $createdBy, $definitionFieldSchema, $rootValues, $subformValues, $readonlyMode === 'none'); // jdy2-xb: subform rows (store)
            [$rootValues, $subformValues] = $this->prepareWriteValues($definitionFieldSchema, $rootValues, $subformValues, in_array($readonlyMode, ['create', 'none'], true) ? $readonlyMode : 'create'); // jdy2-overlay: docgen readonly mode (use)
            $counterGuard = \App\Jdy2Counter\CounterGuard::of($companyId, $conn, $systemId, $columnId); // jdy2-counter: controlled —— 由系统加减的数从 0 起，不收填的
            $rootValues = $counterGuard->create($rootValues);

            // jdy2-xi: formula check (store)
            [$rootValues, $subformValues] = \App\Jdy2Formula\FormulaGate::create($companyId, $definitionFieldSchema, $rootValues, $subformValues,
                ['system' => $systemId, 'column' => $columnId, 'user' => $createdBy, 'trusted' => $readonlyMode === 'none', 'submit' => $status === 'submitted'],
                fn (): array => $this->loadDefinitionFieldSchema($dbName, $systemId, (string) ($def->mongo_object_id ?? '')));
            if ($status === 'submitted') { // jdy2-counter: formula —— 加减的数量是公式的，由服务端算
                [$rootValues, $subformValues] = $counterGuard->formulas($definitionFieldSchema, true, '', [], static fn (): array => [], $rootValues, $subformValues);
            }

            // jdy2-g1: submit guard (store) —— 正式提交时服务端把关：必填（表单页面提交）、成员字段不能选自己；草稿、单据生成等内部写入不拦
            if ($status === 'submitted' && $readonlyMode !== 'none') {
                \App\Jdy2\SubmitGuard::check($createdBy, $definitionFieldSchema, is_array($rootValues) ? $rootValues : [], is_array($subformValues) ? $subformValues : [],
                    ['required' => \App\Jdy2\SubmitGuard::pageSubmit(), 'conn' => $conn]);
            }

            if ($readonlyMode !== 'none') { // jdy2-xb: no client serial (store)
                $rootValues = \App\Jdy2\InstanceWritePolicy::dropSerials($definitionFieldSchema, $rootValues);
            }

            // 正式提交时服务端生成流水号（草稿不占号，避免空号）；客户端传值一律被覆盖。
            $fieldSchema = [];
            if ($status === 'submitted') {
                $fieldSchema = $definitionFieldSchema;
                if ($fieldSchema !== []) {
                    $rootValues = $this->serialGenerator->fillRootValues(
                        $conn,
                        $systemId,
                        $columnId,
                        $fieldSchema,
                        $rootValues
                    );
                }
            }

            // jdy2-counter: create —— 先照规则算好要加减多少：没填数量、选错记录、暂停中的在这里就拦下，什么都不写
            $counter = \App\Jdy2Counter\CounterOp::forCreate($companyId, $conn, $systemId, $columnId, $createdBy, $status, is_array($rootValues) ? $rootValues : [], $subformValues, $counterGuard->rules());
            $counter->assertNoApproval($approvalRequired);

            // 1) Mongo: 主单
            $mongoInstanceId = $this->jdy2InsertMainDocument($conn, $indexTable, $dbName, $instancesColl, [ // jdy2-audit: Z-088 index row first
                'definition_id' => $definitionId,
                'definition_mongo_object_id' => (string) ($def->mongo_object_id ?? ''),
                'system_id' => $systemId,
                'column_id' => $columnId,
                'form_key' => $formKey,
                'status' => $status,
                'root_values' => $rootValues,
                'created_by' => $createdBy,
            ]);

            $linesInserted = 0;
            $instanceOid = new ObjectId($mongoInstanceId);

            try {
                // 2) Mongo: 子表行（每行一文档）
                foreach ($subformValues as $subformFieldId => $rows) {
                    if (! is_array($rows)) {
                        continue;
                    }

                    $lineNo = 0;
                    foreach ($rows as $row) {
                        if (! is_array($row)) {
                            continue;
                        }
                        $lineNo++;
                        $this->mongoWriter->insertDocument($dbName, $linesColl, [
                            'instance_id' => $instanceOid,
                            'subform_field_id' => (string) $subformFieldId,
                            'line_no' => $lineNo,
                            'values' => $row,
                            'created_by' => $createdBy,
                        ]);
                        $linesInserted++;
                    }
                }

                // 3) MySQL: 索引行
                $savedAt = now();
                // jdy2-audit: Z-088 finalize index row —— 索引行在写 Mongo 之前已经以 writing 占好，这里把它转正
                // jdy2-auto: record event (store) —— 普通表单首次提交的记录和索引行转正在同一个事务里；总开关关着时只做 update
                // jdy2-counter: create —— 扣数和索引行转正在同一个事务里，不够就一起回滚，走下面原来的补偿
                $counter->create($mongoInstanceId, fn () => \App\Jdy2Automation\RecordEvents::commit($conn, $companyId, $systemId, $columnId, $mongoInstanceId, $createdBy,
                    $status === 'submitted', \App\Jdy2Automation\RecordEvents::sourceOf($readonlyMode),
                    fn () => DB::connection($conn)->table($indexTable)
                    ->where('mongo_instance_id', $mongoInstanceId)
                    ->where('status', \App\Jdy2\InstanceWriteState::WRITING)
                    ->update([
                        'status' => $status,
                        'created_at' => $savedAt,
                        'updated_at' => $savedAt,
                    ])));
            } catch (\Throwable $e) {
                // 补偿：删除主单；子表行可能已写入，后续可按 instance_id 做清理，这里先保证主单不悬挂。
                $this->mongoWriter->deleteById($dbName, $mongoInstanceId, $instancesColl);
                $this->jdy2CleanupFailedStore($conn, $indexTable, $dbName, $linesColl, $mongoInstanceId); // jdy2-audit: Z-088 cleanup failed store
                throw $e;
            }

            $this->deferFormMessagePush(
                $companyId,
                $systemId,
                $columnId,
                $mongoInstanceId,
                is_array($rootValues) ? $rootValues : [],
                null,
                $status === 'submitted',
                $status === 'submitted',
                is_string($formKey) ? $formKey : '',
                is_array($fieldSchema) ? $fieldSchema : [],
                [
                    'created_by' => $createdBy,
                    'created_at' => $savedAt->format('Y-m-d H:i:s'),
                    'updated_at' => $savedAt->format('Y-m-d H:i:s'),
                ]
            );

            return $counter->warnings() + $counterGuard->notice() + [
                'instance_id' => $mongoInstanceId,
                'definition_id' => $definitionId,
                'mongo_instance_id' => $mongoInstanceId,
                'lines_inserted' => $linesInserted,
                // jdy2-xb: no database name (store)
                'approval' => ! $approvalRequired ? null : \App\Jdy2\InstanceWritePolicy::withoutFlowData( // jdy2-xb: no flow data (store)
                    $this->tryStartApproval(
                        $companyId,
                        $createdBy,
                        $systemId,
                        $columnId,
                        $mongoInstanceId,
                        $this->buildApprovalFormData(
                            is_array($rootValues) ? $rootValues : [],
                            $subformValues,
                            $fieldSchema
                        ),
                        $readonlyMode === 'none' ? $this->buildFieldMap($fieldSchema) // jdy2-xi: formula values (start)
                            : \App\Jdy2Formula\FormulaGate::fieldMap($companyId, $this->buildFieldMap($fieldSchema), $definitionFieldSchema, is_array($rootValues) ? $rootValues : [], $subformValues),
                        $definitionId
                    )
                ),
            ];
        } finally {
            DB::purge($conn);
        }
    }

    /**
     * 表单实例主列表（数据管理页）：MySQL 分页 + Mongo 主单字段值 + 各子表行数（图标列用 line_count）。
     *
     * @param  array{data_scope?: string|null, created_by_user_ids?: list<int>|null, can_create?: bool, can_read?: bool, can_mutate?: bool}|null  $access
     * @return array{items: array<int, array<string, mixed>>, pagination: array<string, int>}
     */
    public function listInstances(
        int $companyId,
        int $definitionId,
        int $page,
        int $perPage,
        int $systemId = 0,
        ?array $access = null,
        bool $includeSubformValues = false
    ): array {
        if (! config('tenant.enabled')) {
            throw new \RuntimeException('tenant mode disabled for this service');
        }

        if ($companyId <= 0 || $definitionId <= 0) {
            throw new \InvalidArgumentException('company_id and definition_id are required');
        }

        $page = max(1, $page);
        $perPage = min(100, max(1, $perPage));

        if ($access !== null && ! ($access['can_read'] ?? false)) {
            return [
                'items' => [],
                'pagination' => [
                    'total' => 0,
                    'page' => $page,
                    'per_page' => $perPage,
                    'last_page' => 1,
                ],
            ];
        }

        if (! (bool) config('tenant.mongodb_enabled', true) || ! class_exists(Manager::class)) {
            throw new \RuntimeException('mongodb extension not installed or mongodb disabled');
        }

        $this->connections->configureMysql($companyId);
        $conn = TenantConnectionManager::MYSQL_CONNECTION;
        $dbName = $this->connections->tenantMysqlDatabaseName($companyId);
        $indexTable = $this->indexTable($systemId);
        $instancesColl = $this->instancesColl($systemId);
        $linesColl = $this->linesColl($systemId);

        try {
            $this->ensureMysqlIndexTable($conn, $indexTable, $systemId);

            $def = $this->resolveDefinitionColumnScope($conn, $systemId, $definitionId);
            $scopeSystemId = (int) ($def->system_id ?? 0);
            $scopeColumnId = (int) ($def->column_id ?? 0);

            $base = DB::connection($conn)->table($indexTable)
                ->where('system_id', $scopeSystemId)
                ->where('column_id', $scopeColumnId)
                ->where('status', '!=', self::STATUS_DELETED);
            $this->applyCreatedByAccessFilter($base, $access);
            $base->where('status', '!=', \App\Jdy2\InstanceWriteState::WRITING); // jdy2-audit: Z-088 hide half-written rows

            $total = (int) (clone $base)->count();

            $offset = ($page - 1) * $perPage;

            $indexRows = (clone $base)
                ->orderByDesc('created_at')
                ->offset($offset)
                ->limit($perPage)
                ->get();

            $ids = [];
            foreach ($indexRows as $r) {
                $mid = (string) ($r->mongo_instance_id ?? '');
                if (strlen($mid) === 24) {
                    $ids[] = $mid;
                }
            }

            $mongoMap = $this->mongoWriter->findManyByIds($dbName, $instancesColl, $ids);

            $countsByInstance = [];
            $valuesByInstance = [];
            if ($ids !== []) {
                $oids = [];
                foreach ($ids as $hex) {
                    $oids[] = new ObjectId($hex);
                }

                $pipeline = [
                    ['$match' => ['instance_id' => ['$in' => $oids]]],
                    ['$group' => [
                        '_id' => ['i' => '$instance_id', 's' => '$subform_field_id'],
                        'line_count' => ['$sum' => 1],
                    ]],
                ];

                $agg = $this->mongoWriter->aggregate($dbName, $linesColl, $pipeline);
                foreach ($agg as $row) {
                    $idPart = $row['_id'] ?? [];
                    if (! is_array($idPart)) {
                        continue;
                    }
                    $instHex = isset($idPart['i']) ? (string) $idPart['i'] : '';
                    $subKey = isset($idPart['s']) ? (string) $idPart['s'] : '';
                    if ($instHex === '' || $subKey === '') {
                        continue;
                    }
                    $countsByInstance[$instHex][$subKey] = (int) ($row['line_count'] ?? 0);
                }

                if ($includeSubformValues) {
                    $valuesByInstance = $this->loadSubformValuesForInstances($dbName, $linesColl, $oids);
                }
            }

            $items = [];
            foreach ($indexRows as $row) {
                $mid = (string) ($row->mongo_instance_id ?? '');
                $doc = $mongoMap[$mid] ?? null;
                $rootValues = is_array($doc) && isset($doc['root_values']) && is_array($doc['root_values'])
                    ? $doc['root_values']
                    : [];

                $subforms = [];
                if ($mid !== '' && isset($countsByInstance[$mid])) {
                    foreach ($countsByInstance[$mid] as $fieldId => $cnt) {
                        $subforms[$fieldId] = ['line_count' => $cnt];
                    }
                }

                $item = [
                    'index_id' => (int) $row->id,
                    'mongo_instance_id' => $mid,
                    'definition_id' => (int) ($row->definition_id ?? $definitionId),
                    'status' => (string) ($row->status ?? ''),
                    'created_by' => (int) ($row->created_by ?? 0),
                    'created_at' => $this->formatMysqlDatetime($row->created_at ?? null),
                    'updated_at' => $this->formatMysqlDatetime($row->updated_at ?? null),
                    'root_values' => $rootValues,
                    'subforms' => $subforms,
                ];
                if ($includeSubformValues) {
                    $item['subform_values'] = $valuesByInstance[$mid] ?? [];
                }
                $items[] = $item;
            }

            $lastPage = (int) max(1, (int) ceil($total / $perPage));

            return [
                'items' => $items,
                'pagination' => [
                    'total' => $total,
                    'page' => $page,
                    'per_page' => $perPage,
                    'last_page' => $lastPage,
                ],
            ];
        } finally {
            DB::purge($conn);
        }
    }

    /**
     * Bulk-load subform line values for a page of instances (data-factory flatten).
     *
     * @param  list<ObjectId>  $oids
     * @return array<string, array<string, list<array<string, mixed>>>>
     */
    private function loadSubformValuesForInstances(string $dbName, string $linesColl, array $oids): array
    {
        if ($oids === []) {
            return [];
        }
        $maxLines = (int) config('forms.instance_list_max_lines', 20000);
        $lineRows = $this->mongoWriter->findLimitedSorted(
            $dbName,
            $linesColl,
            ['instance_id' => ['$in' => $oids]],
            ['instance_id' => 1, 'subform_field_id' => 1, 'line_no' => 1],
            max(1, $maxLines)
        );

        $buckets = [];
        foreach ($lineRows as $line) {
            if (! is_array($line)) {
                continue;
            }
            $instHex = $this->mongoIdToHex($line['instance_id'] ?? null);
            $sfId = trim((string) ($line['subform_field_id'] ?? ''));
            if ($instHex === '' || $sfId === '') {
                continue;
            }
            $vals = isset($line['values']) && is_array($line['values']) ? $line['values'] : [];
            $buckets[$instHex][$sfId][] = $vals;
        }

        return $buckets;
    }

    private function mongoIdToHex(mixed $raw): string
    {
        if (is_string($raw)) {
            $s = trim($raw);
            if (strlen($s) === 24 && ctype_xdigit($s)) {
                return strtolower($s);
            }

            return $s;
        }
        if (is_object($raw) && method_exists($raw, '__toString')) {
            $s = trim((string) $raw);
            if (strlen($s) === 24 && ctype_xdigit($s)) {
                return strtolower($s);
            }

            return $s;
        }
        if (is_array($raw) && isset($raw['$oid']) && is_string($raw['$oid'])) {
            return strtolower(trim($raw['$oid']));
        }

        return '';
    }

    /**
     * 单个子表字段的行分页（弹窗列表）。
     *
     * @return array{items: array<int, array<string, mixed>>, pagination: array<string, int>, mongo_instance_id: string, definition_id: int, subform_field_id: string}
     */
    public function listSubformLines(
        int $companyId,
        int $definitionId,
        string $mongoInstanceId,
        string $subformFieldId,
        int $page,
        int $perPage,
        int $systemId = 0,
        ?array $access = null
    ): array {
        if (! config('tenant.enabled')) {
            throw new \RuntimeException('tenant mode disabled for this service');
        }

        if ($companyId <= 0 || $definitionId <= 0) {
            throw new \InvalidArgumentException('company_id and definition_id are required');
        }

        if (strlen($mongoInstanceId) !== 24 || ! ctype_xdigit($mongoInstanceId)) {
            throw new \InvalidArgumentException('mongo_instance_id must be a 24-char hex ObjectId');
        }

        $subformFieldId = trim($subformFieldId);
        if ($subformFieldId === '') {
            throw new \InvalidArgumentException('subform_field_id is required');
        }

        if ($access !== null && ! ($access['can_read'] ?? false)) {
            throw new \RuntimeException('instance access denied');
        }

        if (! (bool) config('tenant.mongodb_enabled', true) || ! class_exists(Manager::class)) {
            throw new \RuntimeException('mongodb extension not installed or mongodb disabled');
        }

        $page = max(1, $page);
        $perPage = min(500, max(1, $perPage));

        $this->connections->configureMysql($companyId);
        $conn = TenantConnectionManager::MYSQL_CONNECTION;
        $dbName = $this->connections->tenantMysqlDatabaseName($companyId);
        $indexTable = $this->indexTable($systemId);
        $instancesColl = $this->instancesColl($systemId);
        $linesColl = $this->linesColl($systemId);

        try {
            $this->ensureMysqlIndexTable($conn, $indexTable, $systemId);

            $def = $this->resolveDefinitionColumnScope($conn, $systemId, $definitionId);
            $scopeSystemId = (int) ($def->system_id ?? 0);
            $scopeColumnId = (int) ($def->column_id ?? 0);

            $idxQuery = DB::connection($conn)->table($indexTable)
                ->where('system_id', $scopeSystemId)
                ->where('column_id', $scopeColumnId)
                ->where('mongo_instance_id', $mongoInstanceId);
            $this->applyCreatedByAccessFilter($idxQuery, $access);
            $idx = $idxQuery->first();

            if ($idx === null || (string) ($idx->status ?? '') === self::STATUS_DELETED) {
                throw new \RuntimeException('instance not found');
            }

            $main = $this->mongoWriter->findOneById($dbName, $instancesColl, $mongoInstanceId);
            if ($main === null) {
                throw new \RuntimeException('instance not found');
            }

            if ((int) ($main['system_id'] ?? 0) !== $scopeSystemId
                || (int) ($main['column_id'] ?? 0) !== $scopeColumnId) {
                throw new \RuntimeException('instance not found');
            }

            if ((string) ($main['status'] ?? '') === self::STATUS_DELETED) {
                throw new \RuntimeException('instance not found');
            }

            $filter = [
                'instance_id' => new ObjectId($mongoInstanceId),
                'subform_field_id' => $subformFieldId,
            ];

            $total = $this->mongoWriter->countDocuments($dbName, $linesColl, $filter);
            $offset = ($page - 1) * $perPage;
            $rows = $this->mongoWriter->findPaged($dbName, $linesColl, $filter, ['line_no' => 1], $offset, $perPage);

            $items = [];
            foreach ($rows as $line) {
                $lid = isset($line['_id']) ? (string) $line['_id'] : '';
                $items[] = [
                    'mongo_line_id' => $lid,
                    'line_no' => (int) ($line['line_no'] ?? 0),
                    'values' => isset($line['values']) && is_array($line['values']) ? $line['values'] : [],
                ];
            }

            $lastPage = (int) max(1, (int) ceil($total / $perPage));

            return [
                'mongo_instance_id' => $mongoInstanceId,
                'definition_id' => (int) ($idx->definition_id ?? $definitionId),
                'subform_field_id' => $subformFieldId,
                'items' => $items,
                'pagination' => [
                    'total' => $total,
                    'page' => $page,
                    'per_page' => $perPage,
                    'last_page' => $lastPage,
                ],
            ];
        } finally {
            DB::purge($conn);
        }
    }

    /**
     * 单条实例详情（查看/编辑回显）：结构与 POST 提交的 root_values / subform_values 对齐。
     *
     * @param  array{data_scope?: string|null, created_by_user_ids?: list<int>|null, can_create?: bool, can_read?: bool, can_mutate?: bool}|null  $access
     * @return array<string, mixed>
     */
    public function getInstanceDetail(
        int $companyId,
        int $definitionId,
        string $mongoInstanceId,
        int $systemId = 0,
        ?array $access = null
    ): array {
        if (! config('tenant.enabled')) {
            throw new \RuntimeException('tenant mode disabled for this service');
        }

        if ($companyId <= 0 || $definitionId <= 0) {
            throw new \InvalidArgumentException('company_id and definition_id are required');
        }

        if (strlen($mongoInstanceId) !== 24 || ! ctype_xdigit($mongoInstanceId)) {
            throw new \InvalidArgumentException('mongo_instance_id must be a 24-char hex ObjectId');
        }

        if ($access !== null && ! ($access['can_read'] ?? false)) {
            throw new \RuntimeException('instance access denied');
        }

        if (! (bool) config('tenant.mongodb_enabled', true) || ! class_exists(Manager::class)) {
            throw new \RuntimeException('mongodb extension not installed or mongodb disabled');
        }

        $maxLines = (int) config('forms.instance_detail_max_lines', 10000);

        $this->connections->configureMysql($companyId);
        $conn = TenantConnectionManager::MYSQL_CONNECTION;
        $dbName = $this->connections->tenantMysqlDatabaseName($companyId);
        $indexTable = $this->indexTable($systemId);
        $instancesColl = $this->instancesColl($systemId);
        $linesColl = $this->linesColl($systemId);

        try {
            $this->ensureMysqlIndexTable($conn, $indexTable, $systemId);

            $def = $this->resolveDefinitionColumnScope($conn, $systemId, $definitionId);
            $scopeSystemId = (int) ($def->system_id ?? 0);
            $scopeColumnId = (int) ($def->column_id ?? 0);

            $idxQuery = DB::connection($conn)->table($indexTable)
                ->where('system_id', $scopeSystemId)
                ->where('column_id', $scopeColumnId)
                ->where('mongo_instance_id', $mongoInstanceId);
            $this->applyCreatedByAccessFilter($idxQuery, $access);
            $idx = $idxQuery->first();

            if ($idx === null || (string) ($idx->status ?? '') === self::STATUS_DELETED) {
                throw new \RuntimeException('instance not found');
            }

            $main = $this->mongoWriter->findOneById($dbName, $instancesColl, $mongoInstanceId);
            if ($main === null) {
                throw new \RuntimeException('instance not found');
            }

            if ((int) ($main['system_id'] ?? 0) !== $scopeSystemId
                || (int) ($main['column_id'] ?? 0) !== $scopeColumnId) {
                throw new \RuntimeException('instance not found');
            }

            if ((string) ($main['status'] ?? '') === self::STATUS_DELETED) {
                throw new \RuntimeException('instance not found');
            }

            $rootValues = isset($main['root_values']) && is_array($main['root_values'])
                ? $main['root_values']
                : [];

            $linesFilter = ['instance_id' => new ObjectId($mongoInstanceId)];
            $lineCount = $this->mongoWriter->countDocuments($dbName, $linesColl, $linesFilter);

            if ($lineCount > $maxLines) {
                throw new \RuntimeException(
                    'instance subform line count exceeds detail limit ('.(string) $maxLines.'), use subform-lines paging API'
                );
            }

            $lineRows = $lineCount > 0
                ? $this->mongoWriter->findLimitedSorted($dbName, $linesColl, $linesFilter, ['subform_field_id' => 1, 'line_no' => 1], $maxLines)
                : [];

            $buckets = [];
            foreach ($lineRows as $line) {
                $sfId = isset($line['subform_field_id']) ? (string) $line['subform_field_id'] : '';
                if ($sfId === '') {
                    continue;
                }
                $buckets[$sfId][] = $line;
            }

            $subformValues = [];
            foreach ($buckets as $sfId => $bucketLines) {
                usort($bucketLines, static function (array $a, array $b): int {
                    return ((int) ($a['line_no'] ?? 0)) <=> ((int) ($b['line_no'] ?? 0));
                });
                $rows = [];
                foreach ($bucketLines as $bl) {
                    $vals = isset($bl['values']) && is_array($bl['values']) ? $bl['values'] : [];
                    $rows[] = $vals;
                }
                $subformValues[$sfId] = $rows;
            }

            return [
                'index_id' => (int) ($idx->id ?? 0),
                'mongo_instance_id' => $mongoInstanceId,
                'definition_id' => (int) ($idx->definition_id ?? $definitionId),
                'status' => (string) ($idx->status ?? ''),
                'created_by' => (int) ($idx->created_by ?? 0),
                'created_at' => $this->formatMysqlDatetime($idx->created_at ?? null),
                'updated_at' => $this->formatMysqlDatetime($idx->updated_at ?? null),
                'root_values' => $rootValues,
                'subform_values' => $subformValues,
            ];
        } finally {
            DB::purge($conn);
        }
    }

    /**
     * 更新主表实例：合并 root_values，可选全量替换 subform_values，可选更新 submit_mode（draft/submit）。
     *
     * @param  array<string, mixed>|null  $rootValues
     * @param  array<string, array<int, array<string, mixed>>>|null  $subformValues
     * @return array<string, mixed>
     */
    public function updateInstance(
        int $companyId,
        int $definitionId,
        string $mongoInstanceId,
        ?array $rootValues,
        ?array $subformValues,
        ?string $submitMode,
        int $systemId = 0,
        ?array $access = null,
        int $actorId = 0,
        ?string $expectedUpdatedAt = null,
        ?\App\Jdy2\FieldBase $base = null // jdy2-base: field base
    ): array {
        if ($rootValues === null && $subformValues === null && ($submitMode === null || $submitMode === '')) {
            throw new \InvalidArgumentException('at least one of root_values, subform_values or submit_mode is required');
        }

        if ($submitMode !== null && $submitMode !== '' && ! in_array($submitMode, ['draft', 'submit'], true)) {
            throw new \InvalidArgumentException('submit_mode must be draft or submit');
        }

        if ($rootValues !== null) {
            $rootValues = $this->uploadSanitizer->stripUploadingFiles($rootValues);
        }
        if ($subformValues !== null) {
            $subformValues = $this->uploadSanitizer->stripUploadingFilesInSubforms($subformValues);
        }

        [$ctx, $grant] = $this->resolveWritableInstance(
            $companyId,
            $definitionId,
            $mongoInstanceId,
            $systemId,
            $access,
            $actorId
        );
        $returnedResubmit = $grant['mode'] === self::EDIT_RETURNED;
        $approverEdit = $grant['mode'] === self::EDIT_APPROVER;
        $revokedResubmit = $grant['mode'] === self::EDIT_REVOKED;

        // 已经在审批流里的单子不能退回草稿箱：状态一改，后面就没有重新提交这条路了。
        // 撤回过的不在此列——它已经出了流程，转草稿再提交会正常重新启流。
        if (($returnedResubmit || $approverEdit) && $submitMode === 'draft') {
            throw new \InvalidArgumentException('该数据正在审批流程中，不能转为草稿；修改后请直接重新提交');
        }

        $conn = $ctx['conn'];
        $dbName = $ctx['dbName'];
        $main = $ctx['main'];
        // jdy2-auto: draft keep —— 普通表单已经提交过的单子不能变回草稿：内容照常保存，状态不动，返回里说明（流程表单的退回、撤回各有各的路，不在这里管）。
        // 从这里往下就是一次普通的「修改已提交的单」：公式、必填、不能选自己都照查；校验规则在 FormRulesGuard 里按同一个条件查
        $draftIgnored = $submitMode === 'draft' && $grant['mode'] === self::EDIT_FREE && (string) ($main['status'] ?? '') === 'submitted';
        if ($draftIgnored) {
            $submitMode = null;
        }

        $oldRootValues = isset($main['root_values']) && is_array($main['root_values'])
            ? $main['root_values']
            : [];
        $previousStatusForPush = (string) ($main['status'] ?? '');
        $formKeyForPush = trim((string) ($main['form_key'] ?? ''));

        // jdy2-base: field base
        $jdy2Lines = fn (): array => $this->loadSubformValuesForInstances($dbName, $ctx['linesColl'], [$ctx['instanceOid']])[strtolower($mongoInstanceId)] ?? [];
        // 明细是分开读的：读的时候别人正在写，读到的是半截，不能拿来比、也不能拿来合，稍后整个重来
        $jdy2Quiet = function () use ($dbName, $ctx, $mongoInstanceId, $main): void {
            if (! \App\Jdy2\FieldBase::linesQuiet($main, $this->mongoWriter->findOneById($dbName, $ctx['instancesColl'], $mongoInstanceId) ?? [])) {
                throw new \RuntimeException(self::ERR_INSTANCE_STALE);
            }
        };
        // 审批页看到的值来自审批快照。上回同步没成的话快照一直是旧的，重新打开还是旧值、还是被拦：先把快照补成单子上的
        $jdy2Conflict = function (\App\Jdy2\FieldConflict $conflict) use ($approverEdit, $main, $base, $companyId, $definitionId, $mongoInstanceId, $systemId, $actorId, $conn, $dbName): never {
            if ($approverEdit) {
                try {
                    $raw = $this->loadDefinitionFieldSchema($dbName, $systemId, (string) ($this->resolveDefinitionMongoObjectId($conn, $systemId, $definitionId) ?? ''));
                    $this->jdy2ResyncIfChanged($main, $base, [], [], $companyId, $definitionId, $mongoInstanceId, $systemId, $actorId,
                        \App\Jdy2\InstanceWritePolicy::schema($companyId, (int) ($main['system_id'] ?? 0), (int) ($main['column_id'] ?? 0), $raw), $raw);
                } catch (\Throwable $e) {
                    \Illuminate\Support\Facades\Log::warning('jdy2.field_base.resync_failed', ['company_id' => $companyId, 'instance_id' => $mongoInstanceId, 'error' => $e->getMessage()]);
                }
            }
            throw $conflict;
        };

        try {
            if ($approverEdit) { // jdy2-xb: approver subform keys
                $jdy2Schema = \App\Jdy2\InstanceWritePolicy::schema($companyId, (int) ($main['system_id'] ?? 0), (int) ($main['column_id'] ?? 0),
                    $this->loadDefinitionFieldSchema($dbName, $systemId, (string) ($this->resolveDefinitionMongoObjectId($conn, $systemId, $definitionId) ?? '')));
                $base?->assertCodes($jdy2Schema, $rootValues, (array) ($grant['hidden_field_ids'] ?? [])); // jdy2-base: field base
                $subformValues = \App\Jdy2\SubformRows::keyed($jdy2Schema, $subformValues);
                $sentRows = $subformValues ?? [];
                try {
                    [$rootValues, $subformValues] = $this->restrictToEditable(
                        $conn,
                        $dbName,
                        $companyId,
                        $definitionId,
                        $mongoInstanceId,
                        $systemId,
                        $rootValues,
                        $subformValues,
                        $grant,
                        (int) ($main['system_id'] ?? 0),
                        (int) ($main['column_id'] ?? 0)
                    );
                } catch (\InvalidArgumentException $e) {
                    // jdy2-base: 行数和他打开时一样、和现在不一样：是别人加删过行，不是他加的
                    $moved = $base?->given() ? $base->rowsMoved($jdy2Schema, $sentRows, $jdy2Lines(), (array) ($grant['hidden_field_ids'] ?? [])) : [];
                    $base?->given() && $jdy2Quiet();
                    if ($moved === []) {
                        throw $e;
                    }
                    $jdy2Conflict(new \App\Jdy2\FieldConflict($moved));
                }
            }
            $guardObjectId = (string) ($this->resolveDefinitionMongoObjectId($conn, $systemId, $definitionId) ?? '');
            // 审批人按节点授权编辑，授权可放开设计器只读，那条路径已在上面裁剪，这里不再剔除
            $jdy2Schema = \App\Jdy2\InstanceWritePolicy::schema($companyId, (int) ($main['system_id'] ?? 0), (int) ($main['column_id'] ?? 0), $this->loadDefinitionFieldSchema($dbName, $systemId, $guardObjectId)); // jdy2-xi: schema (update) jdy2-xb: latest schema (update)
            $approverEdit || $base?->assertCodes($jdy2Schema, $rootValues);
            [$rootValues, $subformValues] = \App\Jdy2\SubformRows::update($companyId, $actorId, $jdy2Schema, $oldRootValues, // 子表行：和主表同一套规矩
                fn (): array => $this->loadSubformValuesForInstances($dbName, $ctx['linesColl'], [$ctx['instanceOid']])[strtolower($mongoInstanceId)] ?? [],
                $rootValues, $subformValues, $approverEdit ? array_values(array_map('strval', $grant['editable_field_ids'])) : null);
            [$rootValues, $subformValues] = $this->prepareWriteValues(
                $jdy2Schema,
                $rootValues,
                $subformValues,
                $approverEdit ? 'none' : 'update' // 审批人按授权裁，不按只读裁
            );
            $rootValues = \App\Jdy2\InstanceWritePolicy::dropSerials($jdy2Schema, $rootValues);
            $counterGuard = \App\Jdy2Counter\CounterGuard::of($companyId, $conn, (int) ($main['system_id'] ?? 0), (int) ($main['column_id'] ?? 0)); // jdy2-counter: controlled —— 由系统加减的数保持原样
            $rootValues = $counterGuard->update($rootValues, $oldRootValues);
            // jdy2-auto: formula refresh —— 审批人改了数量，合计由服务端按新数量重算，一起存；页面交来的合计不采信。放在比对前面：两个人各改一个数都会带动合计，合计不能算冲突
            $linesRead = false;
            [$computed, $kept] = [[], []];
            if ($approverEdit) {
                [$rootValues, $subformValues, $linesRead, $computed, $kept] = \App\Jdy2Formula\FormulaRefresh::run($companyId, $jdy2Schema, $oldRootValues,
                    fn (): array => $this->loadSubformValuesForInstances($dbName, $ctx['linesColl'], [$ctx['instanceOid']])[strtolower($mongoInstanceId)] ?? [],
                    $rootValues, $subformValues,
                    ['system' => (int) ($main['system_id'] ?? 0), 'column' => (int) ($main['column_id'] ?? 0), 'user' => $actorId, 'instance' => $mongoInstanceId, 'editable' => (array) $grant['editable_field_ids']]);
                if ($linesRead && \App\Jdy2\FieldBase::linesBusy($main)) { // 别人明细正写到一半，读到的不全
                    throw new \RuntimeException(self::ERR_INSTANCE_STALE);
                }
            }
            // jdy2-base: field base —— 页面带了「改之前看到的值」：这次要改的字段打开以后被别人改过就不存。比完到写之间又变了，由下面的条件写拦住
            $base?->given() && is_array($subformValues) && $jdy2Quiet();
            try {
                $base?->check($jdy2Schema, $main, $jdy2Lines, $rootValues, $subformValues, $approverEdit ? array_merge((array) ($grant['hidden_field_ids'] ?? []), $computed) : [], self::ERR_INSTANCE_STALE);
            } catch (\App\Jdy2\FieldConflict $conflict) {
                $jdy2Quiet();
                $jdy2Conflict($conflict);
            }
            // jdy2-xi: formula check (update)
            [$rootValues, $subformValues] = \App\Jdy2Formula\FormulaGate::update($companyId, $jdy2Schema, $oldRootValues,
                fn (): array => $this->loadSubformValuesForInstances($dbName, $ctx['linesColl'], [$ctx['instanceOid']])[strtolower($mongoInstanceId)] ?? [],
                $rootValues, $subformValues,
                ['system' => (int) ($main['system_id'] ?? 0), 'column' => (int) ($main['column_id'] ?? 0), 'user' => $actorId, 'instance' => $mongoInstanceId,
                    'approver' => $approverEdit, 'submit' => $submitMode === 'submit',
                    'draft' => $submitMode === 'draft' || (($submitMode === null || $submitMode === '') && $previousStatusForPush === 'draft')],
                $approverEdit ? (array) ($grant['hidden_field_ids'] ?? []) : [],
                fn (): array => $this->loadDefinitionFieldSchema($dbName, $systemId, $guardObjectId));
            // jdy2-counter: formula —— 加减的数量是公式的，由服务端算
            if ($submitMode === 'submit' || (($submitMode === null || $submitMode === '') && $previousStatusForPush === 'submitted')) {
                [$rootValues, $subformValues] = $counterGuard->formulas($jdy2Schema, $previousStatusForPush !== 'submitted', $mongoInstanceId, $oldRootValues,
                    fn (): array => $this->loadSubformValuesForInstances($dbName, $ctx['linesColl'], [$ctx['instanceOid']])[strtolower($mongoInstanceId)] ?? [], $rootValues, $subformValues);
            }
            // jdy2-xb: rules for approval grants —— 凭审批任务或退回 / 撤回拿到写入权的人，多半不在数据范围里，规则中间件管不到。
            // 放在公式核对后面：按真正要存下的值查；存草稿和中间件一样只查锁定
            if ($grant['mode'] !== self::EDIT_FREE) {
                \App\Jdy2Rules\ApproverEditRules::assertAllowed($companyId, $main, $rootValues, $subformValues, $mongoInstanceId, $actorId, $access, $approverEdit, $submitMode === 'draft', (array) ($grant['hidden_field_ids'] ?? []));
            }
            // jdy2-g1: submit guard (update) —— 正式提交（含退回 / 撤回后重交、编辑已提交的单子）时服务端把关；存草稿不拦。
            // 必填只在表单页面提交、且不是审批人改授权字段时查（审批人改不了别的字段）；不能选自己只看这次新交上来的值
            if ($submitMode === 'submit' || (($submitMode === null || $submitMode === '') && $previousStatusForPush === 'submitted')) {
                \App\Jdy2\SubmitGuard::check($actorId, $jdy2Schema, array_merge($oldRootValues, is_array($rootValues) ? $rootValues : []), $subformValues, [
                    'required' => ! $approverEdit && \App\Jdy2\SubmitGuard::pageSubmit(), 'conn' => $conn,
                    'incoming_root' => is_array($rootValues) ? $rootValues : [], 'stored_root' => $oldRootValues,
                    'stored_subforms' => fn (): array => $this->loadSubformValuesForInstances($dbName, $ctx['linesColl'], [$ctx['instanceOid']])[strtolower($mongoInstanceId)] ?? [],
                ]);
            }

            $set = [];
            if (is_array($rootValues)) {
                $existing = isset($main['root_values']) && is_array($main['root_values']) ? $main['root_values'] : [];
                $set['root_values'] = array_merge($existing, $rootValues);
            }

            $status = null;
            if ($submitMode !== null && $submitMode !== '') {
                $status = $submitMode === 'draft' ? 'draft' : 'submitted';
                $set['status'] = $status;
            }

            // 草稿转正式提交时，对仍为空的流水号字段补生成（已提交实例再次编辑不重生成）。
            $previousStatus = (string) ($main['status'] ?? '');
            $approvalRequired = false;
            $fieldSchema = [];
            if ($status === 'submitted' && $previousStatus !== 'submitted') {
                $approvalRequired = $this->resolveApprovalRequired(
                    $conn,
                    $companyId,
                    (int) ($main['system_id'] ?? $systemId), // jdy2-xb: own system (required)
                    (int) ($main['column_id'] ?? 0)
                );

                $mergedRootValues = $set['root_values']
                    ?? (isset($main['root_values']) && is_array($main['root_values']) ? $main['root_values'] : []);
                $mongoObjectId = (string) ($main['definition_mongo_object_id'] ?? '');
                if ($mongoObjectId === '') {
                    $mongoObjectId = (string) ($this->resolveDefinitionMongoObjectId($conn, $systemId, $definitionId) ?? '');
                }
                $fieldSchema = $this->loadDefinitionFieldSchema($dbName, $systemId, $mongoObjectId);
                if ($fieldSchema !== []) {
                    $set['root_values'] = $this->serialGenerator->fillRootValues(
                        $conn,
                        $systemId,
                        (int) ($main['column_id'] ?? 0),
                        $fieldSchema,
                        is_array($mergedRootValues) ? $mergedRootValues : [],
                        null,
                        true
                    );
                    $newSerials = array_keys(array_filter($set['root_values'], static fn ($v, $k): bool => $v !== ($mergedRootValues[$k] ?? null), ARRAY_FILTER_USE_BOTH)); // jdy2-auto: 这次刚领的流水号
                }
            }

            // jdy2-auto: guarded write —— 校验规则查的时候看到的，和这里读到的不是一个样子：规则等于没查，不能存
            if (! \App\Jdy2\GuardedInstanceWrite::unchangedSinceSeen(request(), $mongoInstanceId, $main, $status ?? $previousStatus, $set['root_values'] ?? $oldRootValues)) {
                throw new \RuntimeException(self::ERR_INSTANCE_STALE);
            }

            // jdy2-rowver: 带着打开时间来换整张明细，而别人正在改其中一行：现在读到的版本号可能还是旧的，等他写完再存
            $rowSafe = $expectedUpdatedAt !== null && $expectedUpdatedAt !== '' && array_filter((array) $subformValues, 'is_array') !== [];
            if ($rowSafe && \App\Jdy2\FieldBase::linesBusy($main)) {
                throw new \RuntimeException(self::ERR_INSTANCE_STALE);
            }

            // jdy2-counter: update —— 存完以后应该算多少；没有规则的表单是空操作
            $counter = \App\Jdy2Counter\CounterOp::forChange($companyId, $conn, $main, $mongoInstanceId, $actorId, $status ?? $previousStatus, $set['root_values'] ?? $oldRootValues,
                fn (): array => array_replace($this->loadSubformValuesForInstances($dbName, $ctx['linesColl'], [$ctx['instanceOid']])[strtolower($mongoInstanceId)] ?? [], array_filter((array) $subformValues, 'is_array')), 'edit', $counterGuard->rules());
            $counter->assertNoApproval($approvalRequired);

            // jdy2-auto: 连点两下 —— 要回「被他人修改」之前再看一眼：库里的状态和内容已经就是这次要存的，算成功，后面的明细、推送、启流都不再做一遍。
            // 要启流的、审批里改的、带明细行的不算：那些不能只看主表
            $settled = fn (): bool => ! $approvalRequired && ! $approverEdit && ! $returnedResubmit && ! $revokedResubmit
                && array_filter((array) $subformValues, static fn ($rows): bool => is_array($rows)) === []
                && \App\Jdy2\GuardedInstanceWrite::alreadySaved($this->connections->buildMongoDsn(), $dbName, $ctx['instancesColl'], $mongoInstanceId, $main, $set, $newSerials ?? []);
            $done = function () use ($companyId, $definitionId, $mongoInstanceId, $systemId, $status, $previousStatus, $draftIgnored): array {
                $detail = $this->getInstanceDetail($companyId, $definitionId, $mongoInstanceId, $systemId);
                $detail['status'] = $status ?? $previousStatus;

                return $detail + ($draftIgnored ? \App\Jdy2\GuardedInstanceWrite::DRAFT_IGNORED : []);
            };

            // 放在所有校验之后，校验失败不应刷新版本，否则用户改正后重试会被误判为冲突
            // jdy2-counter: claim —— 「够不够」也是校验：先只比打开时间（不写库），占到数以后再抢版本；抢不到就把占的放开
            $claim = function (bool $only) use ($conn, $ctx, $expectedUpdatedAt, $settled, $done): ?array {
                if ($expectedUpdatedAt !== null && $expectedUpdatedAt !== '') {
                    try {
                        $this->claimInstanceVersion($conn, $ctx['indexTable'], $ctx['idx'], $expectedUpdatedAt, $only);
                    } catch (\RuntimeException $stale) {
                        if ($stale->getMessage() === self::ERR_INSTANCE_STALE && $settled()) {
                            return $done();
                        }
                        throw $stale;
                    }
                } elseif (! $only && property_exists($ctx['idx'], 'version')) {
                    // jdy2-auto: guarded write —— 没带打开时间的保存也先占一个版本：正文写了、索引行还没更新的这一下，别人拿旧的打开时间来存才拦得住
                    DB::connection($conn)->table($ctx['indexTable'])->where('id', (int) $ctx['idx']->id)
                        ->update(['version' => DB::raw('`version` + 1'), 'updated_at' => \App\Jdy2\GuardedInstanceWrite::nextUpdatedAt($conn)]);
                }

                return null;
            };
            if (($same = $claim(true)) !== null) {
                return $same;
            }

            // jdy2-base: field base —— 要写明细的，先在主单上留记号，写完归零
            $linesToken = array_filter((array) $subformValues, 'is_array') === [] ? '' : bin2hex(random_bytes(8));

            // jdy2-counter: update —— 先占住，再写正文；没占到就不存
            $firstSubmit = $status === 'submitted' && (string) ($ctx['idx']->status ?? '') !== 'submitted';
            try {
                $counter->hold(['table' => $ctx['indexTable'], 'id' => (int) $ctx['idx']->id, 'version' => property_exists($ctx['idx'], 'version'),
                    'status' => $status !== null && ! ($status === 'draft' && (string) ($ctx['idx']->status ?? '') === 'draft') ? $status : null,
                    'event' => $firstSubmit && \App\Jdy2Automation\RecordEvents::sourceOf() !== null]);
            } catch (\App\Jdy2Counter\CounterRejected $busy) {
                if ($busy->reason === \App\Jdy2Counter\CounterRejected::BUSY && $settled()) {
                    return $done();
                }
                throw $busy;
            }
            try {
                $same = $claim(false);
            } catch (\Throwable $e) {
                $counter->cancel();
                throw $e;
            }
            if ($same !== null) {
                $counter->cancel();

                return $same;
            }

            // jdy2-lines: queue —— 整张明细是先删后插，两个人同时存会互相插进对方的行：从写主单到明细写完排队，后存的整张盖掉先存的
            $linesQueue = \App\Jdy2\FieldBase::queue($linesToken, $dbName, $mongoInstanceId);
            try {
                // jdy2-auto: guarded write —— 状态、内容还是上面检查时的样子才写；明细、索引行、提交记录、审批都在它后面，没写成就都不会发生
                if (! \App\Jdy2\GuardedInstanceWrite::write($this->connections->buildMongoDsn(), $dbName, $ctx['instancesColl'], $mongoInstanceId, $main, $set + \App\Jdy2\FieldBase::linesMark($linesToken) + $counter->marks(), ($base?->where($main) ?? []) + ($linesRead || $rowSafe ? \App\Jdy2\FieldBase::linesWhere($main) : []) + $counter->where())) {
                    $counter->cancel(); // jdy2-counter
                    if ($settled()) {
                        return $done();
                    }
                    throw new \RuntimeException(self::ERR_INSTANCE_STALE);
                }

                if (is_array($subformValues)) {
                    $createdBy = (int) ($main['created_by'] ?? 0);
                    foreach ($subformValues as $subformFieldId => $rows) {
                        if (! is_string($subformFieldId) && ! is_int($subformFieldId)) {
                            continue;
                        }
                        $fieldId = trim((string) $subformFieldId);
                        if ($fieldId === '' || ! is_array($rows)) {
                            continue;
                        }
                        $this->replaceSubformValuesForInstance(
                            $dbName,
                            $ctx['linesColl'],
                            $ctx['instanceOid'],
                            $fieldId,
                            $rows,
                            $createdBy
                        );
                    }
                    \App\Jdy2\FieldBase::linesDone($this->connections->buildMongoDsn(), $dbName, $ctx['instancesColl'], $mongoInstanceId, $linesToken); // jdy2-base: field base
                }
            } finally {
                $linesQueue();
            }

            $mysqlUpdate = ['updated_at' => \App\Jdy2\GuardedInstanceWrite::nextUpdatedAt($conn)];
            // jdy2-audit: Z-115 version bump —— 版本列存在时每次保存 + 1（列是抢版本时按需加的）
            if (property_exists($ctx['idx'], 'version')) {
                $mysqlUpdate['version'] = DB::raw('`version` + 1');
            }
            // 索引行本来就是草稿就不再写一遍草稿，免得盖掉别人刚写的「已提交」
            if ($status !== null && ! ($status === 'draft' && (string) ($ctx['idx']->status ?? '') === 'draft')) {
                $mysqlUpdate['status'] = $status;
            }

            // jdy2-auto: record event (update) —— 草稿第一次转提交；看的是索引行的状态：上回正文写完、索引行没写就断了的，重试时照样补得上
            // jdy2-counter: update —— 落账和更新索引行在同一个事务里
            $counter->settle(fn () => \App\Jdy2Automation\RecordEvents::commit($conn, $companyId, (int) ($main['system_id'] ?? $systemId), (int) ($main['column_id'] ?? 0), $mongoInstanceId, $actorId,
                $firstSubmit, \App\Jdy2Automation\RecordEvents::sourceOf(),
                fn () => DB::connection($conn)->table($ctx['indexTable'])
                ->where('id', (int) $ctx['idx']->id)
                ->where('status', '!=', self::STATUS_DELETED) // 刚被删掉的不能写回「已提交」
                ->update($mysqlUpdate)));

            $detail = $this->getInstanceDetail($companyId, $definitionId, $mongoInstanceId, $systemId);

            // 撤回过的单子状态本来就是 submitted，走不到上面那个「草稿转提交」的判定，
            // 得单独认出来，否则改完再提交只是存了个数据，不会重新起审批
            if (
                $approvalRequired
                || $approverEdit
                || (($returnedResubmit || $revokedResubmit) && $status === 'submitted')
            ) {
                $finalRoot = is_array($detail['root_values'] ?? null) ? $detail['root_values'] : [];
                $finalSubforms = is_array($detail['subform_values'] ?? null) ? $detail['subform_values'] : [];
                $mongoObjectId = $this->resolveDefinitionMongoObjectId($conn, $systemId, $definitionId) ?? '';
                $fieldSchema = $this->loadDefinitionFieldSchema($dbName, $systemId, $mongoObjectId);
                $approvalFormData = $this->buildApprovalFormData($finalRoot, $finalSubforms, $fieldSchema, $approverEdit);
                $approvalFieldMap = array_replace_recursive($this->buildFieldMap($fieldSchema), $this->buildFieldMap($jdy2Schema)); // jdy2-xb: field map
                // jdy2-xi: formula values (update)
                if ($approverEdit) {
                    $approvalFormData = \App\Jdy2Formula\FormulaGate::syncData($companyId, $approvalFormData, $jdy2Schema, $finalRoot, $finalSubforms);
                } else {
                    $approvalFieldMap = \App\Jdy2Formula\FormulaGate::fieldMap($companyId, $approvalFieldMap, $jdy2Schema, $finalRoot, $finalSubforms);
                }

                // 审批人改的是进行中实例的数据，流程不动，只把快照更到最新
                if ($approverEdit) {
                    $sync = $this->workflowRuntime->syncFormData(
                        $companyId,
                        $actorId,
                        (int) ($main['system_id'] ?? $systemId), // jdy2-xb: own system (sync)
                        $mongoInstanceId,
                        $approvalFormData,
                        false,
                        \App\Jdy2Formula\FormulaRefresh::fields($jdy2Schema) // jdy2-auto: formula refresh
                    );

                    // 同步失败不能当没发生过：条件分支、成员字段审批人读的都是审批快照，
                    // 快照停在旧值意味着后面整条流程按错的数据走，而且要等流程走偏了才看得出来。
                    // 宁可让这次保存失败、让审批人重试，也不能留下两份对不上的数据。
                    if (($sync['ok'] ?? false) !== true) {
                        throw new \RuntimeException(
                            self::ERR_APPROVAL_SYNC_FAILED.'：'.(string) ($sync['error'] ?? '未知原因')
                        );
                    }
                    $sync = $this->jdy2ResyncIfChanged($main, $base, $sync, $detail, $companyId, $definitionId, $mongoInstanceId, $systemId, $actorId, $jdy2Schema, $fieldSchema); // jdy2-base: field base

                    $detail['approval'] = $sync;
                } else {
                    // 退回后的重新提交要接着原实例走，走启流会另起一条审批，
                    // 退回前的审批记录就跟这张单子失联了。
                    // 撤回后正相反：那条实例已经作废，重新提交就该是一条全新的审批，
                    // 也因此会用当前最新的已启用流程版本，而不是撤回前那一版。
                    $detail['approval'] = $returnedResubmit
                        ? $this->workflowRuntime->resubmitApproval(
                            $companyId,
                            (int) ($main['created_by'] ?? 0),
                            (int) ($main['system_id'] ?? $systemId), // jdy2-xb: own system (resubmit)
                            $mongoInstanceId,
                            $approvalFormData,
                            $approvalFieldMap,
                            $definitionId
                        )
                        : $this->tryStartApproval(
                            $companyId,
                            (int) ($main['created_by'] ?? 0),
                            (int) ($main['system_id'] ?? $systemId), // jdy2-xb: own system (start)
                            (int) ($main['column_id'] ?? 0),
                            $mongoInstanceId,
                            $approvalFormData,
                            $approvalFieldMap,
                            $definitionId
                        );
                }
            }

            $finalStatus = (string) ($detail['status'] ?? ($status ?? $previousStatusForPush));
            if ($finalStatus === 'submitted' && $fieldSchema === []) {
                $mongoObjectId = (string) ($main['definition_mongo_object_id'] ?? '');
                if ($mongoObjectId === '') {
                    $mongoObjectId = (string) ($this->resolveDefinitionMongoObjectId($conn, $systemId, $definitionId) ?? '');
                }
                $fieldSchema = $this->loadDefinitionFieldSchema($dbName, $systemId, $mongoObjectId);
            }
            $this->deferFormMessagePush(
                $companyId,
                (int) ($main['system_id'] ?? $systemId),
                (int) ($main['column_id'] ?? 0),
                $mongoInstanceId,
                is_array($detail['root_values'] ?? null) ? $detail['root_values'] : $oldRootValues,
                $oldRootValues,
                $finalStatus === 'submitted',
                $finalStatus === 'submitted' && $previousStatusForPush !== 'submitted',
                $formKeyForPush,
                $fieldSchema,
                [
                    'created_by' => $detail['created_by'] ?? null,
                    'created_at' => $detail['created_at'] ?? null,
                    'updated_at' => $detail['updated_at'] ?? null,
                ]
            );

            $detail += $counter->warnings() + $counterGuard->notice(); // jdy2-counter
            if ($draftIgnored) { // jdy2-auto: draft keep
                $detail += \App\Jdy2\GuardedInstanceWrite::DRAFT_IGNORED;
            }

            // jdy2-base: field base —— 带了旧值的，把「这次存进去的样子」还给页面当下一次的旧值（服务端可能整理过）。
            // 用自己写的，不用刚读回来的：读之前别人可能又改了，页面拿去当旧值就拦不住了
            $saved = $base?->saved($jdy2Schema, $rootValues, $subformValues, $approverEdit ? (array) ($grant['hidden_field_ids'] ?? []) : []) ?? [];
            if ($approverEdit) { // jdy2-xb: slim result —— 整单里有对审批人隐藏的字段
                return \App\Jdy2\InstanceWritePolicy::approverResult($detail) + $saved + ($base?->given() ? \App\Jdy2\FieldBase::kept($jdy2Schema, $kept, (array) ($grant['hidden_field_ids'] ?? [])) : []);
            }
            if (array_key_exists('approval', $detail)) {
                $detail['approval'] = \App\Jdy2\InstanceWritePolicy::withoutFlowData($detail['approval']);
            }
            foreach ($saved as $part => $values) {
                $detail[$part] = array_replace((array) ($detail[$part] ?? []), $values);
            }

            return $detail;
        } finally {
            DB::purge($conn);
        }
    }

    /** jdy2-auto: guarded write —— 审批那边确实没有在办的（问不到不算） */
    private function jdy2NoApprovalRunning(int $companyId, int $systemId, string $formInstanceId): bool
    {
        $state = $this->workflowRuntime->instanceState($companyId, $systemId, $formInstanceId);

        return ($state['ok'] ?? false) === true && in_array($state['status'] ?? null, [null, 'revoked'], true);
    }

    /** jdy2-auto: guarded write —— 审批已经在办，单子就得是「已提交」：被退成草稿的改回来，只改状态；删掉的不动 */
    private function jdy2KeepSubmitted(int $companyId, int $systemId, string $formInstanceId): void
    {
        $dbName = $this->connections->tenantMysqlDatabaseName($companyId);
        for ($try = 0, $ok = false; $try < 5 && ! $ok; $try++) {
            $now = $this->mongoWriter->findOneById($dbName, $this->instancesColl($systemId), $formInstanceId);
            if (! in_array((string) ($now['status'] ?? ''), ['draft', 'submitted'], true)) {
                return;
            }
            $ok = $now['status'] === 'submitted'
                || \App\Jdy2\GuardedInstanceWrite::write($this->connections->buildMongoDsn(), $dbName, $this->instancesColl($systemId), $formInstanceId, $now, ['status' => 'submitted']);
        }
        if (! $ok) {
            throw new \RuntimeException('单子一直在被修改，没能改回已提交');
        }
        DB::connection(TenantConnectionManager::MYSQL_CONNECTION)->table($this->indexTable($systemId))
            ->where('mongo_instance_id', $formInstanceId)
            ->where('status', 'draft')
            ->update(['status' => 'submitted']);
    }

    /** jdy2-base: field base —— 单独改明细时，主单上那个记号的编号 */
    private string $jdy2LinesToken = '';

    /**
     * jdy2-base: field base —— 两个审批人同时改不同字段，两边都会存下来；先存的人可能后同步，把审批快照里别人刚改的又同步回旧值。
     * 同步完再看一眼单子，变过就按最新的再同步一次。谁最后同步，谁负责看到最新的。
     */
    private function jdy2ResyncIfChanged(array $main, ?\App\Jdy2\FieldBase $base, array $sync, array $sent, int $companyId, int $definitionId, string $id, int $systemId, int $actorId, array $jdy2Schema, array $fieldSchema): array
    {
        for ($i = 0; $base !== null && $base->given() && $i < 5; $i++) {
            $now = $this->getInstanceDetail($companyId, $definitionId, $id, $systemId);
            if (($now['root_values'] ?? []) == ($sent['root_values'] ?? []) && ($now['subform_values'] ?? []) == ($sent['subform_values'] ?? [])) {
                break;
            }
            [$root, $subforms] = [(array) ($now['root_values'] ?? []), (array) ($now['subform_values'] ?? [])];
            $again = $this->workflowRuntime->syncFormData($companyId, $actorId, (int) ($main['system_id'] ?? $systemId), $id,
                \App\Jdy2Formula\FormulaGate::syncData($companyId, $this->buildApprovalFormData($root, $subforms, $fieldSchema, true), $jdy2Schema, $root, $subforms), true);
            if (($again['ok'] ?? false) !== true) {
                throw new \RuntimeException(self::ERR_APPROVAL_SYNC_FAILED.'：'.(string) ($again['error'] ?? '未知原因'));
            }
            [$sync, $sent] = [$again, $now];
        }

        return $sync;
    }

    /** jdy2-counter: lines —— 单独改明细：$edit 拿到现有的明细行，返回改完以后的 */
    private function jdy2LineCounter(int $companyId, array $ctx, string $mongoInstanceId, int $actorId, \Closure $edit): \App\Jdy2Counter\CounterOp
    {
        $counter = \App\Jdy2Counter\CounterOp::forChange($companyId, $ctx['conn'], $ctx['main'], $mongoInstanceId, $actorId, (string) ($ctx['main']['status'] ?? ''),
            is_array($ctx['main']['root_values'] ?? null) ? $ctx['main']['root_values'] : [],
            function () use ($ctx, $edit): array {
                $out = [];
                foreach ($edit($this->mongoWriter->findLimitedSorted($ctx['dbName'], $ctx['linesColl'], ['instance_id' => $ctx['instanceOid']], ['subform_field_id' => 1, 'line_no' => 1],
                    max(1, (int) config('forms.instance_list_max_lines', 20000)))) as $l) {
                    $out[(string) ($l['subform_field_id'] ?? '')][] = (array) ($l['values'] ?? []);
                }

                return $out;
            });
        $counter->assertNoFormula(static fn (): array => \App\Jdy2\InstanceWritePolicy::schema($companyId, (int) ($ctx['main']['system_id'] ?? 0), (int) ($ctx['main']['column_id'] ?? 0), []));

        return $counter;
    }

    /** jdy2-auto: guarded write —— 改明细前确认主单还是检查时的样子（状态变了、内容变了都不行），顺带记下修改时刻 */
    private function assertUnchangedForLines(array $ctx, string $dbName, string $mongoInstanceId, \App\Jdy2Counter\CounterOp $counter): null
    {
        $counter->hold(['table' => $ctx['indexTable'], 'id' => (int) $ctx['idx']->id, 'version' => false, 'status' => null, 'event' => false]); // jdy2-counter: lines
        $root = is_array($ctx['main']['root_values'] ?? null) ? $ctx['main']['root_values'] : [];
        if (! \App\Jdy2\GuardedInstanceWrite::unchangedSinceSeen(request(), $mongoInstanceId, $ctx['main'], (string) ($ctx['main']['status'] ?? ''), $root)
            || ! \App\Jdy2\GuardedInstanceWrite::write($this->connections->buildMongoDsn(), $dbName, $ctx['instancesColl'], $mongoInstanceId, $ctx['main'], \App\Jdy2\FieldBase::rowMark($this->jdy2LinesToken = bin2hex(random_bytes(8))) + $counter->marks(), \App\Jdy2\FieldBase::rowWhere($ctx['main']) + $counter->where())) {
            $counter->cancel(); // jdy2-counter: lines
            throw new \RuntimeException(self::ERR_INSTANCE_STALE);
        }
        \App\Jdy2\InstanceWriteState::bump($ctx['conn'], $ctx['indexTable'], $ctx['idx']); // jdy2-rowver: 正在整单保存的人抢不到版本，不会用旧明细盖掉这一行

        return null;
    }

    /**
     * 软删除一条实例（status=deleted），列表与详情不再返回。
     */
    public function deleteInstance(
        int $companyId,
        int $definitionId,
        string $mongoInstanceId,
        int $systemId = 0,
        ?array $access = null
    ): void {
        $ctx = $this->resolveActiveInstance($companyId, $definitionId, $mongoInstanceId, $systemId, $access, true);
        $this->assertFlowFormDeletable($ctx, $access);

        $conn = $ctx['conn'];
        $dbName = $ctx['dbName'];

        try {
            // jdy2-auto: guarded write —— 能不能删是看着刚才的状态和内容定的，变了就不删
            $seenRoot = is_array($ctx['main']['root_values'] ?? null) ? $ctx['main']['root_values'] : [];
            \App\Jdy2Counter\CounterGuard::assertDeletable($companyId, $conn, (int) ($ctx['main']['system_id'] ?? 0), (int) ($ctx['main']['column_id'] ?? 0), $mongoInstanceId); // jdy2-counter: delete
            // jdy2-counter: delete —— 删掉就全退；退完会超上限的在这里拦下
            $counter = \App\Jdy2Counter\CounterOp::forChange($companyId, $conn, $ctx['main'], $mongoInstanceId, (int) request()->headers->get('X-User-Id', 0), self::STATUS_DELETED, $seenRoot, static fn (): array => [], 'delete');
            if (! \App\Jdy2\GuardedInstanceWrite::unchangedSinceSeen(request(), $mongoInstanceId, $ctx['main'], self::STATUS_DELETED, $seenRoot)) {
                throw new \RuntimeException(self::ERR_INSTANCE_STALE);
            }
            $counter->hold(['table' => $ctx['indexTable'], 'id' => (int) $ctx['idx']->id, 'version' => false, 'status' => self::STATUS_DELETED, 'event' => false]);
            if (! \App\Jdy2\GuardedInstanceWrite::write($this->connections->buildMongoDsn(), $dbName, $ctx['instancesColl'], $mongoInstanceId, $ctx['main'], ['status' => self::STATUS_DELETED] + $counter->marks(), $counter->where())) {
                $counter->cancel();
                throw new \RuntimeException(self::ERR_INSTANCE_STALE);
            }

            $counter->settle(fn () => DB::connection($conn)->table($ctx['indexTable'])
                ->where('id', (int) $ctx['idx']->id)
                ->update([
                    'status' => self::STATUS_DELETED,
                    'updated_at' => now(),
                ]));
        } finally {
            DB::purge($conn);
        }
    }

    /**
     * 全量替换某实例下指定子表字段的全部行（先删后插，与 POST 提交语义一致）。
     *
     * @param  array<int, array<string, mixed>>  $rows
     */
    private function replaceSubformValuesForInstance(
        string $dbName,
        string $linesColl,
        ObjectId $instanceOid,
        string $subformFieldId,
        array $rows,
        int $createdBy
    ): void {
        $this->mongoWriter->deleteManyByFilter($dbName, $linesColl, [
            'instance_id' => $instanceOid,
            'subform_field_id' => $subformFieldId,
        ]);

        $lineNo = 0;
        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }
            $lineNo++;
            $this->mongoWriter->insertDocument($dbName, $linesColl, [
                'instance_id' => $instanceOid,
                'subform_field_id' => $subformFieldId,
                'line_no' => $lineNo,
                'values' => $row,
                'created_by' => $createdBy,
            ]);
        }
    }

    /**
     * 子表新增一行。
     *
     * @param  array<string, mixed>  $values
     * @return array{mongo_line_id: string, line_no: int, subform_field_id: string, mongo_instance_id: string, definition_id: int}
     */
    public function addSubformLine(
        int $companyId,
        int $createdBy,
        int $definitionId,
        string $mongoInstanceId,
        string $subformFieldId,
        array $values,
        int $systemId = 0,
        ?array $access = null
    ): array {
        $subformFieldId = trim($subformFieldId);
        if ($subformFieldId === '') {
            throw new \InvalidArgumentException('subform_field_id is required');
        }

        $values = $this->uploadSanitizer->stripUploadingFiles($values);

        $ctx = $this->resolveActiveInstance($companyId, $definitionId, $mongoInstanceId, $systemId, $access, true);
        $this->ensureFlowFormEditable($ctx, $companyId, $mongoInstanceId, $createdBy);

        $dbName = $ctx['dbName'];
        $conn = $ctx['conn'];
        $instanceOid = $ctx['instanceOid'];
        $linesColl = $ctx['linesColl'];

        try {
            $filter = [
                'instance_id' => $instanceOid,
                'subform_field_id' => $subformFieldId,
            ];
            $jdy2Schema = \App\Jdy2\InstanceWritePolicy::schema($companyId, (int) ($ctx['main']['system_id'] ?? 0), (int) ($ctx['main']['column_id'] ?? 0), $this->loadDefinitionFieldSchema($dbName, $systemId, (string) ($this->resolveDefinitionMongoObjectId($conn, $systemId, $definitionId) ?? ''))); // jdy2-xb: line checks (add)
            $filter['subform_field_id'] = $subformFieldId = \App\Jdy2\InstanceWritePolicy::lineTarget($jdy2Schema, $subformFieldId, true);
            $values = \App\Jdy2\SubformRows::line($companyId, $createdBy, $jdy2Schema, is_array($ctx['main']['root_values'] ?? null) ? $ctx['main']['root_values'] : [], $subformFieldId, $values, null);
            $values = $this->prepareSubformLineValues($conn, $dbName, $systemId, $definitionId, $subformFieldId, $values); // 长度、数字
            $values = \App\Jdy2Formula\FormulaGate::line($companyId, $jdy2Schema, is_array($ctx['main']['root_values'] ?? null) ? $ctx['main']['root_values'] : [], $subformFieldId, $values, null, // jdy2-xi: formula check (line add)
                ['system' => (int) ($ctx['main']['system_id'] ?? 0), 'column' => (int) ($ctx['main']['column_id'] ?? 0), 'user' => $createdBy, 'instance' => $mongoInstanceId]);
            if ((string) ($ctx['main']['status'] ?? '') !== 'draft') { // jdy2-g1: submit guard (line add)
                \App\Jdy2\SubmitGuard::check($createdBy, $jdy2Schema, [], [$subformFieldId => [$values]], ['conn' => $conn, 'incoming_root' => []]);
            }

            $counter = $this->jdy2LineCounter($companyId, $ctx, $mongoInstanceId, $createdBy, static fn (array $l): array => [...$l, ['subform_field_id' => $subformFieldId, 'values' => $values]]); // jdy2-counter: lines
            $this->assertUnchangedForLines($ctx, $dbName, $mongoInstanceId, $counter); // jdy2-auto: guarded write
            $last = $this->mongoWriter->findPaged($dbName, $linesColl, $filter, ['line_no' => -1], 0, 1);
            $lineNo = isset($last[0]['line_no']) ? ((int) $last[0]['line_no']) + 1 : 1;

            $mongoLineId = $this->mongoWriter->insertDocument($dbName, $linesColl, [
                'instance_id' => $instanceOid,
                'subform_field_id' => $subformFieldId,
                'line_no' => $lineNo,
                'values' => $values,
                'created_by' => $createdBy,
            ]);

            \App\Jdy2\FieldBase::linesDone($this->connections->buildMongoDsn(), $dbName, $ctx['instancesColl'], $mongoInstanceId, $this->jdy2LinesToken); // jdy2-base: field base
            $counter->settle(fn () => DB::connection($conn)->table($ctx['indexTable']) // jdy2-counter: lines
                ->where('id', (int) $ctx['idx']->id)
                ->update(['updated_at' => \App\Jdy2\GuardedInstanceWrite::nextUpdatedAt($conn)]));

            return [
                'mongo_line_id' => $mongoLineId,
                'line_no' => $lineNo,
                'subform_field_id' => $subformFieldId,
                'mongo_instance_id' => $mongoInstanceId,
                'definition_id' => $definitionId,
            ];
        } finally {
            DB::purge($conn);
        }
    }

    /**
     * 更新子表一行 values（按 mongo_line_id）。
     *
     * @param  array<string, mixed>  $values
     * @return array{mongo_line_id: string, line_no: int, values: array<string, mixed>}
     */
    public function updateSubformLine(
        int $companyId,
        int $definitionId,
        string $mongoInstanceId,
        string $mongoLineId,
        array $values,
        int $systemId = 0,
        ?array $access = null,
        int $actorId = 0
    ): array {
        if (strlen($mongoLineId) !== 24 || ! ctype_xdigit($mongoLineId)) {
            throw new \InvalidArgumentException('mongo_line_id must be a 24-char hex ObjectId');
        }

        $values = $this->uploadSanitizer->stripUploadingFiles($values);

        $ctx = $this->resolveActiveInstance($companyId, $definitionId, $mongoInstanceId, $systemId, $access, true);
        $this->ensureFlowFormEditable($ctx, $companyId, $mongoInstanceId, $actorId);

        $dbName = $ctx['dbName'];
        $conn = $ctx['conn'];
        $linesColl = $ctx['linesColl'];

        try {
            $line = $this->mongoWriter->findOneById($dbName, $linesColl, $mongoLineId);
            if ($line === null) {
                throw new \RuntimeException('subform line not found');
            }

            $lineInst = isset($line['instance_id']) ? (string) $line['instance_id'] : '';
            if ($lineInst !== $mongoInstanceId) {
                throw new \RuntimeException('subform line not found');
            }

            $jdy2Schema = \App\Jdy2\InstanceWritePolicy::schema($companyId, (int) ($ctx['main']['system_id'] ?? 0), (int) ($ctx['main']['column_id'] ?? 0), $this->loadDefinitionFieldSchema($dbName, $systemId, (string) ($this->resolveDefinitionMongoObjectId($conn, $systemId, $definitionId) ?? ''))); // jdy2-xb: line checks (update)
            \App\Jdy2\InstanceWritePolicy::lineTarget($jdy2Schema, (string) ($line['subform_field_id'] ?? ''), false);
            $values = \App\Jdy2\SubformRows::line($companyId, $actorId, $jdy2Schema, is_array($ctx['main']['root_values'] ?? null) ? $ctx['main']['root_values'] : [],
                (string) ($line['subform_field_id'] ?? ''), $values, is_array($line['values'] ?? null) ? $line['values'] : []);
            $values = $this->prepareSubformLineValues(
                $conn,
                $dbName,
                $systemId,
                $definitionId,
                (string) ($line['subform_field_id'] ?? ''),
                $values
            );
            $values = \App\Jdy2Formula\FormulaGate::line($companyId, $jdy2Schema, is_array($ctx['main']['root_values'] ?? null) ? $ctx['main']['root_values'] : [], (string) ($line['subform_field_id'] ?? ''), $values, is_array($line['values'] ?? null) ? $line['values'] : [], // jdy2-xi: formula check (line update)
                ['system' => (int) ($ctx['main']['system_id'] ?? 0), 'column' => (int) ($ctx['main']['column_id'] ?? 0), 'user' => $actorId, 'instance' => $mongoInstanceId]);
            if ((string) ($ctx['main']['status'] ?? '') !== 'draft') { // jdy2-g1: submit guard (line update)
                \App\Jdy2\SubmitGuard::check($actorId, $jdy2Schema, [], [(string) ($line['subform_field_id'] ?? '') => [$values]], ['conn' => $conn, 'incoming_root' => [],
                    'stored_subforms' => static fn (): array => [(string) ($line['subform_field_id'] ?? '') => [is_array($line['values'] ?? null) ? $line['values'] : []]]]);
            }

            $counter = $this->jdy2LineCounter($companyId, $ctx, $mongoInstanceId, $actorId, static fn (array $l): array => array_map( // jdy2-counter: lines
                static fn (array $x): array => (string) ($x['_id'] ?? '') === strtolower($mongoLineId) ? ['values' => $values] + $x : $x, $l));
            $this->mongoWriter->updateById($dbName, $linesColl, $mongoLineId, [
                // jdy2-auto: guarded write —— 写之前先确认主单没变
                'values' => $this->assertUnchangedForLines($ctx, $dbName, $mongoInstanceId, $counter) ?? $values,
            ]);

            \App\Jdy2\FieldBase::linesDone($this->connections->buildMongoDsn(), $dbName, $ctx['instancesColl'], $mongoInstanceId, $this->jdy2LinesToken); // jdy2-base: field base
            $counter->settle(fn () => DB::connection($conn)->table($ctx['indexTable']) // jdy2-counter: lines
                ->where('id', (int) $ctx['idx']->id)
                ->update(['updated_at' => \App\Jdy2\GuardedInstanceWrite::nextUpdatedAt($conn)]));

            return [
                'mongo_line_id' => $mongoLineId,
                'line_no' => (int) ($line['line_no'] ?? 0),
                'values' => $values,
            ];
        } finally {
            DB::purge($conn);
        }
    }

    /**
     * 删除子表一行（物理删除 Mongo 文档）。
     */
    public function deleteSubformLine(
        int $companyId,
        int $definitionId,
        string $mongoInstanceId,
        string $mongoLineId,
        int $systemId = 0,
        ?array $access = null,
        int $actorId = 0
    ): void {
        if (strlen($mongoLineId) !== 24 || ! ctype_xdigit($mongoLineId)) {
            throw new \InvalidArgumentException('mongo_line_id must be a 24-char hex ObjectId');
        }

        $ctx = $this->resolveActiveInstance($companyId, $definitionId, $mongoInstanceId, $systemId, $access, true);
        $this->ensureFlowFormEditable($ctx, $companyId, $mongoInstanceId, $actorId);

        $dbName = $ctx['dbName'];
        $conn = $ctx['conn'];
        $linesColl = $ctx['linesColl'];

        try {
            $line = $this->mongoWriter->findOneById($dbName, $linesColl, $mongoLineId);
            if ($line === null) {
                throw new \RuntimeException('subform line not found');
            }

            $lineInst = isset($line['instance_id']) ? (string) $line['instance_id'] : '';
            if ($lineInst !== $mongoInstanceId) {
                throw new \RuntimeException('subform line not found');
            }

            $counter = $this->jdy2LineCounter($companyId, $ctx, $mongoInstanceId, $actorId, static fn (array $l): array => array_values(array_filter( // jdy2-counter: lines
                $l, static fn (array $x): bool => (string) ($x['_id'] ?? '') !== strtolower($mongoLineId))));
            $this->assertUnchangedForLines($ctx, $dbName, $mongoInstanceId, $counter); // jdy2-auto: guarded write
            $this->mongoWriter->deleteById($dbName, $mongoLineId, $linesColl);

            \App\Jdy2\FieldBase::linesDone($this->connections->buildMongoDsn(), $dbName, $ctx['instancesColl'], $mongoInstanceId, $this->jdy2LinesToken); // jdy2-base: field base
            $counter->settle(fn () => DB::connection($conn)->table($ctx['indexTable']) // jdy2-counter: lines
                ->where('id', (int) $ctx['idx']->id)
                ->update(['updated_at' => \App\Jdy2\GuardedInstanceWrite::nextUpdatedAt($conn)]));
        } finally {
            DB::purge($conn);
        }
    }

    /**
     * @param  array{data_scope?: string|null, created_by_user_ids?: list<int>|null, can_create?: bool, can_read?: bool, can_mutate?: bool}|null  $access
     * @return array{idx: object, main: array<string, mixed>, dbName: string, conn: string, instanceOid: ObjectId, indexTable: string, instancesColl: string, linesColl: string}
     */
    private function resolveActiveInstance(
        int $companyId,
        int $definitionId,
        string $mongoInstanceId,
        int $systemId = 0,
        ?array $access = null,
        bool $requireMutate = false
    ): array {
        if (! config('tenant.enabled')) {
            throw new \RuntimeException('tenant mode disabled for this service');
        }

        if ($companyId <= 0 || $definitionId <= 0) {
            throw new \InvalidArgumentException('company_id and definition_id are required');
        }

        if (strlen($mongoInstanceId) !== 24 || ! ctype_xdigit($mongoInstanceId)) {
            throw new \InvalidArgumentException('mongo_instance_id must be a 24-char hex ObjectId');
        }

        if ($requireMutate) { // jdy2-freeze: mutate —— 改、删、动明细都先到这里
            \App\Release\CompanyFrozen::check($companyId);
        }
        if ($access !== null) {
            if (! ($access['can_read'] ?? false)) {
                throw new \RuntimeException('instance access denied');
            }
            if ($requireMutate && ! ($access['can_mutate'] ?? false)) {
                throw new \RuntimeException('instance mutate denied');
            }
        }

        if (! (bool) config('tenant.mongodb_enabled', true) || ! class_exists(Manager::class)) {
            throw new \RuntimeException('mongodb extension not installed or mongodb disabled');
        }

        $this->connections->configureMysql($companyId);
        $conn = TenantConnectionManager::MYSQL_CONNECTION;
        $dbName = $this->connections->tenantMysqlDatabaseName($companyId);
        $indexTable = $this->indexTable($systemId);
        $instancesColl = $this->instancesColl($systemId);
        $linesColl = $this->linesColl($systemId);

        $this->ensureMysqlIndexTable($conn, $indexTable, $systemId);

        $def = $this->resolveDefinitionColumnScope($conn, $systemId, $definitionId);
        $scopeSystemId = (int) ($def->system_id ?? 0);
        $scopeColumnId = (int) ($def->column_id ?? 0);

        if ($requireMutate) { // jdy2-close: mutate —— 改、删、动明细都先到这里
            \App\Support\Jdy2\SystemShut::assertWritable($conn, $scopeSystemId);
        }
        $idxQuery = DB::connection($conn)->table($indexTable)
            ->where('system_id', $scopeSystemId)
            ->where('column_id', $scopeColumnId)
            ->where('mongo_instance_id', $mongoInstanceId);
        $this->applyCreatedByAccessFilter($idxQuery, $access);

        $idx = $idxQuery->first();

        if ($idx === null || (string) ($idx->status ?? '') === self::STATUS_DELETED) {
            throw new \RuntimeException('instance not found');
        }

        $main = $this->mongoWriter->findOneById($dbName, $instancesColl, $mongoInstanceId);
        if ($main === null) {
            throw new \RuntimeException('instance not found');
        }

        if ((int) ($main['system_id'] ?? 0) !== $scopeSystemId
            || (int) ($main['column_id'] ?? 0) !== $scopeColumnId) {
            throw new \RuntimeException('instance not found');
        }

        if ((string) ($main['status'] ?? '') === self::STATUS_DELETED) {
            throw new \RuntimeException('instance not found');
        }

        return [
            'idx' => $idx,
            'main' => $main,
            'dbName' => $dbName,
            'conn' => $conn,
            'instanceOid' => new ObjectId($mongoInstanceId),
            'indexTable' => $indexTable,
            'instancesColl' => $instancesColl,
            'linesColl' => $linesColl,
        ];
    }

    /**
     * @param  Builder  $query
     * @param  array{created_by_user_ids?: list<int>|null}|null  $access
     */
    private function applyCreatedByAccessFilter($query, ?array $access): void
    {
        if ($access === null) {
            return;
        }
        if (! array_key_exists('created_by_user_ids', $access)) {
            return;
        }
        $ids = $access['created_by_user_ids'];
        if ($ids === null) {
            // manage_all：不限制创建人
            return;
        }
        $normalized = array_values(array_unique(array_filter(
            array_map(static fn ($id) => (int) $id, $ids),
            static fn (int $id) => $id > 0
        )));
        if ($normalized === []) {
            // 无可读创建人集合 → 强制空结果
            $query->whereRaw('1 = 0');

            return;
        }
        $query->whereIn('created_by', $normalized);
    }

    private function formatMysqlDatetime(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        try {
            if ($value instanceof \DateTimeInterface) {
                return $value->format('c');
            }

            return Carbon::parse((string) $value)->format('c');
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * 乐观锁：调用方带上打开编辑时读到的 updated_at，与当前索引行不一致即拒绝写入。
     * 比对通过后用条件更新抢占版本，避免两个请求同时通过比对。
     * updated_at 只到秒，同一秒内的先后保存无法区分。
     */
    private function claimInstanceVersion(string $conn, string $indexTable, object $idx, string $expectedUpdatedAt, bool $onlyCompare = false): void
    {
        try {
            $expected = Carbon::parse($expectedUpdatedAt)->getTimestamp();
        } catch (\Throwable) {
            throw new \InvalidArgumentException('expected_updated_at is not a valid datetime');
        }

        $current = $idx->updated_at ?? null;
        if ($current === null) {
            return;
        }
        if (Carbon::parse((string) $current)->getTimestamp() !== $expected) {
            throw new \RuntimeException(self::ERR_INSTANCE_STALE);
        }
        if ($onlyCompare) { // jdy2-counter: claim —— 只比，不抢
            return;
        }

        // jdy2-audit: Z-115 version claim —— 用整型 version 抢版本（updated_at 只到秒，同一秒内分不出先后）
        $jdy2Claim = \App\Jdy2\InstanceWriteState::claimVersion($conn, $indexTable, $idx);
        if ($jdy2Claim === true) {
            return;
        }
        if ($jdy2Claim === false) {
            throw new \RuntimeException(self::ERR_INSTANCE_STALE);
        }

        $affected = DB::connection($conn)->table($indexTable)
            ->where('id', (int) $idx->id)
            ->where('updated_at', $current)
            ->update(['updated_at' => now()]);
        if ($affected > 0) {
            return;
        }

        // 与原值同一秒时 MySQL 不计入影响行数，需回读区分
        $latest = DB::connection($conn)->table($indexTable)
            ->where('id', (int) $idx->id)
            ->value('updated_at');
        if ($latest === null || Carbon::parse((string) $latest)->getTimestamp() !== $expected) {
            throw new \RuntimeException(self::ERR_INSTANCE_STALE);
        }
    }

    private function ensureMysqlIndexTable(string $conn, string $table, int $appId): void
    {
        if (Schema::connection($conn)->hasTable($table)) {
            return;
        }

        $s = (string) $appId;
        Schema::connection($conn)->create($table, function (Blueprint $t) use ($s): void {
            $t->id();
            $t->unsignedBigInteger('definition_id');
            $t->string('mongo_instance_id', 24);
            $t->unsignedInteger('system_id');
            $t->unsignedInteger('column_id');
            $t->string('status', 32)->default('draft');
            $t->unsignedBigInteger('created_by');
            $t->timestamps();

            // 索引名带 appId 后缀，避免 per-app 表名过长导致 MySQL 1059（标识符 > 64 字符）。
            $t->index(['definition_id', 'created_at'], 'idx_fii_def_'.$s);
            $t->index(['system_id', 'column_id', 'created_at'], 'idx_fii_sys_'.$s);
            $t->index(['mongo_instance_id'], 'idx_fii_mongo_'.$s);
        });
    }

    /**
     * 判定该栏目提交后是否应当启流，并在应当启流时校验审批流已就绪。
     *
     * 只认 node_type=flow_form：普通表单栏目即便历史上配过审批流也不再启流，
     * 否则同一栏目会随审批流的配置状态在「普通表单」和「审批表单」之间漂移。
     *
     * 流程表单没有可用审批流时必须在写库之前拦截：一旦放行，数据会以「已提交」
     * 落库却永远不进入审批，既不出现在任何人的待办里，也没有补发起的入口。
     * 因此预检拿不到结论时同样拦截，宁可让用户重试，也不产生绕过审批的记录。
     */
    private function resolveApprovalRequired(string $conn, int $companyId, int $systemId, int $columnId): bool
    {
        if ($systemId <= 0 || $columnId <= 0 || ! $this->isFlowFormColumn($conn, $systemId, $columnId)) {
            return false;
        }

        $readiness = $this->workflowRuntime->checkStartReadiness($companyId, $systemId, $columnId);

        if (! ($readiness['ok'] ?? false)) {
            throw new \InvalidArgumentException(
                '该栏目是流程表单，但当前无法确认流转设置（'
                .(string) ($readiness['error'] ?? '审批服务不可用')
                .'）；为避免数据绕过审批，已暂停提交，请稍后重试'
            );
        }

        if (($readiness['ready'] ?? false) === true) {
            return true;
        }

        throw new \InvalidArgumentException(
            ($readiness['reason'] ?? '') === 'empty_flow'
                ? '该栏目的流转还没有任何节点，请先在「基础设置 / 流转设置」中补全流程节点并启用后再提交'
                : '该栏目是流程表单，请先在「基础设置 / 流转设置」中配置并启用流转后再提交'
        );
    }

    /**
     * 流程表单的已提交数据不允许再改，除非操作人拿得到明确的写入授权。
     *
     * 审批人看到的是提交那一刻的数据快照，背后把源数据改了，审批的就不是同一份东西；
     * 何况实例更新还会再次触发启流，等于绕开正在进行的审批另起一条。
     *
     * 只拦「改动前就已经是已提交」的：草稿转正式提交走的也是这些接口，一并拦掉草稿就再也提交不了。
     * 定位不到栏目时按拦截处理，宁可让调用方报错也不放行一次绕过审批的修改。
     *
     * 两类例外：
     * - 被退回给发起人的单子，退回的意义就是让他改完重交，不放行等于把单子锁死在退回态；
     * - 在办审批人，且节点上给了可编辑字段，此时只放行那几个字段。
     *
     * @param  array{main: array<string, mixed>, conn: string}  $ctx
     * @param  bool  $allowApprover  审批人改值只走整实例更新；单独增删子表行不在授权范围内
     * @return array{mode: string, editable_field_ids: list<string>, hidden_field_ids: list<string>}
     */
    /**
     * 取出待写入的实例，并解析写入授权。
     *
     * 栏目数据权限是按「谁创建的」筛行的，而审批人通常不是创建人，按数据权限查根本查不到这条，
     * 会以「实例不存在」被拒——但审批人的写入权来自手上的审批任务，不来自栏目数据权限。
     * 所以先按数据权限查，被拒了再放开创建人范围重查一次，且只有确实拿到审批授权时才放行；
     * 拿不到就把原来那个拒绝原样抛回去，普通表单的越权修改依旧走不通。
     *
     * @param  array<string, mixed>|null  $access
     * @return array{0: array<string, mixed>, 1: array{mode: string, editable_field_ids: list<string>, hidden_field_ids: list<string>}}
     */
    private function resolveWritableInstance(
        int $companyId,
        int $definitionId,
        string $mongoInstanceId,
        int $systemId,
        ?array $access,
        int $actorId,
    ): array {
        try {
            $ctx = $this->resolveActiveInstance($companyId, $definitionId, $mongoInstanceId, $systemId, $access, true);

            return [$ctx, $this->ensureFlowFormEditable($ctx, $companyId, $mongoInstanceId, $actorId, true)];
        } catch (\RuntimeException $denied) {
            if ($access === null || ! in_array($denied->getMessage(), self::ACCESS_DENIED_ERRORS, true)) {
                throw $denied;
            }
        }

        // 不带数据权限重查；这一步只是为了拿到实例去问审批授权，拿不到授权就退回原来的拒绝
        $ctx = $this->resolveActiveInstance($companyId, $definitionId, $mongoInstanceId, $systemId, null, false);

        try {
            $grant = $this->ensureFlowFormEditable($ctx, $companyId, $mongoInstanceId, $actorId, true);
        } catch (\RuntimeException) {
            throw new \RuntimeException($denied->getMessage());
        }

        if ($grant['mode'] === self::EDIT_FREE) {
            if (! $this->isOwnRevokedDraft($ctx, $companyId, $mongoInstanceId, $actorId)) { // jdy2-revoked: own draft
                throw new \RuntimeException($denied->getMessage());
            }
            $grant['mode'] = self::EDIT_REVOKED;
        }

        return [$ctx, $grant];
    }

    /**
     * jdy2-revoked: own draft —— 自己撤回的审批单，先存了一次草稿，还是自己的单。
     *
     * 存过草稿，状态就从「已提交」变成「草稿」，不再去问审批；只能新增、看不到数据的人就再也提交不了。
     * 只在按数据范围查不到时才多问这一次；从没进过审批的草稿、别人撤回的、问不到结论的，一律不放行。
     *
     * @param  array{main: array<string, mixed>, conn: string}  $ctx
     */
    private function isOwnRevokedDraft(array $ctx, int $companyId, string $mongoInstanceId, int $actorId): bool
    {
        $main = $ctx['main'];
        $systemId = (int) ($main['system_id'] ?? 0);
        $columnId = (int) ($main['column_id'] ?? 0);
        if ($actorId <= 0 || $columnId <= 0 || (string) ($main['status'] ?? '') !== 'draft' || ! $this->isFlowFormColumn($ctx['conn'], $systemId, $columnId)) {
            return false;
        }
        $state = $this->workflowRuntime->instanceState($companyId, $systemId, $mongoInstanceId, $actorId);

        return ($state['ok'] ?? false) === true && ($state['status'] ?? null) === 'revoked' && (int) ($state['initiator_id'] ?? 0) === $actorId;
    }

    private function ensureFlowFormEditable(
        array $ctx,
        int $companyId,
        string $mongoInstanceId,
        int $actorId,
        bool $allowApprover = false,
    ): array {
        $free = ['mode' => self::EDIT_FREE, 'editable_field_ids' => [], 'hidden_field_ids' => []];

        $main = $ctx['main'];
        if ((string) ($main['status'] ?? '') !== 'submitted') {
            return $free;
        }

        $columnId = (int) ($main['column_id'] ?? 0);
        if ($columnId <= 0) {
            return $free;
        }

        if (! $this->isFlowFormColumn($ctx['conn'], (int) ($main['system_id'] ?? 0), $columnId)) {
            return $free;
        }

        return $this->resolveWriteGrant($main, $companyId, $mongoInstanceId, $actorId, $allowApprover);
    }

    /**
     * 把审批人提交的数据裁到授权范围内。
     *
     * 前端会把整份表单模型回传（含只读字段的原值），逐键报错等于没法保存，所以是裁剪不是拒绝：
     * 授权外的键直接丢掉，源数据里那些字段保持原样。
     *
     * @param  array<string, mixed>|null  $rootValues
     * @param  array<string, array<int, array<string, mixed>>>|null  $subformValues
     * @param  array{mode: string, editable_field_ids: list<string>, hidden_field_ids: list<string>}  $grant
     * @return array{0: array<string, mixed>|null, 1: array<string, array<int, array<string, mixed>>>|null}
     */
    private function restrictToEditable(
        string $conn,
        string $dbName,
        int $companyId,
        int $definitionId,
        string $mongoInstanceId,
        int $systemId,
        ?array $rootValues,
        ?array $subformValues,
        array $grant,
        int $formSystemId = 0,
        int $columnId = 0,
    ): array {
        $mongoObjectId = (string) ($this->resolveDefinitionMongoObjectId($conn, $systemId, $definitionId) ?? '');
        // jdy2-xb: 授权按最新版表单对应到字段，拿旧版表单来改不会对到别的字段上
        $map = $this->buildFieldMap(\App\Jdy2\InstanceWritePolicy::schema($companyId, $formSystemId, $columnId, $this->loadDefinitionFieldSchema($dbName, $systemId, $mongoObjectId)));
        $codes = $map['codes'];
        $subforms = $map['subforms'];

        // 子表里有对本人隐藏的列时，不能整表重写：审批人提交的行里没有那几列，
        // 而子表行没有行标识，重写后按下标也补不回来，隐藏列的值就被抹掉了。
        // 这种子表降级为按列合并，行的增删不放行。
        $subformsWithHidden = [];
        foreach ($grant['hidden_field_ids'] as $fieldId) {
            $fieldId = trim((string) $fieldId);
            if ($fieldId !== '' && isset($subforms[$fieldId])) {
                $subformsWithHidden[$subforms[$fieldId]] = true;
            }
        }

        $rootCodes = [];
        $columnCodes = [];
        $wholeSubforms = [];
        foreach ($grant['editable_field_ids'] as $fieldId) {
            $fieldId = trim((string) $fieldId);
            if ($fieldId === '') {
                continue;
            }
            $code = trim((string) ($codes[$fieldId] ?? '')) ?: $fieldId;
            if (isset($subforms[$fieldId])) {
                $columnCodes[$subforms[$fieldId]][] = $code;
            } else {
                $rootCodes[$code] = true;
                // 子表整体可编辑时，行的增删改都在授权内
                if (! isset($subformsWithHidden[$fieldId])) {
                    $wholeSubforms[$fieldId] = true;
                }
            }
        }

        // jdy2-xb: 整张明细可编辑、里面又有隐藏列：看得见的列都能改（行不能增删），不能回成功却什么都没存
        foreach (array_keys($subformsWithHidden) as $subformId) {
            if (in_array((string) $subformId, array_map('strval', $grant['editable_field_ids']), true) && ! isset($columnCodes[$subformId])) {
                foreach (array_keys($subforms, $subformId) as $columnId) {
                    if (! in_array((string) $columnId, array_map('strval', $grant['hidden_field_ids']), true)) {
                        $columnCodes[$subformId][] = trim((string) ($codes[$columnId] ?? '')) ?: (string) $columnId;
                    }
                }
            }
        }

        if (is_array($rootValues)) {
            $rootValues = array_intersect_key($rootValues, $rootCodes);
        }

        if (is_array($subformValues)) {
            $detail = $this->getInstanceDetail($companyId, $definitionId, $mongoInstanceId, $systemId);
            $stored = is_array($detail['subform_values'] ?? null) ? $detail['subform_values'] : [];
            $subformValues = $this->restrictSubforms($subformValues, $stored, $wholeSubforms, $columnCodes);
        }

        return [$rootValues, $subformValues];
    }

    /**
     * 子表按列裁剪：整表可编辑的原样放行，只授权了某几列的，以已存行为底、只覆盖那几列。
     *
     * 行数以已存数据为准——只授权了列的审批人不能顺带增删行。
     *
     * @param  array<string, array<int, array<string, mixed>>>  $incoming
     * @param  array<string, mixed>  $stored
     * @param  array<string, true>  $wholeSubforms
     * @param  array<string, list<string>>  $columnCodes
     * @return array<string, array<int, array<string, mixed>>>
     */
    private function restrictSubforms(
        array $incoming,
        array $stored,
        array $wholeSubforms,
        array $columnCodes,
    ): array {
        $out = [];

        foreach ($incoming as $subformFieldId => $rows) {
            $subformFieldId = trim((string) $subformFieldId);
            if ($subformFieldId === '' || ! is_array($rows)) {
                continue;
            }

            if (isset($wholeSubforms[$subformFieldId])) {
                $out[$subformFieldId] = $rows;

                continue;
            }

            $allowed = $columnCodes[$subformFieldId] ?? [];
            $base = is_array($stored[$subformFieldId] ?? null) ? array_values($stored[$subformFieldId]) : [];
            if ($allowed !== [] && count($rows) !== count($base)) { // jdy2-xb: approver row count
                throw new \InvalidArgumentException('这张明细只能改已有的行，不能增加或删除行');
            }
            if ($allowed === [] || $base === []) { // 没授权的子表照旧不动
                continue;
            }

            $rows = array_values($rows);
            foreach ($base as $index => $row) {
                if (! is_array($row) || ! is_array($rows[$index] ?? null)) {
                    continue;
                }
                foreach ($allowed as $code) {
                    if (array_key_exists($code, $rows[$index])) {
                        $row[$code] = $rows[$index][$code];
                    }
                }
                $base[$index] = $row;
            }

            $out[$subformFieldId] = $base;
        }

        return $out;
    }

    /**
     * 问 workflow-service 要这条单子上的写入授权。
     *
     * 只在流程表单的已提交数据这条路径上问，正常提交不会多这次往返。
     * 问不到结论时锁死：宁可让人重试，也不放行一次绕过审批的修改。
     *
     * @param  array<string, mixed>  $main
     * @return array{mode: string, editable_field_ids: list<string>, hidden_field_ids: list<string>}
     */
    private function resolveWriteGrant(
        array $main,
        int $companyId,
        string $mongoInstanceId,
        int $actorId,
        bool $allowApprover,
    ): array {
        if ($actorId <= 0) {
            throw new \RuntimeException(self::ERR_FLOW_FORM_LOCKED);
        }

        $state = $this->workflowRuntime->instanceState(
            $companyId,
            (int) ($main['system_id'] ?? 0),
            $mongoInstanceId,
            $actorId
        );

        if (($state['ok'] ?? false) !== true) {
            throw new \RuntimeException(self::ERR_FLOW_FORM_LOCKED);
        }

        $isInitiator = (int) ($state['initiator_id'] ?? 0) === $actorId;
        $status = $state['status'] ?? null;

        if ($status === 'returned' && $isInitiator) {
            return ['mode' => self::EDIT_RETURNED, 'editable_field_ids' => [], 'hidden_field_ids' => []];
        }

        // 撤回后单子已经不在流程里了，发起人整表可改；字段授权是给审批人用的，不套在他身上
        if ($status === 'revoked' && $isInitiator) {
            return ['mode' => self::EDIT_REVOKED, 'editable_field_ids' => [], 'hidden_field_ids' => []];
        }

        $editable = is_array($state['editable_field_ids'] ?? null) ? $state['editable_field_ids'] : [];
        if ($allowApprover && $editable !== []) {
            return [
                'mode' => self::EDIT_APPROVER,
                'editable_field_ids' => array_values($editable),
                'hidden_field_ids' => is_array($state['hidden_field_ids'] ?? null)
                    ? array_values($state['hidden_field_ids'])
                    : [],
            ];
        }

        throw new \RuntimeException(self::ERR_FLOW_FORM_LOCKED);
    }

    /**
     * 流程表单的已提交数据只有超级管理员能删。
     *
     * 流程数据的删除按身份而不是按审批状态划分，发起人和普通成员都没有删除入口，
     * 否则审批进行到一半标的物被删掉，审批人手上的待办就成了空指向。
     *
     * 草稿还没进审批流，仍按栏目发布配置的常规权限删除。
     * 拿不到调用方身份时按非超管处理：宁可拒绝，也不放行一次越权删除。
     *
     * @param  array{main: array<string, mixed>, conn: string}  $ctx
     * @param  array{is_super_admin?: bool}|null  $access
     */
    private function assertFlowFormDeletable(array $ctx, ?array $access): void
    {
        $main = $ctx['main'];
        if ((string) ($main['status'] ?? '') !== 'submitted') {
            return;
        }

        if ($access !== null && ($access['is_super_admin'] ?? false) === true) {
            return;
        }

        $columnId = (int) ($main['column_id'] ?? 0);
        if ($columnId <= 0) {
            return;
        }

        if ($this->isFlowFormColumn($ctx['conn'], (int) ($main['system_id'] ?? 0), $columnId)) {
            throw new \RuntimeException(self::ERR_FLOW_FORM_DELETE_DENIED);
        }
    }

    private function isFlowFormColumn(string $conn, int $systemId, int $columnId): bool
    {
        $table = $this->appObjectNames->columns($systemId);
        if (! Schema::connection($conn)->hasTable($table)) {
            return false;
        }

        $nodeType = DB::connection($conn)->table($table)->where('id', $columnId)->value('node_type');

        return (string) $nodeType === self::NODE_TYPE_FLOW_FORM;
    }

    /**
     * 正式提交后尝试启流。失败不回滚表单：数据保留，返回 approval 结果供排查。
     *
     * @param  array<string, mixed>  $formData
     * @param  array{codes?: array<string, string>, subforms?: array<string, string>}  $fieldMap
     * @return array<string, mixed>
     */
    private function tryStartApproval(
        int $companyId,
        int $userId,
        int $systemId,
        int $columnId,
        string $formInstanceId,
        array $formData,
        array $fieldMap = [],
        int $formDefinitionId = 0,
    ): array {
        if ($companyId <= 0 || $systemId <= 0 || $columnId <= 0 || $formInstanceId === '') {
            return [
                'ok' => false,
                'reason' => 'missing_context',
                'error' => '启流缺少上下文',
                'company_id' => $companyId,
                'system_id' => $systemId,
                'column_id' => $columnId,
                'form_instance_id' => $formInstanceId,
            ];
        }

        // jdy2-audit: Z-088 revert on start failure —— 启流确实没成时把单据退回草稿，见 jdy2AfterApprovalStart
        return $this->jdy2AfterApprovalStart($companyId, $systemId, $formInstanceId, $this->workflowRuntime->startApproval(
            $companyId,
            $userId > 0 ? $userId : 0,
            $systemId,
            $columnId,
            $formInstanceId,
            $formData,
            $fieldMap,
            $formDefinitionId
        ));
    }

    // ------------------------------------------------------------------
    // 以下方法由 jdy2 overlay 追加（patches.d/30-forms-workflow.mjs，审计 Z-088、Z-022），不是上游代码
    // ------------------------------------------------------------------

    /**
     * 写主单：先在 MySQL 索引表占一行 status=writing，再写 Mongo。
     *
     * 原来的顺序是 Mongo 主单 → 子表行 → MySQL 索引行。进程在中间被杀，就留下「Mongo 里有、索引里没有」的单子，
     * 按字段查询的列表里看得见、点开却报不存在，也没有地方能把它找出来。先占索引行之后，中途断了留下的是一条
     * writing 的索引行，对账命令（jdy2:forms-reconcile）按它就能找到并收拾。store() 里原来的索引行 insert 相应改成了转正。
     *
     * @param  array<string, mixed>  $document
     */
    private function jdy2InsertMainDocument(string $conn, string $indexTable, string $dbName, string $instancesColl, array $document): string
    {
        $oid = new ObjectId;
        $hex = (string) $oid;
        $now = now();

        DB::connection($conn)->table($indexTable)->insert([
            'definition_id' => (int) ($document['definition_id'] ?? 0),
            'mongo_instance_id' => $hex,
            'system_id' => (int) ($document['system_id'] ?? 0),
            'column_id' => (int) ($document['column_id'] ?? 0),
            'status' => \App\Jdy2\InstanceWriteState::WRITING,
            'created_by' => (int) ($document['created_by'] ?? 0),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        try {
            $written = $this->mongoWriter->insertDocument($dbName, $instancesColl, ['_id' => $oid] + $document);
        } catch (\Throwable $e) {
            // 主单没写进去：把刚占的索引行撤掉，不留残留
            try {
                DB::connection($conn)->table($indexTable)
                    ->where('mongo_instance_id', $hex)
                    ->where('status', \App\Jdy2\InstanceWriteState::WRITING)
                    ->delete();
            } catch (\Throwable) {
                // 撤不掉就留给对账命令
            }

            throw $e;
        }

        if ($written !== $hex) {
            // TenantMongoWriter 上「认调用方给的 _id」那处补丁没打上时会走到这里：以实际写入的 id 为准，把占位行改过去
            DB::connection($conn)->table($indexTable)
                ->where('mongo_instance_id', $hex)
                ->where('status', \App\Jdy2\InstanceWriteState::WRITING)
                ->update(['mongo_instance_id' => $written]);
        }

        return $written;
    }

    /**
     * 建单中途失败时的补偿：上游只删主单，这里再清掉已经写进去的子表行和占位的索引行。
     * 每一步都各自吞掉异常——补偿失败不能盖住原来的错误，清不掉的留给对账命令。
     */
    private function jdy2CleanupFailedStore(string $conn, string $indexTable, string $dbName, string $linesColl, string $mongoInstanceId): void
    {
        try {
            $this->mongoWriter->deleteManyByFilter($dbName, $linesColl, ['instance_id' => new ObjectId($mongoInstanceId)]);
        } catch (\Throwable) {
        }

        try {
            DB::connection($conn)->table($indexTable)
                ->where('mongo_instance_id', $mongoInstanceId)
                ->where('status', \App\Jdy2\InstanceWriteState::WRITING)
                ->delete();
        } catch (\Throwable) {
        }
    }

    /**
     * 启流没成时把单据退回草稿。
     *
     * 原来启流失败不回滚表单：单据是「已提交」，却没有审批实例，不在任何人的待办里，也没有补发起的入口。
     * 退回草稿后提交人可以再点一次提交，重新启流。
     *
     * 只在「确认审批那边确实没有在办实例」时才退：启流请求超时的时候，审批实例可能其实已经建好了，
     * 这时把单据退回草稿会变成「草稿却在审批中」，比原来更糟。问不到审批服务就保持原状，
     * 由对账命令事后报告。
     *
     * @param  array<string, mixed>  $result  WorkflowRuntimeClient::startApproval 的返回
     * @return array<string, mixed>
     */
    private function jdy2AfterApprovalStart(int $companyId, int $systemId, string $formInstanceId, array $result): array
    {
        $failed = ($result['ok'] ?? true) === false || ! empty($result['skipped']);
        if (! $failed) {
            // jdy2-auto: guarded write —— 审批发起成功了，单子却正好被另一次没发起成功的提交退成了草稿：改回来
            try {
                $this->jdy2KeepSubmitted($companyId, $systemId, $formInstanceId);
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('forms.keep_submitted_failed', ['company_id' => $companyId, 'system_id' => $systemId, 'form_instance_id' => $formInstanceId, 'error' => $e->getMessage()]);
            }

            return $result;
        }

        $result['reverted_to_draft'] = false;
        try {
            $state = $this->workflowRuntime->instanceState($companyId, $systemId, $formInstanceId);
            // status 为 null：这张单从来没有审批实例；revoked：最近一条已撤回（撤回后重新提交又没启成）
            $noneRunning = ($state['ok'] ?? false) === true
                && (($state['status'] ?? null) === null || ($state['status'] ?? null) === 'revoked');
            if (! $noneRunning) {
                return $result;
            }

            $conn = TenantConnectionManager::MYSQL_CONNECTION;
            $dbName = $this->connections->tenantMysqlDatabaseName($companyId);
            // jdy2-auto: guarded write —— 只改状态，不碰内容。单子还是「已提交」、审批那边确实没有在办的才退；内容刚被别人改过，就重新看一遍两边再退
            for ($try = 0, $back = false; $try < 5 && ! $back; $try++) {
                $now = $this->mongoWriter->findOneById($dbName, $this->instancesColl($systemId), $formInstanceId);
                if ((string) ($now['status'] ?? '') !== 'submitted' || ($try > 0 && ! $this->jdy2NoApprovalRunning($companyId, $systemId, $formInstanceId))) {
                    return $result;
                }
                $back = \App\Jdy2\GuardedInstanceWrite::write($this->connections->buildMongoDsn(), $dbName, $this->instancesColl($systemId), $formInstanceId, $now, ['status' => 'draft']);
            }
            if (! $back) {
                throw new \RuntimeException('单子一直在被修改，没能退回草稿');
            }
            DB::connection($conn)->table($this->indexTable($systemId))
                ->where('mongo_instance_id', $formInstanceId)
                ->where('status', 'submitted')
                ->update(['status' => 'draft', 'updated_at' => now()]);

            // jdy2-auto: guarded write —— 退完再问一次：别人的那次提交正好在这中间发起成功了，就改回「已提交」
            $state = $this->workflowRuntime->instanceState($companyId, $systemId, $formInstanceId);
            if (($state['ok'] ?? false) === true && ! in_array($state['status'] ?? null, [null, 'revoked'], true)) {
                $this->jdy2KeepSubmitted($companyId, $systemId, $formInstanceId);

                return $result;
            }

            $result['reverted_to_draft'] = true;
            $result['message'] = \App\Jdy2\ApprovalStartReason::draftMessage($result); // jdy2-p4: start reason
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('forms.revert_to_draft_failed', [
                'company_id' => $companyId,
                'system_id' => $systemId,
                'form_instance_id' => $formInstanceId,
                'error' => $e->getMessage(),
            ]);
        }

        return $result;
    }

    /**
     * 这张单据交给审批流的真实数据（网关的公开启流入口用，见 Jdy2InternalFormsController）。
     *
     * 公开启流入口原来让调用方自己说「发起人是谁、表单填了什么」。现在由这里按库里的数据组装，
     * 组装办法和 updateInstance() 重新提交时完全一样（buildApprovalFormData + buildFieldMap）。
     *
     * @return array{definition_id: int, status: string, created_by: int, form_data: array<string, mixed>, field_map: array<string, mixed>}
     */
    public function jdy2ApprovalStartPayload(int $companyId, int $systemId, int $columnId, string $mongoInstanceId): array
    {
        if (! config('tenant.enabled')) {
            throw new \RuntimeException('tenant mode disabled for this service');
        }
        if ($companyId <= 0 || $systemId <= 0 || $columnId <= 0) {
            throw new \InvalidArgumentException('company_id, system_id and column_id are required');
        }
        if (strlen($mongoInstanceId) !== 24 || ! ctype_xdigit($mongoInstanceId)) {
            throw new \InvalidArgumentException('mongo_instance_id must be a 24-char hex ObjectId');
        }

        $conn = TenantConnectionManager::MYSQL_CONNECTION;
        $dbName = $this->connections->tenantMysqlDatabaseName($companyId);

        $this->connections->configureMysql($companyId);
        try {
            $idx = DB::connection($conn)->table($this->indexTable($systemId))
                ->where('system_id', $systemId)
                ->where('column_id', $columnId)
                ->where('mongo_instance_id', $mongoInstanceId)
                ->first();
        } finally {
            DB::purge($conn);
        }
        if ($idx === null
            || in_array((string) ($idx->status ?? ''), [self::STATUS_DELETED, \App\Jdy2\InstanceWriteState::WRITING], true)) {
            throw new \RuntimeException('instance not found');
        }
        $definitionId = (int) ($idx->definition_id ?? 0);

        // getInstanceDetail 自己会配置并释放租户连接
        $detail = $this->getInstanceDetail($companyId, $definitionId, $mongoInstanceId, $systemId);

        $this->connections->configureMysql($companyId);
        try {
            $mongoObjectId = (string) ($this->resolveDefinitionMongoObjectId($conn, $systemId, $definitionId) ?? '');
            $fieldSchema = $this->loadDefinitionFieldSchema($dbName, $systemId, $mongoObjectId);
        } finally {
            DB::purge($conn);
        }

        return [
            'definition_id' => $definitionId,
            'status' => (string) ($detail['status'] ?? ''),
            'created_by' => (int) ($detail['created_by'] ?? 0),
            'form_data' => $this->buildApprovalFormData(
                is_array($detail['root_values'] ?? null) ? $detail['root_values'] : [],
                is_array($detail['subform_values'] ?? null) ? $detail['subform_values'] : [],
                $fieldSchema
            ),
            // jdy2-xi: formula values (payload)
            'field_map' => \App\Jdy2Formula\FormulaGate::fieldMap($companyId, $this->buildFieldMap($fieldSchema), $fieldSchema,
                is_array($detail['root_values'] ?? null) ? $detail['root_values'] : [], is_array($detail['subform_values'] ?? null) ? $detail['subform_values'] : []),
        ];
    }
}
