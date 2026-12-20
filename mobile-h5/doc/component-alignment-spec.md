# 22 组件属性对齐规格书

> model 键 = `field.id`；提交键 = `field.code`；create-only、单列全宽、无草稿。

| # | FieldType | 运行态必读属性 | 值形态 | skip 校验 | skip payload | PC 参照 | Golden | 状态 |
|---|-----------|----------------|--------|-----------|--------------|---------|--------|------|
| 1 | input_text | label, description, required, visible, readonly, specialSettings.placeholder, specialSettings.maxLength | string | — | — | property-registry input_text + text-control.vue | golden-minimal.json | ✅ Phase 0 |
| 2 | textarea | label, description, required, visible, readonly, specialSettings.placeholder, specialSettings.rows | string | — | readonly 跳过 | textarea-control.vue | golden-textarea-number.json | ✅ Phase 0 |
| 3 | number | numberFormat, precision, keepDecimalDigits, showThousandsSeparator, placeholder | number \| null | — | readonly/公式 跳过 | number-control.vue + number-percent-format | golden-textarea-number.json | ✅ Phase 0 |
| 4 | date_time | format, placeholder, defaultCurrentTime | string | — | readonly 跳过 | date-time-control.vue + date-display.ts | golden-date-time.json | ✅ Phase 0 |
| 5 | date_range | format, startPlaceholder, endPlaceholder | string[] | — | readonly 跳过 | date-range-control.vue + date-display.ts | golden-date-range.json | ✅ Phase 0 |
| 6 | rich_text | minHeight, placeholder(fallback), relationConfig | string(HTML) | — | readonly 跳过 | rich-text-control.vue + editor/wangEditor | golden-media-fields.json | ✅ Phase 2 |
| 7 | divider | visible, label, styleType(10种), lineColor, titleColor, align, margin* | — | ✅ | ✅ | designer-divider.vue | golden-divider-styles.json | ✅ Phase 2 |
| 8 | serial_number | rules, relationConfig | string(服务端) | ✅ | ✅ | serial-number-control.vue | golden-media-fields.json | ✅ Phase 2 |
| 9 | radio | options, direction, enableOptionColor | string (value) | — | readonly 跳过 | radio-control.vue + options.ts | golden-options.json | ✅ Phase 0 |
| 10 | checkbox | options, direction, enableOptionColor | string[] (value[]) | — | readonly 不着色 | checkbox-control.vue | golden-options.json | ✅ Phase 0 |
| 11 | select | options, placeholder, enableOptionColor | string (value) | — | RuntimeChoiceTrigger + 底部弹层单选 | RuntimeSelectField.vue | golden-options.json | ✅ Phase 0 |
| 12 | multi_select | options, placeholder, enableOptionColor | string[] | — | RuntimeChoiceTrigger + 底部弹层多选 | RuntimeMultiSelectField.vue | golden-options.json | ✅ Phase 0 |
| 13 | member_picker | buttonText, scope, allowSelf, customScopeMembers, defaultCurrentAccount, relationConfig | `{ id, name }` \| null | — | readonly / 关联隐藏 跳过 | member-picker-control.vue + overlay MemberPickerPanel | golden-org-fields.json | ✅ Phase 0 |
| 14 | member_multi | buttonText, scope, allowSelf, customScopeMembers, maxCount, relationConfig | `{ id, name }[]` | — | readonly / 关联隐藏 跳过 | member-multi-control.vue + overlay MemberPickerPanel | golden-org-fields.json | ✅ Phase 0 |
| 15 | department_picker | buttonText, scope, allowSelectParent, defaultCurrentDepartment, relationConfig | `{ id, name, path? }` \| null | — | readonly / 关联隐藏 跳过 | department-picker-control.vue + overlay DeptPickerPanel | golden-org-fields.json | ✅ Phase 0 |
| 16 | department_multi | buttonText, scope, allowSelectParent, maxCount, relationConfig | `{ id, name, path? }[]` | — | readonly / 关联隐藏 跳过 | department-multi-control.vue + overlay DeptPickerPanel | golden-org-fields.json | ✅ Phase 0 |
| 17 | attachment | buttonText, placeholder, maxCount, maxSizeMB, allowedTypes, relationConfig | PersistedFileItem[] | — | readonly 跳过 | attachment-control.vue | golden-media-fields.json | ✅ Phase 2 |
| 18 | image_upload | 同上 + displayMode(card/list), enableImageRecognition(预留) | PersistedFileItem[] | — | readonly 跳过 | image-upload-control.vue | golden-media-fields.json | ✅ Phase 2 |
| 19 | tabs | specialSettings.tabs[], enableCustomColor, customColor | — | ✅ | ✅ | RuntimeTabs.vue | golden-tabs-subform.json | ✅ Phase 5 |
| 20 | subform | addable, deletable, addButtonText, emptyText, defaultRows, minRows, maxRows | row[] (model id) | ✅ | 外键 subform.id | RuntimeSubform.vue | golden-tabs-subform.json | ✅ Phase 5 |
| 21 | select_data | sourceSystemId/ColumnId, selectedDisplayFields, formDisplayFields, filters, mappingRules, sortField, placeholder, buttonText | SelectDataStoredValue | — | readonly 跳过 | select-data-control.vue + overlay SelectDataPickerPanel | — | ✅ Phase 6 |
| 22 | query | 同 select_data 系 + allowMultiple, showTitle | — | ✅ | ✅ | query-control.vue | — | ✅ Phase 6 |

