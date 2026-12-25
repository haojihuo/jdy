<?php

namespace App\Publish;

/**
 * 把蓝图落成租户库里的真实对象。
 *
 * 为什么在网关进程内跑：租户上下文、Bearer 鉴权、`ensure.tenant.db.ready`、
 * `subscription.write.guard` 都挂在网关的中间件上；ai-service 既没有这些，
 * 也不该拿到租户库的写权限。队列当前是 sync 且项目里没有 Job 类，所以导入
 * 是同步跑完再返回，进度靠中途回报给 ai-service，前端轮询着看。
 *
 * 顺序由引用关系决定，不能打乱：
 *   应用 → 栏目（父在子前）→ 表单定义（回填跨表单引用）→ 打印模板 → 审批流
 *   → 数据工厂报表（要先有表单定义才注册得出数据源）
 *
 * 失败策略：
 *  - 应用/栏目/表单定义属于骨架，任一出错就停在那一步，状态 failed（可续传）
 *  - 打印模板/审批流/数据流是挂件，单个失败只记错、继续做完，状态 partially_succeeded
 *
 * 续传靠两样东西：栏目用 company-service 的 client_node_id 幂等键，其余对象
 * 用 id_map 跳过。表单定义是 insert-only（无 PATCH 无 DELETE），重复提交会多
 * 出一个 draft 版本，所以它只能靠 id_map，这点必须守住。
 */
class BlueprintImporter
{
    /** @var array<string, array<string, string>> 栏目 key => 字段 code => 控件 type（看板筛选组件用） */
    private array $fieldTypes = [];

    /** 每建这么多个对象回报一次进度：太密会把导入耗时拖在回报上 */
    private const REPORT_EVERY = 5;

    /** 关键步骤出错就不再往下走，因为后面的对象都要引用它们 */
    private const CRITICAL_STEPS = ['app', 'columns', 'definitions'];

    /** 表单默认发布权限写失败时记错误用的 step（非关键：定义已落库，只是员工暂时打不开） */
    private const FORM_PUBLISH_STEP = 'form_publish';

    private ImportProgress $progress;

    /** 数据工厂额度已经撞墙了。后面报表页建不出来都是它的连带，标成同一个原因 */
    private bool $quotaWall = false;

    /** @var array<string, true> 被套餐挡下没建的数据流：用它的报表页也跟着没建 */
    private array $planShort = [];

    /** @var array<string, mixed> */
    private array $idMap = [];

    private int $sinceLastReport = 0;

    /** @var callable(array<string, mixed>, array<string, mixed>): void */
    private $report;

    /**
     * @param  array<string, mixed>  $blueprint
     * @param  array<string, mixed>  $idMap  上一次跑到哪了
     * @param  callable(array<string, mixed>, array<string, mixed>): void  $report
     * @param  array{skip_flows?: bool, skip_data_flows?: bool}  $options
     */
    public function import(
        TenantWriter $writer,
        array $blueprint,
        array $idMap,
        callable $report,
        array $options = [],
    ): ImportOutcome {
        $this->idMap = $idMap;
        $this->report = $report;
        // 看板上的筛选组件按字段控件类型出下拉 / 日期 / 数字区间
        $this->fieldTypes = PageSchemaBuilder::fieldTypes($blueprint);
        $this->sinceLastReport = 0;
        $this->quotaWall = false;
        $this->planShort = [];

        $columns = $this->orderedColumns($blueprint);
        $forms = is_array($blueprint['forms'] ?? null) ? $blueprint['forms'] : [];
        $prints = is_array($blueprint['print_templates'] ?? null) ? $blueprint['print_templates'] : [];
        $flows = ($options['skip_flows'] ?? false)
            ? []
            : (is_array($blueprint['approval_flows'] ?? null) ? $blueprint['approval_flows'] : []);
        $skipDataFlows = (bool) ($options['skip_data_flows'] ?? false);
        $dataFlows = $skipDataFlows ? [] : $this->byPriority($blueprint['data_flows'] ?? null);
        $pages = $this->pagesOf($blueprint, $skipDataFlows);

        // 报表没导就别建聚合页的栏目：点进去是一张「尚未选择数据源」的空页面，
        // 用户没法自己修，只会以为生成坏了
        $columns = array_values(array_filter(
            $columns,
            fn (array $c): bool => ($c['node_type'] ?? '') !== 'aggregate' || ! $skipDataFlows,
        ));
        // F4（HK4 L1）：表单全删光的分组不建菜单 —— 平台上点开是一个空目录
        $columns = self::withoutEmptyGroups($columns);

        $definable = array_values(array_filter(
            $columns,
            fn (array $c): bool => $this->schemaFor($forms, (string) $c['key']) !== null,
        ));

        $this->progress = new ImportProgress([
            'app' => 1,
            'columns' => count($columns),
            'definitions' => count($definable),
            'prints' => count($prints),
            'flows' => count($flows),
            'data_flows' => count($dataFlows),
            'pages' => count($pages),
            'doc_rules' => count(is_array($blueprint['doc_rules'] ?? null) ? $blueprint['doc_rules'] : []),
        ]);

        $appId = $this->importApp($writer, $blueprint);

        if ($appId > 0) {
            $this->importColumns($writer, $appId, $columns);
        }

        if ($appId > 0 && ! $this->progress->hasErrorsIn('columns')) {
            $this->importDefinitions($writer, $appId, $definable, $forms);
        }

        // 骨架没建全就不要再挂打印和审批：它们引用的 column_id 可能根本不存在
        if ($appId > 0 && ! $this->hasCriticalErrors()) {
            $this->importPrints($writer, $appId, $prints);
            $this->importFlows($writer, $appId, $flows);
            $this->importDataFlows($writer, $appId, $dataFlows);
            // 聚合页要引用上一步建出来的 flow_id，必须排在数据流后面
            $this->importPages($writer, $appId, $pages, $columns);
            // 契约 17 · A9：能力匹配判出的自定义页面——建栏目、交需求书给页面 AI（异步）。失败不影响发布结果（AG2）
            $this->importCustomPages($writer, $appId, $blueprint);
            // R2：单据生成规则要两张表单都已发布，排在最后；挂件，失败只记错
            $this->importDocRules($writer, $appId, $blueprint);
        }

        return new ImportOutcome(
            $this->resolveStatus(),
            $this->progress->toArray(),
            $this->idMap,
            $this->progress->errors(),
            $appId > 0 ? $appId : null,
        );
    }

