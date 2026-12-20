# fdData 数据字典（结合表单设计器）

本文档基于 `src/mock-data/fdData.json`（尤其 `formId=local-1777272752350` 的“最全表单”）整理，并结合表单设计器实现：

- 结构类型定义：`src/views/form-designer/types/schema.ts`
- 组件属性配置：`src/views/form-designer/modules/properties/property-registry.ts`
- 表单属性面板：`src/views/form-designer/modules/properties/panels/form-properties-panel.vue`
- 各类型默认 `specialSettings`：`src/views/form-designer/utils/schema-state.ts`

---

## 1. 顶层结构

`fdData.json` 顶层是数组，每项代表一个表单实例：

- `formId`: 表单唯一 ID（通常和树节点里的 form 节点 id 对齐）
- `parentId`: 父级系统/系统配置的创建菜单 ID（字符串）
- `title`: 表单标题（通常与 `schema.formSchema.title` 一致）
- `schema`: 表单完整 schema（设计器核心数据）

---

## 2. schema 结构说明

### 2.1 `schema.formSchema`（表单属性）
<!-- eg:
      "formSchema": {
        "title": "最全表单",
        "layoutMode": "triple",
        "hiddenFieldPolicy": "recompute_on_hidden",
        "frontendCache": false,
        "buttonConfig": {
          "submit": true,
          "draft": true
        },
        "externalStyle": "default",
        "frontendEvents": "default"
      }, -->

这些是“表单属性”面板对应配置（而不是字段配置）：

- `title`: 表单名称（面板可编辑）
- `layoutMode`: 布局模式，`single | double | triple | quad`（面板可编辑[对应的：单列，双列，三列，四列]，默认三列）
- `buttonConfig.submit`: 是否显示提交按钮（面板可编辑）
- `buttonConfig.draft`: 是否显示草稿按钮（面板可编辑）
- `hiddenFieldPolicy`: 隐藏字段计算策略（当前实现保留字段，面板未开放，在后期规划中）
- `frontendCache`: 前端缓存开关（当前实现保留字段，面板未开放，在后期规划中）
- `externalStyle`: 外观风格标识（当前实现保留字段，面板未开放，在后期规划中）
- `frontendEvents`: 前端事件策略（当前实现保留字段，面板未开放，在后期规划中）

> 备注：当前 UI 面板主要开放了 `title / layoutMode / buttonConfig`，其余字段属于“保留能力位”，JSON 里存在但面板未完整开放。

### 2.2 `schema.fieldSchema`（字段数组）

每一项对应一个控件，核心分为“通用属性 + 类型专属属性（specialSettings）”。

### 2.3 `schema.runtimeState`（运行态,与后端无用需要存起来就行）

- `selectedFieldId`: 设计器当前选中的字段 ID（编辑态临时状态）
- `visibleFieldCount`: 当前可见字段数（运行态统计）

> 建议：后端持久化可保留，但业务查询通常不依赖它。

---

## 3. fieldSchema 通用字段（所有 type 通用）

- `id`: 字段唯一 ID
- `parentId`: 父字段 ID；`null` 表示根字段（如子表字段会挂到子表字段下）
- `order`: 排序号（渲染顺序）
- `code`: 字段编码（程序侧识别 key）
- `label`: 字段名称（用户可见标题）
- `type`: 字段类型（控件类型）
- `typeLabel`: 类型中文名（展示辅助）
- `layoutSpan`: 原始布局宽度（`1/4|1/3|1/2|2/3|3/4|full`）
- `effectiveSpan`: 实际生效宽度（计算后/兼容后）
- `required`: 必填
- `readonly`: 只读
- `visible`: 可见
- `description`: 描述信息
- `subformWidth`: 子表宽度策略（`half|standard|double`，当前常见 `standard`）
- `tabId`: 所属标签页 ID（`tabs` 结构中会用）
- `specialSettings`: 类型专属配置容器
- `placeholder` / `maxLength`: 常见冗余快捷字段（通常与 `specialSettings` 同步）

---

## 4. type 与 specialSettings 说明（结合“最全表单”）

以下优先覆盖 `fdData.json` 里出现的 type，并补充设计器侧备注。