---

## input_text 验收用例

| # | 操作 | 预期 |
|---|------|------|
| 1 | 打开 golden-minimal | 见「姓名」+ 分割线 |
| 2 | 不填直接提交 | 提示「姓名」必填 |
| 3 | 输入「张三」提交 | `root_values.field_1 === "张三"` |
| 4 | readonly: true | 输入框禁用；**不进 root_values** |
| 5 | visible: false | 不渲染、不参与必填 |
| 6 | placeholder 为空 | 显示「请输入」 |
| 7 | maxLength=20 | 输入超过 20 字受限 |

## textarea 验收用例

| # | 操作 | 预期 |
|---|------|------|
| 1 | golden-textarea-number | 见备注多行框，rows≈6 |
| 2 | 输入「一段文字」提交 | `root_values.field_1 === "一段文字"` |
| 3 | required 空提交 | 校验失败 |
| 4 | readonly | 禁用；不进 root_values |

## number 验收用例

| # | 配置 | 预期 |
|---|------|------|
| 1 | 普通 number，输入 12 | model 12 → root_values.field_2 = 12 |
| 2 | 普通不填 | root_values.field_2 = null |
| 3 | percent，输入 13 | model 0.13 → root_values.field_3 = 0.13 |
| 4 | 千分符 field_price | 展示带逗号；提交为数字 |
| 5 | readonly | 不进 root_values |

## date_time 验收用例

| # | 配置 | 预期 |
|---|------|------|
| 1 | YYYY-MM-DD，选 2026-07-20 | model/submit 均为 `"2026-07-20"` |
| 2 | YYYY-MM-DD HH:mm:ss | 值含秒 |
| 3 | YYYY-MM | 值 `"2026-07"` |
| 4 | defaultCurrentTime: true | 打开页自动有当前时间字符串 |
| 5 | defaultValue + defaultCurrentTime | 优先 defaultValue |
| 6 | required 不选 | 校验失败 |
| 7 | readonly | 不可选；不进 root_values |
| 8 | format 非法 | fallback `YYYY-MM-DD` |
| 9 | placeholder 空 + datetime | 「请选择日期时间」 |

## date_range 验收用例

| # | 配置 | 预期 |
|---|------|------|
| 1 | YYYY-MM-DD，选 7/1～7/20 | model/submit `["2026-07-01","2026-07-20"]` |
| 2 | required 不选 | `[]`，校验失败 |
| 3 | YYYY-MM-DD HH:mm / HH:mm:ss | 两字符串均含时分（秒） |
| 4 | YYYY-MM | `["2026-01","2026-06"]` |
| 5 | readonly | 不可选；不进 root_values |
| 6 | start/end placeholder 自定义 | UI 显示自定义文案 |
| 7 | placeholder 空 + datetime format | 「开始时间」「结束时间」 |
| 8 | 清空 | 非 required 时 submit `[]` |
| 9 | format 非法 | fallback `YYYY-MM-DD` |
| 10 | 回显 `2026-07-01 ~ 2026-07-20` | 解析为两元素数组 |

## radio / checkbox / select / multi_select 验收用例