    /**
     * 用户主动放弃时的逆序补偿。
     *
     * 逆序是必须的：打印模板、审批流与数据流存在别的服务里，删应用不会带走它们，
     * 必须先自己删掉，否则会留下指向已消失栏目的孤儿数据。栏目反过来不用管，
     * SystemAppService::delete() 会 forceDeleteAllForApp 把整棵树清掉。
     *
     * 删不掉的对象如实记进 errors，不假装回滚干净了 —— 已启用的审批流就属于
     * 这一类：平台不允许删 active 版本，网关也没有停用接口。
     *
     * @param  array<string, mixed>  $idMap
     */
    public function rollback(TenantWriter $writer, array $idMap): ImportOutcome
    {
        $this->idMap = $idMap;
        $this->progress = new ImportProgress([]);
        $appId = (int) ($idMap['app']['id'] ?? 0);
        $dataFactoryAppId = (int) config('atomic.data_factory_app_id', 1);

        foreach ($this->mapOf('data_flows') as $key => $entry) {
            $flowId = (int) (is_array($entry) ? ($entry['id'] ?? 0) : $entry);

            if ($flowId > 0) {
                $this->attemptDelete(
                    fn () => $writer->deleteDataFlow($dataFactoryAppId, $flowId),
                    'data_flows',
                    (string) $key,
                );
            }
        }

        // R2：单据生成规则存在 docgen 里，删应用不会带走，先删
        $docgen = null;
        foreach ($this->mapOf('doc_rules') as $key => $entry) {
            $ruleId = (int) (is_array($entry) ? ($entry['id'] ?? 0) : $entry);

            if ($ruleId > 0) {
                $docgen ??= $this->docgen($writer);
                $this->attemptDelete(fn () => $docgen->delete((string) $key, $ruleId), 'doc_rules', (string) $key);
            }
        }

        foreach ($this->mapOf('flows') as $key => $entry) {
            $flowId = (int) (is_array($entry) ? ($entry['id'] ?? 0) : $entry);

            if ($appId > 0 && $flowId > 0) {
                $this->attemptDelete(fn () => $writer->deleteApprovalFlow($appId, $flowId), 'flows', (string) $key);
            }
        }

        foreach ($this->mapOf('prints') as $key => $templateId) {
            if ($appId > 0 && (int) $templateId > 0) {
                $this->attemptDelete(
                    fn () => $writer->deletePrintTemplate($appId, (int) $templateId),
                    'prints',
                    (string) $key,
                );
            }
        }

        if ($appId > 0) {
            $this->attemptDelete(fn () => $writer->deleteApp($appId), 'app', (string) $appId);
        }

        return new ImportOutcome(
            'rolled_back',
            ['total' => 0, 'done' => 0, 'step' => null, 'steps' => []],
            $this->idMap,
            $this->progress->errors(),
            $appId > 0 ? $appId : null,
        );
    }

    // ---------- 各步骤 ----------

    /**
     * 自定义页面（契约 17 · A9，AG2）。蓝图里只带会话号（custom_pages_ref，预检时写入），
     * 页面清单与需求书以 ai_custom_pages 为准：用户在预检之后改判、改需求书也能生效，不必再出一版蓝图。
     * 这一步不进 ImportProgress、不记导入错误：页面生成是异步的，成败在工作台的自定义页面卡片上看，失败可重试。
     *
     * @param  array<string, mixed>  $blueprint
     */
    private function importCustomPages(TenantWriter $writer, int $appId, array $blueprint): void
    {
        $sessionId = (int) ($blueprint['custom_pages_ref']['session_id'] ?? 0);

        if ($sessionId <= 0) {
            return;
        }

        try {
            app(\App\Domain\CustomPage\CustomPagePublisher::class)->publishForImport(
                $writer,
                $appId,
                $sessionId,
                $writer->companyId(),
                array_map('intval', $this->mapOf('columns')),
            );
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('ai.custom_page.import_failed', ['session_id' => $sessionId, 'error' => mb_substr($e->getMessage(), 0, 300)]);
        }
    }

