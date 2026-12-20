# oss-service

Newcube **统一文件**原子微服务（Laravel 11）：上传、双模式存储（`local` / `object`）、详情、临时链接、软删除、恢复、物理删除、回收站列表；缩略图接口为占位（后续异步任务）。

- 仓库总览与端口：**[../../README.md](../../README.md)**、**[../README.md](../README.md)**
- 实施说明：**[../../docs/oss-service-implementation.md](../../docs/oss-service-implementation.md)**
- 网关转发：`backend` 的 `ATOMIC_OSS_URL`（`remote` 模式）→ 本服务 `oss-nginx`（默认宿主机 **9109**）

## API（前缀 `/api`）

| 方法 | 路径 | 说明 |
|------|------|------|
| POST | `/v1/oss/files` | 上传（multipart，`enterprise_id` 必填） |
| GET | `/v1/oss/files/{id}` | 详情 |
| POST | `/v1/oss/files/{id}/temporary-url` | 临时链接（JSON 可选 `ttl_seconds`） |
| DELETE | `/v1/oss/files/{id}` | 软删除（进回收站） |
| POST | `/v1/oss/files/{id}/restore` | 恢复 |
| POST | `/v1/oss/files/{id}/purge` | 物理删除 |
| GET | `/v1/oss/recycle-bin` | 回收站（`enterprise_id` 查询参数） |
| POST | `/v1/oss/files/{id}/thumbnails` | 触发缩略图（占位，202） |

健康检查：`GET /health`。

## 环境变量（摘要）

- `DB_*`：元数据表 `oss_files` / `oss_file_variants` 所在库（生产建议与平台主库一致）
- `OSS_DEFAULT_DRIVER`：`local` 或 `object`
- `OSS_LOCAL_DISK` / `OSS_OBJECT_DISK`：对应 `config/filesystems.php` 磁盘名
- `DB_CHARSET` / `DB_COLLATION`：MySQL 5.7 建议使用 `utf8mb4` + `utf8mb4_unicode_ci`（勿用仅 MySQL 8 支持的排序规则）

详见 `.env.example`。

## Docker Compose

默认服务名：`oss-php`、`oss-nginx`，对外端口 **9109**（见根目录 `docker-compose.yml`）。

## 本地运行

```bash
cp .env.example .env
php artisan key:generate
php artisan migrate
```

（按需）`php artisan storage:link`，以便 `public` 磁盘 URL 可访问。
