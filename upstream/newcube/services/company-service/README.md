# company-service

企业管理原子能力：维护公司基础信息（名称、编码、联系方式、地址）及公司级微信公众号配置。

## API（前缀 `/api`）

| 方法 | 路径 | 说明 |
|------|------|------|
| GET | `/v1/companies` | 列表，可选 `code`、`limit` |
| GET | `/v1/companies/{id}` | 详情（含 `wechat_appid`、`wechat_appsecret`、`wechat_token`） |
| POST | `/v1/companies` | 创建（`name`、`code` 必填；微信配置可选） |
| PUT | `/v1/companies/{id}` | 更新（含微信配置字段） |
| DELETE | `/v1/companies/{id}` | 删除 |

### 公司详情中的微信配置字段

| 字段 | 类型 | 说明 |
|------|------|------|
| `wechat_appid` | string \| null | 微信公众号 AppID |
| `wechat_appsecret` | string \| null | 微信公众号 AppSecret |
| `wechat_token` | string \| null | 微信公众号服务器配置 Token |

健康检查：`GET /health`。

## 本地运行

复制 `.env.example` 为 `.env`，执行 `php artisan key:generate` 与 `php artisan migrate`。

Docker Compose 中默认宿主机端口 **9107**（`company-nginx`）。
