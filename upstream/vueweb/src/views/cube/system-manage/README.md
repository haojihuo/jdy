# System Manage

系统管理运行模块。

负责根据发布配置决定表单运行模式，并承载不同运行页面。

## 目录结构

```text
system-manage/
├── index.vue
├── components/
├── pages/
│   ├── data-manage/
│   └── create-only/
├── runtime/
├── service/
└── types.ts
```

### `index.vue`

入口组件：

- 加载 system-manage 页面上下文
- provide 页面状态
- 根据 runtimeMode 分发运行页面

### `components/`

公共组件：

- `sidebar.vue` — 左侧栏目树
- `share-link-dialog.vue` — 分享链接弹框（Demo 阶段）

### `pages/`

不同运行模式页面。

#### `pages/data-manage`

数据管理模式。

支持：

- 数据列表
- 搜索
- 新增
- 编辑
- 删除
- FormRuntime 弹框

#### `pages/create-only`

仅添加数据模式。

用于：

- 只填写表单
- 提交新增数据
- 分享链接入口

### `runtime/`

Cube 与 FormRuntime 的适配层。

职责：

- schema 解析
- model 转换
- payload 构建
- 实例提交数据转换

### `service/`

页面状态和业务服务。

包含：

- 页面状态管理
- API 加载
- `resolveRuntimeMode` — 将 effective-access 的 data_scope 映射为运行模式
- inject key

### `types.ts`

system-manage 相关类型定义。

---

## 运行模式

运行模式由 **当前用户对该栏目的有效 data_scope** 决定（服务端匹配，前端不再自行比对 scopes）：

```text
fetchFormPublishEffectiveAccess → { data_scope, can_* }
    ↓
resolveRuntimeMode(data_scope)
    ↓
create-only | data-manage
```

| 当前用户 data_scope | 运行模式 |
|---|---|
| `add_only` | `create-only`（仅表单添加页） |
| `manage_own` / `manage_dept` / `manage_all` | `data-manage`（列表页；数据范围由后端强制） |
| 无权限 / 请求失败 | `data-manage`（兜底） |

---

## 与 FormRuntime 关系

system-manage **不负责**表单渲染。

```text
发布配置
    ↓
system-manage
    ↓
加载 FormSchema
    ↓
FormRuntime
    ↓
提交数据
```

**FormRuntime 负责：**

- 字段渲染
- 校验
- 默认值
- 数据转换

**system-manage 负责：**

- 页面模式
- 数据管理
- 业务编排

---

## 分享能力说明

当前分享为 Demo 阶段。

**已实现：**

- 分享入口
- 分享链接生成
- 分享页面打开
- FormRuntime 渲染

**未实现：**

- 后端 token
- 分享记录
- 权限
- 有效期
- 分享管理

后续如扩展分享能力，从 `src/views/share` 模块继续开发。
