<?php

namespace App\Publish;

use App\Domain\Actions\AiFlowGuard;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * 导入器用到的那几个原子服务写接口。
 *
 * 刻意不复用各个 EngineController：那些方法收 Request、返 JsonResponse，
 * 是给 HTTP 边界用的。导入器要的是「建出来的 id 是多少、失败原因是什么」，
 * 所以这里把同样的 URL 与请求头收成一组返回值明确的方法。
 *
 * 租户上下文靠 X-Company-Id / X-User-Id 头传递，与网关其它控制器一致；
 * 打印服务额外要求 X-System-Id，数据工厂额外要求 X-Operator-Id 记审计。
 */
class TenantWriter
{
    /** 建栏目/表单定义要写 MySQL + Mongo 双库，给足超时 */
    private const TIMEOUT = 30;

    public function __construct(
        private readonly int $companyId,
        private readonly int $userId,
    ) {}

    /** 当前企业（自定义页面发布要按企业查 ai_custom_pages，AG2） */
    public function companyId(): int
    {
        return $this->companyId;
    }

    /** 当前操作人（请求头里的 X-User-Id）；演示数据没挑到真实成员时用他做创建人 */
    public function operatorId(): int
    {
        return $this->userId;
    }

    // ---------- 应用 ----------

    /** @return int 新建的 system_app_id */
    public function createApp(string $name, ?string $description = null): int
    {
        $payload = ['name' => $name];

        if ($description !== null && $description !== '') {
            $payload['description'] = $description;
        }

        $response = $this->send('app', $name, fn (PendingRequest $c): Response => $c->post(
            $this->url('company', '/api/v1/system-apps'),
            $payload,
        ));

        return $this->requireId($response, 'app', $name);
    }

    public function deleteApp(int $appId): void
    {
        $this->send('app', (string) $appId, fn (PendingRequest $c): Response => $c->delete(
            $this->url('company', '/api/v1/system-apps/'.$appId),
        ));
    }

    /**
     * 打上 / 摘掉 AI 托管标记。
     *
     * 发布成功后调用，让网关的写保护中间件知道这套系统的表单与审批流由蓝图
     * 托管，手工写接口一律拒绝。
     */
    public function setDesignMode(int $appId, string $mode, ?int $aiSessionId = null): void
    {
        $payload = ['design_mode' => $mode];

        if ($aiSessionId !== null) {
            $payload['ai_session_id'] = $aiSessionId;
        }

        $this->send('app', (string) $appId, fn (PendingRequest $c): Response => $c->put(
            $this->url('company', '/api/v1/system-apps/'.$appId.'/design-mode'),
            $payload,
        ));
    }

    public function renameApp(int $appId, string $name): void
    {
        $this->send('app', (string) $appId, fn (PendingRequest $c): Response => $c->put(
            $this->url('company', '/api/v1/system-apps/'.$appId),
            ['name' => mb_substr($name, 0, 50)],
        ));
    }

    // ---------- 栏目 ----------

    /**
     * 建栏目。
     *
     * client_node_id 是 company-service 提供的幂等键：同一个 key 重复提交会
     * 直接返回已存在的那一行，所以续传时无需先查再建。
     *
     * @return int column_id
     */
    public function createColumn(
        int $appId,
        string $nodeType,
        string $name,
        ?int $parentId,
        string $clientNodeId,
    ): int {
        $payload = [
            'node_type' => $nodeType,
            'name' => $name,
            'client_node_id' => $clientNodeId,
        ];

        if ($parentId !== null && $parentId > 0) {
            $payload['parent_id'] = $parentId;
        }

        $response = $this->send('columns', $clientNodeId, fn (PendingRequest $c): Response => $c->post(
            $this->url('company', '/api/v1/system-apps/'.$appId.'/columns'),
            $payload,
        ));

        return $this->requireId($response, 'columns', $clientNodeId);
    }

    // 回滚不需要 deleteColumn（删应用会 forceDeleteAllForApp 清掉整棵树），
    // 但差异同步需要：AI 删掉一个栏目时，租户库里那一个节点要跟着走。

