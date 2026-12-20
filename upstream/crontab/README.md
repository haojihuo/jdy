# Crontab API 服务

基于 **PHP + H2O** 的后端接口，供独立 **Vue / 云平台** 调用。能力包括：消息推送任务、企业多租户、Crontab 生成与同步、多协议网关、协议配置存储、MQTT 站内信（用户收件箱）、企业筛选/预计接收人、微信客服消息与模板消息。

本仓库为 **API-only**（无 SSR 后台页面）。完整字段与 curl 示例见 [`apidoc.html`](./apidoc.html)（OpenAPI **v2.13.0**）。

| 项 | 说明 |
|----|------|
| 应用版本 | 0.1.0（`configs/common.php`） |
| 运行环境 | PHP **8.2+**、MySQL **8.4.x**、Linux、`pdo_mysql` |
| API 域名 | `https://crontab.jdyclouds.com` |
| 云平台 Vue | `https://cloud.jdyclouds.com` |
| 云平台 API（出站） | `https://mp.jdyclouds.com` |
| MQTT WebSocket | `wss://crontab.jdyclouds.com/mqtt`（Nginx 反代 Broker `8083`） |
| 代码仓库 | https://gitee.com/lwenguang234/crontab.git |

---

## 津点云平台仓库结构

津点云低代码平台由下列 **6 个独立 Git 仓库** 组成。本仓库（`crontab`）负责定时任务、消息推送、协议网关与 MQTT 站内信。

