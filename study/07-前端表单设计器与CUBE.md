# 07 · 前端低代码核心：表单设计器 / CUBE 运行时 / 栏目配置 / 打印 / 看板 / 聚合页 / 分享

> 负责范围：`views/form-designer`、`views/cube`、`views/basic-settings/cube-system`、`views/form-print`、`views/aggregate-page`、`views/dashboard-page`、`views/report-view`、`views/share`，以及 `service/api/{form-designer,form-publish,form-print,system-app,system-column,system-manage}.ts`。
>
> 代码基线：服务器工作副本（已叠 overlay），下文路径均相对 `vueweb/src/`。
> 读取位置：`/private/tmp/claude-501/s/409559626670/scratchpad/vueweb-src/src`；干净上游 `/Users/apple/Desktop/claude-project/low-code/upstream/vueweb`（git status 干净）。
> overlay（`low-code/overlay/vueweb/src`）在本范围内**只改了 `views/report-view/index.vue`**（上游没有这个文件，是 jdy2 新增的页面），其余都是上游原样。另外 `use-system-manage-page.ts` 末尾有两处 `// jdy2: export ...` 注释，说明工作副本里有过少量改动，改需求前先和上游 diff 一下。

---

## 1. 概述

### 1.1 业务模型

```
系统(system_apps, 又叫 CUBE 系统卡片)
 └─ 栏目树(system_columns, node_type = group | form | flow_form | aggregate | dashboard)
      ├─ group      分组（只做目录）
      ├─ form       普通表单 → 1 个表单定义(definition, schema 存 Mongo) → N 条实例(instance)
      ├─ flow_form  流程表单（UI 上 kind 仍是 form，formType='flow'，提交后走审批）
      ├─ aggregate  聚合页（数据工厂输出表 + 条件标色表格）
      └─ dashboard  仪表盘（60 列栅格 + 11 种组件）
 每个叶子栏目都有发布配置 (form_publish)：权限块 scopes[] = {data_scope, member_scope, iam_user_ids}
 表单栏目还挂打印模板 (print_templates，可以有多份，其中一份是默认)
```

### 1.2 两个入口（同一套 schema）

| 入口 | 路由 / 组件 | 用途 |
|---|---|---|
| **搭建端**：基础设置 → CUBE 系统 | `views/basic-settings/cube-system/index.vue`（同一路由里用 `subView` 在 `list / column / designer / print` 之间切换） | 系统增删改 → 栏目树 → 表单设计器 / 打印模板 / 发布配置 / 聚合页·仪表盘编辑器（后两者是独立路由 `aggregate-page_editor`、`dashboard-page_editor`） |
| **使用端**：CUBE | `views/cube/system-manage/index.vue`（路由 `cube_system-manage?systemId=`，multiTab） | 左侧是可见栏目树；右侧按叶子类型分发：表单 → `DataManagePage` 或 `CreateOnlyPage`；聚合页 → `AggregatePageRuntime`；仪表盘 → `DashboardPageRuntime` |
| 独立设计器路由 | `form-designer`（meta `requiresFormDesignerMaintain`） | 路由守卫 `router/guard/route.ts:88` 会调 `GET /api/v1/form-designer/maintain-access`，结果不是 `edit` 就跳 403 |
| 分享填报 | `/share/form/:token`（`views/share/form/[token].vue`） | Demo 级，token 只存在 localStorage，见 §7.4 |

### 1.3 分层（表单链路）

```
设计器 DesignerState(树形 FieldSchema[])
   │ buildSchemaFromState()  ← 拍平、给字段发 code、记水位线
   ▼
FormSchema { formSchema, fieldSchema: PersistedFieldSchema[] (扁平, parentId/order), runtimeState }
   │ POST /api/v1/forms/designer/definitions  (system_id + column_id + form_key)
   ▼
后端 forms-service（MySQL 存定义索引，Mongo 存 schema 和实例；X-System-Id 用来隔离应用表）
   │ GET /api/v1/forms/designer/definitions?system_id&column_id
   ▼
FormRuntime (inflateFields → 树) —— model 的键用 field.id
   │ Cube 适配层 form-runtime-adapter / dialog-values / instance.ts  (field.id ⇄ code)
   ▼
POST/PATCH /api/v1/forms/instances  { root_values{code:val}, subform_values{subformFieldId:[{code:val}]} }
```

---

## 2. 表单 Schema 数据结构

定义文件：`views/form-designer/types/schema.ts`（全文 191 行）。

### 2.1 顶层 `FormSchema`（types/schema.ts:125）

```ts
interface FormSchema {
  formSchema: FormSchemaConfig;          // 表单级配置
  fieldSchema: PersistedFieldSchema[];   // 扁平字段列表（持久化形态）
  runtimeState: { selectedFieldId: string|null; visibleFieldCount: number }; // 设计器状态，也一起落库
}
interface FormSchemaConfig {             // :38
  title: string;
  layoutMode: 'single'|'double'|'triple'|'quad';   // 1/2/3/4 列，默认 triple
  hiddenFieldPolicy: string;             // 默认 'recompute_on_hidden'（目前只存不用）
  frontendCache: boolean;
  buttonConfig: { submit: boolean; draft: boolean };   // 运行时显示哪些按钮
  externalStyle: string; frontendEvents: string;       // 预留，默认 'default'
  fieldCodeSeq?: number;                 // 字段 code 发号水位线，只增不减
}
```

### 2.2 字段：设计器形态 `FieldSchema`（树）与持久化形态 `PersistedFieldSchema`（扁平）

| 属性 | 说明 |
|---|---|
| `id` | `field_${Date.now()}_${rand5}`（`newFieldId()`，types/schema.ts:189）。**运行时 model 的键用它** |
| `code` | **数据存储键**，形如 `field_N`。保存时由 `createFieldCodeAllocator`（utils/schema-state.ts:349）给还没有 code 的字段发号，已有的 code 永远不变，`fieldCodeSeq` 是水位线。实例的 `root_values` 用它做键 |
| `parentId` / `order` | 只在持久化形态里有：子表的列、标签页里的字段，`parentId` 指向容器的 id；`order` 是全局先序序号 |
| `tabId` | 字段在 tabs 容器里属于哪个标签页（取 `specialSettings.tabs[].id`） |
| `type` / `typeLabel` | 见 2.3 |
| `layoutSpan` / `effectiveSpan` / `layoutSpanCustomized` | `'1/4'|'1/3'|'1/2'|'2/3'|'3/4'|'full'`。没有手动改过宽度（customized=false）时，宽度跟着 `layoutMode` 走（`modules/runtime/utils/grid-span.ts:31`）。`tabs/subform/divider` 固定 full |
| `required` / `readonly` / `visible` / `description` | 基础属性 |
| `subformWidth` | 作为子表列时的宽度：`half|standard|double` |
| `specialSettings` | **按类型不同的私有配置**（见 2.4），读取时会和 `STATIC_DEFAULTS` 合并补齐 |
| `placeholder` / `maxLength` | 从 specialSettings 冗余抄一份出来（后端/打印取用方便） |
| `relationConfig` | 关联属性（按单选值控制显隐）：`{enabled, sourceFieldId, sourceFieldKey, value}` |

