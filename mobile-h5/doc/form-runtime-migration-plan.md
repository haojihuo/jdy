# 22 组件 + 属性对齐计划（UniApp 固定 create-only、单列全宽、无草稿）

---

## 一、目标与边界

### 要对齐

| 层级 | 内容 |
|------|------|
| 22 种 FieldType | 运行态渲染 + 交互 + 取值/写值 |
| 字段通用属性 | label / description / required / visible / readonly |
| 各组件 specialSettings | 设计器里配置、运行态要生效的属性 |
| 表单属性（精简） | formSchema.title、提交按钮（固定显示） |
| 数据契约 | model key = field.id；提交时 field.code → root_values |

### 刻意不对齐（写进 spec，避免返工）

| PC 能力 | UniApp 处理 |
|---------|-------------|
| layoutMode 多列 | 忽略，固定单列 |
| span / layoutSpan | 忽略，UI 一律整行 |
| 草稿 buttonConfig.draft | 不做 |
| edit / view / preview / 列表 CRUD | 不做，固定 create |
| 公式默认值 / 联动默认值 | 二期（不影响 22 组件属性对齐的主线） |
| relationConfig 关联显隐 | 二期（或标「暂不支持」） |

---

## 二、PC 权威参照（分析时用）

```
vueweb/src/views/form-designer/
├── types/schema.ts                    # FieldType、FormSchema 结构
├── modules/properties/
│   ├── property-registry.ts           # 通用属性 + 各 type 属性入口
│   └── specific/prop-*-special.vue    # 各组件 specialSettings 全集
└── modules/runtime/
    ├── form-runtime.vue               # 总入口（create-only 业务参照 create-only 页）
    ├── runtime-registry.ts            # 19 个叶子控件映射
    ├── runtime-renderer.vue           # tabs/subform 容器分发
    ├── controls/*.vue                 # ★ 每种组件怎么读属性、怎么渲染
    └── utils/validate-runtime.ts      # 必填规则
```

提交 payload 参照：

- `cube/system-manage/runtime/instance.ts`
- `cube/system-manage/runtime/form-runtime-adapter.ts`

---

## 三、UniApp 目标结构（建议）

不必复制 PC 整棵 runtime 树，按职责拆即可：

```
pages/runtime/form/
├── index.vue                          # 拉 schema、init model、校验、POST 提交
├── components/
│   ├── SingleFormPage.vue             # 单列布局壳（标题 + 字段列表 + 提交）
│   ├── SingleFormMobileWidget.vue     # type → 子组件分发（22 分支）
│   └── fields/                        # 22 个（或合并后的）字段组件
│       ├── text-field.vue
│       ├── number-field.vue
│       └── ...
├── utils/
│   ├── schema-inflate.js              # fieldSchema → 树（对齐 inflateFields）
│   ├── field-validate.js              # 对齐 validate-runtime.ts
│   ├── payload-build.js               # id model → code root_values
│   └── field-defaults.js              # defaultCurrentTime 等（不含公式）
└── doc/
    └── component-alignment-spec.md    # ★ 对齐表 + 验收用例（核心交付物）
```

---

## 四、分阶段计划（建议 7 个 Phase）

### Phase 0：对齐规格书（1～2 天）

**产出：** `doc/component-alignment-spec.md`

- 列出 22 个 type（见下方清单）
- 每个 type 填表：属性清单 / UniApp 现状 / PC 参照文件 / 验收标准
- 准备 3～5 份 golden schema（设计器导出 JSON）：
  - 基础 8 控件各一个
  - 选项类 + 组织人员
  - 含 tabs + subform
  - 含 select_data + query
- 明确值形态（选项 value、成员 `{id,name}`、附件 file 对象等）

**完成标准：** 每个 type 都有「属性 → 是否对齐 → PC 文件路径」一行，无空白项。

---

### Phase 1：运行态基础（2～3 天）

与具体控件无关，但所有组件都依赖：

