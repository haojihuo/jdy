# 计划模式 B 块（前端）· 对契约 43 的接口说明和改动请求

日期：2026-12-17。前端按契约做完，下面几处契约没写死或会撞车，前端已经两种都认；请 A 块按「建议」定一种，回我一声。

## 1 方案上的计划摘要放哪个键（**请 A 块注意，会撞车**）

- 契约 5.6 写的是 `proposal.plan: {id, status, …} | null`。但方案上**已经有** `plan: {summary, items}`（`GenerationPresenter::proposal()` 第 315 行，PlainReply 之后原样输出），工作台方案卡标题、悬浮窗 `jdy2/cube-ai/ui/plan-card.vue` 都在读 `plan.items`。覆盖掉的话悬浮窗方案卡会崩。
- **建议**：计划摘要放新键 `proposal.plan_summary`，`plan` 保持原样。
- 前端现状：`planSummaryOf()` 先认 `plan_summary`；没有时，`plan` 长得像计划摘要（有 `id` 数字、`groups` 数组）也认。工作台老卡片读 `plan` 时也做了兜底（`legacyPlanOf()`），覆盖了也不崩；悬浮窗不是 B 块的文件，没改。
- 方案卡要直接在卡上处理会失效项（三个按钮），需要摘要里带 `invalid`（结构同 preview 的 `invalid[]`）和 `losses`；不带时卡上只显示「有 N 处会失效」+〔去原型里选处理办法〕，处理在原型里做。**建议带上**。

## 2 accept 被拦时 `focus_form` / `preview_hash` 放哪

契约 5.1 写的是 `plan.invalid_pending + data.focus_form`、`plan.stale + 新 preview_hash`。前端三处都认：回应顶层 `focus_form` / `preview_hash`、`rejected[0].focus_form` / `rejected[0].preview_hash`、`rejected[0].data.focus_form`。**建议**放顶层（和 `kind` 同级）。走回合（202）时，done 事件载荷里也请带上 `rejected[]` 的 `code`（现在前端把对象里的 `message` 当原因显示，`code` 用来认 `plan.*`）。

## 3 /refine、/resolve 回什么

前端按 `answer` 一样处理：可以是 202 回合，也可以是直接结果；之后重拉 `proposals/pending`，方案 id 变了就自动换成新一版原型、回到总览、只闪 `changed_since_previous` 的。请确认 refine / resolve 会把用户那句话（resolve 是服务端拼的固定句子）落成一条用户消息，不然对话里看不到他说了什么。

## 4 过期方案的〔重新出一版〕

契约 2.3 说过期时只剩〔重新出一版〕〔不要了〕，没写调哪个接口。前端现在调 `POST …/refine`，`text` = 「系统改过了，请按现在的系统重新出一版方案」。如果后端对 expired 计划的 refine 要拒，请告诉我换成什么。

## 5 其他前端读的字段（契约里有，列出来方便对）

- `GET /sessions/{s}` 的 `session.edit_mode`、`GET …/studio-caps` 的 `edit_mode`：前端先用会话里的，没有再用能力接口的；PUT 回来的值在会话下次刷新前优先。
- `POST /chat` 只在 `edit_mode.applicable=true` 时带 `edit_mode`，首次搭建时不带，免得把「没选过」记成「选了直接改」。
- `message.edit_mode`、`message.payload.audit.plan`（第 6 节结构）。有 `audit.plan` 时，前端把正文里以「和原型对账」开头、到空行为止的那一段去掉，改画成按单据分组的框；**所以请后端回复里那一段前后留空行**。
- `/impact` 失败或超时：前端把还挂着 pending 的说成「已有数据的条数没查到，删除前请自己确认」，不写 0。
- `folded_related > 0`：前端会先把 `cards[]` 里 `state=related` 的卡片收起来，点「还牵涉 N 张，点开看」再画出来。**所以请折叠的灰卡片仍然放在 `cards[]` 里**，只用 `folded_related` 告诉前端有几张。
