# D · 文件 · 打印 · 数据工厂 —— 交接单

2026-12-06。范围：oss-service、print-service、datafactory-service，以及网关上这三类入口。
做法：能用 overlay 新增文件（Provider + 中间件 + Support 类）做的都不打锚点；锚点只剩「注册 Provider 的一行」和「必须落在上游函数体里的一行调用」。
没有整文件覆盖上游的文件。没有动 `upstream/`、别的包的文件，没有执行任何改变 git 状态的命令。

## 一、改了哪些文件（全部新增，22 个）

网关（`overlay/newcube/backend/`）

| 文件 | 作用 |
|---|---|
| `app/Providers/Jdy2DataPlaneGuardServiceProvider.php` | 把下面三个守卫挂到 api 组并排在鉴权之后；给 `OssEngineController` 发往 oss 的请求补 `X-Company-Id` / `X-User-Id` |
| `app/Http/Middleware/Jdy2OssGuard.php` | 按 id 的文件操作先核对企业归属；purge 限超管；上传先挡可执行 / 可同源渲染的类型 |
| `app/Http/Middleware/Jdy2DataFactoryGuard.php` | 数据工厂透传要求有「数据工厂」菜单；多编码 / internal / `..` 路径 404；调试接口 404 |
| `app/Http/Middleware/Jdy2PrintGuard.php` | 打印模板写操作要求应用搭建权限；读和导出要求栏目读权限 |
| `config/jdy2_dataplane.php` | 上面三个守卫的 7 个开关（主管批准划入本包白名单，见第八节） |

oss-service（`overlay/newcube/services/oss-service/`）

| 文件 | 作用 |
|---|---|
| `app/Providers/Jdy2OssGuardServiceProvider.php` | 挂守卫、注册归属查询路由 |
| `app/Http/Middleware/Jdy2OssServiceGuard.php` | 第二道归属校验（带 `X-Company-Id` 时严格比对）；内部调用验口令；上传策略入口 |
| `app/Http/Controllers/Jdy2OssOwnerController.php` | `GET /api/v1/internal/jdy2/oss/files/{id}/owner`，只回归属（含回收站），网关守卫用 |
| `app/Support/Jdy2OssUploadPolicy.php` | 危险类型硬拒绝、扩展名白名单、finfo、大小 / 容量、落盘扩展名、raw 的下载方式 |
| `config/jdy2_oss.php` | 上述开关的配置文件 |

print-service（`overlay/newcube/services/print-service/`）

| 文件 | 作用 |
|---|---|
| `app/Providers/Jdy2PrintGuardServiceProvider.php` | 挂中间件；把图片域名白名单里的本机 / 内网 / IP 字面量剔掉 |
| `app/Http/Middleware/Jdy2PrintServiceGuard.php` | 模板保存时去掉元数据键和非法键名；请求体大小上限 |
| `app/Support/Jdy2PrintLimits.php` | 渲染规模上限（行列、合并跨度与总面积、子表行数、多子表联接） |
| `config/jdy2_print.php` | 上限配置 |

datafactory-service（`overlay/newcube/services/datafactory-service/`）

| 文件 | 作用 |
|---|---|
| `app/Providers/Jdy2DataFactoryGuardServiceProvider.php` | 挂守卫；出站请求补口令 / 操作人 / 企业头；运行心跳的监听；强制关闭「同步到外部 cron」模式 |
| `app/Http/Middleware/Jdy2DataFactoryServiceGuard.php` | 带 `{flowId}` / `{logId}` 的路由统一校验归属；internal 路由验口令；调试接口、直传分支、草稿体积、连接测试限速 |
| `app/Support/Jdy2ExternalDbGuard.php` | 外部连接：主机 / 端口校验并按 IP 连接、改主机须重输密码、charset 白名单、连接超时、报错归一 |
| `app/Support/Jdy2DataFactoryLimits.php` | 公式长度 / 嵌套上限、cron 校验与最小间隔、按业务时区的 NOW() 和 cron |
| `app/Support/Jdy2FlowRunHealer.php` | 运行心跳、僵死运行记录自愈 |
| `config/jdy2_df.php` | 上述开关的配置文件 |

锚点补丁与交接

| 文件 | 作用 |
|---|---|
| `overlay/patches.d/40-dataplane.mjs` | 43 处锚点（清单见文件头注释，也是「D 包动了上游哪里」的权威答案） |
| `audit/fix-handoff/D.md` | 本文件 |

锚点落在这些上游文件上（都在本包的上游目标范围内，另加契约第 1 节允许的 `backend/bootstrap/providers.php` 一行）：

- 网关：`bootstrap/providers.php`（+1 行）、`config/oss.php`（+1 项）
- oss：`bootstrap/providers.php`、`config/oss.php`、`app/Domain/Oss/OssFileService.php`（3 处）、`app/Http/Controllers/OssFilesController.php`（1 处）
- print：`bootstrap/providers.php`、`app/Domain/PrintTemplate/TemplateRenderService.php`（4 处）
- datafactory：`bootstrap/providers.php`、`FlowCanvasLoadService.php`、`FlowRunLogService.php`、`ExternalConnectionService.php`、`FlowScheduleService.php`、`FlowRunnerService.php`、`FlowCanvasSaveService.php`、`FlowPublishService.php`、`DynamicMysqlConnection.php`、`ExternalConnectionController.php`、`CleanFormulaEvaluator.php`、`FilterSqlBuilder.php`、`Executors/FilterNodeExecutor.php`