兼容性映射（`schema-state.ts:255`）：`relation_data → query`、`relation_subtable → subform`；更早的 `widgetList` 格式由 `services/designer-api.ts:51 asFormSchema` 转换（只认 input/textarea/number/select/date/switch 这几种）。

### 2.3 字段类型全集（22 种，`FieldType`，types/schema.ts:3；目录 `FIELD_CATALOG` :143）

| 分组 | type | 中文 | 默认宽度 | 运行时控件 | 实例值形态（`runtime/instance.ts:97 DIALOG_VALUE_NORMALIZERS`） |
|---|---|---|---|---|---|
| 常用 | `input_text` | 单行文本 | 1/3 | text-control | string |
| | `textarea` | 多行文本 | full | textarea-control | string |
| | `number` | 数字 | 1/3 | number-control | number（`toStoredNumber`） |
| | `date_time` | 日期时间 | 1/3 | date-time-control | string（按 format） |
| | `date_range` | 日期范围 | 1/2 | date-range-control | `[start,end]` |
| | `radio` | 单选按钮组 | 1/3 | radio-control | string（选项值） |
| | `checkbox` | 复选框组 | 1/3 | checkbox-control | string[] |
| | `select` | 下拉框 | 1/3 | select-control | string |
| | `multi_select` | 下拉复选框 | 1/3 | multi-select-control | string[] |
| 组织架构 | `member_picker` / `member_multi` | 成员单选/多选 | 1/3 | member-control | MemberRef / MemberRef[] |
| | `department_picker` / `department_multi` | 部门单选/多选 | 1/3 | department-control | DeptRef / DeptRef[] |
| 高级 | `subform` | 子表单（容器） | full | runtime-container | 不进 root_values，进 `subform_values[subform.id]` |
| | `select_data` | 选择数据（关联其他表单的记录） | 1/3 | select-data-control | `{mongoInstanceId, indexId, definitionId, displaySnapshot}`（单个或数组） |
| | `query` | 查询（只读展示关联表数据） | full | query-control | 不提交 |
| | `attachment` / `image_upload` | 附件 / 图片 | 1/3 | attachment / image-upload-control | `[{id,name,size,type,uid,url}]`（blob: 地址不落库） |
| | `rich_text` | 富文本 | full | rich-text-control（OSS 上传） | HTML string |
| | `divider` | 分割线 | full | divider-control | 不提交 |
| | `serial_number` | 流水号（**每个表单只能有一个**，`utils/field-placement-rules.ts:5`） | 1/3 | serial-number-control | 后端生成 |
| | `tabs` | 多标签页（容器） | full | runtime-container | 不提交，下钻提交子字段 |

> 注意：`runtimeRegistry`（`modules/runtime/runtime-registry.ts:30`）里只登记了 20 个叶子控件；`subform` 和 `tabs` 由 `runtime-container.vue` 处理。

### 2.4 `specialSettings` 默认值（utils/schema-state.ts:31 `STATIC_DEFAULTS`）

- 文本/数字/日期/选项类都带「默认值 & 公式」这组键：`defaultMode('none'|'custom'|'linkage'|'formula')`、`defaultValue`、`defaultLinkage`、`defaultFormulaText`；另外可能有 `formulaText` + `formulaMode`（老的「计算公式」）。
- `number`：`precision, numberFormat('number'|'percent'), keepDecimalDigits, showThousandsSeparator`
- `date_time`：`format('YYYY-MM-DD'…), allowWeekdaysOnly, enableMinTime, enableMaxTime, defaultCurrentTime`
- 选项类：`options:[{label,color,value?}], enableOptionColor, direction('vertical'), sourceMode('custom')`
- `attachment`：`maxCount 9, maxSizeMB 20, allowedTypes`；`image_upload`：`maxSizeMB 10, displayMode 'card', enableImageRecognition`
- `subform`：`addable, deletable, addButtonText, emptyText`（Cube 还会读 `defaultRows/minRows/maxRows`）
- `select_data` / `query`：`sourceFormName, formDisplayFields, formDisplayFieldIds, filterMatchMode('all'|'any'), filters[], mappingRules[], sortField, sortOrder, allowCreateSourceData, quickFilter`，另外运行时还要读 `sourceSystemId/sourceColumnId/sourceDefinitionId`（由 prop-selectdata-special.vue 写入）
- `tabs`：`tabs:[{id,label}], activeTabId, enableCustomColor, customColor`
- 成员：`scope('all_members'|…), allowSelf, relatedDepartmentFieldId, customScopeMembers, defaultCurrentAccount`；部门：`scope, allowSelectParent, defaultCurrentDepartment, maxCount`
- `serial_number`：`rules:[{id,type:'counter',digits:5,fixedDigits,resetCycle:'none',initialValue:1}, …]`（规则还可以是日期段、固定字符等，见 prop-serial-special.vue）
- `divider`：`styleType 'jd-line-01', lineColor, titleColor, align, marginTop, marginBottom`

### 2.5 示例 JSON（一份持久化的 schema）

```json
{
  "formSchema": {
    "title": "设备巡检单", "layoutMode": "triple", "hiddenFieldPolicy": "recompute_on_hidden",
    "frontendCache": false, "buttonConfig": { "submit": true, "draft": true },
    "externalStyle": "default", "frontendEvents": "default", "fieldCodeSeq": 6
  },
  "fieldSchema": [
    { "id": "field_1733_ab12c", "parentId": null, "order": 1, "code": "field_1", "label": "设备名称",
      "type": "input_text", "typeLabel": "单行文本", "layoutSpan": "1/3", "effectiveSpan": "1/3",
      "layoutSpanCustomized": false, "required": true, "readonly": false, "visible": true,
      "description": "", "subformWidth": "standard", "tabId": null,
      "specialSettings": { "placeholder": "请输入", "maxLength": 50, "defaultMode": "custom", "defaultValue": "",
                           "defaultLinkage": null, "defaultFormulaText": "", "formulaText": "", "formulaMode": "auto" },
      "placeholder": "请输入", "maxLength": 50 },
    { "id": "field_1733_cd34e", "parentId": null, "order": 2, "code": "field_2", "label": "巡检结果",
      "type": "radio", "layoutSpan": "1/3", "effectiveSpan": "1/3", "required": true, "readonly": false,
      "visible": true, "tabId": null, "subformWidth": "standard", "description": "",
      "specialSettings": { "direction": "vertical", "enableOptionColor": true,
        "options": [ { "label": "正常", "value": "正常", "color": "#22c55e" }, { "label": "异常", "value": "异常", "color": "#ef4444" } ],
        "defaultMode": "custom", "defaultValue": "正常" } },
    { "id": "field_1733_ef56g", "parentId": null, "order": 3, "code": "field_3", "label": "异常说明",
      "type": "textarea", "layoutSpan": "full", "effectiveSpan": "full", "required": false, "visible": true,
      "specialSettings": { "rows": 4 },
      "relationConfig": { "enabled": true, "sourceFieldId": "field_1733_cd34e", "sourceFieldKey": "field_1733_cd34e", "value": "异常" } },
    { "id": "field_1733_sub01", "parentId": null, "order": 4, "code": "field_4", "label": "更换配件",
      "type": "subform", "layoutSpan": "full", "effectiveSpan": "full",
      "specialSettings": { "addable": true, "deletable": true, "addButtonText": "新增一行" } },
    { "id": "field_1733_sub02", "parentId": "field_1733_sub01", "order": 5, "code": "field_5", "label": "配件名",
      "type": "input_text", "subformWidth": "standard", "specialSettings": { "maxLength": 50 } },
    { "id": "field_1733_sub03", "parentId": "field_1733_sub01", "order": 6, "code": "field_6", "label": "数量",
      "type": "number", "subformWidth": "half", "specialSettings": { "precision": 0, "numberFormat": "number" } }
  ],
  "runtimeState": { "selectedFieldId": null, "visibleFieldCount": 6 }
}
```