    public function renameColumn(int $appId, int $columnId, string $name): void
    {
        $this->send('columns', (string) $columnId, fn (PendingRequest $c): Response => $c->put(
            $this->url('company', '/api/v1/system-apps/'.$appId.'/columns/'.$columnId.'/name'),
            ['name' => mb_substr($name, 0, 100)],
        ));
    }

    public function moveColumn(int $appId, int $columnId, ?int $parentId): void
    {
        // parent_id 的校验是 min:1，顶层要靠「不传」来表达而不是传 0
        $payload = $parentId !== null && $parentId > 0 ? ['parent_id' => $parentId] : [];

        $this->send('columns', (string) $columnId, fn (PendingRequest $c): Response => $c->put(
            $this->url('company', '/api/v1/system-apps/'.$appId.'/columns/'.$columnId.'/move'),
            $payload,
        ));
    }

    public function deleteColumn(int $appId, int $columnId): void
    {
        $this->send('columns', (string) $columnId, fn (PendingRequest $c): Response => $c->delete(
            $this->url('company', '/api/v1/system-apps/'.$appId.'/columns/'.$columnId),
        ));
    }

    // ---------- 表单定义 ----------

    /**
     * 建表单定义。
     *
     * 表单定义是 insert-only 的：没有 PATCH 也没有 DELETE，重复提交只会多出
     * 一个 draft 版本。所以这里不能靠幂等键，必须靠 id_map 跳过已建的表单。
     *
     * @param  array<string, mixed>  $schema  {formSchema, fieldSchema, runtimeState}
     * @return array{id: int, version: int}
     */
    public function createDefinition(int $appId, int $columnId, array $schema, string $objectKey): array
    {
        $response = $this->send('definitions', $objectKey, fn (PendingRequest $c): Response => $c->post(
            $this->url('forms', '/api/v1/forms/designer/definitions'),
            [
                'system_id' => $appId,
                'column_id' => $columnId,
                'schema' => $schema,
            ],
        ));

        return [
            'id' => $this->requireId($response, 'definitions', $objectKey),
            'version' => (int) ($response->json('version') ?? 1),
        ];
    }

    /**
     * 给表单栏目补一条默认的发布权限。
     *
     * 运行态权限（company-service FormPublishService::resolveEffectiveAccess）只认 form_publish
     * 里 status=published 的那条记录：没有它，除企业超管外谁打开这张表单都是「无权限」，
     * 哪怕已经被加进系统的可见成员。人在「CUBE 系统设置」里是存完定义再点一次「发布表单」
     * 选权限类型 / 权限成员，AI 导入替用户把这一步也做掉。
     *
     * 发布配置是整份替换的，所以先读一遍：管理员已经在「表单权限」里配过的（scopes 非空）
     * 一律不动；只有从未发布过的才写默认值「全员 · 添加并管理本人数据」——员工只看自己
     * 提交的，主管范围由管理员再放大，比默认全部数据稳妥。表单不传 definition_id：
     * 运行态按 {system_id, column_id} 取最新定义（与上游发布弹窗一致）。
     *
     * @return bool true = 本次写入了默认权限；false = 已有配置，未改动
     */
    public function publishForm(int $appId, int $columnId, string $objectKey): bool
    {
        $path = '/api/v1/system-apps/'.$appId.'/columns/'.$columnId.'/publish';

        $current = $this->send('definitions', $objectKey, fn (PendingRequest $c): Response => $c->get(
            $this->url('company', $path),
        ))->json();

        if (is_array($current) && (int) ($current['id'] ?? 0) > 0 && is_array($current['scopes'] ?? null) && $current['scopes'] !== []) {
            return false;
        }

        $this->send('definitions', $objectKey, fn (PendingRequest $c): Response => $c->put(
            $this->url('company', $path),
            [
                'form_key' => (string) $columnId,
                'scopes' => [['data_scope' => 'manage_own', 'member_scope' => 'all', 'sort_order' => 0]],
            ],
        ));

        return true;
    }

    // ---------- 打印模板 ----------

