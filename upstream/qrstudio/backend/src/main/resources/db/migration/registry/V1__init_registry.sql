CREATE TABLE `qr_tenant` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT COMMENT '二维码租户主键',
    `company_id` BIGINT UNSIGNED NOT NULL COMMENT '津点云企业ID',
    `tenant_key` VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL COMMENT '企业扫码路由标识',
    `tenant_name` VARCHAR(120) NOT NULL COMMENT '企业名称快照',
    `database_name` VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL COMMENT '企业二维码数据库名称',
    `provision_status` VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'pending' COMMENT '建库状态：pending、creating、ready、failed',
    `provision_error` VARCHAR(1000) NULL COMMENT '最近一次建库失败原因',
    `provisioned_at` DATETIME(3) NULL COMMENT '企业数据库创建成功时间',
    `created_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) COMMENT '创建时间',
    `updated_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3) COMMENT '更新时间',
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_qr_tenant_company_id` (`company_id`),
    UNIQUE KEY `uk_qr_tenant_tenant_key` (`tenant_key`),
    UNIQUE KEY `uk_qr_tenant_database_name` (`database_name`),
    KEY `idx_qr_tenant_provision_status` (`provision_status`)
) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_0900_ai_ci
  COMMENT='二维码租户、企业数据库及建库状态路由表';

ALTER TABLE `qr_tenant`
    ADD COLUMN `deleted_at` DATETIME(3) NULL COMMENT '软删除时间' AFTER `updated_at`,
    ADD KEY `idx_qr_tenant_deleted_at` (`deleted_at`);

CREATE TABLE `qr_short_code_route` (
    `short_code` VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL COMMENT '全局唯一短码',
    `company_id` BIGINT UNSIGNED NOT NULL COMMENT '所属企业ID',
    `qr_code_id` BIGINT UNSIGNED NOT NULL COMMENT '企业库二维码实例ID',
    `created_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) COMMENT '创建时间',
    PRIMARY KEY (`short_code`),
    KEY `idx_qr_short_code_route_company` (`company_id`)
) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_0900_ai_ci
  COMMENT='公开扫码短码到企业库的路由表';

CREATE TABLE IF NOT EXISTS `resource_event_inbox` (
    `id` BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
    `event_id` VARCHAR(64) NOT NULL COMMENT '调用方事件 ID，全局唯一',
    `company_id` BIGINT NOT NULL,
    `source_code` VARCHAR(64) NOT NULL COMMENT '来源系统，如 cube',
    `resource_type` VARCHAR(32) NOT NULL COMMENT 'system/form/field/record',
    `action` VARCHAR(32) NOT NULL COMMENT 'delete 等',
    `received_count` INT NOT NULL DEFAULT 0,
    `matched_count` INT NOT NULL DEFAULT 0,
    `updated_count` INT NOT NULL DEFAULT 0,
    `occurred_at` DATETIME NULL,
    `processed_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY `uk_resource_event_id` (`event_id`),
    KEY `idx_resource_event_company` (`company_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='上游资源事件幂等收件箱';
