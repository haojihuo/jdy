# FormRuntime Runtime Contract

表单运行时基础层契约（Phase 1 冻结版）。

本文档描述 `src/views/form-designer/modules/runtime/` 对外使用方式、内部职责边界，以及后续业务接入约束。**业务页面应只依赖本文档记录的契约**；`index.ts` 中其余导出视为模块内部 API，变更不保证向后兼容。

## 范围

Phase 1 包含：

- schema 驱动渲染
- model 管理
- 字段运行状态（readonly / disabled / mode）
- 基础规则链（default / formula / relation / required validate）
- 12 列 layout（根区 + tabs）
- 容器（tabs / subform 基础编辑）

Phase 1 **不包含**：submit、API 请求编排、权限、审批、草稿、payload 转换、linkage 默认值、子表高级规则、完整字段校验（maxlength / pattern 等）。

---

## 对外 API

### 组件用法

业务接入的唯一推荐入口是 `FormRuntime`：

```vue
<FormRuntime
  v-model="model"
  :schema="schema"
  mode="create | edit | view | preview"
  :scope="scope"
/>
```

### Props

| Prop | 类型 | 必填 | 默认值 | 说明 |
|------|------|------|--------|------|
| `schema` | `FormSchema` | 是 | — | 完整表单 schema（`formSchema` + `fieldSchema`） |
| `mode` | `FormRuntimeMode` | 否 | `'preview'` | 运行模式，见下表 |
| `scope` | `RuntimeScope` | 否 | `undefined` | 环境作用域，供 select_data / query / member 等使用 |

**`FormRuntimeMode`**

| 值 | 含义 |
|----|------|
| `create` | 新增：可编辑；空 model 时初始化默认值 |
| `edit` | 编辑：可编辑；不覆盖已有 model |
| `view` | 查看：全局只读 |
| `preview` | 新增表单预览：使用 create 渲染逻辑 + preview 视觉主题；支持 default/formula/relation；**不等同 view**；不调用 submit/save/API；公式 number 空值为 `undefined` |

**Preview 语义（Step 12.7+）：**

- `preview` = **create 交互行为** + **preview 视觉主题** + **不保存**
- `preview` ≠ `view`：`view` 为全局只读；`preview` 控件可编辑（`field.readonly` / 公式字段除外）
- 是否持久化由接入层（如 PreviewDrawer）决定，FormRuntime 不提供 submit/save

### v-model

- 类型：`Record<string, unknown>`
- **键规则：一律使用 `field.id`**（见「Model 键契约」）
- 字段更新时可能 emit 新对象；父级若使用 `reactive`，需用 computed 合并（参考 `preview-drawer.vue`）

### scope

```ts
interface RuntimeScope {
  systemId?: string;
  columnId?: string;
  formId?: string;
  instanceId?: string;
}
```

Column Preview 等场景需传入 `systemId` + `columnId`，select_data / query 才能拉取正确数据。

### Expose

```ts
interface RuntimeValidateResult {
  valid: boolean;
  errors: RuntimeValidateError[];
}

interface RuntimeValidateError {
  fieldId: string;  // = field.id
  label: string;
  message: string;
}
```

```vue
<script setup lang="ts">
import { ref } from 'vue';
import FormRuntime from '@/views/form-designer/modules/runtime/form-runtime.vue';

const formRuntimeRef = ref<InstanceType<typeof FormRuntime> | null>(null);

async function onSave() {
  const result = formRuntimeRef.value?.validate();
  if (!result?.valid) {
    // 由接入层展示 errors，FormRuntime 不弹 Message
    return;
  }
  // ...
}
</script>

<template>
  <FormRuntime ref="formRuntimeRef" v-model="model" :schema="schema" mode="create" />
</template>
```

**validate 语义（Phase 1）：**

- 仅校验 `required`
- 跳过 relation 隐藏字段
- 覆盖根区 + tabs 内字段
- **不**校验 subform 行内、divider / query / serial_number
- **不**校验 maxlength / pattern / min / max

### 无其他公开面

- 无 `emit` 事件
- 无 slots
- 无 attrs 透传约定
- 内部 `provide` 的 DI key 不对外承诺

---

## Model 键契约

| 层级 | 键 |
|------|-----|
| 根字段 | `model[field.id]` |
| 子表数组 | `model[subformField.id]` → `Record<string, unknown>[]` |
| 子表行 cell | `row[childField.id]` |
| 公式字段 | `key: field.id` |
| select_data dialogFields | `{ key: field.id, schemaFieldId: field.id }` |

**与 Cube RowDialog 差异：** Cube 运行态读写使用 `field.key`（`= field.name || field.id`），`schemaFieldId` 存 schema id。Cube 接入时必须做 **adapter**，不得要求 FormRuntime 改用 `field.key`。

---

## Mount 顺序

```
schema 变更
  → inflateFields
  → initRuntimeDefaults（mode 为 create/preview 且 model 为空）
      → applyCustomDefaultsToModel
      → applyDefaultFormulasToSchemaModel
  → formula watch（deep, immediate）
  → relation shell 显隐随 model 重算
  → 渲染
```

接入方若在 mount 前已写入 default（如 PreviewDrawer open 时），FormRuntime 见 model 非空则 skip init，不会双写。

---

## Preview 壳层布局契约

FormRuntime 是**唯一** 12 列 grid 宿主。Preview 外层只负责卡片壳，不再做字段级 grid。