    /**
     * @param  array<string, mixed>  $data  TemplateData（schema 3.0）
     * @return int template_id
     */
    public function createPrintTemplate(int $appId, int $columnId, string $name, array $data): int
    {
        $response = $this->send(
            'prints',
            $name,
            fn (PendingRequest $c): Response => $c->withHeaders(['X-System-Id' => (string) $appId])->post(
                $this->url('print', '/api/v1/print-templates'),
                [
                    'system_id' => $appId,
                    'column_id' => $columnId,
                    'name' => $name,
                    'data' => $data,
                ],
            ),
        );

        return $this->requireId($response, 'prints', $name);
    }

    /** @param array<string, mixed> $data */
    public function updatePrintTemplate(int $appId, int $templateId, string $name, array $data): void
    {
        $this->send(
            'prints',
            $name,
            fn (PendingRequest $c): Response => $c->withHeaders(['X-System-Id' => (string) $appId])->put(
                $this->url('print', '/api/v1/print-templates/'.$templateId),
                ['system_id' => $appId, 'name' => $name, 'data' => $data],
            ),
        );
    }

    public function deletePrintTemplate(int $appId, int $templateId): void
    {
        $this->send(
            'prints',
            (string) $templateId,
            fn (PendingRequest $c): Response => $c->withHeaders(['X-System-Id' => (string) $appId])->delete(
                $this->url('print', '/api/v1/print-templates/'.$templateId),
            ),
        );
    }

    // ---------- 仪表盘 / 聚合页 ----------

    /**
     * 存仪表盘定义。
     *
     * 和表单定义一样是 insert-only，重复提交只会多出一版草稿，所以幂等性靠
     * id_map 保证，不能靠重试。
     *
     * @param  array<string, mixed>  $schema  DashboardSchema
     * @return int definition_id
     */
    public function createDashboardDefinition(int $appId, int $columnId, array $schema, string $objectKey): int
    {
        $response = $this->send('pages', $objectKey, fn (PendingRequest $c): Response => $c->post(
            $this->url('company', '/api/v1/system-apps/'.$appId.'/columns/'.$columnId.'/dashboard/definition'),
            ['schema' => $schema],
        ));

        return $this->requireId($response, 'pages', $objectKey);
    }

    /**
     * @param  array<string, mixed>  $schema  AggregateSchema
     * @return int definition_id
     */
    public function createAggregateDefinition(int $appId, int $columnId, array $schema, string $objectKey): int
    {
        $response = $this->send('pages', $objectKey, fn (PendingRequest $c): Response => $c->post(
            $this->url('company', '/api/v1/system-apps/'.$appId.'/columns/'.$columnId.'/aggregate/definition'),
            ['schema' => $schema],
        ));

        return $this->requireId($response, 'pages', $objectKey);
    }

    /**
     * 把刚存的那一版页面定义发布出去。
     *
     * 仪表盘 / 聚合页的定义只是草稿：CUBE 运行态读的是 form_publish 钉住的
     * definition_id（见 company-service DashboardDefinitionService::getPublished），
     * 没有这一行页面就是「尚未发布」的空白页。人在设计器里是存完草稿再点一次
     * 「发布」，AI 导入替用户把这一步也做掉。
     *
     * 发布配置是整份替换的，所以先读一遍：用户在系统设置里改过可见范围的话，
     * 差异同步只换 definition_id，不把人家的配置冲回默认值。从未发布过则给
     * 「全员、管理全部数据」—— 仪表盘是给全公司看的汇总，范围窄了数字就不对。
     */
    public function publishPage(int $appId, int $columnId, int $definitionId, string $objectKey): void
    {
        $path = '/api/v1/system-apps/'.$appId.'/columns/'.$columnId.'/publish';

        $current = $this->send('pages', $objectKey, fn (PendingRequest $c): Response => $c->get(
            $this->url('company', $path),
        ))->json();

        $scopes = [];

        if (is_array($current) && (int) ($current['id'] ?? 0) > 0 && is_array($current['scopes'] ?? null)) {
            foreach ($current['scopes'] as $index => $scope) {
                if (! is_array($scope) || ! isset($scope['data_scope'], $scope['member_scope'])) {
                    continue;
                }

                $row = [
                    'data_scope' => (string) $scope['data_scope'],
                    'member_scope' => (string) $scope['member_scope'],
                    'sort_order' => (int) ($scope['sort_order'] ?? $index),
                ];

                if ($row['member_scope'] === 'custom') {
                    $row['iam_user_ids'] = array_values(array_map(
                        'intval',
                        is_array($scope['iam_user_ids'] ?? null) ? $scope['iam_user_ids'] : [],
                    ));
                }

                $scopes[] = $row;
            }
        }

        if ($scopes === []) {
            $scopes = [['data_scope' => 'manage_all', 'member_scope' => 'all', 'sort_order' => 0]];
        }

        $this->send('pages', $objectKey, fn (PendingRequest $c): Response => $c->put(
            $this->url('company', $path),
            ['definition_id' => $definitionId, 'scopes' => $scopes],
        ));
    }

