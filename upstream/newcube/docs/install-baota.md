# 宝塔面板部署：运行环境与启动流程

本文说明在 **宝塔 Linux 面板**（下称「宝塔」）下，为本项目安装 **Nginx、PHP、MySQL、MongoDB、MQTT、Nacos** 等与 Docker Compose 方案一致的全套运行环境，并完成 **平台网关（backend）** 与 **原子/编排微服务** 的部署与联调要点。

> 若你更倾向 **Docker Compose 一键编排**，见 [install-centos-stream.md](install-centos-stream.md) 与仓库根目录 `README.md`。

## 快速导航

- [一、组件与端口对照](#一组件与端口对照)
- [二、前置条件](#二前置条件)
- [三、安装宝塔面板](#三安装宝塔面板)
- [四、安装运行环境（推荐顺序）](#四安装运行环境推荐顺序)
- [五、获取代码与目录权限](#五获取代码与目录权限)
- [六、数据库与中间件初始化](#六数据库与中间件初始化)
- [七、创建网站与 Nginx](#七创建网站与-nginx)
- [八、PHP 与 Composer](#八php-与-composer)
- [九、环境变量与 Laravel](#九环境变量与-laravel)
- [十、迁移与静态资源](#十迁移与静态资源)
- [十一、Nacos 注册与心跳（微服务）](#十一nacos-注册与心跳微服务)
- [十二、运行模式 ATOMIC_MODE](#十二运行模式-atomic_mode)
- [十三、防火墙与安全](#十三防火墙与安全)
- [十四、健康检测与自愈](#十四健康检测与自愈)
- [十五、验证与常见问题](#十五验证与常见问题)

---

## 一、组件与端口对照

与 `docker-compose.yml` 中的服务对应关系如下（宝塔下端口可按实际站点调整）。

| 组件 | 说明 | 默认端口（参考） |
|------|------|------------------|
| Nginx | 建议 1.27（与 `nginx:1.27-alpine` 一致） | 80 / 443 |
| PHP-FPM | 建议 **PHP 8.2**（与 `docker/php/Dockerfile` 一致） | 9000（内部） |
| MySQL | 建议 **8.0**（与 Laravel 兼容；若面板提供 8.4 亦可） | 3306 |
| MongoDB 7.0 | 文档库 | 27017 |
| MQTT | Eclipse Mosquitto | 1883（可选 WebSocket 9001） |
| Nacos | 配置中心 / 服务发现 | 8848 |
| 平台网关 | `backend` | 例如站点端口 **8080** 或 80 |
| 原子/编排 | `metadata` … `orchestration`（含 **oss-service**、**edition-service**） | **9101–9111**（与 Compose 一致便于联调；**9109** 为 OSS，**9111** 为 edition-service） |

---

## 二、前置条件

- **系统**：常见为 **CentOS 7+、Debian、Ubuntu**（以宝塔官方支持为准）。
- **权限**：root 或具备 sudo；宝塔安装后使用面板管理。
- **资源**：建议内存 **≥ 8GB**（同时运行 MySQL、MongoDB、Nacos、多组 PHP-FPM 时更稳）。
- **网络**：可访问 Composer、PECL、Docker 镜像源（若用 Docker 跑 Nacos）。

---

## 三、安装宝塔面板

1. 打开 [宝塔官网](https://www.bt.cn/) 获取 **Linux 面板** 一键安装命令（随版本更新，请以官网为准）。
2. 安装完成后记录面板地址、用户名与密码，登录 **软件商店**，准备安装下列软件。

---

## 四、安装运行环境（推荐顺序）

按下面顺序安装，可避免依赖未就绪导致的反复配置。

### 4.1 Nginx

- **软件商店** → 安装 **Nginx**（建议 1.27，选稳定版即可）。
- 安装完成后可在 **首页** 设置 **开机自启**。

### 4.2 MySQL

- **软件商店** → 安装 **MySQL**（优先 **8.0**）。
- 在面板 **数据库** 中记录 **root 密码**（或新建专用库与账号）。
- 稍后创建数据库名（如 `newcube`）、用户与授权（本地 `127.0.0.1` 或 `%` 按安全策略选择）。

### 4.3 PHP 8.2

- **软件商店** → 安装 **PHP 8.2**（若无 8.2，可安装 **8.2+**，需自行验证扩展兼容性）。
- 进入 **PHP** → **安装扩展**，至少启用与项目相关的扩展（与 Docker 镜像对齐）：

  - **pdo_mysql**（或 mysqli）
  - **fileinfo**
  - **opcache**
  - **zip**
  - **bcmath**
  - **curl**
  - **intl**（若 Composer 提示缺少）
  - **mongodb**（通常通过 **PECL** 安装 `mongodb`，在面板「PHP → 安装扩展 → mongodb」或命令行 `pecl install mongodb`）

- 调整 **php.ini**（在面板 PHP 设置中）：`upload_max_filesize`、`post_max_size` 可按需 ≥ 32M（与 Nginx `client_max_body_size` 一致）。

### 4.4 Composer

任选一种方式：

- 在服务器 SSH 中按 [Composer 官方文档](https://getcomposer.org/download/) 安装到 `/usr/local/bin/composer`；
- 或在项目目录使用 **php 直接执行** `php composer.phar`。

后续在 `backend` 与各 `services/*-service` 目录执行 `composer install`。

### 4.5 MongoDB

- 建议使用 **MongoDB 7.0**（与 Docker Compose：`mongo:7.0` 一致）。
- **软件商店** 若提供 **MongoDB**，直接安装并设置 root 账号密码；
- 若未提供，可使用 **MongoDB 官方文档** 在对应系统上安装，或 **Docker 单容器** 仅运行 MongoDB（与面板 MySQL 并存时注意端口 **27017** 不冲突）。

创建数据库（如 `newcube`），连接串格式见下文 `MONGODB_DSN`。

### 4.6 MQTT（Mosquitto）

宝塔默认不提供 Mosquitto，常用做法：

**CentOS / RHEL 系示例：**

```bash
sudo yum install -y epel-release
sudo yum install -y mosquitto
sudo systemctl enable --now mosquitto
```

**Debian / Ubuntu 示例：**

```bash
sudo apt-get update
sudo apt-get install -y mosquitto mosquitto-clients
sudo systemctl enable --now mosquitto
```

生产环境请修改 `/etc/mosquitto/mosquitto.conf`：关闭匿名、配置 TLS 等（开发可参考仓库 `docker/mosquitto/mosquitto.conf`）。

### 4.7 Nacos

Nacos 依赖 **Java**，在纯宝塔 LNMP 上最省事的方式是 **单独用 Docker 跑 Nacos 单机**（不跑整套 Compose）：

```bash
# 需已安装 Docker（可用宝塔「Docker」应用或系统自行安装）
docker run -d --name newcube-nacos --restart=unless-stopped \
  -p 8848:8848 -p 9848:9848 -p 9849:9849 \
  -e MODE=standalone -e JVM_XMS=256m -e JVM_XMX=512m \
  nacos/nacos-server:v2.3.2
```

若不能安装 Docker，可在服务器上安装 **JDK 8+**，从 [Nacos 发布页](https://github.com/alibaba/nacos/releases) 下载并单机启动（见官方文档）。

---

## 五、获取代码与目录权限

将仓库放到网站根目录，例如：

```bash
/www/wwwroot/newcube
```

目录应包含 `backend/`、`services/`、`docker/` 等。

设置运行用户（宝塔通常为 `www`）与 Laravel 可写目录：

```bash
cd /www/wwwroot/newcube
sudo chown -R www:www backend storage services 2>/dev/null || true
sudo find backend/storage backend/bootstrap/cache -type d -exec chmod 775 {} \;
sudo find backend/storage backend/bootstrap/cache -type f -exec chmod 664 {} \;
```

对每个微服务目录若存在 `storage/`、`bootstrap/cache/`，同样保证 **www** 可写。

---


## 六、数据库与中间件初始化

1. **MySQL**：在面板 **数据库** 中创建库 `newcube`（名称可自定，与 `.env` 一致），创建用户并授权 **仅本机访问**（若 PHP 与 MySQL 同机，主机填 `127.0.0.1` 或 `localhost`）。
2. **MongoDB**：创建库 `newcube`，用户与 `MONGODB_DSN` 中密码一致。

---

## 七、创建网站与 Nginx

### 7.1 平台网关（backend）

1. **网站** → **添加站点**，域名填实际域名或 IP，根目录指向：

   ```text
   /www/wwwroot/newcube/backend/public
   ```

2. **PHP 版本** 选 **8.2**（或已安装的兼容版本）。
3. **伪静态**：选择 **laravel**（若列表中有），或手动保证：

   ```nginx
   location / {
       try_files $uri $uri/ /index.php?$query_string;
   }
   ```

4. 若需 **非 80 端口**（例如 8080）：在站点 **配置文件** 中增加 `listen 8080;`（或于「网站 → 设置 → 域名管理」添加端口），并放行防火墙。

### 7.2 原子与编排微服务（十个原子服务 + 编排）

每个服务为独立 Laravel 应用，需 **独立站点** 或 **同一 Nginx 多个 server 监听不同端口**：

| 服务目录 | 建议端口 | 文档根 |
|----------|----------|--------|
| `services/metadata-service` | 9101 | `.../metadata-service/public` |
| `services/forms-service` | 9102 | `.../forms-service/public` |
| `services/workflow-service` | 9103 | `.../workflow-service/public` |
| `services/rules-service` | 9104 | `.../rules-service/public` |
| `services/users-service` | 9106 | `.../users-service/public` |
| `services/company-service` | 9107 | `.../company-service/public` |
| `services/orders-service` | 9108 | `.../orders-service/public` |
| `services/oss-service` | 9109 | `.../oss-service/public` |
| `services/datafactory-service` | 9110 | `.../datafactory-service/public` |
| `services/edition-service` | 9111 | `.../edition-service/public` |
| `services/orchestration-service` | 9105 | `.../orchestration-service/public` |

在宝塔中为每个目录 **添加站点**（可用二级域名或 `IP:端口`），**根目录** 指向对应 **`public`**，PHP 选同一版本，伪静态同样使用 **laravel**。

**Nginx 与 PHP-FPM**：宝塔会为每站点生成配置；确保 `fastcgi_pass` 指向当前 PHP 版本的 sock（面板默认即可）。

---

## 八、PHP 与 Composer

在 **SSH** 中（以 `www` 用户或 `sudo -u www` 执行更安全，视面板策略而定）：

```bash
cd /www/wwwroot/newcube/backend
composer install --no-dev --optimize-autoloader
```

对每个微服务：

```bash
for d in metadata-service forms-service workflow-service rules-service users-service company-service orders-service oss-service datafactory-service edition-service orchestration-service; do
  (cd "/www/wwwroot/newcube/services/$d" && composer install --no-dev --optimize-autoloader)
done
```

若前端资源需构建（存在 `package.json` 时），参考 [install-centos-stream.md](install-centos-stream.md) 第四节安装 Node 后，在各目录执行 `npm ci` 或 `npm install` 与构建命令。

---

## 九、环境变量与 Laravel

### 9.1 平台 `backend/.env`

从 `backend/.env.example` 复制：

```bash
cd /www/wwwroot/newcube/backend
cp -n .env.example .env
php artisan key:generate
```

按宝塔实际地址修改（示例：MySQL、Mongo、Nacos、MQTT 均在本机）：

- `APP_URL`：平台对外访问地址，如 `http://你的域名:8080`。
- `DB_HOST=127.0.0.1`，`DB_DATABASE`、`DB_USERNAME`、`DB_PASSWORD` 与面板创建的一致。
- `MONGODB_DSN`：例如  
  `mongodb://用户名:密码@127.0.0.1:27017/newcube?authSource=admin`
- `NACOS_SERVER_ADDR=http://127.0.0.1:8848`
- `MQTT_HOST=127.0.0.1`，`MQTT_PORT=1883`

### 9.2 各微服务 `services/*/.env`

每个服务目录：

```bash
cp -n .env.example .env
php artisan key:generate
```

关键项：

- `NACOS_SERVER_ADDR=http://127.0.0.1:8848`
- `NACOS_SERVICE_IP`：填 **外网或内网可访问的本机 IP**（或域名），供其它机器发现；**同机** 时可填 `127.0.0.1`。
- `NACOS_SERVICE_PORT`：填 **Nginx 对外提供该微服务的端口**（如 **9101** … **9111**），与 Docker 中「通过 nginx 暴露的 HTTP 端口」含义一致。
- `APP_URL`：如 `http://127.0.0.1:9101`（与对应站点一致）。

微服务默认 `DB_CONNECTION=sqlite`，数据在本地 `database/database.sqlite`；确保 `www` 对该文件所在目录可写。

---

## 十、迁移与静态资源

```bash
cd /www/wwwroot/newcube/backend
php artisan migrate --force
php artisan config:cache
php artisan route:cache

# 需落库的微服务（users / company / orders / oss），建议同样执行迁移
for d in users-service company-service orders-service oss-service; do
  (cd "/www/wwwroot/newcube/services/$d" && php artisan migrate --force)
done
```

（按需）`php artisan storage:link`。

---

## 十一、Nacos 注册与心跳（微服务）

Docker 中通过 `docker/php/entrypoint-microservice.sh` 在 **php-fpm 启动前** 执行 `nacos:register` 并后台循环 `nacos:heartbeat`。

在宝塔中 **php-fpm 由面板托管**，不会执行该脚本，需要自行保证：

1. 部署后对 **每个** `services/*-service`（含 `metadata-service`、`oss-service` 等）执行一次注册（可手动或开机脚本），示例：

   ```bash
   cd /www/wwwroot/newcube/services/metadata-service
   sudo -u www php artisan nacos:register
   ```

   ```bash
   cd /www/wwwroot/newcube/services/oss-service
   sudo -u www php artisan nacos:register
   ```

2. **心跳**：使用 **Supervisor**（宝塔 **软件商店** 可安装 **Supervisor 管理器**）为每个服务增加守护进程，例如循环执行心跳（间隔与 Compose 中 5 秒类似）：

   ```bash
   while true; do php artisan nacos:heartbeat; sleep 5; done
   ```

   工作目录（`directory`）设为对应 `services/*-service`，运行用户 **www**，`autostart=true`。

---

## 十二、运行模式 ATOMIC_MODE

- **`ATOMIC_MODE=local`**（默认）：平台不依赖 9101–9111，适合仅部署 **backend** 验证。
- **`ATOMIC_MODE=remote`**：平台通过 HTTP 调用各原子服务与编排服务，需在 `backend/.env` 中配置：

```env
ATOMIC_MODE=remote
ATOMIC_METADATA_URL=http://127.0.0.1:9101
ATOMIC_FORMS_URL=http://127.0.0.1:9102
ATOMIC_WORKFLOW_URL=http://127.0.0.1:9103
ATOMIC_RULES_URL=http://127.0.0.1:9104
ATOMIC_USERS_URL=http://127.0.0.1:9106
ATOMIC_COMPANY_URL=http://127.0.0.1:9107
ATOMIC_ORDERS_URL=http://127.0.0.1:9108
ATOMIC_OSS_URL=http://127.0.0.1:9109
ATOMIC_DATAFACTORY_URL=http://127.0.0.1:9110
# ATOMIC_EDITION_URL=http://127.0.0.1:9111
ATOMIC_ORCHESTRATION_URL=http://127.0.0.1:9105
```

域名或 HTTPS 时改为实际地址。修改后执行：

```bash
php artisan config:clear
```

---

## 十三、防火墙与安全

- 在宝塔 **安全** 中放行 **HTTP/HTTPS**、**8080**（若使用）、**9101–9111**、**8848**（Nacos）、按需 **1883**（MQTT）。
- **不要将 MySQL、MongoDB 端口对公网开放**，仅内网或本机。
- 生产环境修改所有默认密码，MQTT、Nacos 按官方说明开启认证。

---

## 十四、健康检测与自愈

在站点与端口配置完成后，可使用仓库内脚本做 **HTTP 存活探测与失败重启**（详见）：

- [deploy/baota/README.md](../deploy/baota/README.md)

---

## 十五、验证与常见问题

### 验证 URL

| 说明 | 地址 |
|------|------|
| 平台 Laravel | `http://你的站点/up` |
| 平台聚合健康 | `GET http://你的站点/api/v1/platform/health` |
| 各微服务 | `http://IP:9101/health` … `9111/health`（**9109** 为 oss-service，**9111** 为 edition-service） |
| Nacos 控制台 | `http://IP:8848/nacos` |

### 常见问题

1. **500 / storage 不可写**：检查 `backend/storage`、`bootstrap/cache` 属主与权限。
2. **MongoDB 扩展未加载**：`php -m | grep mongodb`，在面板中安装 PECL mongodb 并重载 PHP。
3. **Nacos 注册不上**：检查 `8848` 连通、`NACOS_SERVICE_IP` / `PORT` 是否可被调用方访问。
4. **remote 模式超时**：确认防火墙与 `ATOMIC_*_URL` 使用 **127.0.0.1** 或正确内网 IP。

更多开发与 Docker 侧说明见根目录 `README.md` 与 `services/README.md`。
