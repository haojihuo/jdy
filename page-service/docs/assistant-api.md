# 自定义页面 · AI 助手的接口约定

给工作台界面（对话面板）用。后端在 `jdy2\page-service\app\Page\Assistant\**`。

**改动记录**（改了接口就在这里记一行）

- 2026-12-06 01:45 初稿（接口和事件的样子先定下来，后端还在写；标了「待实现」的以这份为准去做）。
- 2026-12-06 03:15（本机的钟，和上面一条同一个钟；北京时间 19:15）后端做完、部署到开发服务器后对了一遍，改了四处（①③④ 是把文档改成和实际一样，② 是把后端改成和文档一样）：
  ① 截图号是**数字**（`screenshot` 事件的 `id`、`shots/{截图号}` 回的 `id` 都是 `7` 这样的数，不是 `"s-3-1"`）；
  ② `step` 的状态确实只有 `running | ok | failed` 三种——提问、交方案这两步在问题 / 方案摆出来时就记 `ok`
     （早先的后端在等人时记的是 `waiting`，已改掉）；任务被停掉时这两步仍是 `ok`，作废记在 `question.answered = {void: true}` / `plan.status = void` 上；
  ③ `error.code` 补了 `UNFINISHED`；
  ④ `state.run_usage` 在 `idle` 时不是 `null`，是刚结束的那一轮的用量（多一个 `run_id`）；从没跑过才是 `null`。

---

## 0. 先看这几条

1. 都在网关 `/api/v1/pages/{页面号}/assistant/…` 下，带登录。网关现有的转发（`/api/v1/pages/{path?}`）盖得住，**网关不用改**。
   网关只转 JSON、超时 60 秒；这里的接口都是马上回的，干活在后台进程里。
2. **不用 SSE，轮询**：`GET thread?after=<上一次回答里的 cursor>`，有任务在跑时每 1～2 秒问一次，空闲时 5～10 秒或者不问。
3. **事件会变**：正在说的话（`assistant_text`）会变长，步骤（`step`）会从 `running` 变成 `ok`，问题（`question`）会从没答变成答了，
   方案（`plan`）会从 `pending` 变成 `accepted`。变了的事件会**带着原来的 `seq` 再给一次**。
   所以前端**按 `seq` 覆盖**（有就换、没有就加，按 `seq` 排），不要只往后追加。
   `after` 传的是上一次回答里的 `cursor`（不是最大的 `seq`；`last_seq` 和 `cursor` 是同一个数，留着是为了对上最早说好的名字）。
4. 谁能用：这家企业在名单里（先只给我们交付用）+ 调用的人有这个页面的设计权限（和存版本、发布同一个判断）。
   名单外的企业：`state` 回 `enabled: false` 和原因，别的接口回 403 `ASSISTANT_DISABLED`。
5. 助手只写这个页面的**草稿版本**，不发布。发布还是 `POST /pages/{id}/publish`（人点）。
6. 助手每编译通过一次就存一版（`origin = "ai"`），页面的「当前版本」跟着变——预览那一栏照旧用
   `GET /pages/by-column?system_id=&column_id=&version_id=<事件里的 version_id>` 看这一版。

---

## 1. 接口

### 1.1 `GET /pages/{id}/assistant/state`

```json
{
  "enabled": true,
  "reason": null,
  "status": "idle",
  "run_id": null,
  "model": "kimi-k3.1-pro",
  "fallback_in_use": false,
  "activity": null,
  "cursor": 37,
  "usage": { "calls": 12, "input_tokens": 51234, "output_tokens": 7012, "points": 58.3 },
  "run_usage": null,
  "consent": { "external_ai": true },
  "limits": { "max_rounds": 30, "max_work_seconds": 1200, "max_screenshots": 2, "max_message_chars": 4000 }
}
```

