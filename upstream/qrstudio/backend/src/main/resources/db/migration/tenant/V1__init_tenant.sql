-- QRStudio 在津点云企业库 company_{companyId} 中的二维码表迁移。
-- 该库由津点云 company-service 创建并与津点云共用，因此本文件：
--   1. 不包含 CREATE DATABASE / DROP DATABASE / USE；
--   2. 只创建和修改 qr_ 前缀的表，不触碰津点云已有表；
--   3. 迁移历史记在独立的 qr_flyway_schema_history。

CREATE TABLE `qr_data_source` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT COMMENT '数据源主键',
    `source_type` VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL COMMENT '数据源类型：cube、internal、external',
    `source_code` VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL COMMENT '数据源实例编码',
    `source_name` VARCHAR(120) NOT NULL COMMENT '数据源名称',
    `adapter_code` VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL COMMENT '后端适配器编码',
    `external_tenant_id` VARCHAR(128) COLLATE utf8mb4_bin NULL COMMENT '来源系统中的企业或组织ID',
    `base_url` VARCHAR(500) NULL COMMENT '数据源接口基础地址',
    `auth_type` VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL COMMENT '认证方式：host_token、service_token、oauth2等',
    `secret_ref` VARCHAR(255) NULL COMMENT '密钥配置引用，不保存明文密码或Token',
    `extra_config` JSON NULL COMMENT '数据源非敏感扩展配置',
    `enabled` TINYINT(1) NOT NULL DEFAULT 1 COMMENT '是否启用：1启用，0停用',
    `last_check_at` DATETIME(3) NULL COMMENT '最近连接检查时间',
    `last_error` VARCHAR(1000) NULL COMMENT '最近一次连接失败原因',
    `created_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) COMMENT '创建时间',
    `updated_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3) COMMENT '更新时间',
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_qr_data_source_code` (`source_code`),
    KEY `idx_qr_data_source_type_enabled` (`source_type`, `enabled`)
) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_0900_ai_ci
  COMMENT='企业二维码业务数据源及适配器配置表';

CREATE TABLE `qr_config` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT COMMENT '二维码配置主键',
    `data_source_id` BIGINT UNSIGNED NOT NULL COMMENT '数据源ID',
    `client_request_id` VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL COMMENT '客户端创建请求幂等标识',
    `name` VARCHAR(80) NOT NULL COMMENT '配置名称',
    `generation_mode` VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL COMMENT '生成方式：entry入口码、field字段码',
    `purpose` VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL COMMENT '扫码用途：system_entry、create、view_list、view_single、view、jump',
    `source_system_id` VARCHAR(128) COLLATE utf8mb4_bin NOT NULL COMMENT '来源系统ID',
    `source_system_name` VARCHAR(200) NOT NULL COMMENT '来源系统名称快照',
    `source_form_id` VARCHAR(128) COLLATE utf8mb4_bin NULL COMMENT '来源表单ID',
    `source_form_name` VARCHAR(200) NULL COMMENT '来源表单名称快照',
    `source_field_id` VARCHAR(128) COLLATE utf8mb4_bin NULL COMMENT '编码值来源字段ID',
    `source_field_name` VARCHAR(200) NULL COMMENT '编码值来源字段名称快照',
    `jump_url` VARCHAR(1000) NULL COMMENT 'URL跳转地址，仅purpose为jump时使用',
    `expiry_policy` VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL COMMENT '失效规则：form_disabled、days、permanent、date',
    `valid_days` SMALLINT UNSIGNED NULL COMMENT '有效天数，expiry_policy为days时使用',
    `expires_at` DATETIME(3) NULL COMMENT '最终过期时间',
    `status` VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'enabled' COMMENT '配置状态：enabled、disabled、abnormal',
    `abnormal_reason` VARCHAR(500) NULL COMMENT '配置异常原因',
    `version` INT UNSIGNED NOT NULL DEFAULT 1 COMMENT '乐观锁版本号',
    `scan_count` BIGINT UNSIGNED NOT NULL DEFAULT 0 COMMENT '配置扫码次数缓存',
    `created_by` VARCHAR(128) COLLATE utf8mb4_bin NOT NULL COMMENT '创建人ID',
    `created_by_name` VARCHAR(120) NOT NULL COMMENT '创建人名称快照',
    `updated_by` VARCHAR(128) COLLATE utf8mb4_bin NULL COMMENT '最后修改人ID',
    `updated_by_name` VARCHAR(120) NULL COMMENT '最后修改人名称快照',
    `created_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) COMMENT '创建时间',
    `updated_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3) COMMENT '更新时间',
    `deleted_at` DATETIME(3) NULL COMMENT '软删除时间',
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_qr_config_client_request_id` (`client_request_id`),
    KEY `idx_qr_config_data_source_id` (`data_source_id`),
    KEY `idx_qr_config_system_form` (`source_system_id`, `source_form_id`),
    KEY `idx_qr_config_mode_purpose` (`generation_mode`, `purpose`),
    KEY `idx_qr_config_status_created_at` (`status`, `created_at`),
    KEY `idx_qr_config_deleted_at` (`deleted_at`),
    CONSTRAINT `fk_qr_config_data_source`
        FOREIGN KEY (`data_source_id`) REFERENCES `qr_data_source` (`id`)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_0900_ai_ci
  COMMENT='二维码生成规则、扫码行为及来源对象配置主表';