对应的实例提交 payload（`POST /api/v1/forms/instances`）：

```json
{ "system_id": 3, "column_id": 17, "definition_id": 42, "submit_mode": "submit",
  "root_values": { "field_1": "1号泵", "field_2": "异常", "field_3": "轴承异响" },
  "subform_values": { "field_1733_sub01": [ { "field_5": "轴承", "field_6": 2 } ] } }
```

> ⚠ 键名不统一：`root_values` 用 **code** 做键，`subform_values` 外层用**子表字段的 id**（`instance.ts:150 appendSubformPayload` 里取 `schemaFieldId`），内层又用 code。改后端或打印的时候要留意这一点。

### 2.6 布局

- 根区：FormRuntime 是唯一的 **12 列 grid**；span 映射在 `modules/runtime/utils/grid-span.ts`（`resolveLayoutCols`:22，`applyRootFieldLayout`:31）。
- `tabs`：子字段的 `parentId=tabs.id`、`tabId=标签页 id`，每个标签页内部再按 12 列排。
- `subform`：子字段 `parentId=subform.id`，渲染成表格，列宽看 `subformWidth`（`utils/subform-column-width.ts`）。子表里不能再嵌子表（Cube 的 walker 会把这种列标成 `subformCellUnsupported`）。

### 2.7 校验

- **设计期保存前**（`index.vue:395 readSaveTarget`，按顺序）：文本默认值超长 → 公式循环引用/引用失效（`utils/field-dependencies.ts`）→ 标签页名非法 → 标题超长（`FIELD_TITLE_MAX_LENGTH`）→ 标题为空或同层重名 → 选项为空或重复 → 成员/部门自定义范围为空 → 缺 formId/system_id/column_id。
- **运行时**（`modules/runtime/utils/validate-runtime.ts`）：必填（富文本按「语义为空」判断）、文本长度、子表行内必填、严格日期输入（`strict-date-input-guard.ts`）、上传未完成。关联隐藏的字段跳过；`divider/query/serial_number` 跳过。
- **没有**正则、min/max、自定义校验规则。

### 2.8 联动 / 公式 / 默认值（这里有三套机制，容易混）

| 机制 | 存在哪里 | 执行位置 | 说明 |
|---|---|---|---|
| **计算公式**（老） | `specialSettings.formulaText / formulaMode` | `features/formula-editor/runtime`（自写表达式解析器 `formula-evaluator.ts`，引用写法是 `{字段名}`） | 设置后字段变只读（`types.ts:65 resolveRuntimeFieldReadonly`）；支持的类型在 `property-registry.ts:85 FORMULA_CAPABLE_TYPES` |
| **默认值-自定义** | `defaultMode='custom'` + `defaultValue` | `utils/default-value-utils.ts` | 新增时写一次初值 |
| **默认值-公式** | `defaultMode='formula'` + `defaultFormulaText` | `utils/default-value-formula-runtime.ts`（函数目录在 `default-value-formula-catalog.ts`：NOW/TODAY 等时间函数加通用函数） | 依赖变化时重算；子表行内也算 |
| **默认值-数据联动** | `defaultMode='linkage'` + `defaultLinkage: {sourceSystemId, sourceColumnId, sourceDefinitionId, filters[], filterMatchMode, sourceFieldId, sourceDisplayPath}` | `utils/default-value-runtime-utils.ts applyDefaultLinkagesToRuntimeModel`（会去请求源表单实例） | `form-runtime.vue:226`：带防抖 + 依赖签名，签名没变就不重新请求 |
| **关联属性（显隐）** | `relationConfig` | `utils/relation-attribute-utils.ts` | 只支持「单选字段 = 某个值」时显示；被隐藏的字段不提交（`resolveRelationHiddenFieldIds`） |
| **选择数据回填** | `select_data.specialSettings.mappingRules` | `utils/select-data-runtime-utils.ts:1306 applySelectDataFillRules` | 选中源记录后，把源字段的值填到本表字段（子表里只填当前行） |

---

## 3. 设计器（`views/form-designer`）

### 3.1 文件地图

| 区域 | 文件 |
|---|---|
| 页面编排 | `index.vue`（842 行：保存校验、重命名、预览、AI 面板、整份 schema 复制/粘贴） |
| 状态 | `composables/use-designer-state.ts`（`schemaSnapshot = buildSchemaFromState(state)`:51；`hasUnsavedChanges`:68；`appendFromPalette`:97；`onRootCanvasAdd`:109） |
| 生命周期 | `composables/use-designer-lifecycle.ts`（加载 schema、beforeunload 提示） |
| 保存门 | `composables/designer-save-gate.ts`（栏目名重命名和保存串行，避免并发） |
| 组件库 | `modules/palette/palette-config.ts`（三组：常用/组织架构/高级）、`modules/palette/items/*.vue` + `items/index.ts`（每种类型一个图标卡片） |
| 画布 | `components/designer-canvas-shell.vue`（`vue-draggable-plus`，group=`form-widgets`）、`modules/canvas/designer-canvas-field.vue`（2257 行，**每种类型在画布上的预览外观**，按 `field.type` 分支写） + 成员/部门/选择数据/查询各有专门的 view |
| 属性面板 | `modules/properties/property-registry.ts`（类型 → 基础属性 + 专属编辑器）、`panels/component-properties-panel.vue`（字段）、`panels/form-properties-panel.vue`（表单级：标题、布局、按钮）、`specific/prop-*-special.vue`（各类型专属，其中 `prop-selectdata-special.vue` 有 2818 行） |
| 默认值/公式弹窗 | `specific/prop-default-value.vue`、`default-value-formula-dialog.vue`、`default-value-linkage-dialog.vue`；计算公式用的是 `features/formula-editor/components/formula-settings-dialog.vue` |
| 预览 | `modules/preview/preview-drawer.vue` → `FormRuntime mode="preview"` |
| AI 建表 | `components/designer-ai-panel.vue`（3161 行）、`ai-form/*`（DSL → schema、模板匹配）、`utils/ai-*`（输出适配、校验、按 patch 应用）、`services/llm-customer-service.ts`（`/api/v1/agents/form_designer/chat`）、`services/ai-form-template-service.ts`（`/api/form-templates`） |

