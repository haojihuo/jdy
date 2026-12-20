# 路由架构说明与开发规范

本文档描述当前项目（Vue3 + Elegant Router）的路由分层与协作方式。**后续开发者或 AI 辅助编码修改路由前，请先阅读并遵守本文档。**

---

## 一、当前路由设计原则

当前项目采用以下机制：

1. **Elegant Router 自动生成路由骨架**（扫描 `src/views` 目录）
2. **`views/*/routes.ts` 维护业务 meta 补丁**（按模块拆分）
3. **`src/router/routes/index.ts` 作为唯一聚合点**
4. **不允许手改** `src/router/elegant/routes.ts`、`imports.ts`、`transform.ts`、`src/typings/elegant-router.d.ts`

### 职责划分

| 文件 / 目录                    | 职责                                                                                                                                          |
| ------------------------------ | --------------------------------------------------------------------------------------------------------------------------------------------- |
| `src/router/elegant/routes.ts` | **自动生成**。只负责 `path`、`name`、`component`、`layout`、`title`、`i18nKey` 等骨架信息                                                     |
| `src/views/*/routes.ts`        | **模块级 meta 补丁**。只负责 `icon`、`order`、`hideInMenu`、`multiTab`、`constant` 等业务配置                                                 |
| `src/router/routes/index.ts`   | **唯一聚合点**。合并 `generatedRoutes`、`frameworkCustomRoutes`、`moduleRoutePatches`，输出 `createStaticRoutes()`                            |
| `src/router/routes/patch.ts`   | 提供 `applyRouteMetaPatches`（meta 补丁合并）及 `applyFrameworkBlankLayout`（login / 403 / 404 / 500 的 blank 布局修正）                      |
| `build/plugins/router.ts`      | 配置 Elegant Router 生成规则。`onRouteMetaGen` **只允许**生成 `title` 和 `i18nKey`；`403`、`404`、`500` 可保留 `constant: true`（框架内置页） |

### 聚合流程（简要）

```
generatedRoutes（elegant 自动生成）
  + frameworkCustomRoutes（如 exception.ts）
  → applyFrameworkBlankLayout（框架页 blank 布局修正）
  → applyRouteMetaPatches（合并 views/*/routes.ts 补丁）
  → createStaticRoutes() → constantRoutes / authRoutes
```

---

## 二、禁止事项

1. **禁止手改** `src/router/elegant/routes.ts`
2. **禁止手改** `src/router/elegant/imports.ts`
3. **禁止手改** `src/router/elegant/transform.ts`
4. **禁止手改** `src/typings/elegant-router.d.ts`
5. **禁止在 generated 文件里写** `icon` / `order` / `hideInMenu` / `multiTab` / `constant`（业务 meta 一律放模块 `routes.ts`）
6. **禁止新建第二套路由聚合文件**，例如 `src/router/modules/index.ts`
7. **禁止把业务 meta 同时写在** `elegant/routes.ts` **和** `views/*/routes.ts`（避免双轨维护）
8. **禁止删除** `exception.ts`、`builtin.ts`、`_builtin/403`、`404`、`500`、`iframe-page`，除非已确认并完成框架异常页重构

---

## 三、新增页面规范

### 示例：在 `basic-settings` 下新增「数据工厂设置」

**1. 新建页面目录**

```
src/views/basic-settings/data-factory/index.vue
```

**2. 等待 elegant-router 自动生成骨架**

启动 `pnpm dev` 后，watcher 会更新 generated 文件，预期：

| 字段        | 值                                 |
| ----------- | ---------------------------------- |
| `name`      | `basic-settings_data-factory`      |
| `path`      | `/basic-settings/data-factory`     |
| `component` | `view.basic-settings_data-factory` |

**3. 在模块 `routes.ts` 中仅增加 meta 补丁**

文件：`src/views/basic-settings/routes.ts`

```ts
import type { RouteMetaPatch } from '@/router/routes/patch';

export const basicSettingsRoutePatches: RouteMetaPatch[] = [
  // ...已有补丁
  {
    name: 'basic-settings_data-factory',
    meta: {
      localIcon: 'menu-data-factory',
      order: 5,
    },
  },
];

export default basicSettingsRoutePatches;
```

**4. 在 `src/router/routes/index.ts` 中确认已 import 该模块补丁**（`basic-settings` 已接入则无需改聚合文件）

**5. 不需要、也不允许手动修改** `src/router/elegant/routes.ts`

**6. 后端菜单**（若需展示）：在 `/api/v1/users/menu` 返回 `routeKey: "basic-settings_data-factory"`，前端会按本地路由存在性校验后展示。

---

## 四、修改菜单图标 / 排序 / 隐藏规范

| 需求                | 修改位置                     | 示例                                        |
| ------------------- | ---------------------------- | ------------------------------------------- |
| 改 `icon` / `order` | 对应模块 `views/*/routes.ts` | `meta: { icon: '...', order: 1 }`           |
| 隐藏菜单            | 模块 `routes.ts`             | `hideInMenu: true`                          |
| 免登录公共路由      | 模块 `routes.ts`             | `constant: true`（如 `login`）              |
| 多标签页            | 模块 `routes.ts`             | `multiTab: true`（如 `cube_system-manage`） |

