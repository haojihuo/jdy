# 环境、登录与输出约定

## 环境变量

| 变量 | 必填 | 说明 |
|---|---|---|
| `JDY_BASE_URL` | 否 | 网关地址。默认 `https://jdy-cloud.jdyclouds.com`（5174 测试环境，有 AI 生成）。现网 `https://mp.jdyclouds.com` 没有 AI 生成，且必须用户明确要求才切换 |
| `JDY_MOBILE` | 是 | 登录手机号（平台用手机号做用户名） |
| `JDY_PASSWORD` | 是 | 登录密码 |
| `JDY_COMPANY_ID` | 否 | 企业 id。账号只有一家企业时自动选；多家时必填，否则返回 `COMPANY_REQUIRED` 并附企业列表 |
| `JDY_TOKEN_FILE` | 否 | token 缓存文件，默认用户缓存目录 `jdy-cloud/tokens.json`（`$XDG_CACHE_HOME` 或 `~/.cache`；Windows 为 `%LOCALAPPDATA%`），权限 0600，按 `base|mobile|company` 分 key |
| `JDY_TIMEOUT` | 否 | 单次请求超时秒数，默认 60 |

全局参数可覆盖环境变量：`--base URL`、`--company ID`、`--timeout 秒`，必须写在子命令之前：
`python scripts/jdy.py --company 3 system list`。

## 登录流程（脚本自动完成）

1. `POST /api/v1/auth/companies {username, password}` → 该账号可登录的企业列表。
2. `POST /api/v1/auth/login {username, password, company_id, client: "web"}` → `{token, user_id, company_id}`。
3. token 为 Sanctum Bearer，约 30 天有效；每个用户最多 20 个有效 token，所以脚本会缓存并复用，仅在 401 时重新登录一次。
4. 登录接口无验证码、无 IP 白名单；短信验证码只用于注册 / 找回密码（脚本不涉及）。

相关命令：

```bash
python scripts/jdy.py auth companies      # 列企业（不需要 JDY_COMPANY_ID）
python scripts/jdy.py auth me             # 当前身份 + 企业状态
python scripts/jdy.py auth switch 3       # 用企业 3 登录并缓存；后续命令要带 --company 3 或改 JDY_COMPANY_ID
python scripts/jdy.py auth subscription   # 当前企业套餐：plan_code / status / readonly / bridge_locked
python scripts/jdy.py auth logout         # 清掉本地缓存 token
```

## 输出信封

每条命令只输出一行 JSON：

```json
{"ok": true,  "status": 200, "data": {...}, "hint": "可选的下一步提示"}
{"ok": false, "status": 422, "code": "HTTP_422", "message": "可读错误", "detail": {"errors": {...}}}
```

退出码：`0` 成功；`1` 参数用法错误；`2` 登录/凭据错误；`3` 接口 4xx 业务错误；`4` 网络/5xx；`5` 当前环境不支持（如 `AI_NOT_AVAILABLE`）。

常见 `code`：

| code | 含义 / 处理 |
|---|---|
| `MISSING_CREDENTIALS` | 没有 `JDY_MOBILE` / `JDY_PASSWORD`，向用户索取 |
| `AUTH_INVALID_CREDENTIALS` / `LOGIN_FAILED` | 密码错或该环境没有这个账号（demo 账号只在 5174） |
| `COMPANY_REQUIRED` | 多企业账号未指定企业，`data.companies` 里选一个 |
| `SUBSCRIPTION_EXPIRED` (403) | 企业套餐到期 / 平台锁定 / 桥接锁定，写操作被拒，只能读 |
| `SYSTEM_APP_HAS_COLUMN_DATA` (409) | 系统下还有表单数据，先 `data delete` 清空再删系统 |
| `HTTP_422` | 业务校验不过，看 `detail.errors` 的字段名 |
| `HTTP_504` | nginx 网关超时。**后端往往已经处理完**（建企业、提交审批表单、保存数据流都出现过），先用对应的查询命令核对，不要盲目重试造成重复 |
| `NETWORK_ERROR` / `TIMEOUT` | 连接失败（脚本对连接层失败已自动重试一次） |
| `AI_NOT_AVAILABLE` | 该环境没有 `/ai-generator` 路由（现网），换 5174 |

## 中间件 / 隔离要点

- 所有 `/api/v1/*` 都需要 Bearer；网关从 token 解析 `company_id` / `user_id` 下发给微服务，脚本无需再传企业 id（除 `--company` 用来选 token）。
- 表单引擎（`/forms/*`、`/print-templates/*`）要求 `X-System-Id` 头与 body 里的 `system_id` 一致，脚本自动加。
- 租户库懒初始化：新企业建完后 1～2 分钟内 `org` 类命令可能返回 409「该企业数据库尚未就绪」，稍等再试。

## 直接调接口

```bash
python scripts/jdy.py raw GET  /system-apps
python scripts/jdy.py raw POST /org/depts --json '{"name":"质量部","parent_id":1}'
python scripts/jdy.py raw GET  /forms/instances --query '{"system_id":2,"column_id":10,"definition_id":6}' --headers '{"X-System-Id":"2"}'
```

`raw` 不做任何封装，路径相对 `/api/v1`，4xx/5xx 原样返回。