| # | type | 场景 | 预期 |
|---|------|------|------|
| 1 | radio | 选「进行中」 | model/submit = `"doing"` |
| 2 | radio | required 不选 | 校验失败 |
| 3 | radio | horizontal + 彩色 | 横向，label 着色 |
| 4 | checkbox | 选 2 项 | `["important","urgent"]` |
| 5 | checkbox | required 不选 | `[]` 校验失败 |
| 6 | checkbox | enableOptionColor create | 选项 label 着色；readonly 不着色 |
| 7 | select | 选 option_1 | `"option_1"` |
| 8 | select | 清空 | `''`；required 失败 |
| 9 | select | readonly | 展示 label，不提交 |
| 10 | multi_select | 选 vue+java | `["vue","java"]` |
| 11 | multi_select | 清空 | `[]` |
| 12 | 全部 | options 无 value | value 回落 label |
| 13 | 全部 | readonly | 不进 root_values |

## divider 验收用例

| # | 操作 | 预期 |
|---|------|------|
| 1 | golden-minimal | 展示 jd-line-01 分组标题 |
| 2 | golden-divider-styles | 10 种 styleType 均可渲染 |
| 3 | 提交 | 不入 model、不进 root_values |

验证：`?mode=create&fixture=golden-divider-styles`

## attachment / image_upload / rich_text / serial_number 验收用例

| # | type | 操作 | 预期 |
|---|------|------|------|
| 1 | attachment | golden-media-fields 上传 pdf | root_values 为 `{name,size,type,uid,id?,url?}[]` |
| 2 | attachment | required 不上传 | 校验失败 |
| 3 | image_upload | displayMode=card | 卡片缩略图 + 添加 |
| 4 | rich_text | 只输入空格/HTML 空标签 | required 校验失败 |
| 5 | rich_text | 输入 `<p>说明</p>` | 原样提交 HTML 字符串 |
| 6 | serial_number | create 打开 | 显示「按规则自动生成」+「自动」后缀 |
| 7 | serial_number | 提交 | 不进 root_values；跳过必填校验 |
| 8 | 全部 | readonly | 不进 root_values |

验证：`?mode=create&fixture=golden-media-fields`

---

## relationConfig 字段关联（机制 A）

> PC 无 `specialSettings.linkage` / `fieldAssociation`；显隐用 `field.relationConfig`。

| 能力 | 状态 |
|------|------|
| show/hide（radio 值 === relationConfig.value） | ✅ |
| 隐藏时清 model 值（prune） | ✅ create/edit |
| 隐藏时跳过必填 | ✅ |
| 隐藏时不进 root_values | ✅ |
| 动态改 required | ❌（PC 也不做） |
| 隐藏时自动赋值 | ❌ |

验证：`?mode=create&fixture=golden-relation`

## defaultLinkage 数据联动（机制 B）

| 能力 | 状态 |
|------|------|
| defaultMode=linkage 从源表取值 | ✅ `use-runtime-defaults.js` + `default-value-runtime-utils.js` |
| 过滤条件 + debounce 200ms | ✅ `RUNTIME_LINKAGE_DEBOUNCE_MS` |

## defaultFormulaText 默认值公式（机制 C）

| 能力 | 状态 |
|------|------|
| init: custom → defaultFormulaText → linkage | ✅ |
| 语法 `[label]` / `[子表-列]` | ✅ `clean-node-preview.js` |
| 子表行内公式 + SUM 聚合 | ✅ smoke 9/9 |

## formulaText 计算字段（机制 D）

| 能力 | 状态 |
|------|------|
| 语法 `{label}`，变更立即重算 | ✅ `formula-evaluator.js` |
| UI 只读 | ✅ |
| 根级 submit 跳过 | ✅ |
| 子表内列仍提交 | ✅ |

## 编辑已有数据时的公式（编辑、草稿续填、退回重交、审批）

见 `formula/edit-formulas.js`：打开不改不动；改了某个值，用到它的公式（同行、合计、主表）才重算；改回原样回到库里的值。**电脑端目前不同**：已存的行和默认值公式编辑时一律不重算。

## create 提交 payload 规则（对齐 PC instance.ts）

| 情况 | 是否进 root_values |
|------|-------------------|
| 普通字段 `readonly: true` | 否 |
| 根级 `formulaText` 计算字段 | 否 |
| 根级 `defaultFormulaText` 默认值公式 | **是**（可编辑、可提交） |
| `divider` / `query` / `serial_number` / `tabs` | 否（按 type） |
| 子表容器 `readonly: true` | 整表不进 `subform_values` |
| 子表内某列 `readonly: true`（表可编辑） | 仍提交 col.code |
| 子表内 `formulaText` 列 | 提交 |

页面可展示 readonly 字段及预览值，但 create 提交时不写入 payload。