| 任务 | 对齐 PC |
|------|---------|
| definitions → fieldSchema 解析 | schema-state.ts 的 inflateFields |
| 树遍历渲染（根区 + tabs 内 + subform 内） | buildRuntimeNodes + runtime-renderer |
| model：Record<fieldId, value> | form-runtime.vue v-model |
| 通用字段壳：标题 / 描述 / 必填星号 / 只读禁用 | runtime-field.vue |
| visible === false 不渲染 | 根区过滤逻辑 |
| 布局：忽略 span，块级 width: 100% | 不读 grid-span.ts |
| 必填校验骨架 | validate-runtime.ts（含 skip 类型） |
| 提交：buildPayload + POST instances | instance.ts，仅 submit_mode: submit |
| 表单标题 | formSchema.title |

**完成标准：** 用只含 input_text + divider 的 golden schema，能打开页、填值、校验、提交成功。

---

### Phase 2：基础输入类（8 个，3～4 天）

| # | type | specialSettings（运行态必读） | PC 参照 |
|---|------|------------------------------|---------|
| 1 | input_text | placeholder, maxLength | text-control.vue |
| 2 | textarea | placeholder, rows | textarea-control.vue |
| 3 | number | numberFormat, placeholder, keepDecimalDigits, precision, showThousandsSeparator | number-control.vue + number-percent-format.ts |
| 4 | date_time | format, defaultCurrentTime, placeholder | date-time-control.vue |
| 5 | date_range | format, startPlaceholder, endPlaceholder | date-range-control.vue |
| 6 | rich_text | minHeight, placeholder, showToolbar | rich-text-control.vue |
| 7 | divider | styleType, lineColor, titleColor, 边距等 | divider-control.vue + prop-divider-special.vue |
| 8 | serial_number | rules, activeRuleId（只读展示，不参与必填） | serial-number-control.vue |

**验收：** golden schema 中 8 种控件属性与设计器配置一致；serial_number create 时自动展示编号。

---

### Phase 3：选项类（4 个，2～3 天）

| # | type | specialSettings | 备注 |
|---|------|-----------------|------|
| 9 | radio | options, direction, enableOptionColor | 选项 {label,value?,color?} |
| 10 | checkbox | 同上 | 值为数组 |
| 11 | select | options, placeholder | 单选 |
| 12 | multi_select | options, placeholder | 多选数组 |

**验收：** 横向/纵向布局、选项颜色（若 PC preview 有则对齐）；「其他」选项若 schema 有则支持。

---

### Phase 4：组织 + 上传（6 个，4～5 天）

| # | type | specialSettings | 备注 |
|---|------|-----------------|------|
| 13 | member_picker | buttonText, scope, customScopeMembers, relatedDepartmentFieldId | 单选 |
| 14 | member_multi | 同上 | 多选 |
| 15 | department_picker | buttonText, scope, maxCount, allowSelectParent, defaultCurrentDepartment | 单选 |
| 16 | department_multi | 同上 | 多选 |
| 17 | attachment | buttonText, placeholder, maxCount, maxSizeMB, allowedTypes | 对接上传 API |
| 18 | image_upload | 同上 + displayMode(card/list), enableImageRecognition(可选) | 图片预览 |

**验收：** 范围限制（scope）生效；上传数量/大小/格式限制与 PC 一致；payload 中 file 结构与 PC 相同。

---

### Phase 5：容器（2 个，3～4 天）

| # | type | 属性 + 行为 | 备注 |
|---|------|-------------|------|
| 19 | tabs | specialSettings.tabs[], enableCustomColor, customColor | 按 field.tabId 分配子字段 |
| 20 | subform | addable, deletable, addButtonText, emptyText, subformWidth(可忽略) | model = 行数组；行内递归渲染 children |

**要点：**

- tabs：切换 tab 只显示对应 tabId 的 fields
- subform：行增删受 addable/deletable 控制；子字段校验逐行
- 子表内同样单列全宽

**验收：** 含嵌套 tabs + subform 的 golden schema 完整可填、可提交。

---

### Phase 6：关联数据（2 个，5～7 天，最难）

| # | type | specialSettings（核心） | 备注 |
|---|------|------------------------|------|
| 21 | select_data | sourceSystemId/ColumnId/DefinitionId, formDisplayFields, filters, filterMatchMode, mappingRules, allowMultiple, sortField, sortOrder, placeholder | 选数据 + 回填 |
| 22 | query | 同 select_data 系 + showTitle | 只读展示，不入 model，不参与必填 |

**PC 工具链（UniApp 需移植或重写 JS 版）：**