## 二、新增的 `.env` / `jdy2.conf` 键

没有改名的键。下面的键都有缺省值，一个都不写也能跑。键名是 `.env` 里的名字，`jdy2.conf` 侧加不加前缀由 H 定。

必须由 H 写的（契约 2.1 已有，这里只是确认落点）：

| `.env` 键 | 写进哪些服务 | 说明 |
|---|---|---|
| `OSS_RAW_TOKEN` | 网关、oss-service | **硬依赖，见第六节第 1 条**。本包把上游的字面量缺省值去掉了，两边没配就取不到合同附件和审批签名原文件 |
| `INTERNAL_SERVICE_TOKEN` | oss-service、datafactory-service、print-service | 契约 2.1。print-service 只用来带（调 forms / company），见第九节 |
| `INTERNAL_TOKEN_ENFORCE` | oss-service、datafactory-service | 缺省 false：缺口令只记日志 |

本包新增的开关（缺省值即上线后的行为）：

| `.env` 键 | 服务 | 缺省 | 说明 |
|---|---|---|---|
| `OSS_OWNERSHIP_GUARD` | 网关 | `enforce` | `enforce` / `log` / `off` |
| `OSS_PURGE_ADMIN_ONLY` | 网关 | `true` | 物理删除只给企业超管 |
| `DATAFACTORY_MENU_GUARD` | 网关 | `enforce` | `enforce` / `log` / `off` |
| `DATAFACTORY_MENU_ROUTE_KEY` | 网关 | `basic-settings_data-factory` | 判定用的菜单 routeKey |
| `DATAFACTORY_MEMBER_READ_EXEMPT` | 网关 | `true` | 聚合页用的两个只读接口不要求菜单 |
| `PRINT_WRITE_GUARD` | 网关 | `enforce` | |
| `PRINT_READ_GUARD` | 网关 | `log` | 先只记录，见第四节 |
| `OSS_UPLOAD_ALLOWED_EXTENSIONS` | oss | 空（用内置清单） | 逗号分隔 |
| `OSS_UPLOAD_ALLOWLIST_ENFORCE` | oss | `false` | 白名单外、扩展名与内容不符：只记日志 |
| `OSS_UPLOAD_MAX_KB` | oss | `0` | 单文件上限，0 = 不另设 |
| `OSS_ENTERPRISE_QUOTA_MB` | oss | `0` | 企业附件总容量，0 = 不检查 |
| `OSS_QUOTA_ENFORCE` | oss | `false` | 超限只记日志 |
| `PRINT_EXPORT_MAX_BODY_KB` / `PRINT_MAX_ROWS` / `PRINT_MAX_COLS` / `PRINT_MAX_MERGES` / `PRINT_MAX_SUBFORM_ROWS` / `PRINT_MAX_JOIN_ROWS` | print | 20480 / 2000 / 200 / 5000 / 5000 / 50000 | 渲染规模上限 |
| `PRINT_TEMPLATE_STRICT_KEYS` | print | `false` | 不认识的模板顶层键：false 只记日志，true 丢弃 |
| `DF_EXTERNAL_HOST_GUARD` | datafactory | `enforce` | `enforce` / `log` / `off` |
| `DF_EXTERNAL_HOST_ALLOWLIST` | datafactory | 空 | 主机名 / IP / CIDR，逗号分隔；确有内网数据源时填 |
| `DF_EXTERNAL_MIN_PORT` / `DF_EXTERNAL_CONNECT_TIMEOUT` / `DF_CONNECTION_TEST_PER_MINUTE` | datafactory | 1024 / 5 / 20 | |
| `DF_SCHEDULE_MIN_MINUTES` | datafactory | `5` | 定时刷新最小间隔 |
| `DF_FORMULA_MAX_LENGTH` / `DF_FORMULA_MAX_DEPTH` | datafactory | 4000 / 32 | |
| `DF_RUN_STALE_SECONDS` | datafactory | `900` | 0 = 不自愈 |
| `DF_DRAFT_MAX_KB` | datafactory | `2048` | |
| `DF_CRON_SYNC_ALLOW_USER_TOKEN` | datafactory | `false` | true 才允许 `CRON_SYNC_ENABLED` 模式 |
| `BUSINESS_TIMEZONE` | datafactory | `Asia/Shanghai` | 公式 `NOW()`、自定义 cron 按这个时区。**C 包流水号用的业务时区键如果叫别的名字，请主管统一** |

三个服务和网关的开关都在各自的 `config/jdy2_*.php` 里（网关是 `config/jdy2_dataplane.php`），`config:cache` 之后仍然有效；改了 `.env` 要重新 `config:cache` 或 `optimize:clear` 才生效。三档开关写错的值按缺省值处理。

## 三、希望 `apply-overlay.sh` 增加的自检

1. 三个新 overlay 服务（oss / print / datafactory）叠加后各跑一次 `composer dump-autoload -o`（新增了 Provider、中间件、Support、Controller 类）和 `php artisan optimize:clear`。
2. 写 `.env`：第二节「必须由 H 写的」三项。`OSS_RAW_TOKEN` 两边必须是同一个值，且非空。
3. marker 计数（打完补丁后）：`grep -c 'jdy2-audit:'` 至少为
   `backend/bootstrap/providers.php` 含 `jdy2-audit: D dataplane guard` 1 处；
   oss `OssFileService.php` 3、`OssFilesController.php` 1；
   print `TemplateRenderService.php` 4；
   datafactory `DynamicMysqlConnection.php` 5、`FlowRunnerService.php` 4、`FlowScheduleService.php` 4、`ExternalConnectionController.php` 5、`CleanFormulaEvaluator.php` 3。
