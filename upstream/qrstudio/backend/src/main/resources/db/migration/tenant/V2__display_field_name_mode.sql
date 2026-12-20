-- 展示字段名称模式：field_name 使用原字段名称，custom 使用自定义名称。
-- 只改 item_type = 'field' 的行。fixed 及其他异常值保持原样，不删除、不清空、不转成正常字段。
-- 本地只读核对：company_1 有 6 条 field，展示名称与来源名称按二进制比较相同，fixed_value 均为 NULL；
-- company_4 无此表。没有 fixed 或其他 item_type。
-- 展示名称与来源名称相同（含两端都为空）记为 field_name。
-- 因此“自定义名称恰好等于原名称”的历史选择无法恢复，按 field_name 处理。
-- 来源名称缺失且展示名称有值时记为 custom。
-- 比较使用 utf8mb4_bin，避免库默认大小写不敏感比较把不同大小写判成相同。

UPDATE `qr_config_display_field`
SET `item_type` = CASE
    WHEN (`source_field_name` IS NULL OR CHAR_LENGTH(TRIM(`source_field_name`)) = 0)
         AND `display_label` IS NOT NULL
         AND CHAR_LENGTH(TRIM(`display_label`)) > 0
        THEN 'custom'
    WHEN TRIM(`display_label`) COLLATE utf8mb4_bin = TRIM(IFNULL(`source_field_name`, '')) COLLATE utf8mb4_bin
        THEN 'field_name'
    ELSE 'custom'
END
WHERE `item_type` = 'field';

ALTER TABLE `qr_config_display_field`
    DROP COLUMN `fixed_value`,
    MODIFY COLUMN `item_type` VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL
        COMMENT '名称模式：field_name 原字段名称，custom 自定义名称',
    COMMENT = '字段码扫码结果展示字段配置表';