- `select-data-runtime-utils.ts` → readSelectDataSpecialSettings
- `select-data-display-utils.ts`
- 列表 API：与 PC form-designer 数据源接口一致

**验收：** 选一条数据后展示列正确；fill mapping 回填到目标字段；query 仅展示不提交。

---

### Phase 7：联调与收口（2～3 天）

- 用覆盖全部 22 type 的一份大 schema 做端到端测试
- 逐项勾 component-alignment-spec.md
- 与 PC create-only 页对比：同 schema 提交后 root_values / subform_values 结构一致
- 记录二期 backlog：公式、联动默认值、relationConfig、选项关联属性

---

## 五、22 组件属性速查表（实施时逐项打勾）

### 通用（除 query/divider 外大部分适用）

- label, description, required, visible, readonly
- span（UniApp 忽略）

### 各 type 专属

```
input_text      → placeholder, maxLength
textarea        → placeholder, rows
number          → numberFormat, placeholder, keepDecimalDigits, precision, showThousandsSeparator
date_time       → format, defaultCurrentTime, placeholder
date_range      → format, startPlaceholder, endPlaceholder
radio/checkbox  → options, direction, enableOptionColor
select/multi    → options, placeholder
member_*        → buttonText, scope, customScopeMembers, relatedDepartmentFieldId
department_*    → buttonText, scope, maxCount, allowSelectParent, defaultCurrentDepartment
rich_text       → minHeight, placeholder, showToolbar
attachment      → buttonText, placeholder, maxCount, maxSizeMB, allowedTypes
image_upload    → buttonText, placeholder, maxCount, maxSizeMB, allowedTypes, displayMode
divider         → styleType, lineColor, titleColor, marginTop, marginBottom（仅 visible 交互项）
serial_number   → rules, activeRuleId（只读，skip 必填）
subform         → addable, deletable, addButtonText, emptyText + children[]
tabs            → tabs[], enableCustomColor, customColor + children[].tabId
select_data     → 数据源/展示列/筛选/排序/回填/allowMultiple/placeholder
query           → 同 select_data + showTitle（无 required/readonly 写入）
```

### 表单级

- formSchema.title ✅
- layoutMode ❌ 忽略
- buttonConfig.submit ✅（UniApp 固定显示提交）
- buttonConfig.draft ❌

---

## 六、每个组件的实现 SOP（固定流程）

对 22 个 type 都走同一套 5 步，避免遗漏属性：

1. 读 PC `prop-*-special.vue` → 列出所有 specialSettings 键
2. 读 PC `*-control.vue` → 看运行态实际读了哪些键（以 control 为准）
3. 在 UniApp 建 `fields/xxx.vue` → props: field, mode(create), modelValue
4. 写验收项到 spec.md → 至少 2 条：正常填值 + 边界（readonly/必填/空）
5. golden schema 回归 → PC preview 截图 vs UniApp 截图

---

## 七、优先级与工期（参考）

| Phase | 内容 | 预估 |
|-------|------|------|
| 0 | 规格书 + golden JSON | 1～2 天 |
| 1 | 基础框架 | 2～3 天 |
| 2 | 8 基础控件 | 3～4 天 |
| 3 | 4 选项控件 | 2～3 天 |
| 4 | 6 组织/上传 | 4～5 天 |
| 5 | 2 容器 | 3～4 天 |
| 6 | select_data + query | 5～7 天 |
| 7 | 联调收口 | 2～3 天 |
| **合计** | | **约 3～4 周（1 人，含联调）** |

若 select_data / query 业务用得少，可先标 P2，前 20 个约 2 周可上线。

---

## 八、验收清单（最终 Definition of Done）

- [ ] 22 个 FieldType 在 SingleFormMobileWidget 均有分支，无 fallback 占位
- [ ] component-alignment-spec.md 22 行全部 ✅
- [ ] 通用属性：required / visible / readonly / description 行为与 PC create 一致
- [ ] 布局：所有字段单列全宽，不读 span
- [ ] 无草稿；仅提交按钮；submit_mode 恒为 submit
- [ ] 必填：skip 类型与 PC 一致（divider/query/serial_number/subform 容器本身）
- [ ] 同一份 golden schema：UniApp 提交 payload 与 PC create-only 一致（key 为 field.code）
- [ ] 二期项已文档化，未实现项不会在运行态静默失败（应隐藏或明确提示）
