# 2026-05-18 — 清理 Vite 脚手架 HelloWorld

## 修改时间

2026-05-18

## 需求名称

删除未使用的 `HelloWorld.vue` 及专属静态资源

## 修改目的

`HelloWorld.vue` 为 Vite 初始化模板，未被 `App.vue` 或路由引用，与数据工厂业务无关。

## 修改文件列表

| 文件 | 变更类型 |
|------|----------|
| `frontend/src/components/HelloWorld.vue` | 删除 |
| `frontend/src/assets/vite.svg` | 删除（仅 HelloWorld 引用） |
| `frontend/src/assets/vue.svg` | 删除（仅 HelloWorld 引用） |
| `frontend/public/icons.svg` | 删除（仅 HelloWorld 引用） |

**保留**：`frontend/src/assets/join-guide.svg`（**待确认** 是否后续 join 文档使用，当前代码无引用）。

## 每个文件的修改内容

- 移除脚手架演示组件与配套图标，减小仓库噪音。

## 影响范围

- **页面/功能**：无（从未挂载）
- **构建**：`npm run build` 应仍通过

## 测试建议

- `cd frontend && npm run build`
- 打开 `/`、`/designer` 冒烟

## 回滚方案

从 Git 恢复上述文件即可。
