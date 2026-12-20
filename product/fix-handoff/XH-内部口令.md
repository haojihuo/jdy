# XH 内部口令：S19 M2、M3、L1 和 S09 草稿问卷

状态（2026-12-16）：代码在工作区，已测通，**没有部署**。测试数字见 §8。切换步骤见 `product/security-round/S19-开关打开方案.md`。

## 1. 改了什么

| 编号 | 以前 | 现在 |
|---|---|---|
| S19 M2 | 很多服务只要带上企业编号就当成那家企业的人，不看是谁发来的 | 12 个服务最前面加一道检查：必须带网关或合法内部服务的口令。三档：关、只记录、拦截，默认**只记录** |
| S19 M3 | 外面带来的身份头、内部口令头会原样转给后端 | 公网入口的 `/api/`、附件、健康检查、公众号校验文件等 6 处转发，先清掉 60 个头 |
| S19 L1 | 新建的 `.env` 有一小段时间所有人可读 | 部署脚本写第一个值之前就收成 `640 root:nginx`，`apply-overlay.sh` 每次再全部过一遍 |
| S09 低危 | 没发布过的问卷，外人拿到码能看到标题 | 和不存在的问卷回得一模一样 |

检查是一个共用包 `packages/jdy-internal-guard`，各服务只在启动文件里加两处引用。没有新增口令，用的都是各服务已有的。**以后新加的接口默认就要口令**，要公开必须写进白名单和理由，否则测试不过。

### 口令缺失或为空

请求没带、带空的、带错的、服务自己没配口令，四种一样处理：只记录档记告警后放行，拦截档回 403 `INTERNAL_TOKEN_REQUIRED`。**服务自己没配口令是拒绝，不会放行。** 同一接口同一调用方一分钟记一条，不记口令值、不记参数。

## 2. 逐服务结果

“改前”是在隔离环境里不带口令、伪造身份头，把每条路由真打一遍，没被 401 / 403 挡住的条数。改后是拦截档，剩下的都是白名单或参数格式不符的 404。

| 服务 | 改前没挡住 / 总数 | 改后（拦截档） | 认的口令 |
|---|---|---|---|
| ai | 276 / 298 | 只剩公开项 | 网关口令；内部接口认 AI 内部口令；市场接口认市场口令 |
| datafactory | 50 / 61 | 只剩公开项 | 服务间口令；市场接口认市场口令 |
| survey | 35 / 42 | 只剩公开项和 4 条公开填写 | 网关口令 |
| oss | 21 / 24 | 只剩公开项 | 服务间口令 |
| print | 14 / 19 | 只剩公开项 | 服务间口令；沙箱撤销认撤销口令 |
| weboffice | 14 / 33 | 只剩公开项和 WPS 回调 | 网关口令 |
| site | 29 / 129 | 只剩访客接口 | 官网网关口令；套件接口认服务间口令 |
| market | 20 / 311 | 只剩公开项和 1 条展示图 | 市场网关口令 / 市场内部口令 |
| billing | 10 / 178 | 只剩公开项 | 计费网关口令 / 计费内部口令 |
| page、docgen、installer | 4 / 49、4 / 39、4 / 26 | 只剩公开项 | 各自的口令 |

billing、market、page、docgen、installer、site 原来就有自己的检查，这次核对没有漏，这层是再加一道。各服务原来分得更细的检查都还在。

没加这层的：

| 服务 | 结论 |
|---|---|
| partner、custops、ops、log、bridge | 一直是严格校验，没有开关。放行的只有公开接口 |
| users、company、forms、workflow、rules | 走原来的 `JDY2_INTERNAL_TOKEN_ENFORCE`。打开后重扫：company、forms、workflow、rules 只剩 3 条健康检查；users 还剩登录、注册、找回密码、短信、微信登录这些登录前接口，本来就公开，靠它们自己的限流 |
| 消息中心、二维码、帧印 | 自己有口令或签名，没改 |
| 写死系统 | 按规定没碰。它调 users、company、ai 时都带口令 |

## 3. 白名单

按路由定义比对，`%xx` 编码、末尾斜杠、改方法都绕不过去。