```
cube-form-preview-shell       → 白卡片、padding、overflow
cube-form-preview-canvas      → 单列表壳（勿加 --grid12）
FormRuntime                   → .form-runtime-grid（12 列）
```

**禁止：** 在 FormRuntime 外包一层 `cube-form-preview-canvas--grid12`。否则 FormRuntime 会被当成单个 grid item，宽度约 1/12，字段挤在左上角。

当前接入：

| 页面 | mode | scope |
|------|------|-------|
| PreviewDrawer | `preview` | 无 |
| Column Preview | `preview` | `systemId` + `columnId` |

---

## 内部职责边界

### 分层

```
FormRuntime          编排：schema、model、default、formula watch、relation、validate、根 grid
RuntimeRenderer      节点分发：field / widget / container
RuntimeField         字段包装：registry、readonly/disabled、currentModel 续传
RuntimeContainer     tabs grid、subform 表格增删
controls/*           单字段 UI
utils/*              纯函数（grid-span、validate-runtime、subform 等）
```

### FormRuntime 负责

- schema → 渲染树
- v-model 字段级更新
- 12 列 layout + span
- mode 驱动的 readonly / disabled（**仅 view 全局只读**；preview 与 create/edit 同等可交互，含公式字段只读）
- custom + formula 默认值（空 model init）
- 根区 + tabs flat 字段公式实时重算
- relation shell 显隐（根区 + tabs）
- `validate()` expose

### FormRuntime 不负责

- submit / save / 草稿
- API 请求与 payload 转换
- 权限 / 审批
- 业务按钮 / toolbar
- linkage 默认值（异步，接入层编排）
- Cube `field.key` 命名体系

---

## Phase 1 能力清单

| 能力 | 状态 |
|------|------|
| 21 种 FieldType 渲染 + query widget | ✅ |
| 根区 12 列 grid + span | ✅ |
| tabs 容器 + tab 内 grid + relation | ✅ |
| subform 表格 + 行增删 + 只读/编辑 | ✅ 基础 |
| create / edit / view / preview | ✅ |
| scope 注入 | ✅ |
| custom + formula 默认值 | ✅ |
| 根区 + tabs flat 公式重算 | ✅ |
| relation shell 显隐 | ✅ |
| required validate（expose） | ✅ |
| PreviewDrawer / Column Preview 接入 | ✅ |
| subform required / relation / formula | ❌ Phase 2 |
| linkage default | ❌ Phase 2 |
| maxlength / pattern / min / max | ❌ Phase 2 |
| Cube RowDialog 迁移 | ❌ 独立 Step |

---

## 后续 Cube 接入约束

### 接入层必须做

1. **Model adapter**：Cube `field.key` ↔ FormRuntime `field.id`
2. **Scope 注入**：`systemId`、`columnId` 等
3. **壳层布局**：`cube-form-preview-shell` + `cube-form-preview-canvas`（无 `--grid12`）
4. **mode 映射**：新增→`create`，编辑→`edit`，查看→`view`
5. **validate 编排**：保存前调 `validate()`，错误由页面展示
6. **linkage 默认值**：接入层调 `applyDefaultLinkagesToDialogModel`，不扩 FormRuntime props
7. **v-model 合并**：字段更新 emit 新对象时，reactive 父级用 computed 合并

### 接入层禁止做

- 修改 FormRuntime 内核以兼容 `field.key`
- 在 FormRuntime 内做 submit / API / payload
- 外层再套 `cube-form-preview-canvas--grid12`
- 为统一而改动 Cube RowDialog 现有逻辑（应 adapter + 渐进迁移）

---

## 禁止继续塞入 Runtime 的能力

### 永久禁止

- submit / save / 草稿生命周期
- 权限 / 审批流
- 业务操作按钮
- API payload 序列化 / 反序列化
- 列表 / 搜索 / 导出

### Phase 1 冻结期内禁止（Phase 2 再议）

- linkage 默认值执行逻辑
- subform 高级规则（required / relation / formula）
- 完整校验规则集
- Cube field.key 内置兼容
- 公式引擎实现（保持在 `features/formula-editor/runtime`）

### Phase 2 允许扩展的方式

- 扩展 `validate()` 的 errors 内容，**保持** `{ valid, errors }` 形状
- 在 `runtime-container` / `validate-runtime` / `controls` 内增量实现
- **不新增** FormRuntime 业务 props（如 `onSubmit`、`permissions`）

---

## 模块内部导出（非业务契约）

`index.ts` 另导出 `RuntimeField`、`RuntimeRenderer`、`RuntimeContainer`、`controls/*`、`runtimeRegistry`、subform utils 等，供模块内扩展与测试。**业务页面不应直接依赖这些导出。**

---

## 相关文件

| 文件 | 职责 |
|------|------|
| `form-runtime.vue` | 编排入口 |
| `runtime-renderer.vue` | 节点分发 |
| `runtime-field.vue` | 字段包装 |
| `runtime-container.vue` | tabs / subform |
| `context.ts` | DI keys、RuntimeScope |
| `types.ts` | FormRuntimeMode、readonly 解析 |
| `utils/validate-runtime.ts` | validate 实现 |
| `utils/grid-span.ts` | 12 列 span |
| `utils/dialog-fields.ts` | select_data dialogFields 映射 |

---

## 版本

- **Phase 1 冻结**：Step 12（含 Step 8.5 Preview 布局修复；Step 12.7–12.12 Preview 语义与 dead logic 清理）
- 变更本契约前需评审对 PreviewDrawer、Column Preview 及计划中的 Cube 接入的影响
