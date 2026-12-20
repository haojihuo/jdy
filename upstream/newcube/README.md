# Newcube — Laravel 11 低代码平台骨架

本仓库提供 **Nginx `1.27-alpine` + PHP 8.2 + Laravel 11** 与 **MySQL 8.4（主表）、MongoDB 7.0（子表）、MQTT（Eclipse Mosquitto）、Nacos** 的 Docker 编排。**基础能力（原子服务）** 与 **编排能力** 分离：元数据 / 表单 / 流程 / 规则为 **独立 Laravel 微服务目录**（可单独建 Git 仓库），编排服务 **orchestration-service** 仅做 HTTP 组合；共享包 **packages/nacos-laravel-support** 提供 Nacos **注册 + 心跳**，各 `*-nginx` 上挂 **健康检查模板**（见 `docker/healthcheck-template.compose.yml`）。

## 架构要点


| 组件       | 说明                                                                                                                                                                                                              |
| -------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| 主表       | MySQL（示例：`demo_orders`）                                                                                                                                                                                         |
| 子表       | MongoDB（示例：`demo_order_lines`，字段 `master_id` 关联主表 `id`）                                                                                                                                                         |
| 跨库关联     | 主表模型使用 `MongoDB\Laravel\Eloquent\HybridRelations`                                                                                                                                                               |
| 配置中心     | Nacos Open API（`App\Services\Nacos\NacosConfigClient`）                                                                                                                                                          |
| 消息       | MQTT 发布示例（订单创建后主题 `newcube/demo/order.created`）                                                                                                                                                                 |
| 原子微服务    | `services/metadata-service`、`forms-service`、`workflow-service`、`rules-service`、`datafactory-service`、`users-service`、`company-service`、`orders-service`、`oss-service`、`edition-service`（端口 9101–9104、9106–9111） |
| 编排服务     | `services/orchestration-service`（9105），调用原子服务 HTTP                                                                                                                                                              |
| 平台网关     | `backend`：`ATOMIC_MODE=local` 走进程内 LowCode；`remote` 转发到上述服务（含 `ATOMIC_OSS_URL` → `oss-service`）                                                                                                                 |
| Nacos 注册 | `newcube/nacos-laravel-support` + `docker/php/entrypoint-microservice.sh` 心跳循环                                                                                                                                  |


## 快速启动（Docker）

1. 复制环境变量并生成密钥（需在 **PHP 8.2+** 下执行，或使用下方 PHP 容器执行）：

```bash
cd backend
copy .env.example .env
php artisan key:generate
```

若需在宿主机直接执行 `php artisan` / `composer`，可先按 [CentOS Stream 安装文档](docs/install-centos-stream.md) 中的「宿主机安装 PHP 8.2」步骤完成环境准备。

若需在宿主机执行 Node 构建与依赖安装，可按同一文档中的「宿主机安装 Node.js 24.2 与 npm install」步骤执行。

1. 在每个 **微服务** 与 **backend** 中生成 `.env` 与 `APP_KEY`（可只在容器内执行 `php artisan key:generate`）。微服务已带 `vendor` 时可跳过 `composer install`。
2. 在项目根目录启动全部服务：

```bash
docker compose up -d --build
```

1. 在 **平台 PHP 容器** 中安装依赖并迁移（宿主机 PHP 版本过低时务必在容器内执行）：

```bash
docker compose exec php composer install --no-interaction
docker compose exec php php artisan migrate --force
```

1. 启用 **远程原子服务** 时，在 `backend/.env` 或根目录 `.env` 中设置 `ATOMIC_MODE=remote`（`docker-compose.yml` 已传入 `php` 容器），并确保各 `*-nginx` 已启动。
2. 访问：