    /**
     * 发布一个「自定义页面」栏目（契约 17 · A9，AG2）。
     *
     * 和聚合页、仪表盘一样只有「查看」一种权限、发布时不带定义号（页面内容在 page-service）。
     * 默认全员可看，管理员再在「表单权限」里收窄。
     */
    public function publishCustomPageColumn(int $appId, int $columnId, string $objectKey): void
    {
        $this->send('custom_pages', $objectKey, fn (PendingRequest $c): Response => $c->put(
            $this->url('company', '/api/v1/system-apps/'.$appId.'/columns/'.$columnId.'/publish'),
            ['scopes' => [['data_scope' => 'manage_all', 'member_scope' => 'all', 'sort_order' => 0]]],
        ));
    }

    // ---------- 审批流 ----------

    /**
     * @param  array{nodes: array, settings?: array}  $flow
     * @return int flow_id
     */
    public function createApprovalFlow(int $appId, int $columnId, array $flow, string $objectKey): int
    {
        $response = $this->send('flows', $objectKey, fn (PendingRequest $c): Response => $c->post(
            $this->url('workflow', '/api/v1/approval-flows'),
            [
                'system_id' => $appId,
                'column_id' => $columnId,
                'flow' => $flow,
            ],
        ));

        return $this->requireId($response, 'flows', $objectKey);
    }

    /**
     * 开一个新版本。
     *
     * 差异同步不能直接改已启用的那一版：平台的审批流是多版本的，正在跑的实例
     * 引用着 active 版本。所以走人在设计器里的同一条路 —— 新建版本、写入、启用，
     * 旧版本自动降为 history，在途的单子不受影响。
     *
     * @return int 新版本的 flow_id
     */
    public function createApprovalFlowVersion(int $appId, int $columnId, string $objectKey): int
    {
        $response = $this->send('flows', $objectKey, fn (PendingRequest $c): Response => $c->post(
            $this->url('workflow', '/api/v1/approval-flows/versions'),
            ['system_id' => $appId, 'column_id' => $columnId],
        ));

        return $this->requireId($response, 'flows', $objectKey);
    }

    /**
     * @param  array{nodes: array, settings?: array}  $flow
     */
    public function saveApprovalFlow(int $appId, int $columnId, int $flowId, array $flow, string $objectKey): void
    {
        $this->send('flows', $objectKey, fn (PendingRequest $c): Response => $c->post(
            $this->url('workflow', '/api/v1/approval-flows'),
            [
                'system_id' => $appId,
                'column_id' => $columnId,
                'id' => $flowId,
                'flow' => $flow,
            ],
        ));
    }

    public function enableApprovalFlow(int $appId, int $flowId, string $objectKey): void
    {
        $this->send('flows', $objectKey, fn (PendingRequest $c): Response => $c->post(
            $this->url('workflow', '/api/v1/approval-flows/'.$flowId.'/enable'),
            ['system_id' => $appId],
        ));
    }

    public function deleteApprovalFlow(int $appId, int $flowId): void
    {
        $this->send('flows', (string) $flowId, fn (PendingRequest $c): Response => $c->delete(
            $this->url('workflow', '/api/v1/approval-flows/'.$flowId),
            ['system_id' => $appId],
        ));
    }

    // ---------- 数据工厂 ----------