| 字段 | 说明 |
|---|---|
| `enabled` / `reason` | 能不能用。`false` 时 `reason` 是一句能直接给人看的话（「这家企业还没有开通页面助手」「页面助手还没有配置好（缺模型密钥）」）。 |
| `status` | `idle` 没有任务；`running` 在干活（含排队等后台进程接手）；`waiting_user` 在等人回答问题；`waiting_plan` 在等人确认方案。 |
| `run_id` | 当前这一轮任务的号（`idle` 时是 `null`）。等人回答、确认方案期间还是同一个号。 |
| `model` | 这一轮（没有任务时是「下一轮会用的」）型号。 |
| `fallback_in_use` | 这一轮是不是在用备用型号。 |
| `activity` | 现在正在干什么，给「别让人以为它死了」用：`{ "kind": "thinking" | "writing" | "tool" | "queued", "label": "思考中…", "since": "2026-12-06 17:45:10", "seconds": 23 }`；没在干活是 `null`。 |
| `cursor` | 现在的游标（见 `thread`）。 |
| `usage` | 这个页面的助手累计：模型调用次数、输入 / 输出 token、点数。 |
| `run_usage` | 当前这一轮的：`{ run_id, rounds, calls, input_tokens, output_tokens, points, work_seconds, screenshots }`。**`idle` 时是刚结束的那一轮的**（界面可以拿来显示「这一轮用了多少」，`run_id` 是那一轮的号）；这个页面从来没跑过才是 `null`。 |
| `consent.external_ai` | 这家企业有没有开「外部 AI 授权」。没开时助手只看字段结构、截图用假数据（界面上可以提示一句）。 |
| `limits` | 几个上限，给界面显示用。 |

### 1.2 `GET /pages/{id}/assistant/thread?after=<cursor>`

```json
{
  "events": [ { "seq": 12, "type": "assistant_text", "at": "2026-12-06 17:45:33", "run_id": 3, "id": "t-3-2", "text": "我先看看这个系统里有哪些表单…", "streaming": true } ],
  "cursor": 41,
  "last_seq": 41,
  "status": "running",
  "run_id": 3,
  "activity": { "kind": "tool", "label": "正在看《隐患上报与治理》的字段", "since": "…", "seconds": 2 },
  "fallback_in_use": false
}
```

- `after` 不传或传 0：从头给（最多最近 500 条，更早的不给）。
- `events`：`after` 之后**新加的和变了的**事件，按 `seq` 从小到大。**按 `seq` 覆盖**。
- `cursor`：下一次的 `after`。没有新东西时 `events` 是空的、`cursor` 不变。

### 1.3 `POST /pages/{id}/assistant/messages`　`{ "text": "做一块隐患治理大屏" }`

回 `202 { "run_id": 3, "status": "running", "cursor": 38 }`。

- `text` 1～4000 字。
- 这个页面有任务在跑（`running`）：`409 ASSISTANT_BUSY`。
- **在等回答（`waiting_user`）时发消息**：当成对所有还没答的问题的文字回答，任务接着做，回 `202`、同一个 `run_id`。
- **在等确认方案（`waiting_plan`）时发消息**：当成「打回去改」的意见（等于 `plan` 接口的 `revise`），回 `202`。
- 企业的 AI 额度不够：`409 AI_QUOTA_EXCEEDED`；套餐里没有 AI：`403 AI_NOT_IN_PLAN`（`message` 是 AI 服务给的那句话）。

### 1.4 `POST /pages/{id}/assistant/answers`　`{ "question_id": "q-3-1", "option_id": "b", "text": "每人每月最多 2 次" }`

- `option_id`、`text` 至少给一个；问题不让自己填（`allow_text: false`）时只收 `option_id`。
- 回 `200 { "status": "waiting_user" | "running", "pending": 1, "cursor": 40 }`：`pending` 是还有几个问题没答；都答完了任务自己接着做（`status` 变 `running`）。
- 问题不存在、已经答过、不是在等回答：`409 ASSISTANT_NOT_WAITING`。

### 1.5 `POST /pages/{id}/assistant/plan`　`{ "plan_id": "p-3-1", "decision": "accept" | "revise", "feedback": "排行榜不要，换成趋势图" }`