4. `php -l`：本包 22 个新文件里的 20 个 PHP 文件 + 上面列的被打补丁的上游文件。
5. 路由：oss-service `php artisan route:list --path=internal/jdy2` 应有 1 条（`…/files/{id}/owner`）。
6. 行为自检（都是只读请求，直接打本机服务端口，不经网关）：
   - oss：`GET /api/v1/oss/files/1` 带 `X-Company-Id: 999999999` → 404。
   - oss：`GET /api/v1/internal/jdy2/oss/files/999999999/owner`（带内部口令）→ 200，`{"found":false}`。
   - oss：`GET /api/v1/oss/files/1/raw` 不带 `X-Oss-Raw-Token` → 403。
   - datafactory：`POST /api/v1/tenant/self-crud-probe` 带 `X-Company-Id: 1`、不带内部口令 → 404。
   - datafactory：`GET /api/v1/flows/999999999/draft?app_id=1` 带 `X-Company-Id: 1` → 404。
   - 网关：`php artisan tinker --execute="echo config('oss.raw_token') !== '' ? 'ok' : 'EMPTY';"` 应为 `ok`。
7. 原来如果有用 datafactory 的 `tenant/self-crud-probe` 做部署自检的脚本（本仓库 `server/*.sh` 里没搜到），要带上 `X-Internal-Service-Token`，否则得到 404。

## 四、上线后会改变的行为

缺省就生效的（拒绝的是越权或攻击性的请求）：

| 行为 | 对应 | 谁会感觉到 |
|---|---|---|
| 网关按 id 读 / 删 / 恢复 / 取临时地址 / raw 别家企业的文件 → 404 | Z-017 | 正常使用不受影响 |
| `POST /oss/files/{id}/purge` 只有企业超管能调 | Z-017 | 前端目前没有调用 purge 的地方 |
| 上传 php / phtml / phar / html / htm / svg / js / jsp / asp / exe / bat / jar 等，或内容被识别为这些类型（含改了扩展名的）→ 422 | Z-009、Z-037 | 想传网页、矢量图、脚本、可执行文件的人。**内容里带 PHP 开标签的文本文件也会被拒** |
| 新上传文件库里存的类型是按内容识别的，落盘扩展名一律小写 | Z-147 | 无 |
| raw 接口：图片和 PDF 仍内联，其它类型变成下载；加 `nosniff` | Z-147 | 审批签名（图片）不受影响 |
| 新上传的合同附件、付款凭证落在不对外的 local 盘（和审批签名一样），老文件位置不变 | Z-038 | 无（这两类本来就不返回永久地址） |
| 没配 `OSS_RAW_TOKEN` 时 raw 接口一律 403 | Z-039 | **见第六节第 1 条** |
| 数据工厂所有接口（聚合页的 `GET flows`、`GET flows/{id}/output-data` 除外）要求当前用户侧栏里有「数据工厂」菜单 → 否则 403 | Z-019 | 没有该菜单却直接调接口的人；技能包 / `apps/yinhuan` 脚本用的账号要有这个菜单 |
| `data-factory/` 下多编一层的路径、`internal/…`、含 `..` 的路径 → 404；`tenant/self-crud-probe`、`data-sources/test` → 404 | Z-041、Z-154 | 无 |
| 打印模板新建 / 修改 / 删除 / 设默认：要求对该应用有搭建权限 → 否则 403 | Z-040 | 现在以普通成员身份改打印模板的人 |
| 打印模板保存时 `data` 里的 `system_id`、`created_by`、`_id` 等元数据键和 `$` 开头 / 含点的键被去掉 | Z-146 | 无 |
| 打印渲染超过规模上限 → 422 并说明原因 | Z-086 | 上限很宽，正常模板碰不到 |
| 数据流按 flowId 的所有接口先核对企业；运行状态轮询还要求该记录属于这个数据流 → 否则 404 | Z-020、Z-082、Z-151 | 无 |
| `company_id` 为空的数据工厂记录（连接、运行记录、调度）不再对任何企业可见 | Z-081 | 审计时服务器上这类行为 0。**上线前建议再数一遍，见第六节第 5 条** |
| 外部数据库连接：回环、内网、链路本地、保留地址不许连；端口低于 1024 不许连；连接超时 5 秒；失败文案统一成一句 | Z-043 | 连内网库的数据源会失败，需要把地址写进 `DF_EXTERNAL_HOST_ALLOWLIST`。审计时服务器上外部连接为 0 条 |
| 改外部连接的主机 / 端口 / 用户名必须重新输入密码 | Z-042 | 编辑连接的人（前端会收到 422 和中文提示） |
| 连接测试 / 新建 / 修改每人每分钟 20 次 | Z-043 | 无 |
| 自定义 cron 必须是合法的五段式，间隔不小于 5 分钟；已存的高频表达式按 5 分钟执行 | Z-085 | 设了每分钟刷新的数据流 |
| 自定义 cron（非 `*/N` 开头）按表达式本身、按北京时间算下次执行，不再一律「每小时」 | Z-085、Z-113 | 填了 `0 2 * * *` 这类表达式的数据流：以前每小时跑，现在北京时间 2 点跑 |
| 公式里 `NOW()` 返回北京时间（以前是 UTC） | Z-113 | 用了 `NOW()` 的清洗公式，结果会差 8 小时（变成正确的） |
| 公式超过 4000 字符或括号嵌套超过 32 层：该次运行失败并说明原因 | Z-083 | 无 |
| 超过 15 分钟没有进展的 running / pending 运行记录，在下一次有人运行 / 保存 / 发布该数据流时被置为失败 | Z-084 | 被卡死的数据流可以重新跑了 |
| 运行日志接口的 `error_stack` 恒为 null（库里仍保留） | Z-004 | 靠这个字段排查的开发人员改看库或日志 |
| `CRON_SYNC_ENABLED=true` 且没设 `DF_CRON_SYNC_ALLOW_USER_TOKEN=true` 时，同步模式被强制关闭，退回本服务自己的调度器 | Z-153 | 服务器现在就没开同步模式，无影响 |
| 数据工厂直传文件分支（带着文件打 `file-import/upload`）→ 422 | Z-152 | 无（经网关本来就到不了） |
| datafactory 调 forms / company / oss 时带 `X-Internal-Service-Token`、当前操作人 `X-User-Id`；调 oss 带当前企业 `X-Company-Id` | Z-044、Z-131 | C 包打开 forms 的缺头拒绝之前，这里已经带上了 |

