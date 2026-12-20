# oss-service 双模式存储实施说明

相关文档：**[仓库根 README](../README.md)**（架构与端口）、**[services/README.md](../services/README.md)**（微服务列表）、**[gateway-route-map.md](gateway-route-map.md)**（网关 `oss` 域）、**[openapi-service-inventory.md](openapi-service-inventory.md)**（契约纳管）、**[services/oss-service/README.md](../services/oss-service/README.md)**（本服务 API 速查）。

## 已实现范围

- 新增 `services/oss-service`（Laravel 11）基础骨架。
- 新增统一接口：
  - `POST /api/v1/oss/files`
  - `GET /api/v1/oss/files/{id}`
  - `POST /api/v1/oss/files/{id}/temporary-url`
  - `DELETE /api/v1/oss/files/{id}`
  - `POST /api/v1/oss/files/{id}/restore`
  - `POST /api/v1/oss/files/{id}/purge`
  - `GET /api/v1/oss/recycle-bin`
  - `POST /api/v1/oss/files/{id}/thumbnails`
- 双模式配置：
  - `OSS_DEFAULT_DRIVER=local|object`
  - `OSS_LOCAL_DISK=public`
  - `OSS_OBJECT_DISK=s3`
- 网关新增 `oss` 域路由，并支持 `ATOMIC_MODE=local|remote`。

## 数据模型

### `oss_files`

- 保存文件元数据（enterprise、业务关联、driver、bucket、key、大小、哈希、状态等）。
- 软删除 + 回收字段：`deleted_at`、`recycle_at`、`purged_at`。

### `oss_file_variants`

- 保存缩略图/变体记录。
- 唯一约束：`(file_id, variant_code)`。

## 双模式策略

- `local`：使用 `OSS_LOCAL_DISK`。
- `object`：使用 `OSS_OBJECT_DISK`。
- 新上传按当前策略写入；历史记录依赖元数据 `driver + object_key` 读取，避免切换后链接失效。

## 跨服务调用规范

- 业务服务只保存 `file_id`，不保存底层对象直链。
- 调用时至少携带：`enterprise_id`、`biz_domain`、`operator_id`（按业务可选）。
- 临时链接用于私有文件访问，避免永久 URL 泄露。

## 实施阶段

1. **MVP**
   - 上传、详情、临时链接、删除/恢复、回收站。
2. **增强一期**
   - 缩略图异步任务与变体落库。
3. **增强二期**
   - 企业级/业务域级策略覆盖、迁移任务、统一 oss-client。