    /** @param array<string, mixed> $blueprint */
    private function importApp(TenantWriter $writer, array $blueprint): int
    {
        $this->progress->begin('app');
        $existing = (int) ($this->idMap['app']['id'] ?? 0);

        if ($existing > 0) {
            $this->progress->advance('app', skipped: true);
            $this->progress->finish('app');

            return $existing;
        }

        try {
            // 平台的 name 上限 50
            $appId = $writer->createApp(
                mb_substr((string) ($blueprint['app']['name'] ?? '未命名应用'), 0, 50),
                is_string($blueprint['app']['description'] ?? null) ? $blueprint['app']['description'] : null,
            );
        } catch (ImportFailure $e) {
            $this->progress->fail($e);
            $this->progress->finish('app');
            $this->pushReport();

            return 0;
        }

        $this->idMap['app'] = ['id' => $appId];
        $this->progress->advance('app');
        $this->progress->finish('app');
        $this->pushReport();

        return $appId;
    }

    /**
     * @param  array<int, array<string, mixed>>  $columns
     */
    private function importColumns(TenantWriter $writer, int $appId, array $columns): void
    {
        $this->progress->begin('columns');

        foreach ($columns as $column) {
            $key = (string) $column['key'];
            $parentKey = $column['parent_key'] ?? null;
            $parentId = null;

            if (is_string($parentKey) && $parentKey !== '') {
                $parentId = (int) ($this->mapOf('columns')[$parentKey] ?? 0);

                if ($parentId <= 0) {
                    // 父节点没建成，子节点建出来会飘到根上，宁可报错让用户续传
                    $this->progress->fail(new ImportFailure(
                        'columns',
                        $key,
                        "栏目「{$column['name']}」的上级分组还没建成，已跳过。",
                    ));

                    continue;
                }
            }

            if ((int) ($this->mapOf('columns')[$key] ?? 0) > 0) {
                $this->progress->advance('columns', skipped: true);

                continue;
            }

            try {
                $columnId = $writer->createColumn(
                    $appId,
                    (string) $column['node_type'],
                    mb_substr((string) $column['name'], 0, 100),
                    $parentId,
                    $key,
                );
            } catch (ImportFailure $e) {
                $this->progress->fail($e);

                continue;
            }

            $this->remember('columns', $key, $columnId);
            $this->progress->advance('columns');
            $this->maybeReport();
        }

        $this->progress->finish('columns');
        $this->pushReport();
    }

    /**
     * @param  array<int, array<string, mixed>>  $columns
     * @param  array<string, mixed>  $forms
     */
    private function importDefinitions(TenantWriter $writer, int $appId, array $columns, array $forms): void
    {
        $this->progress->begin('definitions');

        foreach ($columns as $column) {
            $key = (string) $column['key'];

            if ((int) ($this->mapOf('definitions')[$key] ?? 0) > 0) {
                $this->progress->advance('definitions', skipped: true);

                continue;
            }

            $columnId = (int) ($this->mapOf('columns')[$key] ?? 0);
            $schema = $this->schemaFor($forms, $key);

            if ($columnId <= 0 || $schema === null) {
                $this->progress->fail(new ImportFailure(
                    'definitions',
                    $key,
                    "表单「{$column['name']}」找不到已建好的栏目，无法导入字段。",
                ));

                continue;
            }

            try {
                $created = $writer->createDefinition($appId, $columnId, $this->resolveReferences($schema, $appId), $key);
            } catch (ImportFailure $e) {
                $this->progress->fail($e);

                continue;
            }

            // 定义已经落库，先记下来：下面补发布权限失败也不该让续传再建一版定义
            $this->remember('definitions', $key, $created['id']);

            try {
                // 没有发布记录，除超管外谁都进不了这张表单；默认「全员 · 本人数据」，管理员再在「表单权限」里调
                $writer->publishForm($appId, $columnId, $key);
            } catch (ImportFailure $e) {
                // 记在单独的 step 下：definitions 是关键步骤，权限没写上不等于定义没建成，
                // 不该把整次发布判成失败、也不该拦住后面的打印 / 审批 / 报表
                $this->progress->fail(new ImportFailure(
                    self::FORM_PUBLISH_STEP,
                    $key,
                    "表单「{$column['name']}」已建好，但默认权限写入失败（{$e->getMessage()}）；员工暂时打不开，可在「表单权限」里手动配置或再同步一次。",
                    $e->httpStatus,
                    $e->remoteCode,
                ));

                continue;
            }

            $this->progress->advance('definitions');
            $this->maybeReport();
        }

        $this->progress->finish('definitions');
        $this->pushReport();
    }