    /**
     * 把一张表单注册成数据工厂能读的数据源。
     *
     * 幂等：datafactory 按 (app_id, company_id, source_code) upsert，source_code 又是
     * 由 system_id + column_id 算出来的，所以重复注册只会刷新一次元数据。
     *
     * 只报字段 code，不报名称类型 —— datafactory 会去 CUBE 拉一份实时的字段表，
     * 按 code 过滤。顺带把子表单挡在外面：子表单会把主表行展开成多行，
     * 报表里的「隐患总数」就会变成「隐患明细条数」。
     *
     * @param  array<int, string>  $fieldCodes
     * @return string source_code，拿去填输入节点的 dataset_code
     */
    public function registerDataSource(
        int $dataFactoryAppId,
        int $appId,
        int $columnId,
        string $datasetName,
        array $fieldCodes,
        string $objectKey,
    ): string {
        $response = $this->send('data_flows', $objectKey, fn (PendingRequest $c): Response => $c->post(
            $this->url('data_factory', '/api/v1/datasets/cube-menu'),
            [
                'app_id' => $dataFactoryAppId,
                'system_id' => $appId,
                'column_id' => $columnId,
                'dataset_name' => mb_substr($datasetName, 0, 128),
                'menu_name' => mb_substr($datasetName, 0, 128),
                'fields' => array_values(array_map(
                    static fn (string $code): array => ['field_code' => $code],
                    $fieldCodes,
                )),
            ],
        ));

        $sourceCode = (string) ($response->json('data.source_code') ?? '');

        if ($sourceCode === '') {
            throw new ImportFailure('data_flows', $objectKey, '数据源注册成功但没有返回 source_code。', $response->status());
        }

        return $sourceCode;
    }

    /**
     * 建或改一条数据流的画布。
     *
     * 同一个接口兼管新建与更新：带 flow_id 是整图替换，不带是新建。
     * 新建才占额度，所以额度超了的 409 只会从这里出来。
     *
     * @param  array<int, array<string, mixed>>  $nodes
     * @param  array<int, array<string, mixed>>  $edges
     * @return int flow_id
     */
    public function saveDataFlow(
        int $dataFactoryAppId,
        string $flowName,
        array $nodes,
        array $edges,
        ?int $flowId,
        string $objectKey,
    ): int {
        $payload = [
            'app_id' => $dataFactoryAppId,
            'flow_name' => mb_substr($flowName, 0, 128),
            'nodes' => $nodes,
            'edges' => $edges,
        ];

        if ($flowId !== null && $flowId > 0) {
            $payload['flow_id'] = $flowId;
        }

        $response = $this->send('data_flows', $objectKey, fn (PendingRequest $c): Response => $c->post(
            $this->url('data_factory', '/api/v1/flows/save'),
            $payload,
        ));

        $id = (int) ($response->json('data.flow_id') ?? 0);

        if ($id <= 0) {
            throw new ImportFailure('data_flows', $objectKey, '数据流保存成功但没有返回 flow_id。', $response->status());
        }

        return $id;
    }

    /** 发布：跑一遍图校验再把结果物化成输出表。不发布的数据流在页面上是一张空表 */
    public function publishDataFlow(int $dataFactoryAppId, int $flowId, string $objectKey): void
    {
        $this->send('data_flows', $objectKey, fn (PendingRequest $c): Response => $c->post(
            $this->url('data_factory', '/api/v1/flows/'.$flowId.'/publish'),
            ['app_id' => $dataFactoryAppId],
        ));
    }

    public function scheduleDataFlow(int $dataFactoryAppId, int $flowId, string $presetKey, string $objectKey): void
    {
        $this->send('data_flows', $objectKey, fn (PendingRequest $c): Response => $c->post(
            $this->url('data_factory', '/api/v1/flows/'.$flowId.'/schedule'),
            [
                'app_id' => $dataFactoryAppId,
                'is_enabled' => true,
                'preset_key' => $presetKey,
            ],
        ));
    }

    public function deleteDataFlow(int $dataFactoryAppId, int $flowId): void
    {
        $this->send('data_flows', (string) $flowId, fn (PendingRequest $c): Response => $c->delete(
            $this->url('data_factory', '/api/v1/flows/'.$flowId),
            ['app_id' => $dataFactoryAppId, 'drop_physical_tables' => true],
        ));
    }

