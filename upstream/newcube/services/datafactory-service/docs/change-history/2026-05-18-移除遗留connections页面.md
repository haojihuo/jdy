# 2026-05-18 — 移除遗留 connections 页面

## 修改时间

2026-05-18

## 需求名称

删除未使用的 `/api/v1/data-factory/connections` 相关遗留代码

## 修改目的

该接口从未在本服务 `routes/api.php` 实现；仅早期脚手架页面 `DataFactoryHome.vue` 调用，且未注册到 Vue Router，属于死代码。

## 修改文件列表

| 文件 | 变更类型 |
|------|----------|
| `frontend/src/views/DataFactoryHome.vue` | 删除 |
| `routes/web.php` | 修改（根路径 JSON 提示） |
| `docs/api-file-map.md` | 修改（移除「未实现接口」一节） |
| `docs/project-map.md` | 修改 |
| `docs/page-file-map.md` | 修改 |

## 每个文件的修改内容

- **DataFactoryHome.vue**：整文件删除；曾 `GET /api/v1/data-factory/connections`。
- **web.php**：`docs` 字段改为 `health`、`api_prefix`、`hint`（指向 `/api/v1/flows` 与 SPA）。
- **文档**：删除对 connections / DataFactoryHome 的说明。

## 影响范围

- **页面**：无（该页未挂载路由）
- **接口**：无（后端本无此路由）
- **其它**：Laravel 根 `GET /` JSON 响应文案变化（仅运维探活）

## 测试建议

- `cd frontend && npm run build`
- 访问列表 `/`、设计器 `/designer` 正常
- `curl` 服务根路径确认 JSON 无 connections 字段

## 回滚方案

从 Git 恢复 `DataFactoryHome.vue` 与 `web.php` 对应片段（不推荐）。