### 3.2 保存与发布流程

1. 进入：搭建端栏目树点表单叶子 → `cube-system/index.vue openFormDesigner` 传入 `{mode, formId(=栏目节点 id，也就是 form_key), formName, columnId, parentId(=系统 id)}`。
2. 加载：`services/designer-api.ts:150 loadDesignerSchema` → `GET /api/v1/forms/designer/definitions?system_id&column_id`；返回 404/422 时用空白模板。
3. 编辑：状态是树形 `FieldSchema[]`；整份 schema 的文本快照用来判断 dirty。
4. **保存**（`index.vue:466 saveDraftOnce`）：校验 → 如果标题改了，先 `PUT …/columns/{id}/name`（表单标题就是栏目名，两边同步）→ `POST /api/v1/forms/designer/definitions {schema, form_key, system_id, column_id}` → 返回 `{id, mongo_object_id, version, push_task_stop}` → 退出设计器。
5. **「发布」不在设计器里**：表单定义一保存，CUBE 运行时（总是取最新定义）**马上生效**，没有草稿/发布两个版本。栏目上的「发布配置」管的是**谁能访问、能看到哪些数据**（§6.3），不是 schema 的版本。
   - 仪表盘/聚合页不一样：编辑器保存的是草稿（`POST …/dashboard/definition`），运行时只有超级管理员能看草稿，其他人只看 `…/dashboard/published`（由发布配置钉住某个 definition）。

### 3.3 设计期的约束规则

- 单例：`serial_number` 每个表单最多一个（`utils/field-placement-rules.ts`）。
- code 不能复用：删掉字段后再新增，也会继续往后发号，避免新字段接管老数据（`schema-state.ts:335-386`）。
- 子表里改了公式引用的名字，会同步改写引用（`utils/subform-formula-ref-rename.ts`）。
- 选择数据的数据源列表：`GET /api/v1/forms/designer/data-sources?system_id&category=form&exclude_column_id`；可选显示字段（含子表层级）：`GET …/data-sources/display-fields`。

---

## 4. 运行时（`modules/runtime`）

契约文档：`modules/runtime/README.md`（标着「Phase 1 冻结版」，**但已经过时**：现在 FormRuntime 有 `emit('action')`，也执行 linkage 默认值，子表的必填和公式也做了，和 README 里写的「Phase 2 才做」对不上）。

```vue
<FormRuntime ref="r" v-model="model" :schema="schema" mode="create|edit|view|preview" :scope="{systemId,columnId,formId,instanceId}" @action="..."/>
```

- `form-runtime.vue:56` props；`:94` emit `action {type:'submit'|'draft', validation}`；`:460` expose `validate / validateUploads / confirmUnfinishedRichTextUpload …`。
- 渲染链：`FormRuntime → runtime-renderer.vue（区分 field/widget/container）→ runtime-field.vue（查 runtimeRegistry、算只读/禁用）→ controls/*`；容器用 `runtime-container.vue`（789 行，tabs 和子表的增删行）。
- **model 用 `field.id` 做键**；子表是 `model[subform.id] = Row[]`，行内 `row[child.id]`，另外有行身份标记（`utils/subform-row-identity.ts`）。
- 模式：`create` 会初始化默认值；`edit` 不覆盖已有值，只对新增的子表行算默认公式；`view` 全部只读；`preview` 按 create 的方式渲染但不保存。
- 默认值初始化顺序：`initRuntimeDefaults`（:303）→ 自定义默认值 → 默认公式 → linkage（异步）→ 订阅 model 变化后防抖重算（:293）。
- 关联隐藏的值会被清掉（`pruneHiddenRelationValues`:377）。
- **FormRuntime 本身不提交**，提交由接入方负责（Cube RowDialog、create-only、share、栏目预览）。

---

## 5. 数据管理（`views/cube/system-manage`）

### 5.1 结构

| 文件 | 职责 |
|---|---|
| `index.vue` | provide `useSystemManagePage()`；按叶子类型分发（表单 / 聚合页 / 仪表盘 / 无权限） |
| `components/sidebar.vue` | 栏目树（`GET …/columns/visible-tree`，按发布权限过滤过的） |
| `service/use-system-manage-page.ts`（2179 行，**巨型 composable**） | 列表状态、列设置、高级搜索、视图页签、排序、行弹窗、审批列、批量删除/打印、mock 模式 |
| `service/use-system-manage-api-data.ts` | 加载栏目树、表单上下文（定义 + effective-access 并发请求）、实例增删改查、子表行分页 |
| `service/instance-query-params.ts:177 buildInstanceQueryParams` | 列表筛选状态 → `POST /instances/query` 的入参 |
| `service/resolve-effective-access.ts` | data_scope → 运行模式 |
| `pages/data-manage/{index,table(3784 行),dialog,components/search-bar,advanced-search}.vue` | 列表页 |
| `pages/create-only/index.vue` | 只能新增（add_only 权限） |
| `runtime/form-runtime-adapter.ts` | Cube 的键（`code||name||id`）⇄ FormRuntime 的键（id） |
| `runtime/field-schema-walker.ts` | 扁平 schema → 弹窗用的字段树（tabs/子表） |
| `runtime/dialog-values.ts` | 生成空 model、表格行与弹窗 model 互转 |
| `runtime/instance.ts` | 提交 payload（`buildInstanceCreatePayloadFromSchema`:261 / `Edit`:280）、`mapInstanceItemToRow`:369、`mapDetailToDialogModel`:464 |
| `runtime/mock-persist.ts`、`buildMockRows` | **栏目还没保存过定义时（apiMode=false）显示 200 条假数据** |

### 5.2 运行模式（README）

`GET …/columns/{cid}/publish/effective-access` → `{data_scope, can_create, can_read, can_mutate, is_super_admin, created_by_user_ids}`：
- `add_only` → `create-only` 页面
- `manage_own/manage_dept/manage_all` → `data-manage` 列表，**数据范围由后端强制过滤**
- 请求失败 → 退回 data-manage

### 5.3 列表查询

`reloadInstanceList`（use-system-manage-page.ts:818）→ `queryFormInstances`：

```json
POST /api/v1/forms/instances/query
{ "system_id":3, "column_id":17, "definition_id":42, "page":1, "per_page":20,
  "with_subform_counts":true, "with_status_counts":true,
  "status":"submitted",                         // 视图页签 all/submitted/draft
  "sort_field":"field_2", "sort_order":"desc",
  "keyword":"泵", "keyword_field_ids":["field_1","field_3"],
  "filters":[{"fieldId":"field_2","operator":"contains","value":["异常"]},
             {"fieldId":"field_7","operator":"range","value":["2026-01-01","2026-01-31"]}],
  "filter_match_mode":"all",
  "field_types":{"field_2":"radio","field_7":"date_time"} }
```