缺省只记日志、要人打开才拒绝的：

| 开关 | 打开后的行为 | 日志关键字（先看一段时间再开） |
|---|---|---|
| `INTERNAL_TOKEN_ENFORCE=true`（oss、datafactory） | 不带企业头的 oss 调用、datafactory 的 `/internal/*` 没有有效口令 → 403 | `jdy2.oss_service_guard.internal_token_missing`、`jdy2.datafactory_service_guard.internal_token_missing` |
| `PRINT_READ_GUARD=enforce`（网关） | 打印模板列表 / 详情 / 导出要求对该栏目有读权限或应用搭建权限 | `jdy2.print_guard.denied`（`mode=log`） |
| `OSS_UPLOAD_ALLOWLIST_ENFORCE=true`（oss） | 白名单外的扩展名、扩展名与内容不符 → 422 | `jdy2.oss_upload.allowlist_would_reject` |
| `OSS_QUOTA_ENFORCE=true` + `OSS_UPLOAD_MAX_KB` / `OSS_ENTERPRISE_QUOTA_MB` | 超单文件上限 / 超企业容量 → 422 | `jdy2.oss_upload.size_would_reject`、`jdy2.oss_upload.quota_would_reject` |
| `PRINT_TEMPLATE_STRICT_KEYS=true`（print） | 模板里不认识的顶层键被丢弃 | `jdy2.print.template_keys_filtered` |

关于缺省值的取舍（请主管确认）：派单时的要求是「会拒绝现有请求的改动走可配置、默认只记录」。我对**越权类**的守卫（oss 归属、数据工厂菜单、打印模板写、外部连接禁内网）缺省用了 `enforce`，理由是它们拒绝的请求在界面上本来就发不出来（没有菜单的人看不到数据工厂、不是搭建者进不了模板设计），而这几条是 P0 / P1，缺省只记录等于上线后漏洞还开着。它们都有 `log` 档，想先观察的话在 `.env` 里改一行即可，不用改代码。打印的**读**权限我没有把握（审批详情里打印的人是否都有栏目读权限没核实），所以缺省 `log`。

## 五、每个 Z 编号的处理结果

主责 27 条：已修 19，只做缓解 7，未修 1。配合 5 条：已修 4，只做缓解 1。