    /**
     * @param  array<int, array<string, mixed>>  $prints
     */
    private function importPrints(TenantWriter $writer, int $appId, array $prints): void
    {
        $this->progress->begin('prints');

        foreach ($prints as $template) {
            // 名字在 precheck 里保证了全局唯一，拿它做幂等键比数组下标稳：
            // 用户改完蓝图再续传时下标会错位，名字不会
            $name = (string) ($template['name'] ?? '');
            $columnKey = (string) ($template['__columnKey'] ?? '');

            if ((int) ($this->mapOf('prints')[$name] ?? 0) > 0) {
                $this->progress->advance('prints', skipped: true);

                continue;
            }

            $columnId = (int) ($this->mapOf('columns')[$columnKey] ?? 0);

            if ($columnId <= 0 || $name === '' || ! is_array($template['data'] ?? null)) {
                $this->progress->fail(new ImportFailure(
                    'prints',
                    $name !== '' ? $name : $columnKey,
                    '打印模板缺少栏目或模板内容，已跳过。',
                ));

                continue;
            }

            try {
                // 同一栏目的第一份模板由 print-service 自动置为默认，
                // 蓝图里 is_default 的那份排在最前，所以不需要再调一次 setDefault
                $templateId = $writer->createPrintTemplate($appId, $columnId, $name, $template['data']);
            } catch (ImportFailure $e) {
                $this->progress->fail($e);

                continue;
            }

            $this->remember('prints', $name, $templateId);
            $this->progress->advance('prints');
            $this->maybeReport();
        }

        $this->progress->finish('prints');
        $this->pushReport();
    }

    /**
     * @param  array<int, array<string, mixed>>  $flows
     */
    private function importFlows(TenantWriter $writer, int $appId, array $flows): void
    {
        $this->progress->begin('flows');

        foreach ($flows as $flow) {
            $columnKey = (string) ($flow['__columnKey'] ?? '');
            $existing = $this->mapOf('flows')[$columnKey] ?? null;
            $flowId = (int) (is_array($existing) ? ($existing['id'] ?? 0) : $existing);
            $enabled = is_array($existing) ? (bool) ($existing['enabled'] ?? false) : false;

            if ($flowId > 0 && $enabled) {
                $this->progress->advance('flows', skipped: true);

                continue;
            }

            $columnId = (int) ($this->mapOf('columns')[$columnKey] ?? 0);

            if ($columnId <= 0 || ! is_array($flow['flow'] ?? null)) {
                $this->progress->fail(new ImportFailure(
                    'flows',
                    $columnKey,
                    '审批流缺少栏目或流程结构，已跳过。',
                ));

                continue;
            }

            try {
                // 上一次建出来但没启用成功：直接补启用，别再建一个版本
                if ($flowId <= 0) {
                    $flowId = $writer->createApprovalFlow($appId, $columnId, $flow['flow'], $columnKey);
                    $this->remember('flows', $columnKey, ['id' => $flowId, 'enabled' => false]);
                } elseif ($this->isStale($existing)) {
                    // 上次启用被退回、之后改过：先把新内容存进那份草稿，否则永远拿旧内容去启用
                    $writer->saveApprovalFlow($appId, $columnId, $flowId, $flow['flow'], $columnKey);
                    $this->remember('flows', $columnKey, ['id' => $flowId, 'enabled' => false]);
                }

                $writer->enableApprovalFlow($appId, $flowId, $columnKey);
            } catch (ImportFailure $e) {
                $this->progress->fail($e);

                continue;
            }

            $this->remember('flows', $columnKey, ['id' => $flowId, 'enabled' => true]);
            $this->progress->advance('flows');
            $this->maybeReport();
        }

        $this->progress->finish('flows');
        $this->pushReport();
    }