    /** 手动跑一次数据流，让刚灌进去的演示数据立刻出现在聚合页 / 仪表盘上。正在跑（409）不算错 */
    public function runDataFlow(int $dataFactoryAppId, int $flowId, string $objectKey): void
    {
        try {
            $this->send('data_flows', $objectKey, fn (PendingRequest $c): Response => $c->post(
                $this->url('data_factory', '/api/v1/flows/'.$flowId.'/run'),
                ['app_id' => $dataFactoryAppId],
            ));
        } catch (ImportFailure $e) {
            if ($e->httpStatus !== 409) {
                throw $e;
            }
        }
    }

    // ---------- 表单数据（演示数据） ----------
    //
    // 只走 forms-service 的公开实例接口（POST / GET detail / DELETE），与人在页面上
    // 录一条、删一条走的是同一条路；forms-service 代码不动，也没有任何演示标记。
    // 区分演示与真实靠 ai-service 自己的账本（AiDemoInstance）。

    /**
     * 往表单里写一条演示数据。
     *
     * 以 $createdBy 这个真实成员的身份提交（X-User-Id），列表里的「创建人」就是
     * 企业里真有的人。流程表单的栏目若已启用审批流，forms-service 会自动启流，
     * 结果放在返回值 approval 里，由调用方决定要不要替它把审批走完。
     *
     * @param  array<string, mixed>  $rootValues
     * @param  array<string, array<int, array<string, mixed>>>  $subformValues  子表字段 id → 行
     * @return array{mongo_instance_id: string, index_id: int, approval: array<string, mixed>|null}
     */
    public function createDemoInstance(
        int $appId,
        int $definitionId,
        array $rootValues,
        array $subformValues,
        int $createdBy,
        string $objectKey,
    ): array {
        $payload = [
            'definition_id' => $definitionId,
            'submit_mode' => 'submit',
            'root_values' => $rootValues === [] ? (object) [] : $rootValues,
            'subform_values' => $subformValues === [] ? (object) [] : $subformValues,
        ];

        $response = $this->send('demo', $objectKey, fn (PendingRequest $c): Response => $this->as($c, $createdBy)
            ->withHeaders(['X-System-Id' => (string) $appId])
            ->post($this->url('forms', '/api/v1/forms/instances'), $payload));

        $mongoId = (string) ($response->json('mongo_instance_id') ?? '');

        if ($mongoId === '') {
            throw new ImportFailure('demo', $objectKey, '表单数据写入成功但没有返回实例 id。', $response->status());
        }

        $approval = $response->json('approval');

        return [
            'mongo_instance_id' => $mongoId,
            'index_id' => (int) ($response->json('index_id') ?? 0),
            'approval' => is_array($approval) ? $approval : null,
        ];
    }

    /**
     * 读一条实例的主信息（删除前核对用）。
     *
     * 上游找不到（已删 / 不属于这张表单）回 404，这里返回 null；其它失败照常抛。
     *
     * @return array{index_id: int, definition_id: int, status: string, created_by: int}|null
     */
    public function getFormInstance(int $appId, int $definitionId, string $mongoInstanceId): ?array
    {
        try {
            $response = $this->send('demo', $mongoInstanceId, fn (PendingRequest $c): Response => $c
                ->withHeaders(['X-System-Id' => (string) $appId])
                ->get($this->url('forms', '/api/v1/forms/instances/detail'), [
                    'definition_id' => $definitionId,
                    'mongo_instance_id' => $mongoInstanceId,
                ]));
        } catch (ImportFailure $e) {
            if ($e->httpStatus === 404) {
                return null;
            }

            throw $e;
        }

        return [
            'index_id' => (int) ($response->json('index_id') ?? 0),
            'definition_id' => (int) ($response->json('definition_id') ?? 0),
            'status' => (string) ($response->json('status') ?? ''),
            'created_by' => (int) ($response->json('created_by') ?? 0),
        ];
    }

