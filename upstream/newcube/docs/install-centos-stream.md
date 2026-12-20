# CentOS Stream 环境安装与启动说明

本文说明在 **CentOS Stream** 服务器上部署本仓库（Docker Compose：Nginx `1.27-alpine`、PHP 8.2、MySQL 8.4、MongoDB 7.0、MQTT、Nacos、平台网关及原子/编排微服务）的步骤。

## 快速导航

> **使用宝塔面板部署**（非 Docker）请直接阅读 [install-baota.md](install-baota.md)。

- [一、前置条件](#一前置条件)
- [二、安装 Docker 与 Compose](#二安装-docker-与-compose)
- [三、可选：宿主机安装 PHP 8.2（用于本地执行 artisan/composer）](#三可选宿主机安装-php-82用于本地执行-artisancomposer)
- [四、可选：宿主机安装 Node.js 24.2 与 npm install](#四可选宿主机安装-nodejs-242-与-npm-install)
- [五、防火墙与安全](#五防火墙与安全)
- [六、获取项目代码](#六获取项目代码)
- [七、环境变量与 APP_KEY](#七环境变量与-app_key)
- [八、构建并启动全部服务](#八构建并启动全部服务)
- [九、平台依赖与数据库迁移](#九平台依赖与数据库迁移)
- [十、运行模式（ATOMIC_MODE）](#十运行模式atomic_mode)
- [十一、验证访问](#十一验证访问)
- [十二、常见问题](#十二常见问题)
- [十三、相关文档](#十三相关文档)

## 一、前置条件

- **系统**：CentOS Stream 9（或 8/10，包名可能略有差异）。
- **权限**：具备 `sudo` 或使用 root。
- **资源**：建议内存 **≥ 8GB**（同时运行 MySQL、MongoDB、Nacos、多组 Nginx/PHP 时更稳）。
- **网络**：可访问 Docker Hub，或已配置镜像加速。

## 二、安装 Docker 与 Compose

### 1. 系统更新与基础工具

```bash
sudo dnf -y update
sudo dnf -y install git curl ca-certificates
```

### 2. 安装 Docker Engine（官方仓库，Stream 9 常用）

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

确认 Compose V2 可用：

```bash
docker compose version
```

### 4. 非 root 使用 Docker（可选）

```bash
sudo usermod -aG docker "$USER"
```

重新登录会话后，`docker` 命令可免 `sudo`。

## 三、可选：宿主机安装 PHP 8.2（用于本地执行 artisan/composer）

项目主要通过 Docker 运行，通常不要求宿主机安装 PHP。若你希望在宿主机直接执行 `php artisan`、`composer`，可按下列步骤安装 PHP 8.2。

### 1. 启用 EPEL 与 Remi 源

```bash
sudo dnf -y install epel-release
sudo dnf -y install https://rpms.remirepo.net/enterprise/remi-release-9.rpm
sudo dnf -y install dnf-utils
sudo dnf module reset php -y
sudo dnf module enable php:remi-8.2 -y
```

### 2. 安装 PHP 8.2 与常用扩展

```bash
sudo dnf -y install php php-cli php-fpm php-mbstring php-xml php-json php-pdo php-mysqlnd php-zip php-bcmath php-gd php-opcache php-pecl-zip php-intl php-curl
```

如需与项目中的 MongoDB 用法一致，再安装扩展：

```bash
sudo dnf -y install php-pecl-mongodb
```

### 3. 验证版本

```bash
php -v
php -m | grep -E 'mongodb|pdo_mysql|bcmath|zip'
```

### 4. 安装 Composer

```bash
php -r "copy('https://getcomposer.org/installer', 'composer-setup.php');"
php composer-setup.php
sudo mv composer.phar /usr/local/bin/composer
rm -f composer-setup.php
composer --version
```

> 若仅使用 Docker，依然建议优先在容器中执行 `composer install` 与 `php artisan`，可避免宿主机与容器版本差异。

## 四、可选：宿主机安装 Node.js 24.2 与 npm install

若你需要在宿主机执行前端构建或 Node 脚本，可安装 Node.js 24.2（含 npm）。

### 1. 安装 nvm 并加载环境

```bash
curl -fsSL https://raw.githubusercontent.com/nvm-sh/nvm/v0.40.3/install.sh | bash
export NVM_DIR="$HOME/.nvm"
[ -s "$NVM_DIR/nvm.sh" ] && \. "$NVM_DIR/nvm.sh"
```

建议将以下内容写入 `~/.bashrc`（安装脚本通常会自动追加）：

```bash
export NVM_DIR="$HOME/.nvm"
[ -s "$NVM_DIR/nvm.sh" ] && \. "$NVM_DIR/nvm.sh"
```

### 2. 安装并启用 Node.js 24.2.0

```bash
nvm install 24.2.0
nvm alias default 24.2.0
nvm use 24.2.0
```

### 3. 验证版本

```bash
node -v
npm -v
```

期望 `node -v` 输出 `v24.2.0`。

### 4. 安装项目 npm 依赖

```bash
cd /opt/newcube/backend
npm install

cd /opt/newcube
for d in metadata-service forms-service workflow-service rules-service users-service company-service orders-service oss-service datafactory-service edition-service orchestration-service; do
  if [ -f "services/$d/package.json" ]; then
    (cd "services/$d" && npm install)
  fi
done
```

> 生产环境建议使用 `npm ci`（在存在 `package-lock.json` 时）以确保依赖可重复安装。

## 五、防火墙与安全

项目会映射端口，例如：

| 端口 | 用途 |
|------|------|
| 8080 | 平台网关 |
| 3306 | MySQL |
| 27017 | MongoDB 7.0 |
| 8848 | Nacos |
| 1883 / 9001 | MQTT |
| 9101–9111 | 原子/编排微服务 HTTP（含 **oss-service 9109**、**edition-service 9111**） |

若启用 **firewalld**，按需开放（**生产环境**应配合内网/安全组，避免将数据库端口暴露到公网）：

```bash
sudo firewall-cmd --permanent --add-port=8080/tcp
sudo firewall-cmd --permanent --add-port=8848/tcp
sudo firewall-cmd --permanent --add-port=9101-9111/tcp
sudo firewall-cmd --reload
```

**SELinux**：Docker 挂载卷在部分环境下可能触发权限问题。若遇异常，先查审计日志与上下文；生产环境应使用正确的卷标签策略，不建议长期 `setenforce 0`。

## 六、获取项目代码

```bash
sudo mkdir -p /opt/newcube
sudo chown "$USER:$USER" /opt/newcube
cd /opt/newcube
```

将本仓库同步到该目录（`git clone`、上传压缩包解压等），确保存在 `docker-compose.yml`、`backend/`、`services/`、`docker/` 等。

## 七、环境变量与 APP_KEY

命令以 **Linux bash** 为准（勿使用 Windows 的 `copy`）。

### 1. 根目录（可选）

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

`APP_KEY` 建议在 **PHP 容器内** 生成（避免宿主机 PHP 版本过低）：

```bash
# 需先完成下一节「启动服务」后再执行
docker compose exec php php artisan key:generate
```

### 3. 各微服务 `services/*-service`

```bash
cd /opt/newcube
for d in metadata-service forms-service workflow-service rules-service users-service company-service orders-service oss-service datafactory-service edition-service orchestration-service; do
  cp -n "services/$d/.env.example" "services/$d/.env"
done
```

在各 `*-php` 容器内执行（容器名以 `docker compose ps` 为准，例如 `newcube-metadata-php`）：

```bash
docker compose exec metadata-php php artisan key:generate
docker compose exec forms-php php artisan key:generate
docker compose exec workflow-php php artisan key:generate
docker compose exec rules-php php artisan key:generate
docker compose exec users-php php artisan key:generate
docker compose exec orchestration-php php artisan key:generate
```

或进入容器后在 `/var/www/html` 下执行 `php artisan key:generate`。

## 八、构建并启动全部服务

```bash
cd /opt/newcube
docker compose up -d --build
```

首次会拉取镜像，耗时较长。等待 **MySQL** 健康检查通过、**Nacos** 与各服务就绪。

## 九、平台依赖与数据库迁移

```bash
cd /opt/newcube
docker compose exec php composer install --no-interaction
docker compose exec php php artisan migrate --force
```

请确认 `backend/.env` 中 `DB_HOST`、`MONGODB_DSN` 等与 `docker-compose.yml` 内服务名一致（示例中多为 `mysql`、`mongodb` 等），具体以 `backend/.env.example` 为准。

## 十、运行模式（ATOMIC_MODE）

| 值 | 说明 |
|----|------|
| `local`（默认） | 平台进程内使用 `App\LowCode\*`，不强制依赖 9101–9111 微服务。 |
| `remote` | 平台通过 HTTP 调用各原子服务与编排服务。 |

在 **`backend/.env`** 或 **项目根目录 `.env`** 中设置 `ATOMIC_MODE=remote`；`docker-compose.yml` 已向 `php` 容器传入 `ATOMIC_*_URL` 等变量。

修改后可在容器内执行：

```bash
docker compose exec php php artisan config:clear
docker compose restart php
```

## 十一、验证访问

将 `服务器IP` 替换为实际地址（本机可用 `127.0.0.1` 或 `localhost`）。

| 说明 | URL |
|------|-----|
| 平台网关 | `http://服务器IP:8080` |
| Laravel 健康检查 | `http://服务器IP:8080/up` |
| 平台信息 | `GET http://服务器IP:8080/api/v1/platform/health`（含 `atomic_mode`） |
| 编排示例 | `POST http://服务器IP:8080/api/v1/orchestrate/demo-order` |
| Nacos 控制台 | `http://服务器IP:8848/nacos` |
| 原子/编排服务 | `http://服务器IP:9101` … `9111`（如 `GET /health`；**9109** 为 oss-service，**9111** 为 edition-service） |

## 十二、常见问题

1. **端口冲突**：使用 `ss -tlnp | grep -E '8080|8848|9101'` 等检查；可修改 `docker-compose.yml` 中的端口映射。
2. **磁盘与日志**：长期运行注意 `docker system df`、卷空间与日志轮转。
3. **生产环境**：修改默认数据库与中间件密码、为 MQTT/Nacos 启用认证、限制防火墙仅开放必要端口、在宿主机或前置机配置 HTTPS 反向代理。

## 十三、相关文档

- 项目总览：`README.md`
- **宝塔面板** 全栈安装与部署：`install-baota.md`
- 微服务目录与端口：`services/README.md`
- 独立仓库拆分：`services/REPO_TEMPLATE.md`