    /**
     * 在数据工厂里把报表搭出来。
     *
     * 一条流三步：注册数据源（把表单变成数据工厂读得到的东西）→ 存画布 → 发布。
     * 发布这一步才会真正跑一遍图并物化输出表，少了它用户点进去只有一张空表。
     * 调度是第四步，但它单独算：cron 服务器连不上不该让已经建好的报表算失败。
     *
     * 额度用完（409）不是错误，是套餐边界：按 priority 建到建不动为止，
     * 剩下的如实告诉用户「升级套餐或删几条再来」。
     *
     * @param  array<int, array<string, mixed>>  $dataFlows  已按 priority 排好
     */
    private function importDataFlows(TenantWriter $writer, int $appId, array $dataFlows): void
    {
        $this->progress->begin('data_flows');

        $dataFactoryAppId = (int) config('atomic.data_factory_app_id', 1);
        $binder = new DataFlowBinder(
            $writer,
            $dataFactoryAppId,
            $appId,
            array_map('intval', $this->mapOf('columns')),
            DataFlowBinder::fieldCodesOf($dataFlows),
        );

        foreach ($dataFlows as $flow) {
            $patternCode = (string) ($flow['pattern_code'] ?? '');
            $columnKey = (string) ($flow['__columnKey'] ?? '');
            $name = (string) ($flow['name'] ?? '');
            $nodes = is_array($flow['data']['nodes'] ?? null) ? $flow['data']['nodes'] : [];

            $existing = $this->mapOf('data_flows')[$patternCode] ?? null;
            $flowId = (int) (is_array($existing) ? ($existing['id'] ?? 0) : $existing);

            if ($flowId > 0 && is_array($existing) && ($existing['published'] ?? false)) {
                $this->progress->advance('data_flows', skipped: true);

                continue;
            }

            $columnId = (int) ($this->mapOf('columns')[$columnKey] ?? 0);

            if ($columnId <= 0 || $patternCode === '' || $name === '' || $nodes === []) {
                $this->progress->fail(new ImportFailure(
                    'data_flows',
                    $patternCode !== '' ? $patternCode : $columnKey,
                    '数据流缺少栏目或画布内容，已跳过。',
                ));

                continue;
            }

            try {
                // 上一次存下来了但没发布成功：直接补发布，别再建一条占额度
                if ($flowId <= 0 || $this->isStale($existing)) {
                    $flowId = $writer->saveDataFlow(
                        $dataFactoryAppId,
                        $name,
                        $binder->bind($flow),
                        DataFlowBinder::edgesOf($flow),
                        $flowId > 0 ? $flowId : null,
                        $patternCode,
                    );
                    $this->remember('data_flows', $patternCode, ['id' => $flowId, 'published' => false]);
                }

                $writer->publishDataFlow($dataFactoryAppId, $flowId, $patternCode);
            } catch (ImportFailure $e) {
                // 数据源还是空表：画布已经存下来了（id_map 里 published=false），
                // 等表单有了数据再续传，这一步会只补发布、不重建
                if ($this->isSourceEmpty($e)) {
                    $this->progress->fail(new ImportFailure(
                        'data_flows',
                        $patternCode,
                        '报表「'.$name.'」已保存但暂未发布：它统计的表单里还没有任何数据，'
                        .'数据工厂发布时推不出输出列。等表单录入几条数据后，回到这里点「补齐报表」即可。',
                        $e->httpStatus,
                        ImportFailure::SOURCE_EMPTY,
                    ));

                    continue;
                }

                if (($limit = PlanLimits::refusal($e, '报表「'.$name.'」', $writer->companyId())) !== null) {
                    $this->planShort[$patternCode] = true;
                    $this->progress->fail($limit);

                    continue;
                }

                $this->progress->fail($this->isQuotaExceeded($e)
                    ? new ImportFailure(
                        'data_flows',
                        $patternCode,
                        '套餐的数据工厂额度已用完，「'.$name.'」及后面的报表没有建。'
                        .'升级套餐或删掉几条现有数据流后，回到这里重新导入即可补上。',
                        $e->httpStatus,
                        $e->remoteCode,
                    )
                    : $e);

                // 额度是硬墙，后面的流一条都建不进去，没必要一条条撞过去
                if ($this->isQuotaExceeded($e)) {
                    $this->quotaWall = true;

                    break;
                }

                continue;
            }

            $this->remember('data_flows', $patternCode, ['id' => $flowId, 'published' => true]);
            $this->scheduleDataFlow($writer, $dataFactoryAppId, $flowId, $flow);
            $this->progress->advance('data_flows');
            $this->maybeReport();
        }

        $this->progress->finish('data_flows');
        $this->pushReport();
    }

    /**
     * 配定时。
     *
     * 单独 try 是有意的：cron 同步服务器连不上会回 502，但报表本身已经建好发布好了，
     * 用户进数据工厂能看到数据，只是不会自动刷新。把这种情况记成一条提示，
     * 比把整条流标成失败、诱使用户重新导入一遍要诚实。
     *
     * @param  array<string, mixed>  $flow
     */
    private function scheduleDataFlow(TenantWriter $writer, int $dataFactoryAppId, int $flowId, array $flow): void
    {
        $preset = (string) ($flow['schedule'] ?? '');

        if ($preset === '') {
            return;
        }

        try {
            $writer->scheduleDataFlow($dataFactoryAppId, $flowId, $preset, (string) ($flow['pattern_code'] ?? ''));
        } catch (ImportFailure $e) {
            $this->progress->fail(new ImportFailure(
                'data_flows',
                (string) ($flow['pattern_code'] ?? ''),
                '报表「'.($flow['name'] ?? '').'」已建好，但定时刷新没配上（'.$e->getMessage().'）。'
                .'可以到数据工厂里手工设置刷新周期。',
                $e->httpStatus,
                $e->remoteCode,
            ));
        }
    }

    /**
     * 仪表盘与聚合页。
     *
     * 两种页面只差一个「schema 怎么来的」：仪表盘的组件绑到表单栏目上，聚合页
     * 绑到刚才建出来的数据流上。定义和表单定义一样是 insert-only，所以幂等靠
     * id_map，不能靠重试。
     *
     * @param  array<int, array<string, mixed>>  $pages
     * @param  array<int, array<string, mixed>>  $columns
     */
    private function importPages(TenantWriter $writer, int $appId, array $pages, array $columns): void
    {
        $this->progress->begin('pages');

        $columnIds = array_map('intval', $this->mapOf('columns'));
        $columnNames = [];

        foreach ($columns as $column) {
            $columnNames[(string) $column['key']] = (string) $column['name'];
        }

        $schemas = new PageSchemaBuilder;

        foreach ($pages as $page) {
            $columnKey = (string) ($page['__columnKey'] ?? '');
            $name = (string) ($page['name'] ?? '');

            if ((int) ($this->mapOf('pages')[$columnKey] ?? 0) > 0) {
                $this->progress->advance('pages', skipped: true);

                continue;
            }

            $columnId = (int) ($columnIds[$columnKey] ?? 0);

            if ($columnId <= 0) {
                $this->progress->fail(new ImportFailure('pages', $columnKey, "页面「{$name}」找不到已建好的栏目，已跳过。"));

                continue;
            }

            try {
                $definitionId = (string) ($page['page_type'] ?? '') === 'dashboard'
                    ? $this->createDashboard($writer, $schemas, $appId, $columnId, $page, $columnIds, $columnNames)
                    : $this->createAggregatePage($writer, $schemas, $appId, $columnId, $page);

                if ($definitionId <= 0) {
                    continue;
                }

                // 存下来的只是草稿，运行态读的是发布记录钉住的那一版；不发布页面就是空白的。
                // 发布失败不记 id_map：续传时会再存一版并重试发布，总比留一张永远空白的页好。
                $writer->publishPage($appId, $columnId, $definitionId, $name);
            } catch (ImportFailure $e) {
                $this->progress->fail(PlanLimits::refusal($e, '报表页「'.$name.'」', $writer->companyId()) ?? $e);

                continue;
            }

            $this->remember('pages', $columnKey, $definitionId);
            $this->progress->advance('pages');
            $this->maybeReport();
        }

        $this->progress->finish('pages');
        $this->pushReport();
    }