- 高级搜索控件 → 算子：input/date/select 用 `contains`，multiselect 用 `contains_any`，daterange 用 `range`；数字按百分比显示的文本匹配用 `match_target:'display'`。
- 子表列只显示「N 行」，点开后用 `GET /instances/subform-lines` 分页加载。
- 审批列：`fetchApprovalStatesByForms`、`fetchMyInitiatedInstances`（流程表单才有）。

### 5.4 新增/编辑/删除

- 打开弹窗：`openCreateRowDialog`:1110 / `openRowDialogByMode`:1213（编辑先拉 `GET /instances/detail`）。
- 提交：`persistRowDialog`:1504 → 校验（通过 FormRuntime bridge）→ `persistRowDialogViaApi`:1431 → `POST /instances` 或 `PATCH /instances`（带 `expected_updated_at` 做**乐观锁**）→ 响应里的 `approval` 不为空就提示「已发起审批」。
- 只读字段默认不提交，例外是：新增时配了默认值的只读字段、公式字段、只读的组织默认值（`instance.ts:180 isSkippedReadonlyField`）。
- 删除：`DELETE /instances`（单条/批量）；子表行另有 `POST/PATCH/DELETE /instances/subform-lines`。

### 5.5 导入 / 导出

**数据管理里没有 Excel 导入导出**（整个 cube 目录搜不到 xlsx/导入/导出）。现有的只有：批量打印（走打印模板，`exportBatchPdf`）。Excel 导入能力在 `basic-settings/data-factory/components/FileImportDrawer.vue`（数据工厂），和表单实例没有关系。要做导入导出需要新开发（前端加按钮，后端加接口）。

---

## 6. 栏目 / 系统配置（`views/basic-settings/cube-system`）

### 6.1 系统

- `system-config/list.vue`、`dialog.vue`；service 走 `service/mock/system-config.ts`（**名字叫 mock，实际是包了一层真实 API**，调的是 `/api/v1/system-apps`）。
- 接口：`GET/POST /system-apps`、`GET/PUT/DELETE /system-apps/{id}`（栏目不为空时不能删）、`GET /system-apps/accessible`（CUBE 可见）、`GET /system-apps/designable`（设计器可搭建，build_scope）、`GET/PUT /system-apps/{id}/access-members`。系统数量超配额时有专门的错误码判断 `isCubeSystemQuotaExceededError`。

### 6.2 栏目树（`column-config/tree.vue`，790 行）

- `GET …/columns/tree`（搭建端，全量）和 `…/columns/visible-tree`（使用端，按权限过滤）。
- 新建：`POST …/columns {node_type, parent_id, name, client_node_id}`，菜单有 新分组 / 新表单 / 新流程表单 / 新聚合页 / 新仪表盘。
- 重命名 `PUT …/{id}/name {name, version}`；移动 `PUT …/{id}/move {parent_id, prev_id, next_id, version}`（拖拽，只有 group 能当放入目标）；删除 `DELETE …/{id}`（软删）；恢复 `POST …/{id}/restore`。所有写操作都带 `version` 做**乐观锁**。旧的 `/api/v1/columns/{id}/…` 路径作为回退。
- 叶子操作：表单 → 设计器 / 打印模板 / 发布；聚合页、仪表盘 → `router.push('aggregate-page_editor'|'dashboard-page_editor', {systemAppId, columnId, …})`。
- `column-config/preview.vue`：选中表单后右侧用 `FormRuntime mode=preview` 预览。

### 6.3 发布配置 / 权限（`column-config/publish-form/`）

- `index.vue`（744 行）：左侧导航分「内部发布」和「公开链接」。
- 内部发布：多个权限块 `scopes[] = {name, data_scope, member_scope('all'|'custom'), iam_user_ids[], sort_order}`；data_scope 可选：`add_only` 仅添加 / `manage_own` 本人 / `manage_dept` 本部门 / `manage_all` 全部（`index.vue:32`）。聚合页和仪表盘只有「查看」一项（=manage_all）。
- 接口：`GET/PUT /system-apps/{sid}/columns/{cid}/publish {definition_id, form_key, scopes}`（仪表盘发布前先用 `fetchLatestDefinitionId` 取最新草稿 id 钉住）。
- 成员候选：`comm/member-panel.vue` + 系统的 access-members。
- **公开链接（`public-link.vue`）只是 UI**：开关、密码、有效期都只存在组件的 `reactive` 里，**不会持久化**；生成的地址 `${origin}/form/${nodeId}`（:68）在路由里没有对应页面。

---

## 7. 打印 / 看板 / 聚合页 / 分享 / report-view

### 7.1 打印模板（`views/form-print`，约 4.2 万行，是范围里最大的模块）

- 入口：搭建端栏目树 → `cube-system/index.vue openFormPrint` → `form-print/index.vue`（加载表单定义 + 最近 1 条实例用来预览）→ `editor/index.vue`（2279 行）。另有独立路由 `form-print_editor`。
- **模板模型（类 Excel 网格）**：`PrintTemplateData`（`service/print-template-types.ts:12`）

```ts
{ cells: Cell[][]; rowHeights: number[]; colWidths: number[];
  merges: {r1,c1,r2,c2}[]; printOptions; paper; referenceBackground?; subformRegions?; repeatRows? }
Cell = { value: string; style: CellStyle; merge: {rows,cols}|{parent}|null;
         binding: FieldBinding|SystemBinding|FormulaBinding|QrCodeBinding|StaticImageBinding|null }
FieldBinding = { type:'field', fieldCode, fieldLabel, format?, recordIndex?, fieldType?, imageConfig?, subformFieldId? }
SubformRegionV2 = { id, mode:'single'|'multi', displayDirection:'row'|'column', showHeaders,
                    tables:[{subformFieldId, subformFieldCode, isPrimary, joinCondition?}],
                    cells, rowHeights, colWidths, merges, anchorRow, anchorCol, spanRows, spanCols,
                    dataRangeMode, dataRangeLimit, pageBreakMode, maxPerPage, … }
PrintOptions = { watermark*, heightMode:'dynamic'|'fixed', repeatHeader, printPurpose:'document'|'detail_label', qrStudio? }
PaperSettings = { type:'A4'|'A3'|'A5'|'B5'|'custom', orientation, margins, zoom, customWidth?, customHeight? }
```
  类型定义在 `editor/types/index.ts`（431 行）。
