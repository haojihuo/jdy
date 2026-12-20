/**
 * 分文件补丁 · G5（2026-12-19 缺口第 5、7 项）：聚合页已发布版给员工看 + 表单分享链接后端化。
 * 由 /srv/jdy-work/G5/g5ops.py 生成（同一份数据也用来部署），幂等。
 *   newcube/services/company-service  AggregateDefinitionService / AggregateDefinitionController / routes/api.php：GET aggregate/published
 *   newcube/backend                    bootstrap/providers.php +2 行（Jdy2AggregatePageServiceProvider、Jdy2FormShareServiceProvider）
 *   vueweb/src                         聚合页 aggregate-api.ts / data-factory-source.ts / aggregate-page-display.vue；
 *                                      share-link-dialog.vue、share/form/[token].vue 改为转到 overlay 新组件
 */
const OPS = [
 {
  "root": "newcube",
  "rel": "services/company-service/app/Domain/Aggregates/AggregateDefinitionService.php",
  "kind": "patch",
  "a": "use App\\Models\\Tenant\\AggregateDefinition;\n",
  "b": "use App\\Models\\Tenant\\FormPublish;\n",
  "before": false
 },
 {
  "root": "newcube",
  "rel": "services/company-service/app/Domain/Aggregates/AggregateDefinitionService.php",
  "kind": "patch",
  "a": "    /**\n     * 插入新版本。",
  "b": "    /**\n     * jdy2-g5：按主键读取属于该栏目的 definition；不存在或不属于该栏目返回 null。\n     */\n    public function getById(int $systemAppId, int $columnId, int $definitionId): ?AggregateDefinition\n    {\n        $this->assertAggregateColumn($systemAppId, $columnId);\n        if ($definitionId <= 0) {\n            return null;\n        }\n\n        /** @var AggregateDefinition|null $row */\n        $row = AggregateDefinition::query()\n            ->where('system_app_id', $systemAppId)\n            ->where('column_id', $columnId)\n            ->whereKey($definitionId)\n            ->first();\n\n        return $row;\n    }\n\n    /**\n     * jdy2-g5：已发布版（照仪表盘）：读取 form_publish 钉住的 definition_id。未发布或指针无效返回 null。\n     */\n    public function getPublished(int $companyId, int $systemAppId, int $columnId): ?AggregateDefinition\n    {\n        $this->assertAggregateColumn($systemAppId, $columnId);\n\n        /** @var FormPublish|null $publish */\n        $publish = FormPublish::query()\n            ->where('company_id', $companyId)\n            ->where('system_app_id', $systemAppId)\n            ->where('column_id', $columnId)\n            ->where('status', FormPublish::STATUS_PUBLISHED)\n            ->first();\n\n        if ($publish === null || $publish->definition_id === null) {\n            return null;\n        }\n\n        return $this->getById($systemAppId, $columnId, (int) $publish->definition_id);\n    }\n\n",
  "before": true
 },
 {
  "root": "newcube",
  "rel": "services/company-service/app/Http/Controllers/AggregateDefinitionController.php",
  "kind": "patch",
  "a": "use App\\Domain\\Companies\\CompanyInfoService;\n",
  "b": "use App\\Domain\\Forms\\FormPublishService;\nuse App\\Domain\\Menus\\AdminPermService;\n",
  "before": false
 },
 {
  "root": "newcube",
  "rel": "services/company-service/app/Http/Controllers/AggregateDefinitionController.php",
  "kind": "patch",
  "a": "use App\\Domain\\SystemApps\\SysAppAccessService;\n",
  "b": "use App\\Models\\Tenant\\IamUser;\n",
  "before": false
 },
 {
  "root": "newcube",
  "rel": "services/company-service/app/Http/Controllers/AggregateDefinitionController.php",
  "kind": "replace",
  "a": " * 鉴权走设计器搭建范围，不看发布成员名单。\n */",
  "b": " * 鉴权走设计器搭建范围，不看发布成员名单。\n *\n * jdy2-g5：GET .../aggregate/published 运行态已发布版（照 DashboardDefinitionController::published）：\n * 系统访问成员 + form_publish 可见性（can_read）；企业超管不受可见性限制。\n */",
  "before": false
 },
 {
  "root": "newcube",
  "rel": "services/company-service/app/Http/Controllers/AggregateDefinitionController.php",
  "kind": "replace",
  "a": "        private readonly SysAppAccessService $access\n    ) {}",
  "b": "        private readonly SysAppAccessService $access,\n        private readonly FormPublishService $publish,\n        private readonly AdminPermService $adminPerm\n    ) {}",
  "before": false
 },
 {
  "root": "newcube",
  "rel": "services/company-service/app/Http/Controllers/AggregateDefinitionController.php",
  "kind": "patch",
  "a": "    /**\n     * POST：insert 新版本，不覆盖旧行。",
  "b": "    /**\n     * jdy2-g5 GET：已发布版（form_publish.definition_id 钉住的 definition）。\n     * 未发布或指针无效返回 200，schema=null；不在可访问范围 / 无查看权限 403。\n     */\n    public function published(Request $request, int $systemAppId, int $columnId): JsonResponse\n    {\n        $companyId = $this->resolveCompanyId($request);\n        if ($companyId instanceof JsonResponse) {\n            return $companyId;\n        }\n\n        $tenantResponse = $this->prepareTenantContext($companyId);\n        if ($tenantResponse !== null) {\n            return $tenantResponse;\n        }\n\n        $platformUserId = (int) $request->header('X-User-Id', 0);\n        if ($platformUserId <= 0) {\n            return \\Newcube\\Nacos\\Api\\ApiError::json('MISSING_USER_ID', 'api.missing_user_id', 422);\n        }\n\n        $inScope = false;\n        foreach ($this->access->listAccessibleSystemApps($companyId, $platformUserId) as $app) {\n            $id = is_object($app) ? (int) ($app->id ?? 0) : (int) ($app['id'] ?? 0);\n            if ($id === $systemAppId) {\n                $inScope = true;\n                break;\n            }\n        }\n        if (! $inScope) {\n            return response()->json(['message' => '该应用不在当前用户可访问范围内'], 403);\n        }\n\n        $level = $this->adminPerm->getPermissionLevel($companyId, $platformUserId);\n        if ($level !== IamUser::PERMISSION_SUPER_ADMIN) {\n            try {\n                $access = $this->publish->resolveEffectiveAccess($companyId, $systemAppId, $columnId, $platformUserId);\n            } catch (InvalidArgumentException $e) {\n                return response()->json(['message' => $e->getMessage()], 422);\n            } catch (RuntimeException $e) {\n                return response()->json(['message' => $e->getMessage()], 404);\n            }\n\n            if (! ($access['can_read'] ?? false)) {\n                return response()->json(['message' => '无权查看该聚合页'], 403);\n            }\n        }\n\n        try {\n            $row = $this->definitions->getPublished($companyId, $systemAppId, $columnId);\n        } catch (InvalidArgumentException $e) {\n            return response()->json(['message' => $e->getMessage()], 422);\n        } catch (RuntimeException $e) {\n            return response()->json(['message' => $e->getMessage()], 404);\n        }\n\n        return response()->json($this->definitions->toPayload($row, $systemAppId, $columnId));\n    }\n\n",
  "before": true
 },
 {
  "root": "newcube",
  "rel": "services/company-service/app/Http/Controllers/AggregateDefinitionController.php",
  "kind": "replace",
  "a": "        $companyId = $this->resolveCompanyId($request);\n        if ($companyId instanceof JsonResponse) {\n            return $companyId;\n        }\n\n        $company = $this->companies->getById($companyId);",
  "b": "        $companyId = $this->resolveCompanyId($request);\n        if ($companyId instanceof JsonResponse) {\n            return $companyId;\n        }\n\n        $tenantResponse = $this->prepareTenantContext($companyId);\n        if ($tenantResponse !== null) {\n            return $tenantResponse;\n        }\n\n        return $this->authorizeDesignable($request, $companyId, $systemAppId);\n    }\n\n    private function prepareTenantContext(int $companyId): ?JsonResponse\n    {\n        $company = $this->companies->getById($companyId);",
  "before": false
 },
 {
  "root": "newcube",
  "rel": "services/company-service/app/Http/Controllers/AggregateDefinitionController.php",
  "kind": "replace",
  "a": "                'error' => $e->getMessage(),\n            ], 500);\n        }\n\n        return $this->authorizeDesignable($request, $companyId, $systemAppId);\n    }",
  "b": "                'error' => $e->getMessage(),\n            ], 500);\n        }\n\n        return null;\n    }",
  "before": false
 },
 {
  "root": "newcube",
  "rel": "services/company-service/routes/api.php",
  "kind": "patch",
  "a": "    Route::post('/system-apps/{systemAppId}/columns/{columnId}/aggregate/definition', [AggregateDefinitionController::class, 'store'])",
  "b": "    // jdy2-g5: aggregate published (runtime)\n    Route::get('/system-apps/{systemAppId}/columns/{columnId}/aggregate/published', [AggregateDefinitionController::class, 'published'])\n        ->whereNumber('systemAppId')\n        ->whereNumber('columnId');\n",
  "before": true
 },
 {
  "root": "newcube",
  "rel": "backend/bootstrap/providers.php",
  "kind": "patch",
  "a": "App\\Providers\\AppServiceProvider::class,",
  "b": "\n    App\\Providers\\Jdy2AggregatePageServiceProvider::class, // jdy2-g5: aggregate published\n    App\\Providers\\Jdy2FormShareServiceProvider::class, // jdy2-g5: form share links",
  "before": false
 },
 {
  "root": "vueweb",
  "rel": "src/views/aggregate-page/services/aggregate-api.ts",
  "kind": "replace",
  "a": " * 草稿走租户库 definition 接口；发布尚未接，getPublishedSchema 仍返回 null。",
  "b": " * 草稿走租户库 definition 接口；已发布版走 aggregate/published（jdy2-g5，照仪表盘 dashboard/published）。",
  "before": false
 },
 {
  "root": "vueweb",
  "rel": "src/views/aggregate-page/services/aggregate-api.ts",
  "kind": "patch",
  "a": "function apiErrorMessage(",
  "b": "/** jdy2-g5: aggregate published */\nfunction publishedUrl(scope: AggregateScope): string {\n  return `${getServiceBaseURL()}/api/v1/system-apps/${scope.systemAppId}/columns/${scope.columnId}/aggregate/published`;\n}\n\n",
  "before": true
 },
 {
  "root": "vueweb",
  "rel": "src/views/aggregate-page/services/aggregate-api.ts",
  "kind": "replace",
  "a": "/**\n * 获取已发布 Schema。\n * 发布接口尚未接通：一律返回 null，运行态不得回退到草稿。\n */\nexport async function getPublishedSchema(scope: AggregateScope): Promise<AggregateSchema | null> {\n  assertValidScope(scope);\n  return null;\n}",
  "b": "/**\n * 获取已发布 Schema（form_publish 钉住的那一版）。未发布返回 null，运行态不得回退到草稿。\n * 后端已核对系统访问成员 + 栏目可见性，无权时抛出后端的提示。\n */\nexport async function getPublishedSchema(scope: AggregateScope): Promise<AggregateSchema | null> {\n  const valid = assertValidScope(scope);\n  try {\n    const res = await axios.get<AggregateDefinitionDto>(publishedUrl(valid), { headers: authHeaders() });\n    if (!res.data?.schema) return null;\n    return normalizeSchema(res.data.schema, res.data.schema.pageName || '聚合页');\n  } catch (error) {\n    throw new Error(apiErrorMessage(error, '加载聚合页失败'));\n  }\n}",
  "before": false
 },
 {
  "root": "vueweb",
  "rel": "src/views/aggregate-page/services/data-factory-source.ts",
  "kind": "patch",
  "a": "import { DF_API_PREFIX, fetchFlowOutputData } from '@/views/basic-settings/data-factory/api/flow';",
  "b": "import axios from 'axios';\nimport { getAuthorization } from '@/service/request/shared';\nimport { getServiceBaseURL } from '@/utils/service';\n",
  "before": true
 },
 {
  "root": "vueweb",
  "rel": "src/views/aggregate-page/services/data-factory-source.ts",
  "kind": "patch",
  "a": "/** 取某个输出表的字段与行数据。",
  "b": "/**\n * jdy2-g5: published data —— 运行态（非超管）取已发布聚合页的数据：网关核对查看人对来源表单的权限后取数，\n * 只返回页面勾选的列；没有「数据工厂」菜单的员工也能看。返回形状同 fetchAggregateOutputData。\n */\nexport async function fetchAggregatePublishedData(\n  scope: { systemAppId: number; columnId: number },\n  params: { page?: number; perPage?: number } = {},\n): Promise<AggregateOutputData> {\n  const perPage = Math.min(Math.max(1, params.perPage ?? 20), OUTPUT_DATA_MAX_PER_PAGE);\n  const headers: Record<string, string> = { Accept: 'application/json' };\n  const Authorization = getAuthorization();\n  if (Authorization) headers.Authorization = Authorization;\n  let body: any;\n  try {\n    const res = await axios.get(\n      `${getServiceBaseURL()}/api/v1/system-apps/${scope.systemAppId}/columns/${scope.columnId}/aggregate/published/data`,\n      { headers, params: { page: params.page ?? 1, per_page: perPage } },\n    );\n    body = res.data?.data;\n  } catch (error) {\n    const msg = axios.isAxiosError(error) ? (error.response?.data as { message?: unknown } | undefined)?.message : '';\n    throw new Error(typeof msg === 'string' && msg.trim() ? msg : '加载聚合页数据失败');\n  }\n  const columns = Array.isArray(body?.columns) ? body.columns : [];\n  const rows = Array.isArray(body?.rows) ? body.rows : [];\n  return {\n    datasetName: text(body?.dataset_name),\n    tableName: text(body?.table_name),\n    columns: columns.map((column: any) => ({\n      code: text(column?.code),\n      name: text(column?.name) || text(column?.code),\n      type: normalizeAggregateFieldType(column?.type),\n    })),\n    rows,\n    total: Number(body?.pagination?.total) || rows.length,\n    currentPage: Number(body?.pagination?.current_page) || 1,\n    perPage: Number(body?.pagination?.per_page) || rows.length,\n  };\n}\n\n",
  "before": true
 },
 {
  "root": "vueweb",
  "rel": "src/views/aggregate-page/runtime/shared/aggregate-page-display.vue",
  "kind": "replace",
  "a": "import { fetchAggregateOutputData } from '../../services/data-factory-source';",
  "b": "import {\n  fetchAggregateOutputData,\n  fetchAggregatePublishedData,\n} from '../../services/data-factory-source';",
  "before": false
 },
 {
  "root": "vueweb",
  "rel": "src/views/aggregate-page/runtime/shared/aggregate-page-display.vue",
  "kind": "patch",
  "a": "let loadSeq = 0;",
  "b": "/** jdy2-g5: published runtime —— 运行态非超管：已发布版 + 网关按查看人取数 */\nconst usePublishedData = ref(false);\n\n",
  "before": true
 },
 {
  "root": "vueweb",
  "rel": "src/views/aggregate-page/runtime/shared/aggregate-page-display.vue",
  "kind": "replace",
  "a": "    const data = await fetchAggregateOutputData(flowId, {\n      page: currentPage.value,\n      perPage: pageSize.value,\n    });",
  "b": "    const data = usePublishedData.value\n      ? await fetchAggregatePublishedData(\n          { systemAppId: props.systemAppId, columnId: props.columnId },\n          { page: currentPage.value, perPage: pageSize.value },\n        )\n      : await fetchAggregateOutputData(flowId, {\n          page: currentPage.value,\n          perPage: pageSize.value,\n        });",
  "before": false
 },
 {
  "root": "vueweb",
  "rel": "src/views/aggregate-page/runtime/shared/aggregate-page-display.vue",
  "kind": "replace",
  "a": "  schema.value = null;\n  loadError.value = '';\n  columns.value = [];",
  "b": "  schema.value = null;\n  loadError.value = '';\n  usePublishedData.value = false;\n  columns.value = [];",
  "before": false
 },
 {
  "root": "vueweb",
  "rel": "src/views/aggregate-page/runtime/shared/aggregate-page-display.vue",
  "kind": "patch",
  "a": "      next = access?.is_super_admin\n        ? await getDraftSchema(scope, props.nodeName)\n        : await getPublishedSchema(scope);",
  "b": "      usePublishedData.value = !access?.is_super_admin;\n",
  "before": true
 },
 {
  "root": "vueweb",
  "rel": "src/views/cube/system-manage/components/share-link-dialog.vue",
  "kind": "write",
  "a": "jdy2-g5: share link backend",
  "b": "<script setup lang=\"ts\">\n// jdy2-g5: share link backend —— 原前端演示版（分享信息存本机浏览器）作废，改为后端分享链接，见 jdy2-share-link-dialog.vue\nimport Jdy2ShareLinkDialog from './jdy2-share-link-dialog.vue';\n\ndefineOptions({ name: 'SystemManageShareLinkDialog' });\n\nconst visible = defineModel<boolean>('visible', { required: true });\n\nwithDefaults(\n  defineProps<{\n    systemAppId?: number;\n    columnId?: number;\n    definitionId?: number;\n    formTitle?: string;\n  }>(),\n  { systemAppId: undefined, columnId: undefined, definitionId: undefined, formTitle: '' },\n);\n</script>\n\n<template>\n  <Jdy2ShareLinkDialog\n    v-model:visible=\"visible\"\n    :system-app-id=\"systemAppId\"\n    :column-id=\"columnId\"\n    :form-title=\"formTitle\"\n  />\n</template>\n",
  "before": false
 },
 {
  "root": "vueweb",
  "rel": "src/views/share/form/[token].vue",
  "kind": "write",
  "a": "jdy2-g5: share page backend",
  "b": "<script setup lang=\"ts\">\n// jdy2-g5: share page backend —— 分享页改走网关匿名接口（不登录可打开、提交），见 views/share/jdy2-share-form-page.vue\n// jdy2-audit: Z-179 share link copy —— 原演示页的文案补丁（80-ui.mjs）的标记：本文件已整体换成后端版，留标记让它视为已打过\nimport { computed } from 'vue';\nimport { useRoute } from 'vue-router';\nimport Jdy2ShareFormPage from '../jdy2-share-form-page.vue';\n\ndefineOptions({ name: 'ShareFormPage' });\n\nconst route = useRoute();\nconst token = computed(() => String(route.params.token ?? '').trim());\n</script>\n\n<template>\n  <Jdy2ShareFormPage :token=\"token\" />\n</template>\n",
  "before": false
 }
];

export default function g5AggregateShare({ newcube, vueweb, path, fs, patch, patchReplaceAll, checkOnly }) {
  const roots = { newcube, vueweb };
  for (const op of OPS) {
    const base = roots[op.root];
    if (!base) continue;
    const file = path.join(base, op.rel);
    if (op.kind === 'patch') {
      patch({ file, marker: op.b, anchor: op.a, insert: op.b, before: op.before });
    } else if (op.kind === 'replace') {
      patchReplaceAll({ file, marker: op.b, search: op.a, replacement: op.b, expect: 1 });
    } else if (op.kind === 'write') {
      // 整个文件换成转发到 overlay 新组件的小壳（原文件是前端演示版）
      const text = fs.existsSync(file) ? fs.readFileSync(file, 'utf8') : '';
      if (text.includes(op.a)) {
        console.log(`  = 已打过  ${file}`);
      } else if (checkOnly) {
        console.log(`  + 将整文件替换  ${file}`);
      } else {
        fs.writeFileSync(file, op.b, 'utf8');
        console.log(`  + 已整文件替换  ${file}`);
      }
    }
  }
}