| 模块 | 仓库 | 技术栈 | 线上入口 |
|------|------|--------|----------|
| 定时任务 / 消息推送 | [lwenguang234/crontab](https://gitee.com/lwenguang234/crontab.git) | PHP 8.2 + H2O | `https://crontab.jdyclouds.com` |
| 前端 Vue（PC） | [jdy_ddjfb/vueweb](https://gitee.com/jdy_ddjfb/vueweb.git) | Vue3 + Vite7 + TypeScript + Element Plus | `https://cloud.jdyclouds.com` |
| 后端（低代码平台） | [jdy_ddjfb/newcube](https://gitee.com/jdy_ddjfb/newcube.git) | Laravel 11 网关 + 微服务 | `https://mp.jdyclouds.com`（API）· `https://cube.jdyclouds.com`（魔方表单） |
| AI 智能体 | [jdy_ddjfb/llm_customer_service](https://gitee.com/jdy_ddjfb/llm_customer_service.git) | Python 3.10+ · FastAPI · LangGraph | 表单设计对话（默认 `:5005`） |
| 移动端源码 | [jdy_ddjfb/vue_uniapp](https://gitee.com/jdy_ddjfb/vue_uniapp.git) | Vue3 + UniApp H5 | 与 PC 共用后端 API |
| 移动端 dist 包 | [jdy_ddjfb/vue_uniapp_dist](https://gitee.com/jdy_ddjfb/vue_uniapp_dist.git) | UniApp H5 构建产物 | 由 `vue_uniapp` 构建后发布 |

### 总览

```mermaid
flowchart TB
  subgraph clients ["客户端"]
    vueweb["vueweb<br/>PC 低代码前端"]
    uniapp["vue_uniapp<br/>移动端源码"]
    unidist["vue_uniapp_dist<br/>H5 构建产物"]
  end

  subgraph platform ["津点云平台服务"]
    newcube["newcube<br/>平台网关 + 原子微服务"]
    crontab["crontab<br/>定时任务 / 消息 / 协议网关"]
    llm["llm_customer_service<br/>表单设计智能体 / 客服"]
  end

  uniapp -->|"npm/HBuilderX 构建"| unidist
  vueweb -->|"/api/v1 鉴权与业务"| newcube
  vueweb -->|"消息推送 / MQTT"| crontab
  vueweb -->|"表单 AI 对话"| llm
  unidist -->|"登录 / 表单运行态 / OSS"| newcube
  crontab -->|"auth/me · 客户 · 成员"| newcube
  crontab -->|"表单实例兜底 URL_CUBE"| newcube
  crontab -->|"微信客服消息 / 模板消息"| newcube
  newcube -->|"字段编码器 / 数据工厂调度"| crontab
```

### 调用关系

```mermaid
flowchart LR
  U[浏览器 / 微信 H5] --> vueweb
  U --> unidist

  vueweb -->|"VITE_API_BASE_URL<br/>mp.jdyclouds.com"| GW[newcube backend 网关]
  vueweb -->|"VITE_CRONTAB_API_BASE_URL<br/>crontab.jdyclouds.com/web"| CR[crontab Api]
  vueweb -->|"VITE_AI_API_BASE_URL"| AI[atagent form_designer]

  unidist -->|"auth / forms / org / oss"| GW

  CR -->|"Bearer Token 出站"| GW
  GW -->|"Acceptfieldeditor · addfactorymessage"| CR
  vueweb -->|"站内信 MQTT wss://crontab.../mqtt"| MQTT[crontab Broker]
  CR --> MQTT
  GW -->|"表单事件 MQTT"| NCMQTT[newcube Mosquitto]
```

### 各仓库目录（摘要）

#### 1. crontab — 定时任务项目（本仓库）

```
crontab/
├── apps/unit/controllers/     Api / Protocolapi / Protocolstorage
├── apps/unit/models/          Timingtask / Company / 协议网关
├── configs/                   common.php · db.php · protocol_api.php
├── web/index.php              HTTP 入口 /web/{Controller}.{action}
├── mqtt/                      站内信发布 / 订阅
├── sendmessage.php            平台端 cron
├── sendcompanymessage.php     企业端 cron
├── runfactory.php             数据工厂 HTTP 调度
└── apidoc.html
```

更完整的本仓库树见下文「目录结构」。

#### 2. vueweb — 前端 Vue 项目

PC 低代码控制台（Soybean Admin 骨架）。开发端口 `8089`，API 指向 `mp.jdyclouds.com`，消息指向本 crontab 服务。

```
vueweb/
├── src/
│   ├── views/
│   │   ├── form-designer/         表单设计器（含 AI 辅助）
│   │   ├── cube/                  魔方 / 系统管理
│   │   ├── basic-settings/        数据工厂、审批流、消息推送、二维码
│   │   ├── message-service/       消息中心 / 推送管理
│   │   ├── platform-manage/       客户、套餐、合同、平台推送
│   │   ├── org-permission/        组织与权限
│   │   ├── approval-app/          审批应用
│   │   └── user-center/           个人中心 / 微信绑定
│   ├── service/                   HTTP 封装
│   ├── store/  router/  layouts/
│   └── components/
├── packages/                      axios / hooks / utils 等 workspace 包
├── docs/
└── package.json                   Vue3 · Vite7 · pnpm
```

#### 3. newcube — 后端项目

Laravel 11 平台网关 + 可拆分原子微服务。`ATOMIC_MODE=local` 进程内跑 LowCode；`remote` 时转发到各 `*-service`。

```
newcube/
├── backend/                       平台网关（/api/v1、鉴权、ATOMIC_MODE）
├── services/
│   ├── metadata-service/          元数据 :9101
│   ├── forms-service/             表单 Schema / 实例 :9102
│   ├── workflow-service/          流程 :9103
│   ├── rules-service/             规则 :9104
│   ├── orchestration-service/     编排 :9105
│   ├── users-service/             用户 :9106
│   ├── company-service/           企业 :9107
│   ├── orders-service/            订单 :9108
│   ├── oss-service/               文件 :9109
│   ├── datafactory-service/       数据工厂 :9110
│   └── edition-service/           版本 :9111
├── packages/nacos-laravel-support/
├── docker/  deploy/  docs/
└── docker-compose.yml
```

#### 4. llm_customer_service — AI 智能体项目

```
llm_customer_service/
└── llm_customer_service/          Python 工作区
    ├── atagent_ai/                Agent + FastAPI + LangGraph
    ├── form_designer_agent/       自然语言 → 表单 JSON actions
    ├── ecs_demo/                  客服示例（GraphRAG / 订单）
    ├── setup.py
    └── start.sh                   atagent run --model ./form_designer_agent --port 5005
```

#### 5. vue_uniapp — 移动端项目

UniApp H5，对齐 PC 表单运行态（字段、子表、默认值与公式）。

```
vue_uniapp/
├── api/                           auth / form / org / oss / column ...
├── pages/
│   ├── login/  home/  system/  column/
│   ├── runtime/form/              表单运行态
│   ├── message/  approval/  user/
│   └── single/                    分享链接入口
├── components/  store/  utils/
├── App.vue  main.js  pages.json
└── manifest.json
```

#### 6. vue_uniapp_dist — 移动端 dist 包

由 `vue_uniapp` 构建产出的静态资源仓库，部署时直接托管，不在此改业务源码。

```
vue_uniapp_dist/
├── index.html
├── assets/                        JS / CSS chunk
└── static/                        图片与运行时静态文件
```

---

## 目录结构

```
crontab/
├── apps/unit/
│   ├── controllers/
│   │   ├── Api.php                 # 消息任务（平台 / 企业）
│   │   ├── Protocolapi.php         # 协议调用网关
│   │   └── Protocolstorage.php     # 协议配置 CRUD
│   └── models/
│       ├── Timingtask.php          # 平台库 + updateCrontabFiles()
│       ├── Company.php             # 企业库 company_{cid}
│       ├── ProtocolGateway.php
│       ├── ProtocolConfigStore.php
│       └── protocol/               # 协议 Schema
├── configs/
│   ├── common.php                  # URL、CRONTAB_ROOT 等
│   ├── db.php.example              # → 复制为 db.php
│   ├── protocol_api.php            # 网关 Token
│   ├── cli_pdo.php                 # CLI 调度 PDO
│   ├── cli_cloud.php               # CLI 调云刷新企业成员
│   ├── cli_filter.php              # 企业筛选 / 预计接收人（与发送同一算法）
│   ├── cli_inbox.php               # 站内信快照 + 收件箱查询
│   ├── cli_send.php                # 调度发送：入库 → MQTT / 微信
│   ├── cli_weixin.php              # newcube 微信客服/模板消息
│   └── web.php
├── web/index.php                   # HTTP 入口 → /web/{Controller}.{action}
├── mqtt/                           # publish / subscribe CLI（站内信 Broker）
├── nginx/crontab.conf              # 生产 Nginx 示例
├── sendmessage.php                 # 平台端 cron 调度入口（站内信 + 微信）
├── sendcompanymessage.php          # 企业端 cron 调度入口（筛选重算；表单日期提醒带 job_id）
├── runfactory.php                  # cron 调度入口（数据工厂 HTTP）
├── addcrontabrecord.php            # 站内信 cron 管道：stdin → MySQL 操作记录（无 ClickHouse）
├── apidoc.html                     # OpenAPI 2.13.0
├── doc/                            # 需求/落地说明（Markdown）
└── index.php                       # 根路径 JSON 服务说明
```

| 层级 | 技术 |
|------|------|
| 框架 | ybluesky/h2o 0.6.x（`composer.json`：`php >= 8.2`） |
| 数据库 | 业务库 `crontab` + 已有企业库 `company_{cid}`（utf8mb4）。请求带 `cid` 时若库不存在返回 `company_db_not_found`，**不自动建库** |
| 消息 | MQTT（`mqtt/phpMQTT.php`）；微信经 newcube `/api/v1/weixin/pushes` |
| 协议 | TCP / UDP / MQTT / HTTP / WS / Modbus / CoAP |

### 相关文档（`doc/`）

| 文档 | 状态 |
|------|------|
| [用户站内信收件箱](./doc/用户站内信收件箱-后端接口需求.md) | 已落地：`mymessagelist` / `badge` / `markread` / `markconfirm`；即时 `Api.pushmessage` 也可入库 |
| [企业筛选与预计接收人](./doc/企业端消息推送-筛选与预计接收人-给后端接口说明.md) | 已落地：`filterRules` + `recipientpreview` |
| [企业筛选运算符细则](./doc/企业端消息推送-筛选触发条件-后端接口需求.md) | 已落地；算人公式以「预计接收人」§1.2 并集为准 |
| [平台自动消息规则中心](./doc/平台自动消息-后端接口需求.md) | **尚未开发**（现网仅内置四类 `types=auto`） |

完整 HTTP 字段与 curl 见 [`apidoc.html`](./apidoc.html)。

---

## 通用约定

| 项 | 说明 |
|----|------|
| 路由 | `https://crontab.jdyclouds.com/web/{Controller}.{action}` |
| CORS | `Allow-Origin:*`（不带 Credentials）；`OPTIONS` → 204（不校验 Token） |
| 写操作响应 | `{"ok":true,…}` / `{"ok":false,"error":"…"}`；列表/详情直接返回数组或对象（无记录为 `[]`）；`uploadfile` 为纯文本路径 |
| 入参 | query 与 JSON body 合并（GET/POST 均可） |
| 操作人 | 构造时 `GET https://mp.jdyclouds.com/api/v1/auth/me` → `admin_id` / `admin_account`；失败则为 `0`。**不从请求体读 admin_id** |
| 状态枚举 | `启用` / `停用`（非法 status 修正为 `停用`） |
| 主键 | `id` 等按整数解析，非法 → `invalid_id` |

### 鉴权

| 模块 | 鉴权 |
|------|------|
| **Api.\*** | **必传** 请求头 `Authorization: Bearer <token>`（与调云 curl 头一致；亦可兼容 body `authorization`）。缺省 → HTTP 401 `authorization_required`。企业端另须数字 `cid` |
| **Protocolapi.\*** | 请求头 `X-Protocol-Api-Token`（`configs/protocol_api.php` 中 `require_token=true`） |
| **Protocolstorage.\*** | 必传 `cid` + `admin_id` |

调云出站（拉客户 / 成员）复用本次请求的同一 `Authorization: Bearer …`；服务端**不落库** Token。基址为 **`https://mp.jdyclouds.com`**（与 Vue 域 `cloud.jdyclouds.com` 不同）。

| 内部方法 | HTTP | 说明 |
|----------|------|------|
| `getlocaluser` | `GET /api/v1/auth/me` | 当前用户：`user_id`/`id`、`username`/`account`/`name`。失败 → `admin_id=0` |
| `getcompany` | `GET /api/v1/platform/customers` | 分页（`page` / `page_size`，`Timingtask::getpageall`）。企业 ID 字段 **`company_id`**；套餐 `expires_at` / `grace_ends_at` |
| `getmembers` | `GET /api/v1/platform/customers/{company_id}/accounts` | 单次请求，取 `data.items`。字段 `user_id` / `weixin_oa_openid` / `permission_level` |
| `getorganizationmembers` | `GET /api/v1/org/members` | 分页；query `dept_id`；头 `X-Company-Id`。字段同上 |

四者均为控制器**私有方法**，不是对外 HTTP 路由。平台端收件人按 `receiveTargets`（入库 `sendman`）过滤：`super_admin_and_admin` / `super_admin_only` / `all_staff`。

企业端 CLI 刷新成员时读取 `runtime/cloudauth/{cid}.token`（企业 API 请求时写入，**不落业务库**），或环境变量 `CRONTAB_CLOUD_TOKEN`。

---

## 接口一览

详情、请求体与样例以 **`apidoc.html`** 为准。

### 消息任务 `Api`

除公开只读接口 `Api.getcrontablist` 外，下列接口均需 `Authorization: Bearer <token>`。入参为 query + JSON 合并。操作人来自云平台 `auth/me`。

**平台端**（库 `crontab.taskmessage`）

| 路由 | 入参 | 响应 |
|------|------|------|
| `Api.uploadfile` | multipart `file`（&lt;100MB） | 纯文本：相对路径 / `1` 空文件 / `2` 超限 |
| `Api.crontaboperaterecordlist` | 可选数字 `cid`；可选 `page`、`page_size` | 登录用户表 `crontaboperaterecord_{admin_id}`，`timer` 倒序。无 cid 读平台库；有 cid 读 `company_{cid}`。不传分页参数时返回数组；传入 `page` 或 `page_size` 时返回 `{list,total,page,page_size}` |
| `Api.getcrontablist` | 公开只读，无参数、无需 Token；可直接访问 `https://crontab.jdyclouds.com/api.getcrontablist` | 返回响应式 HTML 管理页。类型含企业消息、平台消息、套餐到期提醒、数据工厂、MQTT。不展示「每 2 分钟复制 cron」；该同步已改为写文件后立即安装。读取 `/alidata/www/crontab/crontab/1032369731.cron`，不执行系统命令，响应禁止缓存 |
| `Api.pushmessage` | 必填 `tid`；可选 `cid`（默认 `0`）、`adminid`（可逗号分隔）、`message`、`pushMethods`/`sendstyle`、`openid`、`sendcompanyids` | `{ok, exit, channels, inbox, weixin}`。平台任务（`cid=0`）配置了 `sendman` 时忽略 `adminid`，按企业范围和角色从客户账号解析收件人，另返回 `recipient_source=rule`、`batch_id`、`delivery`；没有选人规则时才按 `adminid` 发送。企业任务（`cid>0`）仍须 `adminid`。站内信先入库再 MQTT JSON；微信走 newcube 客服/模板。未传推送方式时用任务 `sendstyle`，否则默认站内信 |
| `Api.messagelist` | 可选 `types`=`push`/`auto`；可选 `page`、`page_size` | 不传分页参数时为 `taskmessage[]`（`isdel=0`）。传入 `page` 或 `page_size` 时为 `{list,total,page,page_size}`，`page` 从 1 开始，`page_size` 默认 10、最大 100 |
| `Api.messagedetail` | 数字 `id` | 单条对象，另含 `selection_rule`（`scope`/`company_ids`/`role`，即选人规则）和 `last_delivery`（最近一批的 `batch_id`、`sent_at`、`success_users[]`（按人列出，每人带全部命中企业 `companies[]`）、`success_count`（去重人数）、`failed_count`、`skipped_count`、`target_companies`、`failed_companies[]`；未发送过为 `null`）；无 `id` 或无记录为 `[]` |
| `Api.addmessage` | `title` 等；`sendmonth/day/hour/minute/week`（星期默认 `*`）；默认 `status=停用`、`types=push`；`confirmMechanism` 只接受 `不要求确认`（默认，未传/空/null 同此）、`要求确认已读`（旧写法 `click_confirm` 同此） | `{ok:true}` / `add_failed` / `invalid_confirm_mechanism`（HTTP 400，附 `allowed`，不入库）/ `customer_list_incomplete`（HTTP 502：`enterpriseScope=all` 时客户目录取不全，附 `total`、`fetched`，不入库）。`enterpriseScope=all` 时 `sendcompanyids` 为按 `total` 翻页取全的客户目录。**不写 crontab**。只保存选人规则 `sendcompany`/`sendcompanyids`/`sendman`；`sendmanids` 创建时为空，每次发送后回写为本批成功投递的平台 `user_id`（与收件箱 `adminid`、`auth/me` 同一口径） |
| `Api.delmessage` | 数字 `id` | 软删后停用 `t_platform=crontab` 的 timingtask 并刷 cron；HTTP 成功只表示软删成功 |
| `Api.messagesendrecordlist` | 可选数字 `adminid`（默认当前登录用户）、`used`、`confirmend`；可选 `page`、`page_size` | 发送记录并合并任务字段。分页规则同 `messagelist` |
| `Api.messagedeliverybatches` | 必填数字 `id`（任务或自动消息规则 ID）；可选 `page`、`page_size`（默认 10，最大 100） | `{list,total,page,page_size,task}`，发送批次按时间倒序。每批：`batch_id`、`snapshot`、`trigger`（`cron`/`push`/`package_expiry`/`package_grace`/`legacy`）、`trigger_label`（到点发送/即时推送/套餐到期提醒/套餐宽限提醒/历史记录）、`sent_at`（`YYYY-MM-DD HH:mm:ss`）、`company_ids[]`、`success_users`、`success_deliveries`、`failed`、`skipped`、`read`、`unread`、`failed_companies[]`。快照上线前的旧记录按「发送分钟 + 可见企业」归为历史批次 `legacy-{YmdHi}-{viewcid}`，不推断企业。`task` 只含 `id`/`title`/`types`/`autotypes`/`status` |
| `Api.messagesendrecorddetail` | 必填数字 `id` → `taskmessage_id`；可选 `batch_id`（只看某一批，含 `legacy-…` 历史批次）、`group`（`row` 默认逐行，`user` 按人合并）、`page`、`page_size`（不传则一页返回全部，最大 100） | 始终返回 `{list,total,page,page_size,group,batch_id,summary,task}`；传 `batch_id` 时 `summary` 只统计该批。逐行时每行是一条投递快照：`batch_id`、`trigger`、`sent_at`、`company_id`、`user_id`、`iam_user_id`、`user_name`、`role`（发送时的值）、`channel`（`站内信`/`微信`/`resolve`）、`status`（`sent`/`failed`/`skipped`）、`error`，以及站内信 `recordid`、`used`、`confirmend`；一人命中多家企业时每家一行，共享同一 `recordid`。`group=user` 时每人一项，带 `companies[]` 和 `deliveries[]`。快照上线前的旧记录 `snapshot=false`，企业、姓名、角色为空。`summary`：`success_users`（成功投递去重人数，界面「已发送人数」）、`success_deliveries`、`failed`、`skipped`、`read`、`unread`（按去重 `recordid`）、`target_companies`、`failed_companies[]`、`batches` |
| `Api.updatemessagesendstatus` | `recordid` + `used=1` 和/或 `confirmend=1` | `{ok:true}` / `invalid_params` / `update_failed` |
| `Api.messagechangerecordlist` | 可选数字 `id` → `taskmessage_id`；可选 `page`、`page_size` | 变更记录。分页规则同 `messagelist`。`id` 是自动消息规则（`types=auto`，`autotypes` 为 `package_expiry`/`package_grace`/`enterprise_auth_result`/`package_activated`）时，返回该规则历次保存的全部版本（同 `autotypes` 的所有任务 ID，含已删除）的记录，按 `timer` 倒序，每条保留实际 `taskmessage_id` |
| `Api.addmessagechangerecord` | 数字 `id`；可选 `admins`/`adminid`/`content`/`status` | `{ok:true}` / `invalid_id` / `add_failed` |
| `Api.updatestatus` | `id` + `status` | `{ok:true,status}`。`push` 写 `timingtask`（含 `t_week`）。`package_expiry` 按「当前到期时间 − 触发节点中的每个天数」各写一条。`package_grace` 按套餐 `grace_days`、宽限频率和固定提醒时间各写一条。两类成功都另返回整数 `jobs`。同类规则只允许一条启用：启用某条套餐到期或宽限规则后，同 `autotypes` 的其它已启用规则自动停用、排期删除，返回 `disabled_rules`（被停用的规则 ID） |
| `Api.rebuildpackageexpiry` | 无必填字段 | `{ok:true,tasks,jobs}`。重建全部已启用的套餐到期提醒和套餐宽限提醒并刷 cron。修改客户到期时间或套餐后由平台网关调用，也可手工调用 |
| `Api.mymessagelist` | 可选 `cid`、`page`、`page_size`、`origin`=`all`/`platform`/`company`、`attention`=`all`/`unsettled`/`pending_confirm`、`days`、`keyword` | `{list,total,page,page_size,badge}`。合并平台库 + 当前企业库，id 为 `{cid}_{recordid}` |
| `Api.mymessagebadge` | 可选 `cid` | `{attention,pendingConfirm,unreadOnly}`，口径与「未读」筛一致 |
| `Api.mymessagemarkread` | `ids`（`{cid}_{recordid}` 数组） | `{ok:true,updated}`，仅本人 |
| `Api.mymessagemarkconfirm` | `ids` | 同时 `read=true` 且 `confirmed=true` |

**企业端**（须数字 `cid`；库 `company_{cid}`）

| 路由 | 入参要点 | 响应 |
|------|----------|------|
| `Api.companymessagelist` | `cid`；可选 `page`、`page_size` | 不传分页参数时为任务数组（无 `types` 筛选）。传入分页参数时为 `{list,total,page,page_size}` |
| `Api.crontaboperaterecordlist` | `cid`；可选 `page`、`page_size` | 本企业库 `crontaboperaterecord_{admin_id}`，`timer` 倒序（工厂 CLI 记录在此）。分页规则同平台 `messagelist` |
| `Api.companymessagedetail` | `cid` + `id` | 单条或 `[]` |
| `Api.addcompanymessage` | `cid` + 内容；`types=auto/form/data`（默认 `auto`）；`sendmantype`；可选 `systemid`/`projectid`、`filterRules`、`formMemberFieldKeys`；`types=auto` 时 `sendmonth/day/hour/minute/week` 同平台 push（缺省 `*/*/*/0/*`）；`types=form` 时日期字段 `datefield/...`；`confirmMechanism` 校验同平台 `addmessage` | `{ok:true,id}` / `invalid_params` / `add_failed` / `invalid_confirm_mechanism`。**不写 crontab** |
| `Api.recipientpreview` | `cid`；可带已存任务 `id`，或直接传 `receive_scope` / `filter_rules` / `filterRules` | `{total_count,items,stats,…}`。与到点发送同一套算人公式 |
| `Api.acceptfieldeditor` | 魔方回调。`cid` + `id`/`taskid`（须 `types=form`）；`content`、`datevalue`/`fields`/`instanceid`；可选 `records[]`、`status=启用`、`sendmanids` | `{ok,created,skipped,jobs,reasons}`。作业在 **`company_{cid}.taskmessagejob`**；`created=0` 不插新行。跳过：`date_empty` / `fire_at_past` / `recipients_empty` / `condition_not_matched`。仅日期时用 `sendhour`/`sendminute`（缺省 09:00）。启用任务不会在无作业时新建 cron |
| `Api.addfactorymessage` | `cid`、`title`、数字 `taskid`、`task`；`week` 默认 `*` | `{ok:true,t_id,status}`；写入**平台库** `timingtask`（`t_platform=cube`，`t_adminid` 来自 auth/me） |
| `Api.delcompanymessage` | `cid` + `id` | 软删并停用本企业 `t_platform=crontab` 的 timingtask |
| `Api.companymessagesendrecordlist` | `cid`；可选数字 `adminid`（默认当前登录用户）、`used`、`confirmend`；可选 `page`、`page_size` | 合并任务字段的发送记录。分页规则同平台 `messagelist` |
| `Api.companymessagesendrecorddetail` | `cid` + `id` → `taskmessage_id`；可选 `page`、`page_size` | 该任务的发送记录。分页规则同平台 `messagelist` |
| `Api.updatecompanymessagesendstatus` | `cid` + `recordid` + `used=1`/`confirmend=1` | `{ok:true}` / `invalid_params` / `update_failed` |
| `Api.companymessagechangerecordlist` | `cid`；可选 `id`；可选 `page`、`page_size` | 变更记录。分页规则同平台 `messagelist` |
| `Api.addcompanymessagechangerecord` | `cid` + 数字 `id` | `{ok:true}` / `invalid_id` / `add_failed` |
| `Api.updatecompanystatus` | `cid` + `id` + `status` | `{ok:true,status}`。`types=auto`：写/更新 `t_tasktype=auto` + `sendcompanymessage.php`（对齐平台 push）。`types=form`：只启停已有 `t_tasktype=form` 作业，尚无作业时成功但不新建 cron |

企业端 `types=auto`（自定义时间提醒）与平台端 `types=push` 定时配置相同：用 `sendmonth/day/hour/minute/week` 写 cron，启用走 `updatecompanystatus` → `t_tasktype=auto` + `sendcompanymessage.php`。平台端 `types=auto` 的 `package_expiry` / `package_grace` 是另一套，勿与企业 `auto` 混淆。

套餐到期提醒（`autotypes=package_expiry`）在启用或调用 `Api.rebuildpackageexpiry` 时生成：

| 项 | 规则 |
|----|------|
| 到期时间 | 客户 `expires_at`（客户管理「当前到期时间」）。列表没有该字段时再查客户详情 |
| 触发节点 | `triggercondition` 原文里的每个正整数天数。`到期前 15 / 7 / 1 天` → 15、7、1；纯数字仍是单天 |
| 发送时刻 | `date(expires_at) − N 天` 的 `00:00:00`，只执行一次。到期时间 `2026-09-30`、触发节点 15/7/1 天，即为 `2026-09-15 00:00:00`、`2026-09-23 00:00:00`、`2026-09-29 00:00:00`。早于现在 1 分钟以上的不排期。到点后停用该条，不会明年再跑 |
| 范围 | `sendcompany=all` 或企业名单为空时用当前全部客户 |
| cron | `php sendmessage.php {companyId} {taskId} package_expiry`。第三参避免和企业库同号任务冲突 |
| 到点 | 只通知这一家企业；按 `sendman` 从组织成员重算接收人；再用最新 `expires_at` 核对，对不上则跳过 |

套餐宽限提醒（`autotypes=package_grace`）在启用或调用同一个 `Api.rebuildpackageexpiry` 时生成：

| 项 | 规则 |
|----|------|
| 触发条件 | 固定为到期后仍处于宽限期内。第一天是到期日的次日，最后一天是到期日加宽限天数 |
| 宽限天数 | 客户当前套餐 `GET /api/v1/plans/{plan_id}` 的 `grace_days`（套餐配置「费用与周期 → 宽限天数」）。天数为 0 或没有套餐则不排期 |
| 宽限频率 | `repeat` 或 `triggercondition`：每天、每 2 天、每 3 天；含「最后」或「不重复」时只排宽限期最后一天 |
| 固定提醒时间 | `sendhour:sendminute`，缺省 09:00。到期时间 `2026-09-30`、宽限 3 天、每天 09:00，即为 `2026-10-01 09:00:00`、`2026-10-02 09:00:00`、`2026-10-03 09:00:00`。早于现在 1 分钟以上的不排期 |
| cron | `php sendmessage.php {companyId} {taskId} package_grace`。到点只通知这一家，并按最新到期日和套餐宽限天数再核对 |

修改使用时间（`extend-period` / `change-plan`）成功后，平台网关用同一次登录 Token 调用 `POST /web/Api.rebuildpackageexpiry`。这次调用会同时重算已启用的到期提醒和宽限提醒。

企业端 `addcompanymessage` 的 `sendmantype`：

| sendmantype | 新增 | 执行 `sendcompanymessage.php` |
|-------------|------|------------------------|
| （空/非法） | 按 `receiveTargets` 过滤本企业成员（与平台端三档相同） | 按库内 `sendmanids` 发布 |
| `specifial` | 必填 `sendmanids`（指定人员，拼写按代码原样；亦可用 `receiveIds`） | 按库内 `sendmanids` 发布 |
| `all` | 拉企业全员写入 `sendmanids` / `sendmanopenids` | **先**再拉全员并更新这两字段，再发布（有 `job_id` 时用作业快照，不重拉） |
| `organization` | 必填 `sendmandeptid`（部门 ID，逗号分隔），经 `getorganizationmembers` 拉部门成员 | **先**按 `sendmandeptid` 重拉部门成员并更新，再发布（有 `job_id` 时用作业快照） |
| `form` | 表单成员字段 key 写入 `sendman`；名单由 `Acceptfieldeditor` 按单据重算 | `sendcompanymessage.php {cid} {id} {job_id}` 使用 `taskmessagejob` 正文与名单 |

`sendmandeptid` 仅组织类型使用。刷新失败则回退到库内已存 `sendmanids`。

`types=form` 的 cron **只由 `Acceptfieldeditor` 拆作业产生**。`updatecompanystatus` 启用时若还没有 form 作业，接口仍成功但 **不会** 写入 `taskmessagejob` / timingtask。查作业请用企业库：

```sql
SELECT * FROM company_{cid}.taskmessagejob WHERE taskmessage_id = '{id}';
```

平台库 `timingtask` 用 `t_taskid`（不是 `t_id`）= 消息 id，且 `t_tasktype='form'`。

企业库 `taskmessage` 另含可选字段 `systemid`（系统ID）、`projectid`（栏目ID）；`addcompanymessage` 写入，列表/详情原样返回（可用别名 `systemId`/`projectId`）。

`addfactorymessage` 必填 `cid`、`title`、数字 `taskid`、`task`（http/https 接口 URL，亦可用 `api`）。同一企业同一 `taskid`（`t_platform=cube`）重复提交则更新。`t_adminid` 来自 `auth/me`。时间：`month`/`day`/`hour`/`week` 默认 `*`，`minute` 默认 `0`。默认 `status=停用`；保存后刷新 `.cron`。启用后执行 `php runfactory.php {cid} {adminid} {taskid}`（HTTP GET `t_task`，头 `X-Company-Id`），调用结果写入 `company_{cid}.crontaboperaterecord_{adminid}`。

启用示例：

```http
POST /web/Api.updatestatus
Authorization: Bearer <token>
Content-Type: application/json

{"id":"1","status":"启用"}
```

失败常见 `error`：`authorization_required`、`cid_required`、`company_db_not_found`、`invalid_id`、`invalid_params`、`not_found`、`add_failed`、`delete_failed`、`update_failed`、`company_db_error`、`serverip_empty`、`crontab_dir_error`、`crontab_update_failed`。CLI 另有 `job_required`、`job_not_found`。

### 协议网关 `Protocolapi`

| 路由 | 说明 |
|------|------|
| `Protocolapi.ping` | 健康检查 |
| `Protocolapi.schemas` | 协议类型与字段 |
| `Protocolapi.invoke` | `{ protocol, operation, payload }` |

### 协议配置 `Protocolstorage`

| 路由 | 说明 |
|------|------|
| `protocoltypes` | 协议类型 |
| `protocolcfglist` / `protocolcfgget` | 列表 / 详情 |
| `protocolcfgsave` / `protocolcfgdelete` | 保存 / 软删（表 `protocolcfg_{protocol}_{admin_id}`） |

### Crontab 调度

| 项 | 说明 |
|----|------|
| 生成 | `Timingtask::updateCrontabFiles()`（启停任务时调用），写完后本机立即执行 `installcrontab.sh` 安装到 `/var/spool/cron/root` |
| 输出 | `{CRONTAB_ROOT}/crontab/{IP去点号}.cron`。文件内不再包含每 2 分钟复制到 root 的任务 |
| 时间字段 | 标准 5 段：`t_minute` 分、`t_hour` 时、`t_day` 日、`t_month` 月、`t_week` 星期（原先星期写死 `*`） |
| 星期取值 | `*` 每天；`0` 或 `7` 周日；`1-6` 周一至周六；亦可 `1,3,5`。消息任务字段 `sendweek`（亦可用 `week`）；工厂字段 `week` |
| 执行 | 平台：`php sendmessage.php {cid} {taskmessage_id}` 管道 `php addcrontabrecord.php {脚本} {cid} {adminid} {taskid}`。套餐到期提醒第三参为 `package_expiry` |
| 企业端 | `php sendcompanymessage.php {cid} {taskmessage_id}`；`types=form` 必须再带 `{job_id}`，正文与名单取 `taskmessagejob`（已 `sent`/`skip` 则跳过） |
| 数据工厂 | `php runfactory.php {cid} {adminid} {taskid}`（自行调用 `crontab_save_operaterecord`，不再管道 addcrontabrecord，避免重复写入） |
| 记录表 | `company_{cid}.crontaboperaterecord_{adminid}`；`cid=0` 写平台库 `crontab` |
| 前置 | `serverip` 表有记录（`s_title`、`s_php`）；`crontab/` 对 php-fpm 可写 |
| 默认 IP | `serverip` 首条，否则 `DEFAULT_SERVER_IP` |

CLI 失败时向 **stderr** 输出 JSON（`ok:false`、`error`、`hint`），成功时向 **stdout** 输出 JSON。常见 `error`：

| error | 含义 | 处理 |
|-------|------|------|
| `invalid_params` | 参数缺失或类型不对 | 核对 argv：平台站内信 `{cid} {taskid}`，企业 `{cid} {taskid} [job_id]`，工厂 `{cid} {adminid} {taskid}` |
| `pdo_exception` | 连不上 MySQL 或建表/写入失败 | 检查 `configs/db.php`、库 `company_{cid}` 是否存在且可写 |
| `task_not_found` | 无匹配启用任务 | 确认已启用；工厂还须 `t_platform=cube` 且 `t_adminid` 与 cron 一致 |
| `job_required` | `types=form` 未带 `job_id` | 确认 `.cron` 由 `Acceptfieldeditor` 生成，命令含第三参 |
| `job_not_found` | `taskmessagejob` 无此 `job_id` | 查企业库；`created=0` 表示回调被 skip，见 `reasons` |
| `invalid_task_url` | `t_task` 不是 http(s) URL | 用 `Api.addfactorymessage` 更新 `task` |
| `curl_error` / `http_error` | 工厂接口网络失败或非 2xx | 查目标 API、证书、`X-Company-Id` |
| `save_failed` | 接口可能已调用但 MySQL 未写入 | 查企业库权限；`detail` 为 PDO 原文 |
| `publish_failed` | 部分 MQTT / 微信发布失败 | 查 `mqtt/config.php`、Broker；微信查 Token、公众号 `msg_template_id` |

站内信：`sendstyle` 含「站内信」时，先写入 `taskmessagesendrecord` 快照再 MQTT 发布 JSON（`id`=`{cid}_{recordid}`），主题 `admin/push/{adminid}`。企业端无 `job_id` 时按 `filterRules` **每次重算**接收人；有筛选且 0 命中则本轮不发（含固定人）；`types=form` 用 `taskmessagejob` 快照。浏览器订阅走 `wss://crontab.jdyclouds.com/mqtt`。

微信：`sendstyle` 含「微信」时调用 `POST https://mp.jdyclouds.com/api/v1/weixin/pushes`。48 小时互动窗口内走 **客服消息**（`customer_service`），其余走 **模板消息**（`template`，模板 ID 取企业微信配置 `msg_template_id`）。平台任务按 `sendcompanyids` 分企业投递。CLI 使用 `CRONTAB_CLOUD_TOKEN` 或 `runtime/cloudauth/{cid}.token`。`Api.pushmessage` 即时补发与上述通道相同（请求 `pushMethods`/`sendstyle` 优先于任务配置）。

平台推送收件人（到点发送、即时推送、套餐提醒共用）：按 `sendcompany`/`sendcompanyids` 确定企业（「全部企业」每次实时拉完整客户目录，与平台「客户管理」同一接口 `GET /api/v1/platform/customers`、不加筛选。该接口忽略 `page_size`，固定每页 `limit=20`，必须按响应 `total` 翻到取满；取不全或失败时本批不发送，记一行 `channel=resolve`、`company_id=0` 的失败，原因 `customer_list_incomplete`/`customer_list_http_*`/`customer_list_auth_missing`），逐家调用 `GET /api/v1/platform/customers/{company_id}/accounts`，按 `sendman` 匹配 `permission_level`，取 `user_id`（平台用户 ID，与 `auth/me`、收件箱 `adminid` 同一口径；`iam_user_id` 另存）。不用 `GET /api/v1/org/members`：它忽略 `X-Company-Id`，返回令牌所属组织。

- **名册核验**：一家企业的名册不可信时，该企业不产生任何收件人，记一行 `channel=resolve`、`status=failed`，不当作「该企业无人」。原因码：`accounts_http_{状态码}` 请求失败；`accounts_bad_response` 响应里没有 `items`；`roster_empty` 返回成功但没有任何账号（客户企业至少有创建人）；`roster_incomplete` 条数少于 `total` 且翻页补不齐。名册正常但没人符合角色时记 `status=skipped`、`no_matching_role`。其余企业照常发送，本批返回 `ok=false` 并列出 `failed_companies`。
- **去重**：按 `user_id` 去重，每人每渠道只发一次。同一人命中多家企业时只写 1 条站内信，快照里每家命中企业各一行，记录该企业下的姓名和角色，并共享同一 `inbox_recordid`。收件箱 `viewcid`：只命中 1 家时写该企业，命中多家时写 `0`，按任务的企业范围判断可见性。`cid=0` 只表示平台存储库，目标企业以快照为准。微信每人发一次，用第一家能找到 openid 的企业公众号。
- **快照**：每次发送写一批 `taskmessagedelivery`（平台库），含 `batch_id`、`company_id`、`user_id`、`iam_user_id`、发送时的 `user_name` 和 `role`、`status`（`sent`/`failed`/`skipped`）和原因。发送后把 `taskmessage.sendmanids` 回写为本批成功投递的去重 `user_id`。

任务 88 核查（2026-10-27，只读）：134 条站内信记录对应 134 个不同 `recordid` 和 134 个不同 `adminid`，没有重复投递或重复写记录；页面约 100 条是旧详情接口每页最多 100 条所致。`sendmanids` 4420 项去重后 221 人、`sendmanopenids` 100 项去重后 5 个，是旧 `addmessage` 对 20 家企业各调一次 `org/members`、每次都拿到操作人所属组织后追加的结果。这批记录由 `Api.pushmessage` 按前端传入的 `adminid` 写入，当时没有保存收件人与企业的对应关系，因此不回填目标企业、不补发，详情显示 `snapshot=false`。

自动消息规则跨版本历史：前端保存自动规则时是「新建任务 + 删除旧任务」，任务 ID 每次都变。`Api.messagechangerecordlist`、`Api.messagedeliverybatches`、`Api.messagesendrecorddetail`、`Api.messagedetail.last_delivery` 收到自动规则的 `id` 时，会按 `autotypes` 合并该规则历次保存的全部任务 ID，前端继续传当前 ID 即可看到完整历史；记录里的 `taskmessage_id`（批次里同名字段）表示实际所属版本。

自动消息规则的发送记录（前端接入）：在「推送消息管理 → 自动消息」卡片的「配置记录」旁加「发送记录」。

1. 打开时调用 `POST /web/Api.messagedeliverybatches`，传规则 `id`，展示批次列表：`sent_at`、`trigger_label`、`company_ids`、`success_users`（已发送人数）、`failed`、`read`/`unread`。`snapshot=false` 的批次标注「历史记录（无企业和姓名快照）」。
2. 点开某一批时调用 `POST /web/Api.messagesendrecorddetail`，传 `id`、该批的 `batch_id` 和 `group=user`，逐人展示企业、姓名、角色、渠道结果和已读状态。

待提 newcube 需求：提供服务间鉴权的批量「企业—账号」名册接口（一次返回多家企业的 `user_id`、`iam_user_id`、姓名、角色），并在读取失败或名单不完整时明确报错，替代现在逐家调用 `customers/{id}/accounts`。

### MQTT CLI

| 脚本 | 说明 |
|------|------|
| `mqtt/publish.php` | 发布；第 5 参 `skip_db` 时不写发送记录（由调度脚本先落库） |
| `mqtt/subscribe.php` / `subscribeAndWaitForMessage.php` | 订阅 |
| `mqtt/config.php` | **本仓站内信 Broker**（由 `.example` 复制，勿提交密钥） |
| 浏览器站内信 | `wss://crontab.jdyclouds.com/mqtt`（见 `nginx/crontab.conf`） |

**双 Broker 约定：** 站内信 / 消息中心只连 **crontab Broker**。表单运行态、审批等业务事件走 **newcube Compose 内 Mosquitto**，两边主题与账号均不混用。

浏览器请用 MQTT 客户端连 `wss://crontab.jdyclouds.com/mqtt`（成功为 **101 Switching Protocols**）。不要用地址栏打开 `https://…/mqtt`（无 WebSocket Upgrade，源站返回 **426**）。服务端：Mosquitto TCP `1883` + 本机 WebSocket `127.0.0.1:8083`，Nginx 反代 `/mqtt`。若公网握手仍失败，检查域名 CDN 是否开启 WebSocket、并对 `/mqtt` 设置不缓存。

---

## 配置

### `configs/db.php`（由 `db.php.example` 复制）

| 键 | 用途 |
|----|------|
| `db` | 业务库 `crontab` |
| `company` | 企业库实例；**可不写 `dbname`**，运行时 `USE company_{cid}` |

### `configs/common.php`

| 键 | 用途 |
|----|------|
| `URL_API` / `URL_CLOUD` | 本服务 / Vue 云平台前端地址 |
| `URL_CUBE` | 魔方表单基址（`Acceptfieldeditor` 未带齐成员 ID 时兜底拉实例） |
| `CRONTAB_ROOT` | 部署根路径（cron 与脚本路径） |
| `DEFAULT_SERVER_IP` | `serverip` 为空时的回退 IP |
| `CRONTAB_LIST_FILE` | `Api.getcrontablist` 读取的项目生成文件，默认 `/alidata/www/crontab/crontab/1032369731.cron` |

出站调云基址写在控制器中：`https://mp.jdyclouds.com`（客户 / 账号接口），与 `URL_CLOUD` 的 Vue 域分开。

### `configs/protocol_api.php`

| 键 | 用途 |
|----|------|
| `enabled` | 是否开放网关 |
| `require_token` / `token` | 强制 Token；头 `X-Protocol-Api-Token` |
| `max_payload_bytes` / `allow_private_range` | 载荷上限 / 是否允许内网目标 |

敏感文件（`db.php`、`mqtt/config.php`、证书）**不要提交 Git**。

---

## 部署（TencentOS Server 4 / EL9）

目标栈：**Nginx + PHP 8.2（php-fpm）+ MySQL 8.4**。以下以 `root`、部署目录 `/alidata/www/crontab` 为例。

### 1. 基础组件

```bash
dnf -y update
dnf -y install epel-release git curl wget unzip nginx

# MySQL 8.4（官方 EL9 源；若已装 MariaDB 先卸载）
dnf -y remove mariadb-server mariadb 2>/dev/null || true
rpm -Uvh https://dev.mysql.com/get/mysql84-community-release-el9-1.noarch.rpm
dnf -y install mysql-community-server
systemctl enable --now mysqld nginx

# PHP 8.2（Remi）
dnf -y install https://rpms.remirepo.net/enterprise/remi-release-9.rpm yum-utils
dnf module reset php -y && dnf module enable php:remi-8.2 -y
dnf -y install php php-cli php-fpm php-mysqlnd php-pdo php-mbstring php-xml \
  php-json php-gd php-curl php-opcache php-process php-bcmath
systemctl enable --now php-fpm

# Composer
curl -sS https://getcomposer.org/installer | php
mv composer.phar /usr/local/bin/composer && chmod +x /usr/local/bin/composer
```

MySQL 初始化后建库（账号密码按现网修改；8.4 使用 `caching_sha2_password`）：

```bash
mysql -uroot -p <<'SQL'
CREATE DATABASE IF NOT EXISTS `crontab`
  DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS 'crontabuser'@'%' IDENTIFIED WITH caching_sha2_password BY '请改成强密码';
GRANT ALL PRIVILEGES ON `crontab`.* TO 'crontabuser'@'%';
GRANT ALL PRIVILEGES ON `company_%`.* TO 'crontabuser'@'%';
FLUSH PRIVILEGES;
SQL
```

可选：固定 CLI 路径并与 `serverip.s_php` / 环境变量 `CRONTAB_PHP_BIN` 对齐：

```bash
mkdir -p /usr/local/php8.2/bin
ln -sf "$(which php)" /usr/local/php8.2/bin/php
```

### 2. 拉取代码与配置

```bash
mkdir -p /alidata/www && cd /alidata/www
git clone https://gitee.com/lwenguang234/crontab.git crontab
cd /alidata/www/crontab
git checkout master
composer install --no-dev -o

cp -n configs/db.php.example configs/db.php
cp -n mqtt/config.php.example mqtt/config.php
# 编辑：configs/db.php、common.php、protocol_api.php、mqtt/config.php

mkdir -p crontab upload
# php-fpm 用户以实际为准（apache / nginx）
chown -R apache:apache crontab upload
```

更新：

```bash
cd /alidata/www/crontab
git pull origin master
composer install --no-dev -o
```

### 3. Nginx

```bash
cp /alidata/www/crontab/nginx/crontab.conf /etc/nginx/conf.d/crontab.conf
# 确认证书与 php-fpm sock：unix:/run/php-fpm/www.sock
nginx -t && systemctl reload nginx
```

要点：`root` 为项目根；`try_files` → `/web/index.php`；CDN 回源场景下 **80 端口勿无条件 301 到 HTTPS**（见仓库配置注释）。

### 4. 系统 cron

启用或重建任务时会立刻把 `{IP去点号}.cron` 安装为 root 的定时任务，不等待下一轮复制。公开清单 `Api.getcrontablist` 只展示业务任务，不包含同步自身的命令。

```bash
# 文件名 = 服务器 IP 去点号，例如 103.236.97.31 → 1032369731.cron
# 手工安装（与 installcrontab.sh 相同）
bash /alidata/www/crontab/installcrontab.sh 1032369731.cron
```

手工试跑：

```bash
/usr/local/php8.2/bin/php /alidata/www/crontab/sendmessage.php 0 1
/usr/local/php8.2/bin/php /alidata/www/crontab/sendcompanymessage.php 12 1
/usr/local/php8.2/bin/php /alidata/www/crontab/sendcompanymessage.php 12 101 12
```

### 5. 验收

```bash
php -v | head -1          # 8.2.x
mysql --version           # 8.4.x
systemctl is-active nginx php-fpm mysqld

curl -s http://127.0.0.1/
curl -s -X POST http://127.0.0.1/web/Api.messagelist \
  -H 'Authorization: Bearer YOUR_TOKEN' \
  -H 'Content-Type: application/json' -d '{}'
curl -s http://127.0.0.1/web/Protocolapi.ping \
  -H 'X-Protocol-Api-Token: YOUR_PROTOCOL_TOKEN'
```

---

## 常见问题

| 现象 | 处理 |
|------|------|
| `authorization_required` | Api 请求补上 `Authorization: Bearer <token>` |
| 工厂 `task_not_found` / `t_adminid` 对不上 | Token 调 `auth/me` 失败会写成 `admin_id=0`；请确认登录态后重新保存/启用任务以刷新 cron |
| 启用失败 `serverip_empty` / `crontab_dir_error` | 写入 `serverip`；保证 `crontab/` 可写 |
| `cid_required` / `company_db_error` / `company_db_not_found` | 企业端补数字 `cid`；库须已存在（**不会自动建** `company_{cid}`）；检查 `configs/db.php` 的 `company.host` 与授权 |
| Nginx 502 | `fastcgi_pass` 与 php-fpm `listen` 一致（sock） |
| cron 仍用旧 PHP | 改 `serverip.s_php` / `CRONTAB_PHP_BIN`，再启停任务重写 `.cron` |
| 公网 301 死循环 | CDN HTTP 回源时源站 80 直接出站，勿强制跳 HTTPS 并缓存 |
| `Protocolstorage` 失败 | 补 `cid`、`admin_id` |
| `Protocolapi` 401 | 头 `X-Protocol-Api-Token` 与 `protocol_api.php` 一致 |

---

## 说明

- 认证由 **Vue / 云平台** 签发；本服务校验请求头 Token，用 `GET /api/v1/auth/me` 解析操作人，用 `cid` 做租户隔离。
- Composer 依赖见 `composer.json`；勿把生产密码写入版本库。