    /**
     * 软删一条实例（上游把状态置为 deleted，数据还在库里，DBA 可恢复）。
     *
     * 只删「这一条」：definition_id + mongo_instance_id 定位，没有任何批量条件。
     * 已提交的流程表单上游只放行超级管理员删除，所以带上 X-Form-* 访问头声明
     * 超管身份 —— 这是网关给已登录超管透传的同一组头，不是新口子。
     *
     * @return bool true = 删了；false = 上游说已经不存在（404）
     */
    public function deleteFormInstance(int $appId, int $definitionId, string $mongoInstanceId, int $columnId = 0): bool
    {
        // 带了权限头直连 forms-service，就要把 definition 真正所属的应用和栏目一并带上，否则被它的栏目核对 403（复核 R3-01）
        $scope = $columnId > 0 ? ['system_id' => $appId, 'column_id' => $columnId] : [];

        try {
            $this->send('demo', $mongoInstanceId, fn (PendingRequest $c): Response => $c
                ->withHeaders([
                    'X-System-Id' => (string) $appId,
                    'X-Form-Access-Enforce' => '1',
                    'X-Form-Is-Super-Admin' => '1',
                    'X-Form-Can-Read' => '1',
                    'X-Form-Can-Mutate' => '1',
                    'X-Form-Created-By-In' => '*',
                ])
                ->delete($this->url('forms', '/api/v1/forms/instances'), [
                    'definition_id' => $definitionId,
                    'mongo_instance_id' => $mongoInstanceId,
                ] + $scope));
        } catch (ImportFailure $e) {
            if ($e->httpStatus === 404) {
                return false;
            }

            throw $e;
        }

        return true;
    }

    // ---------- 审批运行态（演示数据自动走审批） ----------

    /**
     * 某条表单实例对应的审批实例状态。没启过流时 status 为 null、instance_id 为 0。
     *
     * @return array{status: string|null, instance_id: int, initiator_id: int}
     */
    public function approvalInstanceState(int $appId, string $formInstanceId, int $viewerId): array
    {
        $response = $this->send('demo', $formInstanceId, fn (PendingRequest $c): Response => $this->as($c, $viewerId)
            ->get($this->url('workflow', '/api/v1/approval-runtime/instance-state'), [
                'system_id' => $appId,
                'form_instance_id' => $formInstanceId,
            ]));

        $status = $response->json('status');

        return [
            'status' => is_string($status) && $status !== '' ? $status : null,
            'instance_id' => (int) ($response->json('instance_id') ?? 0),
            'initiator_id' => (int) ($response->json('initiator_id') ?? 0),
        ];
    }

    /**
     * 审批实例详情（含 tasks 列表）。以 $viewerId 身份看；发起人总能看到自己的单。
     *
     * @return array<string, mixed>
     */
    public function approvalInstance(int $appId, int $instanceId, int $viewerId): array
    {
        $response = $this->send('demo', (string) $instanceId, fn (PendingRequest $c): Response => $this->as($c, $viewerId)
            ->get($this->url('workflow', '/api/v1/approval-runtime/instances/'.$instanceId), ['system_id' => $appId]));

        $data = $response->json();

        return is_array($data) ? (is_array($data['data'] ?? null) ? $data['data'] : $data) : [];
    }

    /** 以 $userId（该任务的审批人）身份办理一个待办：approve / reject */
    public function approvalAct(int $appId, int $taskId, string $action, int $userId, string $comment): void
    {
        $this->send('demo', (string) $taskId, fn (PendingRequest $c): Response => $this->as($c, $userId)
            ->post($this->url('workflow', '/api/v1/approval-runtime/tasks/'.$taskId.'/actions'), [
                'system_id' => $appId,
                'action' => $action,
                'comment' => mb_substr($comment, 0, 1000),
            ]));
    }

    /** 以发起人身份撤回一条在途审批（清除演示数据前用，失败由调用方决定要不要继续） */
    public function approvalRevoke(int $appId, int $instanceId, int $initiatorId, string $comment): void
    {
        $this->send('demo', (string) $instanceId, fn (PendingRequest $c): Response => $this->as($c, $initiatorId)
            ->post($this->url('workflow', '/api/v1/approval-runtime/instances/'.$instanceId.'/revoke'), [
                'system_id' => $appId,
                'comment' => mb_substr($comment, 0, 1000),
            ]));
    }

    // ---------- 组织 ----------