- 核心 composable：`use-sheet-state.ts`（3104 行）、`use-sheet-persist.ts`（保存）、`use-sheet-selection.ts`、`use-subform-region.ts`、`use-formula-engine.ts`、`use-print-data-resolver.ts`。
- 预览/出 PDF：`components/print-preview-dialog.vue`（3780 行，分页几何在 `utils/preview-page-geometry.ts`）；后端渲染接口 `POST /print-templates/{id}/export`（返回 html 或 pdf）、`/export-batch`（返回 blob，超时按条数动态放宽）。
- 接口（`service/print-template-remote.ts`）：`GET/POST /api/v1/print-templates`、`GET/PUT/DELETE /{id}`、`PATCH /{id}/default`；预设库 `GET /api/v1/print-template-presets[/id]`。请求头带 `X-System-Id`。
- **mock 回退**（`service/config.ts`、`print-template.ts:29`）：未登录 / `VITE_PRINT_USE_MOCK` / 开发环境远端失败时，改用 localStorage（`print-template-mock.ts`）。
- AI 排版：`use-print-template-ai.ts`、`ai-dashscope.ts`（开发环境会**从浏览器直接调用 DashScope**，key 取自 env 或 sessionStorage，生产环境禁用）、Coze 流式。
- 二维码：`service/qr-studio-print.ts`（对接 QRStudio，打印前签发 qrUrl）。
- `ptcf-converter.ts`：模板格式转换（老格式 / 外部格式）。

### 7.2 仪表盘（`views/dashboard-page`）

- Schema（`types/schema.ts:523`）：`{pageId, pageType:'dashboard', pageName, versionNo, layout:{type:'grid', columns:60, rowHeight, gap}, widgets: DashboardWidget[], globalSettings}`。
- Widget：`{widgetId, widgetType: text|clock|counter|metric|bar|line|pie|ranking|table|progress|filter, rendererKey, title, content?, position{x,y,w,h}, datasetId?, dataSource{sourceType:'form'|'aggregation'|'data_factory', sourceId, sourceName}, dataBinding{dimensions[], metrics[{aggregation: sum|avg|max|min|count|distinct_count|earliest|latest, calculation: none|ratio|mom|yoy}], filters[], filterMatchMode}, style}`。
- 组件库：`constants/widget-registry.ts`（11 种，默认尺寸按 60 列换算）；渲染全在 `components/widget-placeholder.vue`（6444 行），属性面板 `editor/components/property-panel.vue`（6678 行）。
- 取数：服务端聚合 `POST …/dashboard/runtime-query/{aggregate|table|field-distinct}`（编辑器用的是 `draft-*` 系列）；前端引擎 `services/dashboard-query-engine.ts` 负责数据集缓存、展开子表行、诊断绑定。数据源列表：表单走 `getFormDesignerDataSources/DisplayFields`，数据工厂走 `GET /system-apps/{sid}/dashboard/data-factory/flows[/id/fields]`。
- 定义：`GET/POST …/columns/{cid}/dashboard/definition`（草稿，每保存一次就 insert 一个新版本）、`GET …/dashboard/published`。
- 筛选器组件会联动其他组件（`utils/cascade-selection.ts`、`dashboard-filter-query.ts`），可以自动刷新（`chart-refresh.ts`）。

### 7.3 聚合页（`views/aggregate-page`）

- Schema（`types/schema.ts:118`）：`{pageType:'aggregate', pageName, versionNo, sourceType:'data_factory', source:{flowId, datasetName, tableName}, columns:[{code,name,type}], selectedFields:string[], colorRules:[{mode:'joint'|'independent', applyScope:'row'|'column', color, colorEnabled, conditions:[{field, fieldCode, operator, value}]}], tableDisplay:{density, align}}`。只存配置，不存数据快照。
- 数据：数据工厂的输出表（`services/data-factory-source.ts` 调 `fetchFlowOutputData`），条件标色在前端算（`utils/color-rules.ts`）。
- 定义：`GET/POST …/columns/{cid}/aggregate/definition`。
- ⚠ **`getPublishedSchema` 写死返回 `null`**（`services/aggregate-api.ts:173`）。CUBE 运行时对非超级管理员加载的是 published，所以**普通用户看到的聚合页永远是空的**。

### 7.4 分享（`views/share`）

- CUBE 列表上的「分享」按钮（`components/share-link-dialog.vue`）生成 `share-<时间戳>-<随机串>` 这样的 token，用 `saveFormShareMockEntry` 存进 **当前浏览器的 localStorage**（`share/form-share-mock-storage.ts`）。
- `/share/form/:token` 页面（`[token].vue:93`）从 localStorage 取出 `{systemId, columnId}` → 拉定义 → FormRuntime → `saveFormInstance`（**仍然要求登录的 Bearer**，未登录跳 login）。
- 结论：**换一台设备、换一个浏览器，链接都打不开**。没有后端 token、有效期、密码、匿名提交，README 也写明了是「Demo 阶段」。

### 7.5 report-view（jdy2 overlay 新增）

- `/report-view?id=<报告id>`：手机端的 AI 洞察报告页（报告 Word 页脚二维码指向这里）。页面里自己带登录流程（`/auth/companies` → `/auth/login` → `authStore.loginByToken`），然后 `fetchInsightReport` 渲染 structure。**和低代码表单没有关系**，只是放在我们组的范围里。

---

## 8. 接口对照表

基础前缀 `getServiceBaseURL()`。表单类接口都带 `Authorization: Bearer`；没有 token 时退回 `X-Company-Id / X-User-Id`（仅联调用）；带了 system_id 的再加 `X-System-Id`。