**不要改 generated 文件。** 改完后执行 `pnpm dev` 确认菜单与路由行为正常。

---

## 五、login / home 特殊说明

- **`login` 已从 `_builtin` 拆出**至 `src/views/login`
- **`src/views/login/routes.ts`** 负责 `constant: true`、`hideInMenu: true`（免登录、不出现在侧栏）
- **`src/views/home/routes.ts`** 负责 `icon`、`order`
- **`home` / `login` 的业务 meta 不应再出现在** `src/router/elegant/routes.ts`（骨架仅 `title` + `i18nKey`）
- **`/login` 未登录可访问**，不代表系统免登录；**业务页面仍须登录**，由路由守卫与 `meta.constant` 控制
- 全量重生后，login / 403 / 404 / 500 的 **blank 布局** 由 `applyFrameworkBlankLayout` 在聚合层修正，无需手改 generated 文件

### 当前已接入模块补丁的文件

- `src/views/login/routes.ts`
- `src/views/home/routes.ts`
- `src/views/basic-settings/routes.ts`
- `src/views/cube/routes.ts`
- `src/views/form-designer/routes.ts`（可为空数组占位）
- `src/views/platform-manage/routes.ts`
- `src/views/org-permission/routes.ts`
- `src/views/user-center/routes.ts`（可为空数组占位）

---

## 六、\_builtin 和 exception 说明

### `_builtin`（框架内置页）

仅保留：

- `src/views/_builtin/403`
- `src/views/_builtin/404`
- `src/views/_builtin/500`
- `src/views/_builtin/iframe-page`

**不要**把业务模块页面放在 `_builtin` 下。

### `exception.ts`（菜单下异常演示）

- 提供 `/exception` 父级及 `/exception/403`、`/exception/404`、`/exception/500`
- 子页复用 `view.403` / `view.404` / `view.500` 组件

### `builtin.ts`（Vue Router 内置）

- `root`：重定向到首页（`VITE_ROUTE_HOME`）
- `not-found`：`/:pathMatch(.*)*` 兜底，未匹配路径最终落到 404 组件

### 404 多入口（框架设计，非重复路由）

| 入口       | path               | 说明                     |
| ---------- | ------------------ | ------------------------ |
| 独立常量页 | `/404`             | generated 路由 `404`     |
| 菜单子页   | `/exception/404`   | `exception.ts`           |
| 兜底       | `/:pathMatch(.*)*` | `builtin.ts` `not-found` |

HTTP 错误跳转（如 `service/request`）通常使用 `/exception/403|404|500`。

---

## 七、重新生成 generated 路由的正确方式

**仅在**修改 `build/plugins/router.ts` 或路由生成规则、且需清除历史 meta 锁定时，才需要全量重生。

### 步骤

1. **停止** `pnpm dev`
2. **删除**以下文件（不要手改其内容，而是删除后触发重生）：
   - `src/router/elegant/routes.ts`
   - `src/router/elegant/imports.ts`
   - `src/router/elegant/transform.ts`
   - `src/typings/elegant-router.d.ts`
3. 执行 **`pnpm dev`**，等待 `[elegant-router] watcher ready`
4. **检查** generated 文件：
   - 业务路由 meta 仅含 `title`、`i18nKey`
   - `403` / `404` / `500` 含 `constant: true`
   - `home` / `login` **不含** `icon` / `order` / `hideInMenu` / `constant`（由模块 `routes.ts` 补丁提供）
5. 执行 **`pnpm lint`** 和 **`pnpm typecheck`**

> 注意：Elegant Router 合并策略会**保留**旧 `routes.ts` 中的 meta；若未删除文件直接 `pnpm dev`，历史 `icon` / `hideInMenu` 等可能无法自动清除。

---

## 八、AI 编码注意事项

如果使用 **Cursor / AI** 修改路由，**请先阅读本文档**。

AI 修改路由时必须遵守：

1. **先判断**是「新增页面」还是「修改菜单 meta」
2. **新增页面** → 改 `src/views` 目录结构，等待 elegant 自动生成骨架
3. **修改菜单 meta** → 改对应 `views/*/routes.ts`，**不**改 generated 文件
4. **不直接改** `src/router/elegant/*` 与 `src/typings/elegant-router.d.ts`
5. **不创建**第二套路由聚合系统
6. **修改后必须输出**：
   - 修改文件列表
   - 是否改动 generated 文件（应为「否」，全量重生除外）
   - 新增 `route name` / `path`（若适用）
   - 是否更新模块 `routes.ts`
   - `pnpm lint` / `pnpm typecheck` 结果

---

## 九、总结

**路由骨架归 Elegant Router 自动生成，业务 meta 归模块 `routes.ts` 管理。不要混写，不要手改 generated 文件。**