    /**
     * @param  array<string, mixed>  $page
     * @param  array<string, int>  $columnIds
     * @param  array<string, string>  $columnNames
     *
     * @throws ImportFailure
     */
    private function createDashboard(
        TenantWriter $writer,
        PageSchemaBuilder $schemas,
        int $appId,
        int $columnId,
        array $page,
        array $columnIds,
        array $columnNames,
    ): int {
        $name = (string) ($page['name'] ?? '');
        $schema = $schemas->dashboard(
            $columnId,
            $name,
            is_array($page['widgets'] ?? null) ? $page['widgets'] : [],
            $columnIds,
            $columnNames,
            $page,
            $this->fieldTypes,
        );

        if ($schema === null) {
            $this->progress->fail(new ImportFailure(
                'pages',
                (string) ($page['__columnKey'] ?? ''),
                "仪表盘「{$name}」上的组件都没能绑到表单上，页面建了但是空的。",
            ));

            return 0;
        }

        return $writer->createDashboardDefinition($appId, $columnId, $schema, $name);
    }

    /**
     * @param  array<string, mixed>  $page
     *
     * @throws ImportFailure
     */
    private function createAggregatePage(
        TenantWriter $writer,
        PageSchemaBuilder $schemas,
        int $appId,
        int $columnId,
        array $page,
    ): int {
        $name = (string) ($page['name'] ?? '');
        $patternCode = (string) ($page['pattern_code'] ?? '');
        $flow = $this->mapOf('data_flows')[$patternCode] ?? null;
        $flowId = (int) (is_array($flow) ? ($flow['id'] ?? 0) : $flow);

        if ($flowId <= 0 && isset($this->planShort[$patternCode])) {
            $this->progress->fail(PlanLimits::skipped('pages', (string) ($page['__columnKey'] ?? ''), '报表页「'.$name.'」', '它要用的报表受套餐限制没有建成，报表补上它就跟着补上'));

            return 0;
        }

        if ($flowId <= 0) {
            // 额度截断是最常见的原因，而且它连带的失败必须标成同一个业务码：
            // 上游要靠这个认出「系统是好的，只是报表没配额」，而不是当成故障
            $this->progress->fail(new ImportFailure(
                'pages',
                (string) ($page['__columnKey'] ?? ''),
                $this->quotaWall
                    ? "报表页「{$name}」在等它的报表：套餐的数据工厂额度已用完。"
                    : "报表页「{$name}」对应的报表没有建成，页面里暂时没有数据。",
                0,
                $this->quotaWall ? ImportFailure::QUOTA_EXCEEDED : null,
            ));

            return 0;
        }

        return $writer->createAggregateDefinition(
            $appId,
            $columnId,
            $schemas->aggregate($name, $page, $flowId),
            $name,
        );
    }

    /**
     * 蓝图里的两类页面合成一张导入清单。
     *
     * @param  array<string, mixed>  $blueprint
     * @return array<int, array<string, mixed>>
     */
    private function pagesOf(array $blueprint, bool $skipDataFlows): array
    {
        $out = [];

        foreach (is_array($blueprint['dashboards'] ?? null) ? $blueprint['dashboards'] : [] as $dashboard) {
            if (is_array($dashboard)) {
                $out[] = $dashboard + ['page_type' => 'dashboard'];
            }
        }

        if ($skipDataFlows) {
            return $out;
        }

        foreach (is_array($blueprint['aggregate_pages'] ?? null) ? $blueprint['aggregate_pages'] : [] as $page) {
            if (is_array($page)) {
                $out[] = $page + ['page_type' => 'aggregate'];
            }
        }

        return $out;
    }

    private function isQuotaExceeded(ImportFailure $failure): bool
    {
        return $failure->remoteCode === ImportFailure::QUOTA_EXCEEDED || $failure->httpStatus === 409;
    }

    /**
     * 数据工厂发布校验里「输出字段无法从上游推导」这一条，对刚生成的系统来说
     * 只有一个成因：分组节点的上游表单一行数据都没有（FlowGraphPublishValidator →
     * OutputPreviewShapeBuilder::shapeFromAggregate 遇到空行集直接返回空列）。
     * 画布本身在 save 时已经过了结构校验，所以这里按措辞认，不再去探表。
     */
    private function isSourceEmpty(ImportFailure $failure): bool
    {
        return $failure->httpStatus === 422
            && str_contains($failure->getMessage(), '输出字段无法从上游推导');
    }

