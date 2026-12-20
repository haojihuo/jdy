# 拆为独立 Git 仓库时的检查清单

1. **复制目录**：将某一 `*-service` 目录作为新仓库根目录（不要带上其他服务代码）。
2. **Composer 私有包**：将 `packages/nacos-laravel-support` 作为 Git 子模块置于 `packages/nacos-laravel-support`，或发布到私有 Satis/Packagist，在 `composer.json` 的 `repositories` 中指向。
3. **环境变量**：保留 `.env.example` 中的 `NACOS_*`、`SERVICE_*`；编排服务额外保留 `ATOMIC_*_URL` 指向各原子服务的 **HTTP 根地址**（含协议与端口）。平台网关还需 `ATOMIC_OSS_URL` 指向 **oss-service**（统一文件）。
4. **健康检查**：对外暴露的 HTTP 由 Nginx 提供，探活使用 `GET /health`；Docker 模板见 `../docker/healthcheck-template.compose.yml`。
5. **CI**：在流水线中执行 `composer install`、`php artisan key:generate`、`php artisan config:cache`（按需），镜像构建沿用 `../docker/php/Dockerfile` 与 `entrypoint-microservice.sh`。