- `revise` 时 `feedback` 必填（1～2000 字）。
- 回 `200 { "status": "running", "cursor": 44 }`。方案不存在、已经定过：`409 ASSISTANT_NOT_WAITING`。

### 1.6 `POST /pages/{id}/assistant/stop`

回 `200 { "status": "idle" | "running", "cursor": 45 }`。在等人的任务马上停；正在干活的几秒内停下（停下来以后 `thread` 里多一条 `notice`，`status` 变 `idle`）。没有任务也回 200。
已经编译通过存下来的版本留着。

### 1.7 `POST /pages/{id}/assistant/reset`

清空这个页面的对话（事件、助手记着的上下文）；**版本不动**。有任务在跑回 `409 ASSISTANT_BUSY`（先停）。回 `200 { "status": "idle", "cursor": 0 }`。

### 1.8 `GET /pages/{id}/assistant/shots/{截图号}`

网关只转 JSON，所以截图不是图片地址，是这个接口回的一段 JSON：

```json
{ "id": 7, "mime": "image/png", "width": 1440, "height": 900, "bytes": 183422, "data": "<base64>" }
```

`截图号` 是数字（`screenshot` 事件里的 `id`）。

前端拼成 `data:image/png;base64,…` 放进 `<img>`。只有能设计这个页面的人取得到；截图只留最近 20 张，更早的回 `404`。

### 1.9 错误

都是 `{ "code", "message" }`，`message` 是能直接给人看的中文。

| 状态码 | `code` | 什么时候 |
|---|---|---|
| 403 | `ASSISTANT_DISABLED` | 这家企业不在名单里 |
| 403 | `PAGE_FORBIDDEN` | 没有这个页面的设计权限 |
| 404 | `PAGE_NOT_FOUND` | 没有这个页面（别的企业的页面也是这个） |
| 409 | `ASSISTANT_BUSY` | 有任务在跑 |
| 409 | `ASSISTANT_NOT_WAITING` | 回答 / 确认方案的时候它没在等 |
| 409 / 403 | `AI_QUOTA_EXCEEDED` / `AI_NOT_IN_PLAN` | 企业的 AI 额度 |
| 422 | `VALIDATION_FAILED` | 参数不对 |
| 503 | `ASSISTANT_NOT_CONFIGURED` | 服务器上没配模型密钥 |

---

## 2. 事件

每条都有：`seq`（这个页面里从 1 往上编）、`type`、`at`（`YYYY-MM-DD HH:mm:ss`，北京时间）、`run_id`。下面只列各自多出来的字段。

### `user_message`

`{ text, user_id, user_name }`

### `assistant_text`

`{ id, text, streaming }`　助手对人说的话。边出边存：同一条的 `text` 会变长，`streaming: false` 表示这段说完了。Markdown 不保证有，按纯文字显示、保留换行就行。

### `step`

`{ id, tool, label, status: "running" | "ok" | "failed", detail? }`

- `label` 是给人看的话：「看这个系统里有哪些表单和数据流」「看《隐患上报与治理》的字段」「写页面代码（已写 3,200 字）」「编译检查」「看预览截图」。
- `detail`：一句结果（「12 个字段」「编译通过」「3 处错误」「改了 2 处」），失败时是原因。
- `tool` 的取值：`list_sources`、`get_fields`、`sample_rows`、`ask_user`、`propose_plan`、`save_manifest`、`write_page`、`edit_page`、`read_page`、`build`、`screenshot`、`done`。界面可以拿它选图标，别的不用管。
- `ask_user`、`propose_plan` 这两步在问题 / 方案摆到人面前时就是 `ok`（人回答、确认以后 `detail` 会换成回答的内容或者确认的结果）；
  在等人看的是任务的 `status`（`waiting_user` / `waiting_plan`）和那条 `question` / `plan` 事件，步骤没有「等待」这个状态。
  一轮任务结束（做完、失败、被停）时还在 `running` 的步骤会变成 `failed`（`detail` 是「已停止」或「没做完」）。

