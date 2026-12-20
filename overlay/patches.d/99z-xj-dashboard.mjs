/**
 * 分文件补丁 · XJ 看板取数（product/fix-handoff/XJ-看板.md，对应 S08-1、S08-2）。幂等。
 *
 *   newcube/backend  DashboardRuntimeQueryController：明细、选项、汇总按查看人的数据权限；请求里的字段只认图表绑定过的；
 *                    明细只回显示的列；「按全部数据」时没有全部数据权限的人只看总合计、不能筛选（DashboardAccess，RT4-7）
 *   company-service  DashboardDefinitionService：第一次保存的看板缺省「按查看人」；老看板没设过的保持原样
 *   forms-service    看板内部取数接口收 created_by_in，并回 scope_applied；数受限查看人看不到的记录来自几个提交人（RT4-10）
 *   datafactory      fields 多给来源表单；运行中的数据流重新运行回 409，不再 500
 *   vueweb           设计器的「统计范围」设置、发布提示、查看页说明
 *
 * 上线顺序：forms-service、datafactory-service 先于网关。网关发现 forms-service 没按范围查会拒绝给数。
 */
export default function xjDashboard({ newcube, vueweb, path, patch, patchReplaceAll }) {
  const swap = (file, marker, search, replacement, expect = 1) => patchReplaceAll({ file, marker, search, replacement, expect });
  if (newcube) gateway(), gatewayTests(), forms(), company(), datafactory();
  if (vueweb) web();

  function gateway() {
    const f = path.join(newcube, 'backend/app/Http/Controllers/Api/V1/DashboardRuntimeQueryController.php');
    const A = '\\App\\Support\\Jdy2\\DashboardAccess';
    const X = '\\App\\Support\\Jdy2\\DashboardLimitedException';
    const refuse = (indent) => `${indent}} catch (${X} $e) { // jdy2-xj: limited\n${indent}    return ${A}::refuse($e);\n`;

    swap(f, '明细、字段选项一律按查看人的数据权限', ' * 故意不转发用户对关联表单的 data_scope（不带 X-Form-Access-Enforce），\n * 以保证所有有仪表盘查看权的用户看到同一份指标/图表数据。\n',
      ' * jdy2-xj：明细、字段选项一律按查看人的数据权限；汇总按看板自己的「统计范围」设置（见 App\\Support\\Jdy2\\DashboardAccess）。\n');
    patch({
      file: f,
      marker: 'jdy2-xj: viewer state',
      anchor: '    private const DATA_FACTORY_MAX_ROWS = 50000;\n',
      insert: `\n    // jdy2-xj: viewer state（每个请求重新设）\n    private ${A} $jdy2Access;\n\n    /** 这次向表单服务取数限定的创建人；null = 不限 */\n    private ?array $jdy2Creators = null;\n\n    /** 这次汇总是不是按全部数据算 */\n    private bool $jdy2All = false;\n\n    /** 防反推要数条数时，和图表自己的取数一起发；只用一次 */\n    private ?\\Closure $jdy2Along = null;\n\n    private function jdy2Send(int $companyId, int $systemAppId, string $url, array $payload): \\Illuminate\\Http\\Client\\Response\n    {\n        [$along, $this->jdy2Along] = [$this->jdy2Along, null];\n\n        return ($along === null ? null : $along($url, $payload)) ?? $this->formsClient($companyId, $systemAppId)->post($url, $payload);\n    }\n`,
    });
    patch({
      file: f,
      marker: 'jdy2-xj: viewer init',
      anchor: '        return null;\n    }\n\n    private function companyClient(',
      before: true,
      insert: `        // jdy2-xj: viewer init\n        $this->jdy2Access = new ${A}($request);\n        $this->jdy2Creators = null;\n        $this->jdy2All = false;\n        $this->jdy2Along = null;\n\n`,
    });

    // 批量预加载：只给字段名，不给全公司的选项值（前端的选项都走 field-distinct）
    swap(f, 'jdy2-xj: no bulk choices (form)',
      `            $choiceRows = $choiceKeys === []
                ? []
                : $this->callDashboardFieldDistinct(
                    $companyId,
                    $systemAppId,
                    $definitionId,
                    $choiceKeys,
                    $subformSpecs
                );
`, '            $choiceRows = []; // jdy2-xj: no bulk choices (form)\n');
    swap(f, 'jdy2-xj: no bulk choices (flow)',
      `            $choiceRows = $choiceCodes === []
                ? []
                : $this->callDataFactoryFieldDistinct($companyId, $systemAppId, $flowId, $choiceCodes);
`, '            $choiceRows = []; // jdy2-xj: no bulk choices (flow)\n');
    patch({
      file: f,
      marker: 'jdy2-xj: bound fields only (bulk)',
      anchor: `                    $source['filter_field_ids'] ?? []
                );
`,
      insert: `                $datasets[$sourceId]['fields'] = ${A}::keepFields($datasets[$sourceId]['fields'] ?? [], $source['field_ids']); // jdy2-xj: bound fields only (bulk)\n`,
    });
    swap(f, 'jdy2-xj: flow rows need full access',
      "                $this->defaultDatasetName($ref),\n                $ref['kind'] === 'data_factory',\n",
      "                $this->defaultDatasetName($ref),\n                // jdy2-xj: flow rows need full access\n                $ref['kind'] === 'data_factory' && $this->jdy2Access->flowIsOpen($this->callDataFactoryFields($companyId, $systemAppId, $ref['id'])['source_forms']),\n");
    patch({ file: f, marker: 'jdy2-xj: limited (draft dataset)', anchor: "        } catch (\\Throwable $e) {\n            Log::warning('dashboard.draft_dataset.failed', [", before: true, insert: refuse('        ').replace('jdy2-xj: limited', 'jdy2-xj: limited (draft dataset)') });

    // 预览时编辑器里还没保存的「统计范围」
    patch({
      file: f,
      marker: 'jdy2-xj: preview scope',
      anchor: "            'sort' => 'sometimes|nullable|string|max:32',\n            'limit' => 'sometimes|integer|min:0|max:2000',\n        ];\n        if ($allowWidgetOverride) {\n",
      insert: "            $rules['data_scope'] = 'sometimes|nullable|string|in:viewer,all'; // jdy2-xj: preview scope\n",
    });

    // ---- 明细表 ----
    swap(f, 'jdy2-xj: bound sort only', `        if ($sortField !== '' && ! str_contains($sortField, '.')) {
            $displayFieldIds[] = $sortField;
        }

        $filterFieldIds = $this->collectFilterFieldIdsForTarget($schema, $widgetId);
`, `        // jdy2-xj: bound sort only。请求里的排序字段不能自己把自己加进允许范围
        $filterFieldIds = $this->collectFilterFieldIdsForTarget($schema, $widgetId);
        $jdy2Shown = ${A}::shownFieldIds($widget);
        $jdy2Request = array_merge($jdy2Shown, $filterFieldIds);
`);
    swap(f, 'jdy2-xj: bound filters only', "            if ($fieldId === '' || ! in_array($fieldId, $allowFieldIds, true)) {\n                return response()->json(['message' => '筛选字段不在'.$scopeLabel.'明细表允许范围内'], 422);",
      "            // jdy2-xj: bound filters only\n            if ($fieldId === '' || ! in_array($fieldId, $jdy2Request, true)) {\n                return response()->json(['message' => '筛选字段不在'.$scopeLabel.'明细表允许范围内'], 422);");
    swap(f, "$sortField !== $styleSort && ! in_array($sortField, $jdy2Shown, true)", "str_contains($sortField, '.') || ! in_array($sortField, $allowRootFieldIds, true)",
      "str_contains($sortField, '.') || ($sortField !== $styleSort && ! in_array($sortField, $jdy2Shown, true))");
    patch({
      file: f,
      marker: 'jdy2-xj: table viewer scope',
      anchor: `        try {
            $meta = $this->fetchDisplayFields($companyId, $systemAppId, (int) $formColumnId);
`,
      before: true,
      insert: `        // jdy2-xj: table viewer scope
        try {
            $jdy2Form = $this->jdy2Access->form($systemAppId, (int) $formColumnId);
            if (! $jdy2Form['can_read']) {
                throw ${A}::formDenied();
            }
            $this->jdy2Creators = $jdy2Form['creators'];
        } catch (${X} $e) {
            return ${A}::refuse($e);
        }

`,
    });
    patch({
      file: f,
      marker: 'jdy2-xj: shown columns only',
      anchor: "            $columns = $this->buildTableColumns($widget, $fields, $resolved['subform_meta']);\n",
      insert: `            // jdy2-xj: shown columns only。看不到的字段不给；筛选、排序用的字段只用来查，不跟着行出来
            $jdy2Hidden = $this->jdy2Access->hiddenFields($systemAppId, $definitionId);
            foreach ([...array_column($requestFilters, 'fieldId'), $effectiveSort] as $jdy2Field) {
                if (isset($jdy2Hidden[$jdy2Field])) {
                    throw new ${X}('你没有查看这个字段的权限，不能按它筛选或排序', 403, 'DASHBOARD_SOURCE_DENIED');
                }
            }
            $columns = ${A}::visibleColumns($columns, $jdy2Hidden);
            $rootFieldIds = array_values(array_intersect($rootFieldIds, array_column($columns, 'fieldId')));
            if ($columns === []) {
                return response()->json(['widget_id' => $widgetId, 'dataset_id' => $sourceId, 'columns' => [], 'items' => [], 'page' => 1,
                    'per_page' => $perPage, 'has_more' => false, 'total' => 0, 'summary' => (object) []]);
            }
`,
    });
    swap(f, "DashboardAccess::project($pageResult['items'], $columns)", "                'items' => $pageResult['items'],\n", `                'items' => ${A}::project($pageResult['items'], $columns),\n`);
    patch({ file: f, marker: 'jdy2-xj: limited (table)', anchor: "        } catch (\\Throwable $e) {\n            Log::warning('dashboard.runtime_query.table_failed', [", before: true, insert: refuse('        ').replace('jdy2-xj: limited', 'jdy2-xj: limited (table)') });

    // ---- 明细表（数据流） ----
    patch({
      file: f,
      marker: 'jdy2-xj: flow table access',
      anchor: "            $schema = $this->callDataFactoryFields($companyId, $systemAppId, $flowId);\n            $fields = $this->buildDataFactoryFields($schema['fields']);\n            $allowedCodes = array_map(static fn (array $f) => $f['fieldId'], $fields);\n            foreach ($filterGroup['filters'] as $filter) {\n",
      before: true,
      insert: `            // jdy2-xj: flow table access
            if (! $this->jdy2Access->flowIsOpen($this->callDataFactoryFields($companyId, $systemAppId, $flowId)['source_forms'])) {
                throw ${A}::flowDenied();
            }
`,
    });
    patch({
      file: f,
      marker: 'jdy2-xj: flow columns only',
      anchor: "            $fieldCodes = array_values(array_unique($fieldCodes));\n\n            if ($sortField !== ''",
      before: true,
      insert: "            // jdy2-xj: flow columns only。空列表在数据工厂那边等于「全部字段」\n            if ($fieldCodes === []) {\n                return response()->json(['widget_id' => $widgetId, 'dataset_id' => $sourceId, 'columns' => [], 'items' => [], 'page' => 1,\n                    'per_page' => $perPage, 'has_more' => false, 'total' => 0, 'summary' => (object) []]);\n            }\n",
    });
    swap(f, "DashboardAccess::project($result['items'], $columns)", "                'items' => $result['items'],\n", `                'items' => ${A}::project($result['items'], $columns),\n`);
    patch({ file: f, marker: 'jdy2-xj: limited (flow table)', anchor: "        } catch (\\Throwable $e) {\n            Log::warning('dashboard.runtime_query.data_factory_table_failed', [", before: true, insert: refuse('        ').replace('jdy2-xj: limited', 'jdy2-xj: limited (flow table)') });
    swap(f, "'source_forms' => is_array($payload['source_forms']",
      "            'fields' => is_array($payload['fields'] ?? null) ? array_values($payload['fields']) : [],\n        ];\n    }\n\n    /**\n     * 数据工厂输出表数据查询",
      "            'fields' => is_array($payload['fields'] ?? null) ? array_values($payload['fields']) : [],\n            'source_forms' => is_array($payload['source_forms'] ?? null) ? $payload['source_forms'] : null, // jdy2-xj\n        ];\n    }\n\n    /**\n     * 数据工厂输出表数据查询");

    // ---- 汇总 ----
    swap(f, 'jdy2-xj: bound filters only (aggregate)', "            if ($fieldId === '' || ! in_array($fieldId, $allowFieldIds, true)) {\n                return response()->json(['message' => '筛选字段不在'.$scopeLabel.'组件允许范围内'], 422);",
      `            // jdy2-xj: bound filters only (aggregate)\n            if ($fieldId === '' || ! in_array($fieldId, array_merge(${A}::shownFieldIds($widget), $filterFieldIds), true)) {\n                return response()->json(['message' => '筛选字段不在'.$scopeLabel.'组件允许范围内'], 422);`);
    patch({
      file: f,
      marker: 'jdy2-xj: aggregate scope',
      anchor: "            if ($ref['kind'] === 'data_factory') {\n                return $this->executeDataFactoryWidgetAggregate(",
      before: true,
      insert: `            // jdy2-xj: aggregate scope
            $this->jdy2All = $this->jdy2Access->summaryScope($schema, $mode, $data['data_scope'] ?? null, $systemAppId) === ${A}::ALL;
            $jdy2Limited = false;
            if ($ref['kind'] === 'form') {
                $jdy2Form = $this->jdy2Access->form($systemAppId, $ref['id']);
                if (! $this->jdy2All && ! $jdy2Form['can_read']) {
                    throw ${A}::formDenied();
                }
                $this->jdy2Creators = $this->jdy2All ? null : $jdy2Form['creators'];
                // 没有这张表全部数据权限、也不能搭建这个应用的人：只看总合计，不能筛选（RT4-7）
                $jdy2Limited = $this->jdy2All && (! $jdy2Form['can_read'] || $jdy2Form['creators'] !== null) && ! $this->jdy2Access->unrestricted($systemAppId);
                if ($jdy2Limited && $effectiveFilters !== []) {
                    throw ${A}::noFilter();
                }
            }
`,
    });
    patch({
      file: f,
      marker: 'jdy2-xj: inference guard (form)',
      anchor: "            $sort = $this->applyComparisonSort($widget, $sort, $comparison);\n            $result = $this->callDashboardAggregate(",
      before: true,
      insert: `            // jdy2-xj: inference guard (form)
            $jdy2Check = null;
            // 不能按自己看不到的字段（设计器里设成隐藏的）筛选，不管统计范围（RT4-4）
            $jdy2Hidden = $effectiveFilters === [] ? [] : $this->jdy2Access->hiddenFields($systemAppId, $definitionId);
            foreach ($effectiveFilters as $jdy2F) {
                if (isset($jdy2Hidden[(string) ($jdy2F['fieldId'] ?? '')])) {
                    throw new ${X}('不能按你看不到的字段筛选', 403, 'DASHBOARD_SOURCE_DENIED');
                }
            }
            if ($jdy2Limited) {
                // 「按全部数据」时只给不带条件的总合计：不分组、不做同比环比；隐藏字段做的指标不给（RT4-7）
                ${A}::assertTotalOnly($metrics, $filterGroup, false, $this->jdy2Access->hiddenFields($systemAppId, $definitionId));
                $dimensions = [];
                $comparison = ${A}::NO_COMPARISON;
                // 门槛按他看不到的记录来自多少个提交人算，不少于 5 个才给；和取数同一套条件、每次现数不缓存（RT4-9、RT4-10）
                $jdy2People = $this->jdy2Submitters($companyId, $systemAppId, $definitionId, $fieldTypeById, $resolved['subform_specs'], $filterGroup,
                    array_values(array_unique(array_map('strval', array_column($metrics, 'fieldId')))), $jdy2Form['can_read'] ? ($jdy2Form['creators'] ?? []) : []);
                ${A}::assertEnoughPeople($jdy2People);   // 不够就不去取合计
                $jdy2Check = fn (array $r): array => ${A}::totalOnly($r, $jdy2People);
            }
`,
    });
    swap(f, 'jdy2-xj: total only (form)', '            return response()->json($this->wrapAggregateResponse($widgetId, $sourceId, $result));\n',
      `            $result = $jdy2Check === null ? $result : $jdy2Check($result); // jdy2-xj: total only (form)\n\n            return response()->json($this->wrapAggregateResponse($widgetId, $sourceId, $result));\n`.replace('return response()->json($this->wrapAggregateResponse($widgetId, $sourceId, $result));', 'return response()->json($this->wrapAggregateResponse($widgetId, $sourceId, $result) + array_intersect_key($result, [\'notice\' => 1]));'));
    patch({ file: f, marker: 'jdy2-xj: limited (aggregate)', anchor: "        } catch (\\Throwable $e) {\n            if ($e instanceof \\RuntimeException && $e->getMessage() === 'AGGREGATE_CATEGORY_LIMIT_EXCEEDED') {", before: true, insert: refuse('        ').replace('jdy2-xj: limited', 'jdy2-xj: limited (aggregate)') });

    swap(f, 'jdy2-xj: send together', "        $r = $this->formsClient($companyId, $systemAppId)->post(\n            $this->formsUrl('/api/v1/internal/forms/dashboard-query/aggregate'),\n            [\n                'definition_id' => $definitionId,\n                'filters' => $filters,",
      "        $r = $this->jdy2Send($companyId, $systemAppId, // jdy2-xj: send together\n            $this->formsUrl('/api/v1/internal/forms/dashboard-query/aggregate'),\n            [\n                'definition_id' => $definitionId,\n                'filters' => $filters,");
    // ---- 汇总（数据流） ----
    patch({
      file: f,
      marker: 'jdy2-xj: flow aggregate access',
      anchor: "        $schemaFields = $this->callDataFactoryFields($companyId, $systemAppId, $flowId);\n",
      insert: `        // jdy2-xj: flow aggregate access
        $jdy2Open = $this->jdy2Access->flowIsOpen($schemaFields['source_forms']);
        if (! $this->jdy2All && ! $jdy2Open) {
            throw ${A}::flowDenied();
        }
`,
    });
    patch({
      file: f,
      marker: 'jdy2-xj: inference guard (flow)',
      anchor: '        $result = $this->callDataFactoryAggregate(\n            $companyId,\n            $systemAppId,\n            $flowId,\n            $this->toDataFactoryFilters($effectiveFilters, $allowedFilterCodes),\n',
      before: true,
      insert: `        // jdy2-xj: inference guard (flow)
        // 没有每张来源表单全部数据权限、也不能搭建这个应用的人：不能筛选；数据流可能只取了部分记录，合计也不给（RT4-1、RT4-7）
        if ($this->jdy2All && ! $jdy2Open && ! $this->jdy2Access->unrestricted($systemAppId)) {
            if ($effectiveFilters !== []) {
                throw ${A}::noFilter();
            }
            ${A}::assertTotalOnly($metrics, $filterGroup, true);
        }

`,
    });

    // ---- 字段选项 ----
    swap(f, 'jdy2-xj: shown fields only (options)', '            $ids = array_merge($ids, $this->collectBoundFieldIds($widget, true));\n',
      `            $ids = array_merge($ids, ${A}::shownFieldIds($widget)); // jdy2-xj: shown fields only (options)\n`);
    const empty = (indent) => `${indent}return response()->json(['rows' => [], 'dataset_id' => $datasetId, 'page' => $page, 'per_page' => $limit, 'has_more' => false]);\n`;
    patch({
      file: f,
      marker: 'jdy2-xj: flow options access',
      anchor: "                $schemaFields = $this->callDataFactoryFields($companyId, $systemAppId, $ref['id']);\n",
      insert: `                // jdy2-xj: flow options access\n                if (! $this->jdy2Access->flowIsOpen($schemaFields['source_forms'])) {\n${empty('                    ')}                }\n`,
    });
    patch({
      file: f,
      marker: 'jdy2-xj: options viewer scope',
      anchor: "            $wantedFieldIds = [$fieldId];\n",
      before: true,
      insert: `            // jdy2-xj: options viewer scope\n            $jdy2Form = $this->jdy2Access->form($systemAppId, $ref['id']);\n            if (! $jdy2Form['can_read']) {\n${empty('                ')}            }\n            $this->jdy2Creators = $jdy2Form['creators'];\n`,
    });
    patch({
      file: f,
      marker: 'jdy2-xj: hidden options',
      anchor: "            $resolved = $this->resolveTableFieldBindings($meta, array_values(array_unique($wantedFieldIds)));\n",
      before: true,
      insert: `            // jdy2-xj: hidden options\n            if (array_intersect_key(array_flip($wantedFieldIds), $this->jdy2Access->hiddenFields($systemAppId, $definitionId)) !== []) {\n${empty('                ')}            }\n`,
    });
    patch({ file: f, marker: 'jdy2-xj: limited (options)', anchor: "        } catch (\\Throwable $e) {\n            Log::warning('dashboard.runtime_query.field_distinct_failed', [", before: true, insert: refuse('        ').replace('jdy2-xj: limited', 'jdy2-xj: limited (options)') });

    // ---- 发给表单服务：带上创建人范围，并核对它真的按范围查了 ----
    for (const [name, anchor] of [
      ['table', "                ...($filterGroup !== null ? ['filter_group' => $filterGroup] : []),\n            ]\n        );\n\n        if ($r->failed()) {\n            throw new \\RuntimeException('仪表盘明细查询失败"],
      ['options', "                'field_types' => $fieldTypes,\n            ]\n        );\n\n        if ($r->failed()) {\n            throw new \\RuntimeException('读取筛选选项失败"],
      ['aggregate', "                    'filters' => is_array($filterGroup['filters'] ?? null) ? $filterGroup['filters'] : [],\n                ],\n            ]\n        );\n\n        if ($r->failed()) {\n            $payload = $r->json();"],
    ]) {
      const cut = anchor.indexOf('            ]\n        );\n');
      swap(f, `jdy2-xj: creators (${name})`, anchor,
        `${anchor.slice(0, cut)}                ...($this->jdy2Creators !== null ? ['created_by_in' => $this->jdy2Creators] : []), // jdy2-xj: creators (${name})\n            ]\n        );\n        $this->jdy2AssertScoped($r);\n${anchor.slice(cut + '            ]\n        );\n'.length)}`);
    }
    patch({
      file: f,
      marker: 'private function jdy2AssertScoped(',
      anchor: '    private function companyClient(',
      before: true,
      insert: `    /** jdy2-xj：受限的查看人看不到的记录，各来自多少个提交人（RT4-10）。$seen 是他能看到的创建人，空 = 一条也看不到 */
    private function jdy2Submitters(int $companyId, int $systemAppId, int $definitionId, array $fieldTypes, array $subformSpecs, array $filterGroup, array $fieldIds, array $seen): array
    {
        $r = $this->jdy2Send($companyId, $systemAppId, $this->formsUrl('/api/v1/internal/forms/dashboard-query/aggregate'), [
            'definition_id' => $definitionId,
            'field_types' => $fieldTypes,
            'subform_specs' => $subformSpecs,
            'filter_group' => [
                'match_mode' => ($filterGroup['match_mode'] ?? '') === 'any' ? 'any' : 'all',
                'filters' => is_array($filterGroup['filters'] ?? null) ? $filterGroup['filters'] : [],
            ],
            'jdy2_submitters' => ['fields' => $fieldIds, 'seen' => array_values(array_unique(array_map('intval', $seen)))],
        ]);
        $people = $r->successful() ? $r->json('submitters') : null;
        if (! is_array($people) || count($people) !== count($fieldIds)) {
            // 表单服务还是老版本或者出错：数不出人数就不给数
            throw new ${X}('暂时不能核对这个图表统计了多少人的数据，请稍后重试', 503, 'DASHBOARD_ACCESS_UNAVAILABLE');
        }

        return array_map('intval', array_values($people));
    }

    /** jdy2-xj：要了范围，表单服务却没说按范围查过（两边版本不一致），不给数 */
    private function jdy2AssertScoped(Response $r): void
    {
        if ($this->jdy2Creators !== null && $r->successful() && $r->json('scope_applied') !== true) {
            throw new ${X}('表单服务暂时不能按数据权限查询，请稍后重试', 502, 'DASHBOARD_ACCESS_UNAVAILABLE');
        }
    }

`,
    });
  }

  /** 上游测试里假的 company-service 没给数据范围（真的一定给）、假的 forms-service 没有表单定义，补上；断言不动 */
  function gatewayTests() {
    const t = path.join(newcube, 'backend/tests/Feature/DashboardRuntimeQueryGatewayTest.php');
    const all = "'data_scope' => 'manage_all', 'created_by_user_ids' => null";
    swap(t, "], 200); // jdy2-xj", "['can_read' => true, 'is_super_admin' => false], 200);", `['can_read' => true, 'is_super_admin' => false, ${all}], 200); // jdy2-xj`, 5);
    swap(t, `${all}, // jdy2-xj`, "                    'can_read' => true,\n                    'is_super_admin' => false,\n", `                    'can_read' => true,\n                    ${all}, // jdy2-xj\n                    'is_super_admin' => false,\n`, 3);
    swap(t, "'schema' => ['fieldSchema' => []]", "            if (str_contains($url, 'forms.stub') && str_contains($path, 'display-fields')) {\n",
      "            if (str_contains($url, 'forms.stub') && str_contains($path, '/designer/definitions')) {\n                return Http::response(['schema' => ['fieldSchema' => []]], 200);\n            }\n            if (str_contains($url, 'forms.stub') && str_contains($path, '/display-fields')) {\n", 8);
    patch({ file: t, marker: 'jdy2-xj: source form access', before: true, anchor: "            if (str_contains($url, 'company.stub') && str_contains($path, 'dashboard/definition')) {\n",
      insert: `            if (str_contains($url, 'effective-access')) { // jdy2-xj: source form access\n                return Http::response(['can_read' => true, 'is_super_admin' => false, ${all}], 200);\n            }\n` });
    swap(t, "'source_forms' => []", "                    'flow_id' => 7,\n                    'flow_name'", "                    'flow_id' => 7,\n                    'source_forms' => [],\n                    'flow_name'");
    swap(t, "                'source_forms' => [], // jdy2-xj", "\n                'flow_id' => 7,\n                'flow_name'", "\n                'flow_id' => 7,\n                'source_forms' => [], // jdy2-xj\n                'flow_name'");
  }

  function forms() {
    const c = path.join(newcube, 'services/forms-service/app/Http/Controllers/FormDashboardQueryInternalController.php');
    const s = path.join(newcube, 'services/forms-service/app/Domain/Forms/FormDashboardQueryService.php');
    patchReplaceAll({
      file: c,
      marker: "'created_by_in' =>",
      search: "            'definition_id' => 'required|integer|min:1',\n",
      replacement: "            'created_by_in' => 'sometimes|array', 'created_by_in.*' => 'integer', // jdy2-xj\n            'definition_id' => ['required', 'integer', 'min:1'],\n",
      expect: 3,
    });
    const scope = '        $this->queries->limitToCreators($validated[\'created_by_in\'] ?? null); // jdy2-xj\n';
    patchReplaceAll({ file: c, marker: "limitToCreators($validated['created_by_in'] ?? null); // jdy2-xj: before query", search: '        try {\n            $re', replacement: `${scope.replace('// jdy2-xj', '// jdy2-xj: before query')}        try { // jdy2-xj\n            $re`, expect: 2 });
    swap(c, 'jdy2-xj: before query (distinct)', '        try {\n            $rows = ', `${scope.replace('// jdy2-xj', '// jdy2-xj: before query (distinct)')}        try {  // jdy2-xj\n            $rows = `);
    patchReplaceAll({ file: c, marker: "+ ['scope_applied' => true]", search: '        return response()->json($result);\n', replacement: "        return response()->json($result + ['scope_applied' => true]); // jdy2-xj\n", expect: 2 });
    swap(c, "'scope_applied' => true, // jdy2-xj", "            'has_more' => $hasMore,\n", "            'has_more' => $hasMore,\n            'scope_applied' => true, // jdy2-xj\n".replace("$hasMore,\n            'scope", "$hasMore, // jdy2-xj\n            'scope"));
    patch({
      file: s,
      marker: 'function limitToCreators(',
      anchor: '    private const AGGREGATE_DECIMAL_SCALE = 8;\n',
      insert: `
    /** jdy2-xj：只查这些人建的记录；null = 不限，空数组 = 一条也没有 */
    private ?array $creators = null;

    /** @param  list<int>|null  $ids */
    public function limitToCreators(?array $ids): void
    {
        $this->creators = $ids === null ? null : array_values(array_unique(array_map('intval', $ids)));
    }
`,
    });
    patch({ file: s, marker: 'use Jdy2DashboardCounts;', anchor: "class FormDashboardQueryService\n{\n", insert: '    use Jdy2DashboardCounts; // jdy2-xj: several counts in one scan\n\n' });
    patch({ file: s, marker: 'use Jdy2DashboardSubmitters;', anchor: "class FormDashboardQueryService\n{\n", insert: '    use Jdy2DashboardSubmitters; // jdy2-xj: RT4-10 submitters\n\n' });
    patch({
      file: c,
      marker: 'jdy2-xj: submitters',
      anchor: '    public function aggregate(Request $request): JsonResponse\n    {\n',
      insert: `        // jdy2-xj: submitters
        if ($request->has('jdy2_submitters')) {
            return \\App\\Support\\Jdy2DashboardSubmittersEndpoint::handle($request, $this->queries);
        }
`,
    });
    patch({
      file: c,
      marker: 'jdy2-xj: count requests',
      anchor: '    public function aggregate(Request $request): JsonResponse\n    {\n',
      insert: `        // jdy2-xj: count requests
        if ($request->has('count_requests')) {
            return \\App\\Support\\Jdy2DashboardCountsEndpoint::handle($request, $this->queries);
        }
`,
    });
    patch({
      file: s,
      marker: "...($this->creators !== null ? ['created_by'",
      // G3 12-19：线上 G6 在 buildBaseMatch 里加了草稿排除，锚点改成 return 数组里的 system_id / column_id 两行（全文件唯一）
      anchor: "        return [\n            'system_id' => $systemId,\n            'column_id' => $columnId,\n",
      insert: "            ...($this->creators !== null ? ['created_by' => ['$in' => $this->creators]] : []), // jdy2-xj\n",
    });
  }

  function company() {
    const f = path.join(newcube, 'services/company-service/app/Domain/Dashboards/DashboardDefinitionService.php');
    patch({
      file: f,
      marker: 'jdy2-xj: data scope',
      anchor: "            $version = $latest !== null ? ((int) $latest->version) + 1 : 1;\n",
      insert: '            $schema = DashboardDataScope::onSave($schema, $latest?->schema_json); // jdy2-xj: data scope\n',
    });
  }

  function datafactory() {
    const q = path.join(newcube, 'services/datafactory-service/app/Services/Dashboard/DashboardOutputQueryService.php');
    patch({
      file: q,
      marker: "'source_forms' =>",
      anchor: "            'last_update_time' => $ctx['last_update_time'],\n            'fields' => $ctx['fields'],\n",
      insert: "            'source_forms' => Jdy2FlowSourceForms::of($flowId), // jdy2-xj\n",
    });
    patch({
      file: q,
      marker: "'all_grouped' =>",
      anchor: "            'source_forms' => Jdy2FlowSourceForms::of($flowId), // jdy2-xj\n",
      insert: "            'all_grouped' => Jdy2FlowSourceForms::allGrouped($flowId), // jdy2-xj: custom pages\n",
    });
    const r = path.join(newcube, 'services/datafactory-service/app/Http/Controllers/FlowRunLogController.php');
    // 和「更新数据」同一个判断；判断到写下运行记录之间用一把短锁隔开，连点两次也只跑一个
    swap(r, 'jdy2-xj: rerun while running', '        if ($runner->isFlowEditLocked($flowId)) {\n',
      "        // jdy2-xj: rerun while running\n        $jdy2Start = \\Illuminate\\Support\\Facades\\Cache::lock('df:rerun:'.$flowId, 15);\n        if ($runner->hasActiveRunForFlow($appId, $flowId, $companyId) || $runner->isFlowEditLocked($flowId) || ! $jdy2Start->get()) {\n");
    swap(r, 'jdy2-xj: rerun lock release', `                (int) $parent->id,
            );
        } catch (RunCompanyContextException $e) {
            $this->runContext->logRejected($e);

            return $this->runContext->json($e);
        }
`, `                (int) $parent->id,
            );
        } catch (RunCompanyContextException $e) {
            $this->runContext->logRejected($e);

            return $this->runContext->json($e);
        } finally {
            $jdy2Start->release(); // jdy2-xj: rerun lock release
        }
`);
  }

  function web() {
    const dash = (p) => path.join(vueweb, 'src/views/dashboard-page', p);
    const schema = dash('types/schema.ts');
    patch({
      file: schema,
      marker: "dataScope?: 'viewer' | 'all'",
      anchor: 'export interface GlobalSettings {\n',
      insert: "  /** jdy2-xj：统计范围。viewer 按查看人的数据权限；all 按全部数据；没有 = 以前建的看板，按全部数据 */\n  dataScope?: 'viewer' | 'all';\n",
    });
    patch({
      file: schema,
      marker: "dataScope: 'viewer', // jdy2-xj",
      anchor: 'export function createDefaultGlobalSettings(): GlobalSettings {\n  return {\n',
      insert: "    dataScope: 'viewer', // jdy2-xj\n",
    });

    const query = dash('services/dashboard-runtime-query.ts');
    patch({ file: query, marker: 'dataScope?: string; // jdy2-xj', anchor: 'export interface DashboardWidgetAggregateInput {\n', insert: '  dataScope?: string; // jdy2-xj: 预览时还没保存的统计范围\n' });
    patch({ file: query, marker: 'notice?: string; // jdy2-xj', anchor: 'export interface DashboardWidgetAggregatePayload {\n', insert: '  notice?: string; // jdy2-xj\n' });
    patch({
      file: query,
      marker: 'input.dataScope : undefined, // jdy2-xj',
      anchor: '        sort: input.sort || undefined,\n        limit: input.limit ?? undefined,\n        ...(mode === \'design\' && input.widget\n',
      before: true,
      insert: "        data_scope: mode === 'design' ? input.dataScope : undefined, // jdy2-xj\n",
    });
    patch({ file: query, marker: "notice: typeof data.notice", anchor: "      categories: Array.isArray(data.categories)\n", before: true, insert: "      notice: typeof data.notice === 'string' ? data.notice : '', // jdy2-xj\n" });
    patch({ file: dash('services/dashboard-query-engine.ts'), marker: 'notice?: string; // jdy2-xj', anchor: 'export interface DashboardWidgetAggregateResult {\n', insert: '  notice?: string; // jdy2-xj: 有些分组没显示的说明\n' });

    const widget = dash('components/widget-placeholder.vue');
    patch({ file: widget, marker: 'dataScope: props.globalSettings?.dataScope, // jdy2-xj', anchor: "        mode: props.dataQueryMode === 'published' ? 'published' : 'design',\n        widget: queryWidgetWithAppliedFilters(),\n      });\n      const accepted = acceptAggregateView(", before: true, insert: '        dataScope: props.globalSettings?.dataScope, // jdy2-xj\n' });
    swap(widget, "aggregateKeptError.value = result.notice ?? ''; // jdy2-xj", "      updateAggregateResult(result);\n      aggregateError.value = '';\n      aggregateKeptError.value = '';\n",
      "      updateAggregateResult(result);\n      aggregateError.value = '';\n      aggregateKeptError.value = result.notice ?? ''; // jdy2-xj\n");
    patch({
      file: widget,
      marker: 'jdy2-xj: reload on scope',
      anchor: 'watch(pageFilters, (next, previous) => {\n  if (!previous || JSON.stringify(next) === JSON.stringify(previous)) return;\n  reloadAggregate(false, false, true)',
      before: true,
      insert: "// jdy2-xj: reload on scope\nwatch(\n  () => props.globalSettings?.dataScope,\n  () => {\n    reloadAggregate().catch(() => {});\n  },\n);\n\n",
    });

    // 规则不让看时不留着筛选前的数：筛选条件写着「法务」、下面却是全公司的合计，会看错
    swap(query, 'jdy2-xj: refused', "    throw new Error(apiErrorMessage(error, '加载图表数据失败'));\n",
      "    // jdy2-xj: refused = 服务端按规则不给看，不是查询出错\n    const status = (error as { response?: { status?: number } })?.response?.status;\n    throw Object.assign(new Error(apiErrorMessage(error, '加载图表数据失败')), {\n      refused: status === 403 || status === 422 || status === 503,\n    });\n");
    swap(widget, 'jdy2-xj: refused', "    } catch (error) {\n      rememberAggregateFailure({\n        seq: input.seq,\n        keepPicture: input.keepPicture,\n        pageFilter: input.pageFilter,\n        background: input.background,\n",
      "    } catch (error) {\n      const refused = input.pageFilter && (error as { refused?: boolean })?.refused === true; // jdy2-xj: refused\n      if (refused && input.seq === aggregateSeq.value) aggregateKeptError.value = '';\n      rememberAggregateFailure({\n        seq: input.seq,\n        keepPicture: input.keepPicture && !refused,\n        pageFilter: input.pageFilter,\n        background: input.background && !refused,\n");
    // 说明文字原来和图表并排，长一点就把图表挤出卡片
    swap(widget, "'has-kept-note'", "        'is-filter': widget.widgetType === 'filter',\n      }\"\n    >\n      <p\n        v-if=\"aggregateKeptError && useServerAggregate\"\n        class=\"dashboard-widget-placeholder__table-loadmore\"\n",
      "        'is-filter': widget.widgetType === 'filter',\n        'has-kept-note': aggregateKeptError && useServerAggregate,\n      }\"\n    >\n      <p\n        v-if=\"aggregateKeptError && useServerAggregate\"\n        class=\"dashboard-widget-placeholder__table-loadmore\"\n");
    patch({
      file: widget,
      marker: '.dashboard-widget-placeholder__body.has-kept-note {',
      anchor: '.dashboard-widget-placeholder__data-updated {\n',
      before: true,
      insert: '.dashboard-widget-placeholder__body.has-kept-note {\n  flex-direction: column;\n  align-items: stretch;\n\n  > .dashboard-widget-placeholder__table-loadmore {\n    padding: 0 0 4px;\n    text-align: center;\n  }\n}\n\n',
    });

    const editor = dash('editor/index.vue');
    patch({ file: editor, marker: 'import Jdy2DataScopeSelect', anchor: "import DashboardPropertyPanel from './components/property-panel.vue';\n", insert: "import Jdy2DataScopeSelect from '../components/jdy2-data-scope-select.vue'; // jdy2-xj\n" });
    patch({
      file: editor,
      marker: '<Jdy2DataScopeSelect',
      anchor: '      <ElSelect\n        v-model="autoRefreshDataValue"\n',
      before: true,
      insert: '      <Jdy2DataScopeSelect\n        :schema="schema"\n        @change="schema.globalSettings.dataScope = $event"\n      />\n',
    });

    const display = dash('runtime/shared/dashboard-page-display.vue');
    patch({ file: display, marker: "from '../../utils/jdy2-data-scope'", anchor: "import { calcCanvasRows, rowsToPx } from '../../utils/grid-layout';\n", insert: "import { dataScopeNote } from '../../utils/jdy2-data-scope'; // jdy2-xj\n" });
    patch({
      file: display,
      marker: 'dashboard-page-display__scope',
      anchor: '    <div v-if="schema && widgetCount > 0" class="dashboard-page-display__canvas">\n',
      insert: '      <p class="dashboard-page-display__scope">{{ dataScopeNote(schema.globalSettings) }}</p>\n',
    });
    patch({
      file: display,
      marker: '.dashboard-page-display__scope {',
      anchor: '.dashboard-page-display__grid {\n',
      before: true,
      insert: '.dashboard-page-display__scope {\n  margin: 0 0 8px;\n  font-size: 12px;\n  line-height: 1.5;\n  color: #8390a5; // 深浅两种画布上都看得清\n}\n\n',
    });

    const publish = path.join(vueweb, 'src/views/basic-settings/cube-system/column-config/publish-form/index.vue');
    swap(publish, "from '@/views/dashboard-page/utils/jdy2-data-scope'", "import { fetchLatestDefinitionId } from '@/views/dashboard-page/services/dashboard-api';\n",
      "import {\n  fetchLatestDefinitionId,\n  getDraftSchema,\n} from '@/views/dashboard-page/services/dashboard-api';\nimport { confirmPublicFigures } from '@/views/dashboard-page/utils/jdy2-data-scope'; // jdy2-xj\n");
    patch({
      file: publish,
      marker: 'jdy2-xj: confirm public figures',
      anchor: "        ElMessage.warning('请先在仪表盘编辑器中保存草稿后再发布');\n        return;\n      }\n",
      insert: "      // jdy2-xj: confirm public figures\n      const draft = await getDraftSchema({ systemAppId, columnId });\n      if (\n        draft.globalSettings?.dataScope === 'all' && // 没设置过的老看板员工按自己的权限统计，不用确认\n        !(await confirmPublicFigures(draft, '发布'))\n      ) {\n        return;\n      }\n",
    });
  }
}
