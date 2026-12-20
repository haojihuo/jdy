# backend — 平台网关（Newcube）

本目录为 **Laravel 11** 应用，作为平台 **统一 HTTP 入口**：对外提供 `/api/v1/...`，并通过 `config/atomic.php` 与环境变量 **`ATOMIC_MODE`** 在以下两种模式间切换：

- **`local`**：进程内调用 `App\LowCode\*`（含企业、订单、用户、元数据、表单、流程、规则及 **OSS 文件** `App\LowCode\OssEngine` 等）
- **`remote`**：HTTP 转发到各原子微服务与编排服务

## 与 oss-service 的关系

- 对外路径：`/api/v1/oss/*`（定义于 `routes/api.php`，控制器 `App\Http\Controllers\Api\V1\OssEngineController`）
- **`remote`** 时需配置 **`ATOMIC_OSS_URL`**（示例：`http://oss-nginx`，Docker 内与 `docker-compose.yml` 中 `oss-nginx` 一致）
- 详见仓库根目录 [README.md](../README.md)、[docs/oss-service-implementation.md](../docs/oss-service-implementation.md)、[docs/gateway-route-map.md](../docs/gateway-route-map.md)

## 外部系统认证接口

外部系统复用津点云当前登录：带 `Authorization: Bearer <token>` 调用，只传 `app_code`，不要自己传用户或企业 ID，也不要调 `/auth/login`。接口不签发新 Token，也不会顶掉宿主登录。

```text
POST /api/v1/external-auth/context
{"app_code":"qrstudio"}
```

成功 `200` 会返回 `allowed`、`user_id`、`company_id`、`username`、`company_name` 等。`allowed` 为 `true` 才能进；之后继续用同一把 Token 调业务接口。

`401`：Token 无效或过期。`403` `EXTERNAL_APP_NOT_REGISTERED`：应用未在 `config/external-auth.php` 登记。`403` `EXTERNAL_APP_FORBIDDEN`：当前用户菜单没有该应用入口。新应用需登记 `app_code` 和菜单 `route_key`。

## 本地开发提示

```bash
cp .env.example .env
php artisan key:generate
php artisan migrate
```

完整架构、端口（含 **oss-service 9109**、**edition-service 9111**）与 Compose 说明见 **[仓库根 README](../README.md)**。