    /**
     * 企业成员（给成员 / 部门字段挑真人）。拿不到就返回空，演示数据里这两类字段留空而已。
     *
     * @return array<int, array{id: int, name: string, dept_id: int|null, dept_name: string}>
     */
    public function listMembers(int $limit = 50): array
    {
        try {
            $response = $this->send('demo', 'members', fn (PendingRequest $c): Response => $c->get(
                $this->url('company', '/api/v1/org/members'),
                ['page' => 1, 'page_size' => max(1, min(100, $limit))],
            ));
        } catch (ImportFailure) {
            return [];
        }

        $out = [];

        foreach (is_array($response->json('items')) ? $response->json('items') : [] as $item) {
            if (! is_array($item) || (int) ($item['id'] ?? 0) <= 0) {
                continue;
            }

            $out[] = [
                'id' => (int) $item['id'],
                'name' => (string) ($item['display_name'] ?? ''),
                'dept_id' => isset($item['primary_dept_id']) ? (int) $item['primary_dept_id'] : null,
                'dept_name' => (string) ($item['primary_department_name'] ?? ''),
            ];
        }

        return $out;
    }

    // ---------- 内部 ----------

    /**
     * @param  callable(PendingRequest): Response  $call
     *
     * @throws ImportFailure
     */
    private function send(string $step, string $objectKey, callable $call): Response
    {
        try {
            $response = $call($this->client());
        } catch (ConnectionException $e) {
            // 原子服务没起来是最常见的失败：说清是连不上，而不是让用户对着 0 猜
            throw new ImportFailure($step, $objectKey, '服务不可达：'.$e->getMessage());
        }

        if ($response->failed()) {
            throw new ImportFailure(
                $step,
                $objectKey,
                $this->failureMessage($response),
                $response->status(),
                is_string($response->json('code')) ? $response->json('code') : null,
                is_array($response->json('data')) ? $response->json('data') : [],
            );
        }

        return $response;
    }

    /**
     * 把 422 里的校验明细拼进去。
     *
     * Laravel 风格的校验失败只在 message 里给一句「发布校验未通过」，真正的原因
     * 在 errors.{field}[] 里；只记 message 的话，事后看失败清单根本不知道是哪条
     * 规则没过，也没法按原因分类处理。
     */
    private function failureMessage(Response $response): string
    {
        $message = (string) ($response->json('message') ?? '');

        if ($message === '') {
            $message = $response->body() ?: 'HTTP '.$response->status();
        }

        $errors = $response->json('errors');

        if (! is_array($errors)) {
            return $message;
        }

        $details = [];

        array_walk_recursive($errors, static function (mixed $item) use (&$details): void {
            if (is_string($item) && trim($item) !== '') {
                $details[] = trim($item);
            }
        });

        $details = array_values(array_unique($details));

        if ($details === []) {
            return $message;
        }

        return $message.'：'.implode('；', array_slice($details, 0, 5));
    }

    private function requireId(Response $response, string $step, string $objectKey): int
    {
        $id = (int) ($response->json('id') ?? $response->json('data.id') ?? 0);

        if ($id <= 0) {
            throw new ImportFailure($step, $objectKey, '接口成功返回但没有给出 id，无法继续引用该对象。', $response->status());
        }

        return $id;
    }

    private function client(): PendingRequest
    {
        // 发布、同步、演示数据都走这里：AI 对话过程中一律调不动，只有人点按钮发起的请求和任务能写（契约 30 · 2.7）
        AiFlowGuard::assertHumanTriggered('改动正式系统');

        return Http::timeout(self::TIMEOUT)
            ->acceptJson()
            ->withHeaders([
                'X-Company-Id' => (string) $this->companyId,
                'X-User-Id' => (string) $this->userId,
                'X-Operator-Id' => (string) $this->userId,
            ] + \App\Support\ServiceAuth::token());
    }

    /**
     * 换一个操作人身份发请求（演示数据要以真实成员身份提交、以审批人身份办理）。
     *
     * 用 replaceHeaders 而不是 withHeaders：后者是 array_merge_recursive，同名头会
     * 变成两个值一起发出去。$userId <= 0 时保持当前操作人不变。
     */
    private function as(PendingRequest $client, int $userId): PendingRequest
    {
        if ($userId <= 0) {
            return $client;
        }

        return $client->replaceHeaders([
            'X-User-Id' => (string) $userId,
            'X-Operator-Id' => (string) $userId,
        ]);
    }

    private function url(string $service, string $path): string
    {
        return rtrim((string) config('atomic.'.$service.'_url'), '/').$path;
    }
}