### `question`

`{ id, text, options: [{ id, label }], allow_text, answered }`

- `answered`：没答是 `null`；答了是 `{ option_id, text, at }`；任务被停掉、作废了的问题是 `{ void: true }`（界面上置灰）。
- 一次可能并排来两个问题，都答完才接着做。
- `options` 可能是空的（只能填文字）。

### `plan`

```json
{
  "id": "p-3-1",
  "title": "隐患治理大屏",
  "summary": "给管理层看的一屏：上面五个数字，中间两张图，下面是能筛选的隐患清单。",
  "blocks": [ { "title": "五个数字", "desc": "隐患总数、已关闭、治理中、逾期未整改、重大隐患", "sources": ["detail"] } ],
  "sources": [
    { "key": "hazards", "from_label": "表单《隐患上报与治理》", "fields": ["隐患编号", "隐患位置", "风险等级"], "scope": "全部记录", "personal": false },
    { "key": "mine", "from_label": "表单《隐患上报与治理》", "fields": ["隐患编号"], "scope": "只看整改人是自己的", "personal": true }
  ],
  "notes": ["数据流的统计每 10 分钟重算一次"],
  "status": "pending",
  "feedback": null
}
```

- `status`：`pending` 等人定；`accepted` 同意了；`revised` 打回去了（`feedback` 是意见）；`void` 任务停了。
- `sources[].personal`：是不是只给本人看的数据。`scope` 是一句人话。
- 界面：卡片 + 「就这么做」「再改改（带输入框）」两个按钮。

### `build`

`{ version_id, ok, errors: [{ line, column, message }] }`　`ok: true` 时 `version_id` 是刚存下来的那一版；`ok: false` 时 `version_id` 是 `null`、`errors` 是错误清单（最多 30 条）。

### `version`

`{ version_id, no, note }`　存了一版（编译通过才存）。预览切到这一版。

### `screenshot`

`{ id, url, width, height, findings: ["…"], data_mode: "real" | "sample" }`　`id` 是数字。

- `url`：`/api/v1/pages/{id}/assistant/shots/{截图号}`（见 1.8，回的是 JSON）。
- `findings`：程序检查出来的问题（「页面上出现了 NaN」「有 1 张图片没加载出来」「表格比卡片宽，右边被裁掉」）；没问题是空数组。
- `data_mode`：`sample` = 企业没开外部 AI 授权，截图里是假数据。

### `notice`

`{ level: "info" | "warning" | "error", text }`　如「Kimi 被限流，这一轮改用备用型号」「已停止」「后台进程中断过，接着做」。

### `done`

`{ summary, version_id }`　这一轮做完了。`summary` 是助手写的「做了什么 / 改了什么」。

### `error`

`{ message, retryable, code? }`　这一轮没做成。`retryable: true` 时界面可以放一个「再试一次」（就是把上一条 `user_message` 再发一遍）。
`code`：`BUDGET_ROUNDS`、`BUDGET_TIME`、`BUDGET_TOKENS`、`REWRITE_LOOP`、`MODEL_DOWN`、`MODEL_REFUSED`、`WORKER_LOST`、`UNFINISHED`（模型改到一半没调工具就停了，草稿还没编译通过）、`INTERNAL`。

---

## 3. 一轮任务大致是什么样

```
user_message                       用户：做一块隐患治理大屏
assistant_text (streaming→false)   我先看看这个系统里有什么…
step list_sources (running→ok)
step get_fields ×3
question                           status = waiting_user，等回答
  ← POST answers
plan                               status = waiting_plan，等确认
  ← POST plan {accept}
step save_manifest
step write_page                    label 里的字数会涨
step build → build{ok:false}       有错就改
step edit_page
step build → build{ok:true} + version
step screenshot → screenshot
step edit_page / build / version   看图发现问题再改
done                               status = idle
```

对话修改（页面已经有内容）是同一个流程，一般没有 `plan`（只改界面不动清单时不用再确认方案；要多读一张表时会再出一张 `plan`）。