CREATE TABLE `qr_config_display_field` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT COMMENT '展示字段主键',
    `config_id` BIGINT UNSIGNED NOT NULL COMMENT '二维码配置ID',
    `item_type` VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL COMMENT '展示项目类型：field来源字段、fixed固定值',
    `display_label` VARCHAR(120) NOT NULL COMMENT '扫码页面展示名称',
    `source_field_id` VARCHAR(128) COLLATE utf8mb4_bin NULL COMMENT '来源字段ID',
    `source_field_name` VARCHAR(200) NULL COMMENT '来源字段名称快照',
    `fixed_value` VARCHAR(1000) NULL COMMENT '固定展示内容',
    `sort_order` INT UNSIGNED NOT NULL DEFAULT 0 COMMENT '展示顺序，数字越小越靠前',
    `created_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) COMMENT '创建时间',
    `updated_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3) COMMENT '更新时间',
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_qr_display_field_config_sort` (`config_id`, `sort_order`),
    KEY `idx_qr_display_field_source_field` (`source_field_id`),
    CONSTRAINT `fk_qr_display_field_config`
        FOREIGN KEY (`config_id`) REFERENCES `qr_config` (`id`)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_0900_ai_ci
  COMMENT='字段码扫码结果展示字段及固定值配置表';

CREATE TABLE `qr_config_target_record` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT COMMENT '绑定记录主键',
    `config_id` BIGINT UNSIGNED NOT NULL COMMENT '二维码配置ID',
    `source_record_id` VARCHAR(128) COLLATE utf8mb4_bin NOT NULL COMMENT '来源系统业务记录ID',
    `record_label` VARCHAR(255) NULL COMMENT '业务记录显示名称快照',
    `source_field_value` VARCHAR(512) NULL COMMENT '编码来源字段值快照',
    `sort_order` INT UNSIGNED NOT NULL DEFAULT 0 COMMENT '绑定记录顺序',
    `created_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) COMMENT '创建时间',
    `updated_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3) COMMENT '更新时间',
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_qr_target_record_config_record` (`config_id`, `source_record_id`),
    KEY `idx_qr_target_record_source_record` (`source_record_id`),
    CONSTRAINT `fk_qr_target_record_config`
        FOREIGN KEY (`config_id`) REFERENCES `qr_config` (`id`)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_0900_ai_ci
  COMMENT='查看单条数据配置所绑定的来源业务记录表';

