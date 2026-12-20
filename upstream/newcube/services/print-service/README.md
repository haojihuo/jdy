# print-service（打印模板原子服务）

> 本目录当前仅为基础框架：Laravel 11 标准骨架 + 网关/Nacos/Docker Compose 预留接入点。
> 打印业务代码、业务依赖（如 PDF/条码等扩展包）由打印开发人员按需求自行开发与安装，本框架不预装。

## 定位

- Newcube 原子微服务之一，未来承载打印业务（模板、任务、渲染等，均待开发）。
- 供平台网关（`../backend`）在 `ATOMIC_MODE=remote` 时通过 HTTP 调用。

## 网关转发

- 网关路由：`/api/v1/print-templates/*` 与 `/api/v1/print-template-presets/*` 按原资源路径透传到本服务。
  - 例：网关 `GET /api/v1/print-templates/1` → 本服务 `GET /api/v1/print-templates/1`。
- 目标地址：`backend/config/atomic.php` 的 `print_url`（环境变量 `ATOMIC_PRINT_URL`，默认 `http://print-nginx`）。
- 请求头透传（网关 `PrintEngineController` 已实现）：
  - `Authorization`（Header，Bearer Token，原样透传，用于下游鉴权）
  - `X-Company-Id`（Header，企业/租户 ID，网关从登录态解析后注入，用于数据隔离）
  - `X-User-Id`（Header，当前用户 ID，网关从登录态解析后注入）
  - `X-System-Id`（Header，应用 ID，由网关原样透传，用于应用隔离）
- 响应透传：`Content-Type`、`Content-Disposition`（支持 PDF 等文件下载）；导出类路径网关超时 320s（覆盖批量导出上限）。

## API

- `GET /api/v1/ping`：服务连通性检查。
- `/api/v1/print-templates`：租户打印模板 CRUD 与设默认接口。
- `/api/v1/print-template-presets`：平台预置打印模板只读接口（阶段 2 补充）。

## 健康检查

- `GET /health`：服务探活（返回 `status/service/role/capability/timestamp`，供 docker-compose healthcheck 与 Nacos 使用）
- `GET /up`：Laravel 内置健康检查（`bootstrap/app.php` 中 `health: '/up'`）

## Nacos 注册（已预留）

- 依赖 `newcube/nacos-laravel-support`（本地 path 包：`../../packages/nacos-laravel-support`）。
- 容器内由 `docker/php/entrypoint-microservice.sh` 自动执行 `nacos:register` 与周期 `nacos:heartbeat`。
- 服务名 `newcube-print`，参数见 `.env.example` 的 `NACOS_*`。

## Docker Compose（已预留）

- 根目录 `docker-compose.yml` 中的 `print-php`（PHP-FPM）与 `print-nginx`（宿主机端口 **9112**）。
- nginx 配置：`docker/nginx/print.conf`。

## 数据库迁移

- 目录：`database/migrations/`（当前仅 Laravel 标准 users/cache/jobs 三张表）。
- 打印业务表由打印开发人员新增迁移；容器启动时 `RUN_MIGRATIONS=true` 可自动执行 `php artisan migrate --force`。

## 本地初始化（打印开发人员）

```bash
cd services/print-service
composer install          # vendor 不入库，需自行安装
cp .env.example .env
php artisan key:generate
php artisan serve         # 或经 docker-compose 启动 print-php / print-nginx
```