### 4.1 `input_text`（单行文本）

常见 `specialSettings`：

- `placeholder`: 占位提示
- `maxLength`: 最大长度
- `formulaText`: 公式表达式（如示例里的求和）
- `formulaMode`: 公式模式（常见 `auto`）

面板对应：占位符、最大长度、公式。

### 4.2 `textarea`（多行文本）

常见 `specialSettings`：

- `placeholder`
- `rows`: 行数

面板对应：占位符、行数。

### 4.3 `number`（数字）

常见 `specialSettings`：

- `placeholder`
- `precision`: 小数位
- `numberFormat`: 显示格式（`number/percent/...`）
- `keepDecimalDigits`: 是否固定小数位
- `showThousandsSeparator`: 千分位
- `formulaText` / `formulaMode`

面板对应：格式、占位提示、公式。

### 4.4 `date_time`（日期时间）

常见 `specialSettings`：

- `format`: 日期格式（如 `YYYY-MM-DD`）
- `placeholder`
- `allowWeekdaysOnly`
- `enableMinTime` / `enableMaxTime`
- `defaultCurrentTime`
- `formulaText` / `formulaMode`

面板对应：日期专属配置 + 公式。

### 4.5 `radio`（单选按钮组）

常见 `specialSettings`：

- `direction`: 排列方向（vertical/horizontal）
- `enableOptionColor`: 是否启用选项颜色
- `options`: 选项数组（`label/color[/value]`）

面板对应：选项管理（choice-special），可配置选项及样式。

### 4.6 `select`（下拉框）

常见 `specialSettings`：

- `placeholder`
- `sourceMode`: 数据源模式（常见 `custom`）
- `enableOptionColor`
- `options`
- （可能含）`formulaText`

面板对应：选项专属配置。

### 4.7 `multi_select`（下拉复选框）

与 `select` 类似，差异在值是多选集合。

### 4.8 `attachment`（附件）

常见 `specialSettings`：

- `placeholder`
- `maxCount`: 最大数量
- `maxSizeMB`: 单文件大小限制
- `allowedTypes`: 扩展名白名单
- `buttonText`: 按钮文案

面板对应：附件专属设置。

### 4.9 `image_upload`（图片）

常见 `specialSettings`：

- `placeholder`
- `maxCount`
- `maxSizeMB`
- `allowedTypes`
- `buttonText`
- `displayMode`: 展示模式（如 `card`）
- `enableImageRecognition`: 图片识别开关

面板对应：图片专属设置。

### 4.10 `rich_text`（富文本）

常见 `specialSettings`：

- `minHeight`: 最小高度

面板对应：最小高度。

### 4.11 `divider`（分割线）

常见 `specialSettings`：

- `dividerStyle`: 样式（如 `rounded_title`）
- `lineColor`
- `titleColor`

面板对应：分割线样式配置。

### 4.12 `serial_number`（流水号）

常见 `specialSettings`：

- `rules`: 规则数组（计数器、日期、字面量等）
- `activeRuleId`: 当前规则
- `showAddMenu`: 是否显示新增规则入口

面板对应：流水号规则配置（serial-special）。

### 4.13 `tabs`（多标签页）

常见 `specialSettings`：

- `tabs`: 标签页数组（`id/label`）
- `activeTabId`: 当前激活标签
- `enableCustomColor`
- `customColor`

关联机制：

- 子字段通过 `tabId` 绑定到对应标签页。

面板对应：tabs 专属配置。

### 4.14 `subform`（子表单）

常见 `specialSettings`：

- `addable` / `deletable`
- `addButtonText`
- `emptyText`

结构机制：

- 子表子字段通过 `parentId = subform 字段 id` 形成层级。

面板对应：子表专属配置。


### 5.纯前端内容
表单布局：单列，双列，三列，四列。来回切换的时候 除了整行不需要动，其他的都是按照你选择的变成几分之一，举例子：单行就是所有组件都自己占一行；双列除了整行的组件其他的都改成1/2；三列除了整行的组件，其他的都改成1/3；四列除了整行的组件，其他的都改成1/4 。布局宽度就是怎么设置就怎么显示。