    /**
     * 数据流按 priority 从小到大，额度不够时砍的才是最不重要的那几条。
     *
     * @return array<int, array<string, mixed>>
     */
    private function byPriority(mixed $dataFlows): array
    {
        $items = array_values(array_filter(is_array($dataFlows) ? $dataFlows : [], 'is_array'));

        usort($items, static fn (array $a, array $b): int => ((int) ($a['priority'] ?? 999)) <=> ((int) ($b['priority'] ?? 999)));

        return $items;
    }

    // ---------- 引用回填 ----------

    /**
     * 第二趟：把蓝图里的 __targetFormKey 换成真实的 system_id / column_id。
     *
     * sourceDefinitionId 只在目标表单的定义恰好已经建好时才填。填不上也没关系：
     * 设计器和运行时都优先用 {system_id, column_id} 去解析最新的 definition，
     * 存下来的 definition_id 只是缓存（见 prop-selectdata-special.vue 的
     * 「优先按栏目解析最新 definition」）。正因如此，A↔B 互相关联的两张表单
     * 不需要排序，也不会互相卡住。
     *
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>
     */
    private function resolveReferences(array $schema, int $appId): array
    {
        $fields = is_array($schema['fieldSchema'] ?? null) ? $schema['fieldSchema'] : [];

        foreach ($fields as $index => $field) {
            if (! is_array($field) || ($field['type'] ?? '') !== 'select_data') {
                continue;
            }

            $settings = is_array($field['specialSettings'] ?? null) ? $field['specialSettings'] : [];
            $targetKey = (string) ($settings['__targetFormKey'] ?? '');
            unset($settings['__targetFormKey']);

            $targetColumnId = (int) ($this->mapOf('columns')[$targetKey] ?? 0);

            if ($targetColumnId > 0) {
                $settings['sourceSystemId'] = $appId;
                $settings['sourceColumnId'] = $targetColumnId;

                $targetDefinitionId = (int) ($this->mapOf('definitions')[$targetKey] ?? 0);

                if ($targetDefinitionId > 0) {
                    $settings['sourceDefinitionId'] = $targetDefinitionId;
                }
            }

            $fields[$index]['specialSettings'] = $settings;
        }

        $schema['fieldSchema'] = array_values($fields);

        return $schema;
    }

    // ---------- 工具 ----------

    /**
     * 栏目按「父在子前」排好序。
     *
     * 蓝图里本来就是摊平的先根序，但不能指望它：用户在目录阶段可以手工改动，
     * 排错一次就会建出一棵挂错父节点的树。这里按「父已就位」逐轮取，
     * 取不出来的（父不存在或成环）留到最后，由建树时报错。
     *
     * @param  array<string, mixed>  $blueprint
     * @return array<int, array<string, mixed>>
     */
    /**
     * 去掉下面（含下下层）一个非分组栏目都没有的分组。
     *
     * @param  array<int, array<string, mixed>>  $columns
     * @return array<int, array<string, mixed>>
     */
    public static function withoutEmptyGroups(array $columns): array
    {
        do {
            $used = [];
            foreach ($columns as $c) {
                if (($c['parent_key'] ?? null) !== null) {
                    $used[(string) $c['parent_key']] = true;
                }
            }
            $before = count($columns);
            $columns = array_values(array_filter(
                $columns,
                static fn (array $c): bool => ($c['node_type'] ?? '') !== 'group' || isset($used[(string) ($c['key'] ?? '')]),
            ));
        } while (count($columns) !== $before);

        return $columns;
    }

    private function orderedColumns(array $blueprint): array
    {
        $columns = [];

        foreach (is_array($blueprint['columns'] ?? null) ? $blueprint['columns'] : [] as $column) {
            $key = is_array($column) ? (string) ($column['key'] ?? '') : '';

            if ($key !== '') {
                $columns[$key] = [
                    'key' => $key,
                    'name' => (string) ($column['name'] ?? $key),
                    'node_type' => (string) ($column['node_type'] ?? 'form'),
                    'parent_key' => is_string($column['parent_key'] ?? null) && $column['parent_key'] !== ''
                        ? (string) $column['parent_key']
                        : null,
                ];
            }
        }

        $ordered = [];
        $placed = [];
        $remaining = $columns;

        while ($remaining !== []) {
            $progressed = false;

            foreach ($remaining as $key => $column) {
                $parent = $column['parent_key'];

                if ($parent === null || isset($placed[$parent])) {
                    $ordered[] = $column;
                    $placed[$key] = true;
                    unset($remaining[$key]);
                    $progressed = true;
                }
            }

            if (! $progressed) {
                // 父节点缺失或成环：原样附在后面，建树时会报 parent 未建成
                foreach ($remaining as $column) {
                    $ordered[] = $column;
                }

                break;
            }
        }

        return $ordered;
    }

    /**
     * @param  array<string, mixed>  $forms
     * @return array<string, mixed>|null
     */
    private function schemaFor(array $forms, string $columnKey): ?array
    {
        $form = $forms[$columnKey] ?? null;

        if (! is_array($form) || ! is_array($form['formSchema'] ?? null) || ! is_array($form['fieldSchema'] ?? null)) {
            return null;
        }

        return $form;
    }

