# 工作台界面这边想让后端补的东西

工作台界面（`overlay\vueweb\src\views\custom-page\**`）在做的时候发现的、要动 `page-service\app` 才能做好的地方。
界面这边都留了退路，后端没补之前不会坏，只是差一截。补了以后在对应那条后面写一句「已补」。

**改动记录**

- 2026-12-06 01:50 初稿，两条。
- 2026-12-06 02:35 后端（助手后端子任务）：两条都**已补**，本地自动测试过了，随助手后端一起部署到开发服务器。
  第 1 条：`sources[]` 每项多了 `column_id`（表单是栏目号，数据流是 `null`）；第 2 条：版本列表和单个版本多了 `created_by_name`（查不到是 `null`）。

---

## 1. `by-column` 回的数据源里带上表单的栏目号（`sdk.open` 按数据源名字打开记录要用）

**要什么**：`App\Http\Controllers\Present::sources()` 每个数据源多一个键

```php
'column_id' => ($s['kind'] ?? '') === 'form' ? (int) ($s['column_id'] ?? 0) : null,
```

（表单的数据源给它读的那个栏目号；数据流给 `null`。`resolved['sources']` 里本来就有 `column_id`，见 `ManifestValidator` 第 221～225 行。）
这样 `GET /pages/by-column`、`GET /pages/{id}/versions/{vid}`、`POST /pages/check` 回的 `sources[]` 里都会有。

**为什么**：`sdk.open` 改成了 `sdk.open({ source: 'hazards', record: row._id })`——页面只说数据源的名字，
由平台（宿主 `host.vue`）找到它读的是哪个栏目，再打开那一条记录的查看窗口。宿主手里只有 `by-column` 回的 `sources[]`，里面现在没有栏目号。

栏目号不算要瞒着页面的东西（页面拿不到 `sources[]` 以外的；这个号只在宿主里用，不往沙箱里发——宿主给页面的 `boot` 数据里我会把它去掉），
固定条件、表单定义号、字段内部编号照旧不给。

**没补之前界面怎么办**：有设计权限的人（工作台里、栏目配置的预览里、管理员在系统里打开），宿主另外取这一版的清单（`GET /pages/{id}/versions/{vid}`）
自己从 `from.form` 里认栏目号，能打开；**没有设计权限的普通成员**点了只会看到一句「这条记录暂时打不开」。所以这一条不补，普通成员用不了「点一行看详情」。

## 2. 版本列表里带上「谁存的」的名字

**要什么**：`GET /pages/{id}/versions`（和 `…/versions/{vid}`）每一版多一个 `created_by_name`（成员姓名；查不到给 `null`）。

**为什么**：工作台「版本」页要显示「第几版、谁、什么时候、AI 还是手改」。现在只有 `created_by`（用户号）。

**没补之前界面怎么办**：是自己存的显示「我」，助手存的（`origin = "ai"`）显示「页面助手」，别人存的显示「成员 #用户号」。