| 功能 | 方法 & 路径 | 前端函数（文件:行） |
|---|---|---|
| 设计器维护权限 | GET `/api/v1/form-designer/maintain-access` | form-designer.ts:133 |
| 保存表单定义 | POST `/api/v1/forms/designer/definitions` | form-designer.ts:161 `saveFormDefinition` |
| 读取表单定义 | GET `/api/v1/forms/designer/definitions?definition_id ｜ mongo_object_id ｜ system_id+column_id`（三选一） | :323 `getFormDefinitionSchema` |
| 选择数据：数据源列表 | GET `/api/v1/forms/designer/data-sources` | :209 |
| 选择数据：显示字段 | GET `/api/v1/forms/designer/data-sources/display-fields` | :264 |
| 新增实例 | POST `/api/v1/forms/instances` | :374 `saveFormInstance` |
| 实例分页（老接口） | GET `/api/v1/forms/instances` | :424 |
| 实例查询（筛选/排序/计数） | POST `/api/v1/forms/instances/query` | :507 `queryFormInstances` |
| 实例详情 | GET `/api/v1/forms/instances/detail` | :585 |
| 更新实例 | PATCH `/api/v1/forms/instances`（expected_updated_at） | :612 |
| 删除实例 | DELETE `/api/v1/forms/instances` | :632 |
| 子表行 分页/增/改/删 | GET/POST/PATCH/DELETE `/api/v1/forms/instances/subform-lines` | :549 / :662 / :691 / :712 |
| 系统应用增删改查 | GET/POST `/api/v1/system-apps`，GET/PUT/DELETE `/{id}` | system-app.ts:62-173 |
| 可见系统 / 可搭建系统 | GET `/system-apps/accessible`、`/system-apps/designable` | system-app.ts:111 / :119 |
| 系统访问成员 | GET/PUT `/system-apps/{id}/access-members` | system-app.ts:127 / :138 |
| 栏目树（全量 / 按权限） | GET `/system-apps/{sid}/columns/tree`、`/visible-tree` | system-column.ts:139 / :151 |
| 栏目列表 / 新建 | GET/POST `/system-apps/{sid}/columns` | :160 / :169 |
| 栏目 重命名/移动/删除/恢复 | PUT `…/{id}/name`、PUT `…/{id}/move`、DELETE `…/{id}`、POST `…/{id}/restore` | :197 / :213 / :232 / :251 |
| 发布配置 | GET/PUT `/system-apps/{sid}/columns/{cid}/publish` | form-publish.ts:77 / :108 |
| 当前用户有效权限 | GET `…/publish/effective-access` | form-publish.ts:93 |
| 打印模板增删改查 / 设默认 | GET/POST `/api/v1/print-templates`，GET/PUT/DELETE `/{id}`，PATCH `/{id}/default` | form-print/service/print-template-remote.ts:58-109 |
| 打印导出 | POST `/print-templates/{id}/export`、`/export-batch` | :112 / :150 |
| 打印预设 | GET `/api/v1/print-template-presets[/id]` | print-template-preset-remote.ts |
| 仪表盘定义（草稿/已发布） | GET/POST `…/columns/{cid}/dashboard/definition`，GET `…/dashboard/published` | dashboard-page/services/dashboard-api.ts:123-181 |
| 仪表盘取数 | POST `…/dashboard/runtime-query[/draft]-{aggregate,table,field-distinct,dataset}` | dashboard-runtime-query.ts、dashboard-form-query.ts |
| 仪表盘数据工厂源 | GET `/system-apps/{sid}/dashboard/data-factory/flows[/{id}/fields]` | dashboard-data-factory.ts |
| 聚合页定义 | GET/POST `…/columns/{cid}/aggregate/definition`（发布接口**还没有**） | aggregate-page/services/aggregate-api.ts:129/:148 |
| AI 建表对话 | POST `/api/v1/agents/form_designer/chat` | form-designer/services/llm-customer-service.ts |
| 表单模板 | `/api/form-templates` | ai-form-template-service.ts |
| （遗留）用户/菜单 | `/systemManage/*` | service/api/system-manage.ts——soybean 模板自带的，**和 CUBE 无关** |

---

## 9. 关键文件路径:行号速记

| 要找什么 | 位置 |
|---|---|
| 字段类型枚举 / 目录 / 默认 schema | `views/form-designer/types/schema.ts:3 / :143 / :172` |
| 各类型的 specialSettings 默认值 | `views/form-designer/utils/schema-state.ts:31`（流水号在 :237） |
| 树 ⇄ 扁平、code 发号 | `schema-state.ts:299 inflateFields`、`:349 createFieldCodeAllocator`、`:433 buildSchemaFromState` |
| 组件库分组 | `modules/palette/palette-config.ts:12` |
| 组件库卡片映射 | `modules/palette/items/index.ts` |
| 拖入新字段的初始化 | `modules/canvas/palette-clone.ts` |
| 画布外观分支 | `modules/canvas/designer-canvas-field.vue:900+` |
| 属性面板注册 | `modules/properties/property-registry.ts:105`；支持公式的类型 :85 |
| 保存校验 + 保存 | `views/form-designer/index.vue:395 readSaveTarget`、`:466 saveDraftOnce` |
| 加载 schema / 兼容老格式 | `services/designer-api.ts:150 / :51` |
| 运行时控件注册 | `modules/runtime/runtime-registry.ts:30` |
| 运行时只读规则 | `modules/runtime/types.ts:65` |
| 运行时默认值/联动 | `modules/runtime/form-runtime.vue:226 / :303` |
| 运行时必填校验 | `modules/runtime/utils/validate-runtime.ts` |
| 默认值支持的类型 / linkage 结构 | `utils/default-value-utils.ts:13 / :24` |
| Cube 值归一化（提交前） | `views/cube/system-manage/runtime/instance.ts:97 / :120` |
| Cube 列表加载 / 提交 | `service/use-system-manage-page.ts:818 / :1431 / :1504` |
| 筛选 → 服务端参数 | `service/instance-query-params.ts:177` |
| 发布权限选项 | `basic-settings/cube-system/column-config/publish-form/index.vue:32` |
| 聚合页 published 写死 null | `views/aggregate-page/services/aggregate-api.ts:173` |
| 分享 mock token | `views/share/form-share-mock-storage.ts`、`views/share/form/[token].vue:93` |
| 公开链接（只有 UI） | `publish-form/public-link.vue:68` |
| 设计器路由守卫 | `router/guard/route.ts:88` |

---

## 10. 问题 / 技术债

1. **聚合页对普通用户永远是空的**：`aggregate-api.ts:173 getPublishedSchema` 写死 `return null`，而 CUBE 运行时对非超管走 published（`aggregate-page-display.vue:164`）。后端缺聚合页的 published 接口，或者前端还没接上。
2. **分享和公开链接是假的**：分享 token 只存在 localStorage，换设备就打不开，而且要登录；发布配置里的「公开链接」，密码和有效期都不保存，生成的 `/form/{nodeId}` 路由也不存在。对外填报（匿名、微信服务号）完全缺失。
3. **表单 schema 没有版本和发布概念**：设计器一保存就影响线上填报和历史数据的展示；删字段只是 code 不再复用，历史数据里还是存着旧 code 的值。仪表盘有草稿/发布，表单却没有，两边模型不一致。
4. **键名体系混乱**：运行时用 `field.id`，Cube 用 `code||name||id`，`root_values` 用 code，`subform_values` 外层用子表 id。一层层 adapter（form-runtime-adapter / dialog-values / instance / field-schema-walker）是 bug 高发区。
5. **数据管理没有 Excel 导入导出**，也没有批量编辑；只有批量删除和批量打印。
6. **巨型文件**：`use-system-manage-page.ts` 2179 行、`table.vue` 3784、`designer-canvas-field.vue` 2257、`prop-selectdata-special.vue` 2818、`designer-ai-panel.vue` 3161、`widget-placeholder.vue` 6444、`property-panel.vue` 6678、`print-preview-dialog.vue` 3780、`use-sheet-state.ts` 3104。改动风险高，测试主要依赖 `*.test.ts`（数量不少，记得先跑 vitest）。
7. **新增字段类型要手动改的地方分散在约 25 个文件里**（见 §11），没有统一的插件注册点；`switch(type)`/`Set<FieldType>` 白名单到处都是（默认值、联动源、公式、校验跳过、Cube 归一化、打印格式化、AI 适配、docgen、审批展示……）。
8. **三套公式/默认值机制并存**（`formulaText` 计算公式 / `defaultFormulaText` 默认公式 / `defaultLinkage` 联动），引用的写法也不同（`{字段名}` 按 label 引用，改名要重写引用）。
9. **README 过时**：`modules/runtime/README.md` 写的「Phase 1 不做 linkage、子表校验、emit」和代码不一致；`features/formula-editor/README.md` 说用 `Function` 求值，实际已经换成自写解析器。
10. **mock 残留**：apiMode=false 时 Cube 显示 200 条假数据（`buildMockRows`），用户会误以为是真数据；`service/mock/system-config.ts` 名字叫 mock 实际调真实接口；打印模块有 localStorage mock 回退；`ai-coze-service.ts` 写死了 `http://localhost:3001`（目前已被注释，没有引用）；打印 AI 在开发环境从浏览器直连 DashScope。
11. **校验能力弱**：没有正则、数值范围、唯一性、跨字段校验；`hiddenFieldPolicy/frontendCache/externalStyle/frontendEvents` 只存不用。
12. 调试日志残留：`[审批调试] console.warn`（use-system-manage-page.ts:1496 附近）、`debugProbeColumnApprovalFlow`。
13. `relationConfig` 只支持「单选 = 值」一种条件，不支持多条件、AND/OR、按其他字段类型判断。