| 编号 | 结果 | 说明 |
|---|---|---|
| Z-017 | 已修 | 网关 `Jdy2OssGuard` + oss 侧 `Jdy2OssServiceGuard` 两层；恢复 / 物理删除靠新增的归属接口判回收站里的文件；purge 限超管 |
| Z-019 | 已修 | 网关菜单守卫（缺省 enforce）。说明两点：有菜单的人经数据工厂读表单仍是「全企业数据、不按栏目权限」，这是把数据工厂当管理员工具的设计，没有改；聚合页的两个只读接口对普通成员开放（否则聚合页打不开） |
| Z-020 | 已修 | 读缓存前先校验归属（锚点）+ 服务侧守卫对 flowId 统一校验 |
| Z-039 | 已修（代码部分） | 两边 `config/oss.php` 的字面量缺省值被空串覆盖；随机值由 H 写入 |
| Z-040 | 已修（写）；读与导出缺省只记录 | 见第四节 |
| Z-041 | 已修（网关部分）；内部路由口令先带后验 | 网关路径判断已修；datafactory `/internal/*` 的口令校验缺省只记日志。forms 的 internal 路由归 C |
| Z-042 | 已修 | |
| Z-043 | 已修 | 校验后按 IP 连接（防 DNS 重绑定）；白名单配置项已留 |
| Z-081 | 已修 | 8 处宽松条件改严格等值 |
| Z-082 | 已修 | 服务侧守卫在控制器读缓存之前校验 |
| Z-083 | 已修 | |
| Z-084 | 只做缓解 | 心跳 + 僵死记录自愈 + 运行锁续期。仍在 php-fpm 里同步执行；改真队列是计划第 5 节的根治方案，本轮不做。控制器里的 `env('DATAFACTORY_FLOW_MATERIALIZE_QUEUE_CONNECTION')` 没动 |
| Z-085 | 已修 | |
| Z-086 | 已修 | |
| Z-113 | 只做缓解 | 数据工厂 `NOW()` 和自定义 cron 按业务时区；`next_run_at` 等存库时间仍是 UTC，规则待定 |
| Z-129 | 只做缓解 | 单文件上限和企业容量做成可配置、缺省不检查 / 只记日志（口径待用户定）。记录数配额不在本包的服务里 |
| Z-131 | 只做缓解 | 带上了操作人身份和口令；行数上限上游已有（5 万行，没有调低——调低会让现有数据流悄悄少数据）；仍是请求内串行拉取 |
| Z-145 | 只做缓解 | 白名单里的本机 / 内网 / IP 字面量在启动时剔除并记日志。跳转防护要在 Gotenberg 配置里做，Gotenberg 目前没部署 |
| Z-146 | 已修（键过滤） | 元数据键和非法键名被去掉。没有改成整文档替换：模板里删掉的顶层键仍不会从 Mongo 清除（只影响存储整洁，不影响渲染） |
| Z-147 | 已修 | |
| Z-148 | 未修 | 计划里列为可后置。要把 raw / content / 网关上传三处改成流式，涉及网关控制器的响应方式，改动面大，本轮没做 |
| Z-149 | 已修 | |
| Z-150 | 只做缓解 | 两处转义补上了反斜杠。没有删除这些代码（要删上百行上游代码，锚点做不稳）；哪天要启用，仍应先改成绑定参数 |
| Z-151 | 已修 | 归属校验 + 体积上限 2MB |
| Z-152 | 已修 | 服务侧关闭直传分支 |
| Z-153 | 只做缓解 | 没法改成服务间口令：消息中心那一端按 B 包的修复恰恰要求用户 token。改为缺省强制关闭同步模式 |
| Z-154 | 已修 | 网关 404；服务侧不带内部口令 404 |
| Z-004（配合） | 已修（本包部分） | 运行日志不返回 `error_stack`。`.env` 的调试开关归 H |
| Z-009（配合） | 已修（本包部分） | 第二道。主止血在 H 的 nginx，不能互相替代 |
| Z-037（配合） | 已修（本包部分） | html / svg / js 上传被拒；raw 非图片强制下载 |
| Z-038（配合） | 只做缓解 | 新的合同附件落私有盘、raw 加 nosniff。`/storage` 下已有文件的永久地址、合同目录 403 靠 H 的 nginx |
| Z-044（配合） | 已修（本包部分） | datafactory 调 forms 带身份和口令。定时触发的运行没有「当前用户」，只带口令不带 `X-User-Id`——C 包对带有效口令的内部调用不要强求 `X-User-Id` |

## 六、需要主管协调的事

1. **`OSS_RAW_TOKEN` 必须和本包同一次上线**（H）。本包去掉了字面量缺省值，`apply-overlay.sh` 要在叠加的同时把同一个随机值写进网关和 oss-service 的 `.env`，否则审批手写签名、合同附件、付款凭证的原文件一律 403。
2. **缺省值取舍**：见第四节末尾。如果主管要求严格按「默认只记录」，把 `OSS_OWNERSHIP_GUARD`、`DATAFACTORY_MENU_GUARD`、`PRINT_WRITE_GUARD`、`DF_EXTERNAL_HOST_GUARD` 在 `.env` 里写成 `log` 即可。
3. **网关出站口令由 A 带**：A 的 `Jdy2GatewayGuardServiceProvider` 已经给发往 oss / datafactory / print 的请求统一带 `X-Internal-Service-Token`（并且会覆盖同名头），所以本包的网关 Provider 没有再带。打开 oss / datafactory 的 `INTERNAL_TOKEN_ENFORCE` 之前，要确认 A 那边读到的口令和这两个服务 `.env` 里的是同一个值。
4. **`BUSINESS_TIMEZONE` 键名**要和 C 包（流水号时区）统一。
5. **上线前数一遍空企业行**（只读查询，数据工厂中心库）：`df_external_connections`、`df_flow_runs`、`df_flow_schedules`、`df_flows` 里 `company_id IS NULL` 的行数。审计时都是 0；不是 0 的话这些行上线后对所有企业不可见，要先补上企业 id。
6. **别的部署环境**（例如 5174 那套）如果有连内网库的外部连接，要先配 `DF_EXTERNAL_HOST_ALLOWLIST`。
7. **E 包**：ai-service 发布器是直连 print / datafactory 的，不经网关，不受网关守卫影响；会经过 print 的键过滤和规模上限（正常模板无影响）。它调 oss / datafactory 的 internal 路由时要不要带口令，取决于它调的是哪些路径——目前看到它只调 `print-templates` 和数据工厂的普通接口，不涉及。
8. ~~网关 `config:cache`~~：已解决，见第八节。
9. `patch-upstream.mjs` 的头注释清单归 A；本包动了上游哪里以 `patches.d/40-dataplane.mjs` 的头注释为准。

## 七、验收记录

在服务器 `/tmp/jdy2-fix-D/` 做，用完已删除（含测试产生的临时文件）；没有碰 `/opt/jdy2`、`/etc`，没有重启、没有写库、没有跑 `server/*.sh`。底板是本地 `upstream/` 的干净副本。