CREATE TABLE `qr_code` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT COMMENT '二维码实例主键',
    `config_id` BIGINT UNSIGNED NOT NULL COMMENT '二维码配置ID',
    `target_record_id` BIGINT UNSIGNED NULL COMMENT '配置绑定记录ID',
    `source_record_id` VARCHAR(128) COLLATE utf8mb4_bin NULL COMMENT '来源业务记录ID',
    `source_field_value` VARCHAR(512) NULL COMMENT '生成时编码字段值快照',
    `short_code` VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL COMMENT '二维码随机短码',
    `config_version` INT UNSIGNED NOT NULL COMMENT '生成时配置版本号',
    `status` VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'active' COMMENT '二维码状态：active、invalid',
    `invalid_reason` VARCHAR(500) NULL COMMENT '二维码失效原因',
    `invalidated_at` DATETIME(3) NULL COMMENT '二维码失效时间',
    `expires_at` DATETIME(3) NULL COMMENT '二维码过期时间',
    `generated_by` VARCHAR(128) COLLATE utf8mb4_bin NOT NULL COMMENT '生成人ID',
    `generated_by_name` VARCHAR(120) NOT NULL COMMENT '生成人名称快照',
    `generated_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) COMMENT '二维码生成时间',
    `last_scanned_at` DATETIME(3) NULL COMMENT '最近扫码时间',
    `scan_count` BIGINT UNSIGNED NOT NULL DEFAULT 0 COMMENT '二维码扫码次数缓存',
    `updated_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3) COMMENT '更新时间',
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_qr_code_short_code` (`short_code`),
    KEY `idx_qr_code_config_status` (`config_id`, `status`),
    KEY `idx_qr_code_target_record_id` (`target_record_id`),
    KEY `idx_qr_code_source_record_id` (`source_record_id`),
    KEY `idx_qr_code_expires_at` (`expires_at`),
    CONSTRAINT `fk_qr_code_config`
        FOREIGN KEY (`config_id`) REFERENCES `qr_config` (`id`)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT `fk_qr_code_target_record`
        FOREIGN KEY (`target_record_id`) REFERENCES `qr_config_target_record` (`id`)
        ON UPDATE RESTRICT ON DELETE SET NULL
) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_0900_ai_ci
  COMMENT='实际可扫码二维码实例及其绑定业务记录表';

CREATE TABLE `qr_scan_log` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT COMMENT '扫码日志主键',
    `qr_code_id` BIGINT UNSIGNED NULL COMMENT '二维码实例ID',
    `config_id` BIGINT UNSIGNED NULL COMMENT '二维码配置ID',
    `scanned_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) COMMENT '扫码时间',
    `result_code` VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL COMMENT '扫码结果编码',
    `result_message` VARCHAR(500) NULL COMMENT '扫码结果说明',
    `user_id` VARCHAR(128) COLLATE utf8mb4_bin NULL COMMENT '扫码用户ID',
    `user_name` VARCHAR(120) NULL COMMENT '扫码用户名称快照',
    `client_type` VARCHAR(32) NULL COMMENT '扫码客户端类型',
    `ip_address` VARCHAR(45) CHARACTER SET ascii COLLATE ascii_bin NULL COMMENT '客户端IPv4或IPv6地址',
    `user_agent` VARCHAR(500) NULL COMMENT '浏览器User-Agent',
    `device_info` VARCHAR(255) NULL COMMENT '设备信息摘要',
    `trace_id` VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL COMMENT '请求追踪ID',
    `duration_ms` INT UNSIGNED NULL COMMENT '扫码处理耗时毫秒数',
    PRIMARY KEY (`id`),
    KEY `idx_qr_scan_log_config_time` (`config_id`, `scanned_at`),
    KEY `idx_qr_scan_log_code_time` (`qr_code_id`, `scanned_at`),
    KEY `idx_qr_scan_log_result_time` (`result_code`, `scanned_at`),
    KEY `idx_qr_scan_log_trace_id` (`trace_id`),
    CONSTRAINT `fk_qr_scan_log_code`
        FOREIGN KEY (`qr_code_id`) REFERENCES `qr_code` (`id`)
        ON UPDATE RESTRICT ON DELETE SET NULL,
    CONSTRAINT `fk_qr_scan_log_config`
        FOREIGN KEY (`config_id`) REFERENCES `qr_config` (`id`)
        ON UPDATE RESTRICT ON DELETE SET NULL
) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_0900_ai_ci
  COMMENT='二维码扫码请求、处理结果及访问终端日志表';