| 服务 | 接口 | 理由 |
|---|---|---|
| 全部 | `GET /`、`up`、`health`、`healthz` | 健康检查，没有业务内容 |
| 全部 | `GET storage/{path}` | 文件下载。oss 自己验签名和有效期；别的服务是框架自带的签名地址，签名不对一律拒绝 |
| billing | `GET ready/{what}` | 监控用，只回就绪或没就绪 |
| market | `GET market/public/site-items/{code}/shots/{n}` | 官网主题展示图，图片标签直接打开，带不了头；只给已上架商品 |
| site | `GET site-api/v1/fallback`、`GET …/s/{key}/items`、`POST …/leads`、`POST …/visit` | 官网访客用：找不到页面时的兜底、列表、留言、访问统计 |
| site | `GET site-preview/{token}/{path?}` | 预览链接，地址里的令牌就是凭证 |
| survey | `survey-public/{code}` 的打开、开始答题、传附件、提交，共 4 条 | 扫码填写，填的人没有账号；有频率限制 |
| weboffice | `files/{file_id}/content` 的读、写 | WPS 服务器按签名地址取、存文件 |
| weboffice | 带 WPS 签名检查的回调 | WPS 服务器直接打进来，验 WPS 签名和文档令牌 |
| print | `GET api/v1/ping` | 只回固定文字 |

不用进白名单的：微信、支付宝付款回调和数据工厂定时回调都先到网关，网关转进来时带口令，渠道签名和定时密钥照旧由服务自己验。

## 4. 调用表

| 谁调 | 调谁 | 带什么 | 结论 |
|---|---|---|---|
| 网关 | users、company、rules、forms、workflow、oss、datafactory、print | `X-Internal-Service-Token` | 已带，客户端伪造的先清掉 |
| 网关 | ai、weboffice、survey | `X-Gateway-Internal-Token` | 已带 |
| 网关 | billing、market、page、site、docgen、partner、ops、custops、log | 各自的网关口令 | 已带 |
| ai | company、forms、workflow | 服务间口令 | 已带 |
| ai | page、market、billing、自己 | 各自内部口令 | 已带 |
| **page** | **ai（查外部 AI 授权）** | **原来不带** | **已补**：ai 新开一条只读内部接口，page 改用它 |
| page | ai 用量、company、forms、datafactory、billing | 各自口令 | 已带 |
| site | company、forms、market、partner、billing、ai、ops、custops | 各自口令 | 已带 |
| survey | company、billing | 服务间口令、计费口令 | 已带 |
| weboffice | 网关、billing | 用户登录凭证、计费口令 | 已带 |
| company | users、rules、网关、billing | 统一自动带 | 已带 |
| datafactory、forms、print | forms、company、oss、workflow、billing | 统一自动带 | 已带 |
| users | company、billing | 已带 | 已带 |
| installer、docgen、billing、partner、market、custops、ops、bridge | 对方 | 各自专用口令 | 已带 |
| 消息中心（crontab） | 网关 | 登录凭证或定时密钥 | 不直连服务 |
| 二维码 | 网关 | 登录凭证 | 不直连服务 |
| 帧印 | partner 公开回调 | 内容签名 | 不直连这 12 个服务 |
| 定时任务、队列、命令行 | 本服务进程内执行 | 不发请求 | 不受影响；它们往外调时走上面各行 |
| **`17-oss-service.sh` 自检** | **oss** | **原来不带** | **已补**，口令走标准输入，不出现在命令行 |
| `health.sh`、各部署脚本的自检 | billing、market、installer、site、ai | 故意不带，就是要看到 403 | 不改。日志里来源程序是 `curl/…`，看日志时自动排除 |

## 5. 开关

| jdy2.conf | 值 | 默认 |
|---|---|---|
| `JDY2_INTERNAL_GUARD_MODE` | off / log / enforce，12 个服务一起 | log |
| `JDY2_INTERNAL_GUARD_MODES` | 单独定几个，如 `oss:enforce,print:enforce`，优先 | 空 |

`server/41-internal-guard.sh`：`status` 看状态，`report 7` 看最近 7 天谁没带口令，`ready 7` 判断能不能切，`apply` 生效并实测。写错值会停下来不写；主口令没配的服务不让切到拦截。

## 6. 发布文件

**顺序：先 `packages/` 和 `server/`，再各服务。ai-service 要和 page-service 同一批或更早**，否则这段时间页面助手查不到授权，按没授权处理。没有数据库变更，没有新的依赖。

- 共用包：`packages/jdy-internal-guard/` 整个目录
- 9 个自研服务的 `bootstrap/app.php`、`bootstrap/providers.php`：ai、billing、market、page、site、installer、survey、docgen、weboffice
- 上游服务：`overlay/patches.d/99z-xh-internal-guard.mjs`（oss、datafactory、print）
- ai：`routes/api.php`、`app/Http/Controllers/ToolsController.php`
- page：`app/Billing/AiService.php`
- survey：`app/Http/Controllers/FillController.php`
- 部署：`server/41-internal-guard.sh`（新）、`lib.sh`、`apply-overlay.sh`、`04-fpm-nginx.sh`、`05-frontend.sh`、`17-oss-service.sh`、`30-partner-promo.sh`、`cluster.steps`、`config-registry.json`、`jdy2.conf.example`
- 测试：12 个 `InternalGuardTest`、page 的 `AiConsentTokenTest`、ai 的 `RouteCoverageTest`、survey 的 `SurveyFlowTest`