| 项目 | 结果 |
|---|---|
| `node --check`：`patch-upstream.mjs` 和 `patches.d/*.mjs` | 通过 |
| 完整应用第一遍（当时工作区里各包的补丁一起跑） | 退出码 0；本包 43 处全部「已打上」 |
| 完整应用第二遍 | 退出码 0；本包 43 处全部「已打过」，新打 0 处 |
| `php -l`：本包 19 个新 PHP 文件 + 21 个被打补丁的上游文件，共 40 个 | 全部无语法错误 |
| 两边 `config/oss.php` 实际求值 | `raw_token` 缺省为空串 |
| 网关：一次性 `.env` 下 `route:list` 正常；逐路由展开中间件，12 条受保护路由上三个守卫都排在鉴权（含 A 的子类）之后 | 通过 |
| 网关守卫行为（下游全部用 `Http::fake`，不发真实请求） | 67 项断言全过 |
| oss-service（sqlite 内存库 + 临时目录盘，走完整 HTTP 内核） | 37 项全过 |
| datafactory-service（sqlite 内存库） | 90 项全过 |
| print-service（不连库、不连 Mongo） | 16 项全过 |
| 三个服务 `config:cache` 后 `jdy2_*` 配置在缓存里 | 通过 |

没有验到的：

- 没有用真实账号经真实网关走一遍（红线内做不到）。菜单判定用的是替身的 `MenuAssemblyService`，真实菜单模板里「数据工厂」对各身份是否如预期可见，要上线后看 `jdy2.datafactory_guard.menu_denied` 日志。
- datafactory 和 print 的测试借用了 oss-service 的 vendor（三个服务的 composer 依赖声明相同，上游仓库里只带了 oss 和网关的 vendor）；真实的数据流物化、Mongo 读写、Gotenberg 导出没有跑。
- 心跳只验了「查库触发」这一路；出站请求触发的那一路只有代码走查。
- 外部连接只验了校验逻辑和「回环地址在连接前被拒」，没有真的连一个外部 MySQL。

## 八、追加记录（2026-12-06，主管回复之后）

主管回复：越权类守卫缺省 `enforce` 保持；批准新增 `overlay/newcube/backend/config/jdy2_dataplane.php`；`BUSINESS_TIMEZONE` 键名由主管在 H 收尾时和 C 包统一，本包不改。

本次改动（2 个文件，都在白名单内）：

- 新增 `overlay/newcube/backend/config/jdy2_dataplane.php`：网关侧 7 个开关（`OSS_OWNERSHIP_GUARD`、`OSS_PURGE_ADMIN_ONLY`、`DATAFACTORY_MENU_GUARD`、`DATAFACTORY_MENU_ROUTE_KEY`、`DATAFACTORY_MEMBER_READ_EXEMPT`、`PRINT_WRITE_GUARD`、`PRINT_READ_GUARD`），键名和缺省值不变。
- 改 `Jdy2DataPlaneGuardServiceProvider::register()`：不再读 `env()`，只在配置文件缺失时补一个空数组（三个守卫读配置都带缺省值，缺文件时落在更严的一档）。

验收（服务器 `/tmp/jdy2-fix-D/`，网关副本 + 一次性 `.env`，用完已删除）：

| 项目 | 结果 |
|---|---|
| `php -l` 两个文件 | 通过 |
| 不写任何开关：不缓存 / `config:cache` 后 | 两种情况下 7 个键都是缺省值 |
| `.env` 把 7 个开关全改成非缺省值，再 `config:cache` | 缓存状态下（运行时 `env()` 已取不到值）`config('jdy2_dataplane.*')` 7 个键全部是 `.env` 里的新值 |
| 写错的值（`OSS_OWNERSHIP_GUARD=disabled`、`PRINT_READ_GUARD=` 空） | 回到缺省值，没有变成放行 |
| 网关守卫行为测试，`config:cache` 状态下和清缓存后各跑一遍 | 两遍都是 67 项全过 |

说明：这次只叠了网关的 overlay 并手工注册了 A 和 D 两个 Provider 来测，没有重跑整套 `patch-upstream.mjs`（锚点文件没有变化）。`apply-overlay.sh` 的自检第 4 条 `php -l` 清单里请加上 `backend/config/jdy2_dataplane.php`。


## 九、追加记录（2026-12-06，H 第二阶段核对出的缺口：print-service 出站没带服务间口令）

来源：`audit/上线手册.md` 5.3。print-service 导出时要去 forms 取字段定义、去 company 取成员和部门名字，上游这两个 client（`FormsDefinitionClient`、`CompanyOrgClient`）只带企业头，不带 `X-Internal-Service-Token`；forms / company 打开强制开关后导出会失败。

本次改动（2 个文件，都在白名单内，没有新增锚点）：

- `overlay/newcube/services/print-service/config/jdy2_print.php`：加 `internal_token`，读 `.env` 的 `INTERNAL_SERVICE_TOKEN`。
- `overlay/newcube/services/print-service/app/Providers/Jdy2PrintGuardServiceProvider.php`：`boot()` 里加 `Http::globalRequestMiddleware`，给发往 `services.forms.url`、`services.company.url` 的请求补 `X-Internal-Service-Token`（写法同 B 包在 users / company 的做法，按协议 + 主机 + 端口匹配）。口令为空不带；调用方自己带了不覆盖；发往其它地址（Gotenberg 等）不带。

需要 H 配合：`apply-overlay.sh` 给 print-service 的 `.env` 也写 `INTERNAL_SERVICE_TOKEN`（第二节原来写的是「print-service 本包没有读它」，现在读了；`INTERNAL_TOKEN_ENFORCE` 仍然不用写，print 自己不验口令）。上线手册 5.3 里「D（打印）」这一处可以划掉。

验收（服务器 `/tmp/jdy2-fix-D/`，用完已删除）：