---

## 11. 改需求速查

### 11.1 新增一种字段类型（例：`rating` 评分）

| # | 文件 | 改什么 |
|---|---|---|
| 1 | `form-designer/types/schema.ts` | `FieldType` 联合类型 + `FIELD_CATALOG`（中文名、默认宽度） |
| 2 | `form-designer/utils/schema-state.ts` | `STATIC_DEFAULTS[rating]`；如果需要整行宽度，加进 `FULL_WIDTH_LOCKED_TYPES` |
| 3 | `modules/palette/palette-config.ts` | 放进某个分组 |
| 4 | `modules/palette/items/` | 新建 `field-rating-item.vue`，并在 `items/index.ts` 里注册（`Record<FieldType>` 不加会编译报错） |
| 5 | `modules/canvas/designer-canvas-field.vue` | 画布上的预览外观分支，以及占位文本函数（:234 一带） |
| 6 | `modules/properties/property-registry.ts` | 基础属性 + 专属编辑器；需要新编辑器就新建 `specific/prop-rating-special.vue`，并在 `type-specific-properties-panel.vue` / `component-properties-panel.vue` 里按 `editor` 键分发 |
| 7 | `modules/runtime/controls/rating-control.vue` + `runtime-registry.ts` | 运行时控件 |
| 8 | `modules/runtime/utils/validate-runtime.ts` | 必填怎么算空；如果不参与校验就加进 SKIPPED |
| 9 | `utils/default-value-utils.ts` / `property-registry.ts FORMULA_CAPABLE_TYPES` | 是否支持默认值、联动源、公式 |
| 10 | `utils/form-json-schema.ts` | 导出 JSON Schema 的类型映射 |
| 11 | `cube/system-manage/runtime/instance.ts DIALOG_VALUE_NORMALIZERS` | 提交前的值归一化；`dialog-values.ts` 负责回显；`list-field-preview.ts`、`use-system-manage-page.ts formatDisplayValueByColumn` 负责列表单元格显示；`mapFieldSchemaItemToAdvancedMeta`（:407）决定高级搜索用什么控件 |
| 12 | `views/form-print/editor/utils/print-value-formatter.ts`、`components/field-sidebar.vue`、`utils/classify-addable-fields.ts` | 打印显示 |
| 13 | `views/dashboard-page/services/dashboard-datasets.ts`、query-engine | 看板能不能当维度或指标 |
| 14 | AI：`utils/ai-form-output-adapter.ts`、`ai-schema-validator.ts`、`ai-fields-to-schema.ts`、`llm-updated-schema-adapter.ts`、`ai-form/templates.ts`、`ai-form/dsl-to-schema.ts` | 让 AI 能生成和识别 |
| 15 | 其他会读字段类型的地方 | `approval-app/utils/form-display.ts`（审批详情）、`service/api/docgen.ts`、`ai-tools/shared/binding.ts` |
| 16 | **后端** forms-service | `field_types` 比较逻辑（筛选、排序）、display 文本格式化、打印服务渲染 |

> 快速找全：`grep -rl "'serial_number'" src`，结果就是要检查的文件清单（约 30 个）。

### 11.2 其他常见需求

| 需求 | 入口 |
|---|---|
| 字段加一个通用属性（比如「唯一」） | `FieldSchema` / `PersistedFieldSchema` 类型 → `schema-state.ts` 的 inflate/hydrate/pushFields 三处 → `property-registry.ts BASE_PROPERTIES` + `prop-*.vue` → `validate-runtime.ts` → 后端校验 |
| 表单级配置（比如提交后跳转） | `FormSchemaConfig` + `defaultFormSchema` → `panels/form-properties-panel.vue` → 接入方（Cube dialog / create-only / share）读取 |
| 加一种校验规则 | `validate-runtime.ts`（运行时）+ `index.vue readSaveTarget`（设计期配置合法性） |
| 加一种联动 | `relation-attribute-utils.ts`（显隐）或 `default-value-runtime-utils.ts`（取值）；`form-runtime.vue` 里调度 |
| 列表加一列系统字段（创建人、时间） | `use-system-manage-api-data.ts mapInstanceItemToRow` + `table.vue` 列设置；后端 `QueryFormInstancesItem` 本来就返回 created_by/created_at |
| 列表加筛选算子 | `instance-query-params.ts resolveOperator` + `advanced-search.vue` + 后端 query |
| Excel 导入导出 | 新开发：`table.vue` 工具栏 + 新 API；值的格式参考 `instance.ts` 的归一化 |
| 新增一种权限 data_scope | `form-publish.ts` 类型 → `publish-form/index.vue:32` 选项 → `resolve-effective-access.ts` 运行模式 → 后端 `FormPublishScope::DATA_SCOPES` |
| 新增一种栏目类型 | `system-column.ts SystemColumnNodeType/TreeNodeKind/toUiKind` → `tree.vue` 新建菜单、打开编辑器 → `cube/system-manage/index.vue` 分发 → 发布配置 `ColumnPublishKind` → 后端 |
| 真分享 / 公开填报 | 替换 `share/form-share-mock-storage.ts`（换成后端 form_share 表）+ 在 `public-link.vue` 加保存 + 匿名提交接口 + 免登录路由（参考 report-view 的常量路由做法） |
| 聚合页发布 | 后端补 `…/aggregate/published` → 改 `aggregate-api.ts:173` |
| 看板加组件 | `types/schema.ts DashboardWidgetType` → `constants/widget-registry.ts` → `widget-placeholder.vue` 渲染 → `property-panel.vue` 配置 → 后端 runtime-query |
| 打印加一种绑定 | `editor/types/index.ts CellBinding` → `use-sheet-state.ts` → `print-preview-dialog.vue` / `resolve-placeholder-binding.ts` → 后端 export 渲染 |