`bootstrap/app.php`、`routes/api.php`、`lib.sh`、`apply-overlay.sh`、`04`、`30` 里也有别的包的改动，按整个文件发。

发布后：重跑 `04-fpm-nginx.sh`（多机里应用机、任务机都要）、`30-partner-promo.sh`、`apply-overlay.sh backend`、`33-config-status.sh`，再跑 `41-internal-guard.sh apply` 和 `status`。

## 7. 回退

- 检查误伤：`JDY2_INTERNAL_GUARD_MODE=log`，跑 `41-internal-guard.sh apply`，几秒生效，不动数据。
- 清头误伤：把 `conf.d/jdy2-strip-headers.inc` 里对应那行删掉，`nginx -t` 后重载；长期改法是从 `04` 的清单里去掉。
- 整体退代码：先退 page，再退 ai；共用包可以留着，没有服务引用就不起作用。
- `.env` 权限不用退。

## 8. 测试数字

### 跑过并通过

- **各服务全量，和没有这次改动的代码逐条对比：新增失败 0，丢失用例 0。**

| 服务 | 用例 | 失败（改前同样失败） | 服务 | 用例 | 失败（改前同样失败） |
|---|---|---|---|---|---|
| ai | 1388 | 1（1） | oss | 46 | 0 |
| billing | 219 | 0 | page | 45 | 0 |
| datafactory | 360 | 95（95） | print | 41 | 2（2） |
| docgen | 91 | 0 | site | 302 | 0 |
| installer | 49，跳过 4 | 0 | survey | 55 | 0 |
| market | 305，跳过 21 | 0 | weboffice | 84 | 1（1） |

- **业务链路**：在自己搭的一整套里跑（25 个服务、真数据库和 Mongo、真 nginx 入口、AI 和外部渠道是替身），分「只记录」「拦截」「全部口令开关都开」三轮，每轮先还原成同一份数据。三轮结果逐项一样：主流程 57 步过 54，补充流程 36 步过 33，**没有一步是被口令拦的**。失败的 6 步见下面。
- 1497 次页面读取（不同身份 × 接口）三轮对比：只有 3 次不同，都是浏览器去读 AI 的内部导入记录，原来就是 403，只是提示文字变了。
- 「全开」下另外跑通：服务商打包 → 签名 → 企业装出新系统；单据生成到目标单据建好；数据流运行出 3 行结果。
- 直接打 11 个服务的端口并伪造身份头：全部 403。
- `41-internal-guard.sh` 在假机器上：查看、切换、回退、写错值、口令没配，都符合预期；日志里没有口令。
- nginx：7 个入口各带 60 个伪造头，全部清掉；登录凭证、幂等键等正常的头都在。

### 链路跑出来、已修的两处（单元测试原来没发现）

1. 安装器的市场接口在对照表里配错了口令，拦截档会把「市场 → 安装器」全挡掉，安装、打包都会失败。已修，并加了一条测试：对照表认的口令必须和接口自己认的是同一把，12 个服务都跑。
2. `41 … report / ready` 读不懂带参数的接口名，会漏掉真的缺口令记录。已修；看不懂的记录现在会让 `ready` 不放行。

### 跑过但失败（三轮都一样，和口令无关）

- 加员工 404：测试脚本传的部门编号是 0。
- 建二维码、二维码取字段 502：二维码程序没起。
- 数据流定时 422：测试脚本的预设名不对。
- 安装详情、客户中心详情 404：测试脚本的地址不对。

### 没跑

- 二维码、帧印、消息中心没有起真程序（内存不够）。安装链路里二维码和消息中心是只回空列表的替身。
- 页面助手问答（测试企业没开通）、官网发布后的访客页（测试站访客入口 404，没查）、WPS 在线编辑（要外网回调）。
- 数据流定时运行、加员工这两步没有走通过，拦截档下没验证。
- 没有在 RG 靶场上跑：它锁给了复测用。R18 合包时要带上本包再跑一遍。
- 正式站的真实流量。所以默认「只记录」，满 7 天没有异常再切。

## 9. 误伤风险

- **先切后看会出事的**：自己写的脚本、外部系统如果直接打服务端口，切拦截后会 403。`report` 里能看到。
- ai 比 page 晚发：页面助手在这段时间会当成没授权。
- 某台机器的 `.env` 少一把口令：切拦截前脚本会拒绝切；手工改 `.env` 绕过脚本就没有这层保护。
- 以后新加接口默认要口令，忘了写白名单的公开接口在拦截档会 403；测试会先报出来。
- nginx 清头：如果有外部系统故意带内部口令头走公网入口，会失效。仓库里没有找到这种用法。