    /**
     * R2 单据生成规则：每条先在本地按平台口径查一遍（DocRuleCheck），再建（草稿）、启用。
     * 启用被拒（比如几条绕成了圈）时规则留作草稿、记错误；套餐没有单据生成、服务没接上时整步跳过并照实说。
     *
     * @param  array<string, mixed>  $blueprint
     */
    private function importDocRules(TenantWriter $writer, int $appId, array $blueprint): void
    {
        $bp = new \App\Domain\Generation\Blueprint\Blueprint($blueprint);
        $rules = \App\Domain\Generation\DocRules\DocRules::all($bp);
        $this->progress->begin('doc_rules');

        if ($rules === []) {
            $this->progress->finish('doc_rules');

            return;
        }

        $docgen = $this->docgen($writer);
        $why = $docgen->unavailable($appId);

        if ($why !== null) {
            foreach ($rules as $rule) {
                $this->progress->advance('doc_rules', skipped: true);
            }
            $this->progress->note($why.'。');
            $this->progress->finish('doc_rules');
            $this->pushReport();

            return;
        }

        $planOff = $docgen->planOff();

        foreach ($rules as $rule) {
            $key = (string) ($rule['key'] ?? '');
            $entry = $this->mapOf('doc_rules')[$key] ?? null;
            $what = '单据生成规则'.PlanLimits::ruleName($bp, $rule);

            if (is_array($entry) && (int) ($entry['id'] ?? 0) > 0 && ($entry['enabled'] ?? false) === true) {
                $this->progress->advance('doc_rules', skipped: true);

                continue;
            }

            // 还没配上的（目标有必填项生成时填不了）：不写进平台，说一句缺什么
            if (is_array($rule['missing'] ?? null) && $rule['missing'] !== []) {
                $this->progress->advance('doc_rules', skipped: true);
                $this->progress->note(\App\Domain\Generation\DocRules\DocRules::missingText($bp, \App\Domain\Generation\DocRules\DocRules::normalize($bp, $rule)).'。');

                continue;
            }

            if ($planOff !== null && (int) ($entry['id'] ?? 0) <= 0) {
                $this->progress->fail(PlanLimits::skipped('doc_rules', $key, $what, $planOff, 403));

                continue;
            }

            $problems = \App\Domain\Generation\DocRules\DocRuleCheck::problems($bp, $rule);
            $payload = $problems === [] ? \App\Domain\Generation\DocRules\DocRulePayload::build($bp, $rule, $appId, $this->idMap) : null;

            if ($payload === null) {
                $this->progress->fail(new ImportFailure('doc_rules', $key, $problems !== [] ? implode('；', $problems) : '单据生成规则用到的单据还没有建好，已跳过。'));

                continue;
            }

            try {
                $ruleId = (int) ($entry['id'] ?? 0);
                if ($ruleId <= 0) {
                    $ruleId = $docgen->create($key, $payload);
                    // 建好就记：下面启用失败，续传也不该再建一条
                    $this->remember('doc_rules', $key, ['id' => $ruleId, 'enabled' => false]);
                } elseif ($this->isStale($entry)) {
                    $docgen->update($key, $ruleId, $payload);
                    $this->remember('doc_rules', $key, ['id' => $ruleId, 'enabled' => false]);
                }
                $docgen->enable($key, $ruleId);
            } catch (ImportFailure $e) {
                $this->progress->fail(PlanLimits::refusal($e, $what, $writer->companyId()) ?? $e);

                continue;
            }

            $this->remember('doc_rules', $key, ['id' => $ruleId, 'enabled' => true]);
            $this->progress->advance('doc_rules');
            $this->maybeReport();
        }

        $this->progress->finish('doc_rules');
        $this->pushReport();
    }

    /** 平台上留着草稿、但蓝图后来改过（ImportRunService 续传时标的，见 AsBuilt） */
    private function isStale(mixed $entry): bool
    {
        return is_array($entry) && ($entry['stale'] ?? false) === true;
    }

    private function docgen(TenantWriter $writer): DocgenClient
    {
        return new DocgenClient($writer->companyId(), $writer->operatorId());
    }

    /** @return array<string, mixed> */
    private function mapOf(string $kind): array
    {
        return is_array($this->idMap[$kind] ?? null) ? $this->idMap[$kind] : [];
    }

    private function remember(string $kind, string $key, mixed $value): void
    {
        $map = $this->mapOf($kind);
        $map[$key] = $value;
        $this->idMap[$kind] = $map;
    }

    private function attemptDelete(callable $delete, string $step, string $objectKey): void
    {
        try {
            $delete();
        } catch (ImportFailure $e) {
            $this->progress->fail($e);
        }
    }

    private function hasCriticalErrors(): bool
    {
        foreach (self::CRITICAL_STEPS as $step) {
            if ($this->progress->hasErrorsIn($step)) {
                return true;
            }
        }

        return false;
    }

    private function resolveStatus(): string
    {
        if ($this->hasCriticalErrors()) {
            return 'failed';
        }

        return $this->progress->hasErrors() ? 'partially_succeeded' : 'succeeded';
    }

    private function maybeReport(): void
    {
        if (++$this->sinceLastReport >= self::REPORT_EVERY) {
            $this->pushReport();
        }
    }

    private function pushReport(): void
    {
        $this->sinceLastReport = 0;
        ($this->report)($this->progress->toArray(), $this->idMap);
    }
}
