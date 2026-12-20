# datafactory-service（数据工厂原子服务）

## 服务定位

`datafactory-service` 是平台的数据工厂原子服务，负责数据工厂相关的元数据管理与手动执行入口。

- 对外提供连接管理、流水线管理、运行记录查询等 API。
- 被 `backend` 网关通过 `/api/v1/data-factory/*` 透传调用。
- 当前为 MVP 一期：`run` 为占位执行逻辑，后续可替换为真实执行引擎。

## 当前能力范围（MVP）

- 数据源主档（`df_data_sources`）与对象元数据（`df_data_source_objects`、`df_data_source_fields`）。
- 数据流编排（`df_flows`、`df_flow_nodes`、`df_flow_edges`）与节点配置（`df_node_*_config`）。
- 执行与结果（`df_flow_runs`、`df_flow_run_logs`、`df_result_tables`、`df_result_table_fields`）。
- 租户联调探针：`/api/v1/tenant/self-crud-probe`（复用现有原子服务联调模式）。

## API 清单

### 健康检查

- `GET /health`

### 数据工厂 API

- 当前 API 路由仅保留联调探针，业务路由待基于新表结构重新挂载。
- 新表对应的 Model / Repository / 命名规范见：`docs/datafactory-naming-conventions.md`

### 租户探针

- `POST /api/v1/tenant/self-crud-probe`

## 请求约定

- 数据工厂业务接口要求请求头携带 `X-Company-Id`，用于公司/租户数据隔离。
- API 响应保持 Laravel JSON 风格，校验失败返回 422。

## 本地运行

```bash
cd services/datafactory-service
composer install
cp .env.example .env
php artisan key:generate
php artisan migrate
php artisan serve
```

或通过项目根目录 `docker-compose.yml` 启动 `datafactory-php` + `datafactory-nginx`（默认端口 `9110`）。

## 关键配置

见 `.env.example`：

- `NACOS_*`：Nacos 注册与发现。
- `DB_*`：MySQL 连接（默认 `newcube`）。
- `SERVICE_CAPABILITY=datafactory`：健康检查能力标识。

## 与网关集成

- 网关控制器：`backend/app/Http/Controllers/Api/V1/DataFactoryEngineController.php`
- 网关路由：`/api/v1/data-factory/{path?}` 透传到 `ATOMIC_DATAFACTORY_URL`
- 默认目标地址：`http://datafactory-nginx`

## Frontend (frozen)

Product UI is vueweb `src/views/basic-settings/data-factory`. In-repo `frontend/` is **frozen**. See `frontend/README.md` and `docs/FRONTEND-FROZEN.md`. Do not run `npm run dev` / `npm run build` there.

The section below is historical and must not be followed.

---

## 同仓前端（Vue 3 + Vite）

前后端物理分离在 **`frontend/`** 目录：独立 `package.json`、独立 Vite 配置，与 Laravel 根目录的 `vite.config.js` / `resources/js` 解耦，后续可将整个 `frontend/` 迁出为独立仓库。

### 目录结构（摘要）

```text
frontend/
  package.json
  vite.config.ts          # base=/data-factory/，build 输出到 ../public/data-factory
  postcss.config.js       # 避免继承 Laravel 根 postcss（tailwind）
  index.html
  .env.example
  .env.development
  src/
    main.ts
    App.vue
    router/
    views/
    api/http.ts           # Axios + X-Company-Id（VITE_COMPANY_ID）
```

### 开发

```bash
cd services/datafactory-service/frontend
cp .env.example .env.development   # 可按需调整
npm install
npm run dev
```

- 浏览器访问 Vite 控制台给出的地址（默认 `http://localhost:5173`）。
- 接口路径使用 **`/api/v1/...`**（与后端一致）；开发环境下 Vite 将 **`/api` 代理**到 `VITE_DEV_API_ORIGIN`（默认 `http://127.0.0.1:9110`，即直连 `datafactory-nginx` 或宿主机映射端口）。
- 联调时在 `frontend/.env.development` 中设置 **`VITE_COMPANY_ID`**，请求会自动带 **`X-Company-Id`** 请求头。

### 生产构建

```bash
cd services/datafactory-service/frontend
npm run build
```

- 产物输出目录：**`public/data-factory/`**（由 `vite.config.ts` 的 `build.outDir` 指定）。
- 静态资源 **`base`** 为 **`/data-factory/`**，与 Nginx 配置一致。
- 仓库 **`.gitignore` 已忽略 `/public/data-factory`**，部署前需在 CI 或镜像构建中执行 `npm run build`。

### Nginx（Docker）

`docker/nginx/datafactory.conf` 中已配置：

- **`location ^~ /data-factory/`**：SPA `try_files`，回退到 `index.html`。
- **`/`**：仍走 Laravel `index.php`，**`/api/v1/*`** 由 PHP 处理。

生产访问示例：`http://<host>:9110/data-factory/`（端口以 `docker-compose.yml` 为准）。

### 拆仓迁移（仅迁前端）

1. 将 **`frontend/`** 目录复制或 `git subtree split` 到新仓库根（或 `apps/web`）。
2. 在新仓库中配置 **`VITE_API_BASE_URL`** 指向现网网关或 `datafactory-service` 的 API 根（例如 `https://api.example.com` 或 `https://df.example.com`，需与 CORS/网关策略一致）。
3. 删除或停用本仓库内 `frontend/` 后，后端与网关路由不变；静态资源改由 CDN / 独立 Nginx 托管。