| 项目 | 结果 |
|---|---|
| `node --check`：`patch-upstream.mjs` + 6 个 `patches.d/*.mjs`（10、20、30、40、70、80） | 通过 |
| 带全部 patches.d 完整应用两遍 | 两遍退出码都是 0；第二遍新打 0 处；本包 43 处第二遍全部「已打过」 |
| `php -l`：本包 overlay 的 PHP 文件 + 被打补丁的上游文件（40 个）+ `backend/config/jdy2_dataplane.php` | 全部无语法错误 |
| 原有 print 测试 | 16 项全过 |
| 新增出站口令测试 | 9 项全过：发往 forms / company 带口令；发往 Gotenberg、同主机不同端口、同主机不同协议不带；调用方已带的不覆盖；口令为空不带；直接调上游两个 client 发出的请求确实带了口令 |
| print-service `config:cache` 后 | `config('jdy2_print.internal_token')` 仍取到 `.env` 里的值 |

没有验到的：没有对真实的 forms / company 发请求（下游用 `Http::fake`）；对方开强制开关后的端到端导出没有跑。

## 十、第二轮（2026-12-06，依据 `audit/review/R1.md` ~ `R4.md`）

### 10.1 逐条处理结果

| 复核编号 | 级别 | 结果 | 说明 |
|---|---|---|---|
| R1-02（Z-040 写守卫可被方法覆盖绕过） | 应修 | 已修（本包部分） | `Jdy2PrintGuard` 改成「只有 GET / HEAD 和 `POST {id}/export`、`POST {id}/export-batch` 算读，其余一律按写」；判断用真实方法；带 `_method`（查询串、表单体、JSON 体）或 `X-HTTP-Method-Override` 头的请求一律按写处理。「api 请求带方法覆盖一律 400」的全局中间件**认为归 A 包** |
| R1-03（`%3F` / `%23` 绕过调试入口拦截） | 应修 | 已修（本包部分） | 网关 `Jdy2DataFactoryGuard`：解码后的路径带 `?`、`#`、控制字符一律 404。服务侧 `Jdy2DataFactoryServiceGuard`：调试接口不再看内部口令，改成单独开关 `DF_DEBUG_ROUTES_ENABLED`（缺省关 = 一律 404）。通用守卫 `Jdy2PlatformRouteGuard` 和 `weixin/*%3F` **认为归 A 包** |
| R1-04（Z-019 普通成员仍可读全部数据流输出） | 应修 | 已修 | `DATAFACTORY_MEMBER_READ_EXEMPT` 缺省改为 false：`GET flows`、`GET flows/{id}/output-data` 也要数据工厂菜单。副作用见 10.3 |
| R1-05（Z-040 读和导出默认不拦） | 应修 | 已修 | `PRINT_READ_GUARD` 缺省改为 `enforce`。评估见 10.3 |
| R1-11（XML 内容检查容易绕过） | 建议 | 已加强 | 网关和 oss 两处：带命名空间前缀的 `<x:script>` 等标签、XHTML / SVG 命名空间声明也拒绝。仍只看前 4KB，真正兜底的还是 nginx 的强制下载；自检里加「`/storage/x.xml` 是 attachment」**认为归 H 包** |
| R1-12（`print-template-presets` 没有路径形态检查） | 建议 | 已修 | 预置模板只放行 `GET` / `HEAD` 的「空 / 纯数字 id」两种形态，其余 404 |
| R3-03（平台管理员看不到客户企业的营业执照） | 应修 | 已修 | 见 10.2 |
| R3-20（每次按 id 取文件多一次归属查询） | 建议 | 已做 | 归属结果按文件 id 缓存 5 分钟（文件不换企业、id 不复用；查不到的不缓存） |
| R1-06（各强制开关默认关）中 oss / datafactory 部分 | — | 不改 | 先带后验是契约 2.1 的约定，何时打开见上线手册 5.3 |
| R3-02（打印「填写人」取不到姓名） | 应修 | 认为归 A 包 | 被挡的是 `org/internal/platform-users/{id}/profile`，守卫在 `Jdy2PlatformRouteGuard` |
| R4 第 119 行、S-2（`OSS_RAW_TOKEN` 的空窗和 17 脚本重跑后两边不一致） | — | 认为归 H 包 | 本包代码侧无法缓解：恢复字面量缺省值就等于撤掉 Z-039。需要脚本保证「先写两边口令，再叠代码」 |
| R4 S-15（`/storage/` 下音视频、svg 不再内嵌显示） | — | 认为归 H 包 | nginx 模板。本包的 raw 接口只服务合同和签名，不受影响 |

按 R3 第 180 行的建议，重新 grep 了 `upstream/vueweb` 里所有对本包守卫路径的调用：

- 按 id 的 oss 接口：表单附件、富文本、微信消息素材、个人头像（按企业存，同企业）、本企业认证材料、合同和付款凭证（由平台方上传，归平台企业）、审批签名——都是同企业；跨企业的只有 R3-03 那两处。
- 打印接口：只有数据管理页的批量打印和模板设计器在调；审批详情里没有打印入口。
- 数据工厂接口：数据工厂页面，加上聚合页（设计器选数据源、运行时读输出表）。仪表盘走的是另一组路由，不经过本守卫。

### 10.2 R3-03 的出口是怎么限定的

`Jdy2OssGuard` 在「文件不属于当前企业」时，同时满足下面几条才放行，否则仍然 404：

1. 动作只能是查看详情（`GET /oss/files/{id}`）。删除、恢复、物理删除、临时地址、raw 都不放行。
2. 文件的业务域是认证材料（`company-cert`，可用 `OSS_PLATFORM_CERT_DOMAINS` 配）。平台方读不到客户企业的表单附件、合同、签名。
3. 当前企业是平台企业（A 包的 `GatewayIdentity::isPlatformCompany`，问不到按「不是」）。
4. 这个人是平台企业超管，或侧栏里有「企业认证审核」或「客户管理」菜单（`OSS_PLATFORM_CERT_MENU_KEYS`）。