- 平台网关：`http://localhost:8080`
- Laravel 健康检查：`http://localhost:8080/up`
- 平台：`GET http://localhost:8080/api/v1/platform/health`（含 `atomic_mode`）
- 编排示例：`POST http://localhost:8080/api/v1/orchestrate/demo-order`（`remote` 时转发到 orchestration-service）
- 原子服务直连：`http://localhost:9101` … `9104`、`9106`、`9107`、`9108`、`9109`、`9110`、`9111`（`/health`、`/api/v1/...`；其中 **9109** 为 `oss-service`，**9111** 为 `edition-service`）
- Nacos 控制台：`http://localhost:8848/nacos`（默认账号密码见 [Nacos 文档](https://nacos.io/)）

更多说明见 `services/README.md`、`services/REPO_TEMPLATE.md`（独立仓库拆分）。**CentOS Stream 服务器安装**见 [docs/install-centos-stream.md](docs/install-centos-stream.md)。

## 宝塔（LNMP）部署与健康自愈

- **完整运行环境安装与部署流程**（Nginx、PHP、MySQL、MongoDB、MQTT、Nacos、多站点与 `ATOMIC_MODE` 等）：见 `[docs/install-baota.md](docs/install-baota.md)`。
- **健康检测与自愈脚本**（类 K8S 存活探测 + 失败重启）：见 `[deploy/baota/README.md](deploy/baota/README.md)`。

## 主从表示例 API

创建主表 + 子表（子表写入 MongoDB）：

```http
POST /api/v1/demo/orders
Content-Type: application/json

{
  "title": "测试订单",
  "lines": [
    { "sku": "SKU-1", "qty": 2, "meta": { "note": "行备注" } }
  ]
}
```

查询（含关联行）：

```http
GET /api/v1/demo/orders/1
```

企业管理 / 订单管理（`ATOMIC_MODE=local` 时落库 MySQL；`remote` 时转发至 `company-service` / `orders-service`）：

```http
POST /api/v1/companies
Content-Type: application/json

{ "name": "示例公司", "code": "DEMO-001", "contact": "张三", "address": "上海市" }
```

```http
POST /api/v1/orders
Content-Type: application/json

{ "company_id": 1, "title": "采购单", "lines": [{ "sku": "A-1", "qty": 2 }] }
```

统一文件 OSS（`ATOMIC_MODE=local` 时走网关内 `App\LowCode\OssEngine`；`remote` 时转发至 `oss-service`，`ATOMIC_OSS_URL`）：

```http
POST /api/v1/oss/files
Content-Type: multipart/form-data

enterprise_id=1&biz_domain=forms&file=@./demo.png
```

详见 [docs/oss-service-implementation.md](docs/oss-service-implementation.md)、[services/oss-service/README.md](services/oss-service/README.md)。

## Nacos 配置示例

在 Nacos 中创建配置：`dataId` 如 `newcube-app.yaml`，`group` 与 `.env` 中 `NACOS_GROUP` 一致；应用可通过 `NacosConfigClient::getConfig()` / `publishConfig()` 读写。

## 生产注意

- 跨 MySQL 与 MongoDB 的写入 **非单一 ACID 事务**；示例在 Mongo 失败时删除已写主表记录，生产可改为 **Saga / 本地消息表 / 最终一致**。
- Mosquitto 默认允许匿名连接，仅用于开发；生产请启用认证与 TLS。
- 将 `MYSQL_`*、`MONGODB_`*、Nacos、MQTT 密码改为强口令并限制网络访问。

## 目录结构（摘要）

```
backend/                           # 平台网关（HTTP 入口 + ATOMIC_MODE 路由）
backend/app/LowCode/              # local 模式：进程内实现领域串联
services/                         # 微服务代码总目录（可拆独立仓库）
services/metadata-service/       # 原子：元数据
services/forms-service/          # 原子：表单 schema
services/workflow-service/       # 原子：流程定义 / 实例
services/rules-service/          # 原子：规则求值
services/datafactory-service/    # 原子：数据工厂（连接/流水线/Run）
services/users-service/          # 原子：用户信息管理
services/company-service/       # 原子：企业管理
services/orders-service/         # 原子：订单管理
services/oss-service/            # 原子：统一文件上传（local/object 双模式）
services/edition-service/        # 原子：版本/发行版管理
services/orchestration-service/ # 编排：组合原子 HTTP（跨域编排入口）
packages/nacos-laravel-support/   # Nacos 注册与心跳（Composer 包）
docker/                           # 镜像配置与运行时（nginx/php/mosquitto + 健康检查模板）
deploy/                           # 运维/部署脚本（宝塔健康检测与自愈等）
docs/                             # 安装与部署文档（CentOS Stream、宝塔方案等）
```

## 各目录说明（表格 · 至二级目录）

以下用表格说明主要路径。`backend/` 与各 `services/*-service/` 均为 **Laravel 11** 项目，**二级目录结构一致**，共用一节「Laravel 二级目录」表。

### 仓库顶层


| 路径                   | 说明                                                                                                                                                                              |
| -------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `backend/`           | 平台网关：`ATOMIC_MODE=local` 时进程内跑 `App\LowCode\`*，`remote` 时 HTTP 转发原子/编排服务；对外 `/up`、聚合健康与业务 API。                                                                                  |
| `services/`          | 原子能力（metadata / forms / workflow / rules / **datafactory** / users / company / orders / **oss** / **edition**）与编排（orchestration）；子目录可单独建 Git 仓库，详见 `services/REPO_TEMPLATE.md`。 |
| `packages/`          | 共享 Composer 包；当前为 `nacos-laravel-support`（Nacos 注册与心跳）。                                                                                                                         |
| `docker/`            | Compose 用 Nginx / PHP 镜像与配置、Mosquitto、健康检查模板等。                                                                                                                                  |
| `deploy/`            | 非 Docker 或面板场景的运维脚本（如宝塔健康自愈）。                                                                                                                                                   |
| `docs/`              | 安装与部署文档（Markdown，无子目录）。                                                                                                                                                         |
| `docker-compose.yml` | 编排 Nginx、PHP、MySQL、MongoDB、MQTT、Nacos、平台与各微服务。                                                                                                                                  |
| `.env.example`       | 根目录环境变量示例（如 `ATOMIC_MODE`），与 `backend/.env` / 各服务 `.env` 对齐使用。                                                                                                                  |


### `services/` 下一级（各微服务）


| 路径                                               | 默认宿主机端口 | 说明                                                                  |
| ------------------------------------------------ | ------- | ------------------------------------------------------------------- |
| `services/metadata-service/`                     | 9101    | 元数据领域 API；`GET /health`、`/api/v1/...`。                              |
| `services/forms-service/`                        | 9102    | 表单 schema。                                                          |
| `services/workflow-service/`                     | 9103    | 流程定义与实例。                                                            |
| `services/rules-service/`                        | 9104    | 规则求值。                                                               |
| `services/datafactory-service/`                  | 9110    | 数据工厂（连接/流水线/Run）。                                                   |
| `services/users-service/`                        | 9106    | 用户信息管理。                                                             |
| `services/company-service/`                      | 9107    | 企业管理（公司信息）。                                                         |
| `services/orders-service/`                       | 9108    | 订单管理（业务订单）。                                                         |
| `services/oss-service/`                          | 9109    | 统一文件：`/api/v1/oss/`*；双模式存储；详见 `docs/oss-service-implementation.md`。 |
| `services/edition-service/`                      | 9111    | 版本/发行版：`GET/POST /api/v1/editions`。                                 |
| `services/orchestration-service/`                | 9105    | 跨域编排：组合原子服务 HTTP，不承载领域模型持久化。                                        |
| `services/README.md`、`services/REPO_TEMPLATE.md` | —       | 分层与端口说明；拆独立仓库检查清单。                                                  |


### Laravel 二级目录（`backend/` 与各 `services/*-service/`）

表中路径均为 **相对该 Laravel 项目根目录**（如 `backend/app`、`services/metadata-service/app`）。


| 路径           | 说明                                                                                            |
| ------------ | --------------------------------------------------------------------------------------------- |
| `app/`       | 应用代码：`Http`、`Models`、`Services`、`Providers` 等；**仅平台** `backend` 含 `LowCode`（`local` 模式进程内编排）。 |
| `bootstrap/` | Laravel 引导、框架预热缓存。                                                                            |
| `config/`    | 应用配置；平台含 `atomic.php` 等；微服务含 `NACOS_`*、编排上游 `ATOMIC_*_URL` 等。                                 |
| `database/`  | 迁移、种子、工厂（各项目按需使用）。                                                                            |
| `public/`    | `index.php` 与可公开静态资源。                                                                         |
| `resources/` | 视图与前端源码（若使用）。                                                                                 |
| `routes/`    | `web.php`、`api.php`、控制台路由等。                                                                   |
| `storage/`   | 日志、缓存、会话、上传；运行时生成，勿提交敏感内容。                                                                    |
| `tests/`     | 自动化测试。                                                                                        |


### `docker/` 二级目录


| 路径                                        | 说明                                                                         |
| ----------------------------------------- | -------------------------------------------------------------------------- |
| `docker/nginx/`                           | 平台与各微服务虚拟主机配置（如 `metadata.conf`、`orchestration.conf` 等），供 `/health` 与业务反代。 |
| `docker/php/`                             | PHP 镜像 `Dockerfile`；`entrypoint-microservice.sh`（启动时注册 Nacos、后台心跳）。        |
| `docker/mosquitto/`                       | MQTT Broker 配置 `mosquitto.conf`。                                           |
| `docker/healthcheck-template.compose.yml` | （文件）Nginx 探活片段说明；各 `*-nginx` 已按此思路配置。                                      |


### `packages/nacos-laravel-support/` 二级目录


| 路径        | 说明                                                      |
| --------- | ------------------------------------------------------- |
| `config/` | 包默认配置（如 `nacos.php`）供宿主应用合并。                            |
| `src/`    | Nacos 注册/注销/心跳实现与 `nacos:register`、`nacos:heartbeat` 等。 |


### `deploy/` 二级目录


| 路径              | 说明                                                                        |
| --------------- | ------------------------------------------------------------------------- |
| `deploy/baota/` | 宝塔计划任务驱动的健康探测与失败重启脚本；示例配置与健康说明见同目录 `README.md`、`health-monitor*.example`。 |


### `docs/` 文档文件


| 文件                              | 说明                                                   |
| ------------------------------- | ---------------------------------------------------- |
| `install-centos-stream.md`      | CentOS Stream 下 Docker、PHP、Node 等环境准备。               |
| `install-baota.md`              | 宝塔 LNMP 部署、组件安装与平台/微服务联调。                            |
| `oss-service-implementation.md` | **oss-service** 接口、双模式存储、网关 `ATOMIC_OSS_URL` 与主库表说明。 |
| `gateway-route-map.md`          | 网关域与下游映射（含 **oss** 域）。                               |
| `openapi-service-inventory.md`  | 各服务 OpenAPI 纳管矩阵（含 **oss-service**）。                 |


---

已按「基础能力（原子服务） / 编排能力」拆分，并加上 Nacos 注册 + 心跳 与 健康检查模板。摘要如下。

1. 共享包 packages/nacos-laravel-support

NacosInstanceRegistrar：register / deregister / heartbeat（Nacos v1 HTTP）。
Artisan：nacos:register、nacos:heartbeat。
配置合并：config/nacos.php（NACOS_SERVICE_NAME、NACOS_SERVICE_IP、NACOS_SERVICE_PORT 等）。
2. 原子微服务（独立目录，可单独建 Git 仓库）
目录	Composer 名	默认端口	能力
services/metadata-service	newcube/metadata-service	9101	元数据 API
services/forms-service	newcube/forms-service	9102	表单 schema
services/workflow-service	newcube/workflow-service	9103	流程定义 / 实例
services/rules-service	newcube/rules-service	9104	规则求值
services/datafactory-service	newcube/datafactory-service	9110	数据工厂（连接/流水线/Run）
services/users-service	newcube/users-service	9106	用户信息
services/company-service	newcube/company-service	9107	企业管理
services/orders-service	newcube/orders-service	9108	订单管理
services/oss-service	newcube/oss-service	9109	统一文件 OSS（上传/临时链接/回收）
services/edition-service	newcube/edition-service	9111	版本/发行版 API
每个服务：GET /health（role: atomic + capability），业务在 /api/v1/...，与原先单体中的路由对齐。

1. 编排服务 services/orchestration-service

newcube/orchestration-service，端口 9105。
POST /api/v1/orchestrate/demo-order：依次调用 元数据列表 → 规则求值 → 启动流程实例（示例编排）。
config/atomic.php 中配置各原子服务基址（Docker 内为 [http://metadata-nginx](http://metadata-nginx) 等）。
健康检查：role: orchestration。
4. Nacos 与心跳
docker/php/entrypoint-microservice.sh：启动时 nacos:register，后台每 5 秒 nacos:heartbeat。
注册到 Nacos 的 IP/端口 为 对外 HTTP（NACOS_SERVICE_IP=*-nginx，NACOS_SERVICE_PORT=80），与发现侧一致。
5. 健康检查模板
docker/healthcheck-template.compose.yml：说明片段；实际已写在各 -nginx 的 healthcheck（wget /health）。
6. 平台网关 backend
新增 config/atomic.php，环境变量 ATOMIC_MODE：local 用进程内 App\LowCode，remote 用 HTTP 转发到各原子服务。
新增 OrchestrationProxyController：POST /api/v1/orchestrate/demo-order 在 remote 时转发到 orchestration-service，local 时在进程内串联四个领域服务。
docker-compose.yml 中 php（平台） 已注入 ATOMIC_MODE 与各 ATOMIC__URL，可与根目录 .env 对齐。
7. 文档
services/README.md：分层与端口。
services/REPO_TEMPLATE.md：拆成独立仓库时的清单。
根目录 README.md 已更新为微服务架构说明。
首次启动微服务：在每个 services/*-service 与 backend 中执行 copy .env.example .env 与 php artisan key:generate（建议在对应容器内执行）。将 ATOMIC_MODE=remote 写入 backend/.env（或根 .env）即可让网关走远程原子服务与编排服务。

---

下面是一份面向 **CentOS Stream** 服务器、与当前仓库（Docker Compose 一键拉起 Nginx、PHP 8.2、MySQL、MongoDB、MQTT、Nacos、平台 + 原子/编排微服务）对齐的 **环境安装与启动操作说明**。命令以 **bash** 为准（不要用 Windows 的 `copy`）。

---

## 一、前置条件

- 系统：**CentOS Stream 9**（或 8/10，步骤类似；包名可能略有差异）。
- 权限：具备 `sudo` 或使用 root。
- 硬件：建议内存 **≥ 8GB**（同时跑 MySQL、MongoDB、Nacos、多组 Nginx/PHP 时更稳）。
- 网络：可访问 Docker Hub（ping registry-1.docker.io或curl -v [https://registry-1.docker.io/v2/）](https://registry-1.docker.io/v2/）) 或已配置镜像加速。

---

## 二、安装 Docker 与 Compose

### 1. 系统更新与基础工具

```bash
sudo dnf -y update
sudo dnf -y install git curl ca-certificates
```

### 2. 安装 Docker Engine（官方仓库方式，Stream 9 常用）

```bash
sudo dnf -y install dnf-plugins-core
sudo dnf config-manager --add-repo https://download.docker.com/linux/centos/docker-ce.repo
sudo dnf -y install docker-ce docker-ce-cli containerd.io docker-buildx-plugin docker-compose-plugin
```

### 3. 启动并设置开机自启

```bash
sudo systemctl enable --now docker
sudo docker run --rm hello-world
```

确认 `docker compose version` 可用（Compose V2 插件）。

### 4. 非 root 使用 Docker（可选）

```bash
sudo usermod -aG docker "$USER"
# 重新登录会话后生效
```

---

## 三、防火墙与安全

项目会映射端口，例如：**8080**（平台）、**3306**（MySQL）、**27017**（MongoDB）、**8848**（Nacos）、**1883/9001**（MQTT）、**9101–9104、9106–9111**（各微服务 Nginx，含 **oss-service 9109**、**edition-service 9111**）。若启用 **firewalld**，按需开放（生产应配合内网/安全组，勿对公网全开数据库）。

```bash
sudo firewall-cmd --permanent --add-port=8080/tcp
sudo firewall-cmd --permanent --add-port=8848/tcp
sudo firewall-cmd --permanent --add-port=9101-9111/tcp
# 若需外网调试 MySQL/Mongo（不推荐生产）
# sudo firewall-cmd --permanent --add-port=3306/tcp
# sudo firewall-cmd --permanent --add-port=27017/tcp
sudo firewall-cmd --reload
```

**SELinux**：Docker 挂载卷在部分环境下可能需调整策略；若遇权限/挂载问题，可查阅当前策略或临时用 `setenforce 0` 排查（生产应改为正确标签策略，而非长期关闭）。

---

## 四、获取项目代码

```bash
sudo mkdir -p /opt/newcube
sudo chown "$USER:$USER" /opt/newcube
cd /opt/newcube
# 将仓库放到此目录，例如 git clone 或上传解压，保证存在 docker-compose.yml 与 backend/、services/ 等
```

---

## 五、环境变量与 APP_KEY（Linux）

### 1. 根目录（可选，用于 `ATOMIC_MODE` 等）

若使用根目录 `.env.example`：

```bash
cd /opt/newcube
cp -n .env.example .env
# 按需编辑：ATOMIC_MODE=local 或 remote 等
```

### 2. 平台 `backend`

```bash
cd /opt/newcube/backend
cp -n .env.example .env
```

生成密钥可在 **宿主机**（需 PHP ≥ 8.2 + Composer）或 **进入容器后**执行（推荐容器内，避免宿主机 PHP 版本过旧）：

```bash
# 先启动 compose 后再执行（见下一节）
docker compose exec php php artisan key:generate
```

### 3. 各微服务 `services/*-service`

对每个服务目录同样：

```bash
for d in metadata-service forms-service workflow-service rules-service users-service company-service orders-service oss-service edition-service orchestration-service; do
  cp -n "/opt/newcube/services/$d/.env.example" "/opt/newcube/services/$d/.env"
done
docker compose exec metadata-php php artisan key:generate
# … 或对每个 *-php 容器执行 key:generate（容器名见 docker-compose.yml，如 newcube-metadata-php）
```

实际容器名以 `docker compose ps` 为准；也可在对应 `*-php` 容器内 `cd /var/www/html && php artisan key:generate`。

---

## 六、构建并启动全部服务

```bash
cd /opt/newcube
docker compose up -d --build
```

等待 **MySQL healthy**、Nacos、各服务就绪（首次拉镜像较慢）。

---

## 七、平台依赖与数据库迁移

```bash
cd /opt/newcube
docker compose exec php composer install --no-interaction
docker compose exec php php artisan migrate --force
```

`backend/.env` 需与 Compose 中 MySQL/MongoDB 等一致（示例里常见为 `DB_HOST=mysql`、`MONGODB_DSN` 指向 `mongodb` 服务等），具体以 `backend/.env.example` 为准。

---

## 八、运行模式说明

- `**ATOMIC_MODE=local**`（默认）：平台 `php` 容器内直接跑 `App\LowCode\*`，不强制依赖 9101–9111 微服务。
- `**ATOMIC_MODE=remote**`：平台通过 HTTP 调用原子服务与编排服务；可在 `**backend/.env**` 或 **根目录 `.env`** 设置，且 `docker-compose.yml` 已向 `php` 容器传入相关环境变量（含 `**ATOMIC_OSS_URL`** → `http://oss-nginx`）。

修改后建议：

```bash
docker compose exec php php artisan config:clear
# 必要时重启：docker compose restart php
```

---

## 九、验证访问

在服务器本机或内网客户端（将 `服务器IP` 替换为实际地址）：


| 说明        | URL                                                                                       |
| --------- | ----------------------------------------------------------------------------------------- |
| 平台网关      | `http://服务器IP:8080`                                                                       |
| 健康检查      | `http://服务器IP:8080/up`                                                                    |
| 平台信息      | `GET http://服务器IP:8080/api/v1/platform/health`                                            |
| Nacos 控制台 | `http://服务器IP:8848/nacos`                                                                 |
| 原子/编排直连   | `http://服务器IP:9101` … `9111`（`/health`；**9109** 为 oss-service，**9111** 为 edition-service） |


---

## 十、常见问题

1. **端口被占用**：`ss -tlnp | grep -E '8080|8848|9101'` 等，修改 `docker-compose.yml` 映射或停掉冲突服务。
2. **磁盘与日志**：长期运行注意 `docker system df`、卷与日志轮转。
3. **生产环境**：修改默认数据库密码、MQTT/Nacos 认证、限制暴露端口、HTTPS 反向代理（可在宿主机再加一层 Nginx）。
4. 

---