CREATE TABLE `qr_config_operation_log` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT COMMENT '操作日志主键',
    `config_id` BIGINT UNSIGNED NOT NULL COMMENT '二维码配置ID',
    `action` VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL COMMENT '操作类型：create、update、enable、disable、repair、abnormal、delete、invalidate',
    `operator_id` VARCHAR(128) COLLATE utf8mb4_bin NULL COMMENT '操作人ID，系统操作可以为空',
    `operator_name` VARCHAR(120) NOT NULL COMMENT '操作人名称快照，系统操作保存系统',
    `change_summary` VARCHAR(1000) NULL COMMENT '操作说明',
    `before_data` JSON NULL COMMENT '修改前关键配置',
    `after_data` JSON NULL COMMENT '修改后关键配置',
    `trace_id` VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL COMMENT '请求追踪ID',
    `created_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) COMMENT '操作时间',
    PRIMARY KEY (`id`),
    KEY `idx_qr_config_log_config_time` (`config_id`, `created_at`),
    KEY `idx_qr_config_log_action_time` (`action`, `created_at`),
    KEY `idx_qr_config_log_trace_id` (`trace_id`),
    CONSTRAINT `fk_qr_config_log_config`
        FOREIGN KEY (`config_id`) REFERENCES `qr_config` (`id`)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB
  DEFAULT CHARSET=utf8mb4
  COLLATE=utf8mb4_0900_ai_ci
  COMMENT='二维码配置创建、修改、启停、异常及删除审计日志表';

INSERT INTO `qr_data_source` (
    `source_type`,
    `source_code`,
    `source_name`,
    `adapter_code`,
    `auth_type`,
    `enabled`
) VALUES (
    'cube',
    'cube_main',
    '津点云CUBE',
    'cube',
    'host_token',
    1
);

ALTER TABLE `qr_data_source`
    ADD COLUMN `deleted_at` DATETIME(3) NULL COMMENT '软删除时间' AFTER `updated_at`,
    ADD KEY `idx_qr_data_source_deleted_at` (`deleted_at`);

ALTER TABLE `qr_config_display_field`
    ADD COLUMN `deleted_at` DATETIME(3) NULL COMMENT '软删除时间' AFTER `updated_at`,
    ADD COLUMN `active_sort_order` INT UNSIGNED
        GENERATED ALWAYS AS (IF(`deleted_at` IS NULL, `sort_order`, NULL)) STORED
        COMMENT '未删除时的排序键；已删除为 NULL，不占用唯一约束',
    DROP INDEX `uk_qr_display_field_config_sort`,
    ADD UNIQUE KEY `uk_qr_display_field_config_sort` (`config_id`, `active_sort_order`),
    ADD KEY `idx_qr_display_field_deleted_at` (`deleted_at`);

ALTER TABLE `qr_config_target_record`
    ADD COLUMN `deleted_at` DATETIME(3) NULL COMMENT '软删除时间' AFTER `updated_at`,
    ADD COLUMN `active_source_record_id` VARCHAR(128) COLLATE utf8mb4_bin
        GENERATED ALWAYS AS (IF(`deleted_at` IS NULL, `source_record_id`, NULL)) STORED
        COMMENT '未删除时的来源记录ID；已删除为 NULL，不占用唯一约束',
    DROP INDEX `uk_qr_target_record_config_record`,
    ADD UNIQUE KEY `uk_qr_target_record_config_record` (`config_id`, `active_source_record_id`),
    ADD KEY `idx_qr_target_record_deleted_at` (`deleted_at`);

ALTER TABLE `qr_code`
    ADD COLUMN `deleted_at` DATETIME(3) NULL COMMENT '软删除时间' AFTER `updated_at`,
    ADD KEY `idx_qr_code_deleted_at` (`deleted_at`);

ALTER TABLE `qr_config`
    ADD COLUMN `source_field_code` VARCHAR(128) COLLATE utf8mb4_bin NULL
        COMMENT '编码值来源字段稳定编码，供打印模板匹配'
        AFTER `source_field_name`;