放行时网关不给这次转发补 `X-Company-Id`，oss-service 把它当内部调用处理（受 `INTERNAL_TOKEN_ENFORCE` 管）；归属查询接口为此多返回一个 `biz_domain` 字段。每次放行记一条 `jdy2.oss_guard.platform_cert_read` 日志。整个出口可用 `OSS_PLATFORM_CERT_READ=false` 关掉。

### 10.3 两个缺省值改动会影响谁

- **`DATAFACTORY_MEMBER_READ_EXEMPT=false`**：没有数据工厂菜单的成员，打开「数据源是数据工厂输出表」的聚合页时取不到数据（接口 403）。这是按主管要求和 R1-04 改的；R3 那边原先核对通过的正是这个豁免。如果业务上要让普通成员看这类聚合页，有两条路：给他们数据工厂菜单，或把这个开关设回 true（接受「成员可读全部数据流输出」）。更细的做法——只放行当前用户能访问的聚合页引用到的数据流——要网关知道聚合页的引用关系，本轮没做。
- **`PRINT_READ_GUARD=enforce`**：判断是不会误伤正常查看。能调到打印读接口的只有两类人：在数据管理页里批量打印的人（能看到该栏目的数据列表，栏目读权限必然有）和模板搭建者（有搭建权限）。守卫对这两类都放行。没有把握的一点：`publish/effective-access` 对「数据范围只有本人」这类成员返回的 `can_read` 是否为 true，是读码结论，没有用真实账号验。上线后看 `jdy2.print_guard.denied` 日志，有误伤就把开关改回 `log`。

### 10.4 本轮改动的文件（9 个，都在白名单内，没有新增锚点）

- 网关：`config/jdy2_dataplane.php`、`Jdy2OssGuard.php`、`Jdy2DataFactoryGuard.php`、`Jdy2PrintGuard.php`、`Jdy2DataPlaneGuardServiceProvider.php`
- oss-service：`Jdy2OssOwnerController.php`、`Jdy2OssUploadPolicy.php`
- datafactory-service：`Jdy2DataFactoryServiceGuard.php`、`config/jdy2_df.php`（另改了 Provider 头注释一行）

新增 `.env` 键（都有缺省值）：网关 `OSS_PLATFORM_CERT_READ`（true）、`OSS_PLATFORM_CERT_DOMAINS`（`company-cert`）、`OSS_PLATFORM_CERT_MENU_KEYS`；datafactory `DF_DEBUG_ROUTES_ENABLED`（false）。
缺省值变化：`DATAFACTORY_MEMBER_READ_EXEMPT` true → false；`PRINT_READ_GUARD` log → enforce。第二节、第四节表格里这两项以本节为准。
第三节自检第 6 条里「datafactory 探针不带内部口令 → 404」现在带不带口令都是 404。

### 10.5 验收（服务器 `/tmp/jdy2-fix-D/`，用完已删除）

| 项目 | 结果 |
|---|---|
| `node --check` 主脚本和 6 个 `patches.d/*.mjs`；带全部 patches.d 完整应用两遍 | 两遍退出码都是 0；第二遍新打 0 处；本包 43 处第二遍全部「已打过」 |
| `php -l`：本包 PHP 文件 + 被打补丁的上游文件（40 个）+ `backend/config/jdy2_dataplane.php` | 全部通过 |
| 网关守卫测试（下游 `Http::fake`） | 100 项全过（原 67 项按新缺省值调整，新增 33 项） |
| oss-service 测试 | 42 项全过 |
| datafactory-service 测试 | 93 项全过 |
| print-service 测试 | 25 项全过 |

复核员给的复现方式，补跑结果（都是对守卫直接发请求，身份和下游用替身）：

| 复现 | 修复后 |
|---|---|
| R1-02：`POST /print-templates/5` + 头 `X-HTTP-Method-Override: POST` + 体 `_method=DELETE` | 403 |
| R1-02：`POST /print-templates/5?_method=PUT`、`POST /print-templates/5/default?_method=PATCH`（同样的头） | 403 |
| R1-03：`POST data-factory/tenant/self-crud-probe%3F`、`GET data-factory/data-sources/test%3F` | 网关 404；服务侧即使带有效内部口令打 `data-sources/test?` 也是 404 |
| R1-04：没有数据工厂菜单的员工 `GET data-factory/flows`、`GET flows/9/output-data` | 403 |
| R1-05：对栏目没有读权限的成员读模板列表、详情、批量导出 | 403（缺省配置下） |
| R1-12：`GET print-template-presets/..%2Fprint-templates/5` | 404 |
| R3-03：平台企业超管 / 有审核菜单的成员 `GET /oss/files/{客户认证材料 id}` | 放行，转发时不带企业头 |
| R3-03 反向：平台方读客户的其它业务域文件、对认证材料做删除 / 恢复 / 物理删除 / raw / 临时地址；非平台企业超管读别家认证材料；平台企业里没有这两个菜单的成员 | 全部 404 |

没有验到的：仍然没有真实账号经真实网关的端到端验证；「是不是平台企业」在测试里是往缓存里放的替身数据；R1-02 里「下游把带 `_method` 的 POST 当 DELETE」这一步没有起 print-service 复现，只验了网关不再放行。
