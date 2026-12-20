<?php

/**
 * jdy2 overlay 新增文件（第四波 Z3 数据修改留痕，契约 product/26 §1 Z3）。
 *
 * 值来自 forms-service 的 .env；没配就用这里的缺省值（开关缺省打开：用户要直接用）。
 * 写成配置文件而不是在代码里 env()：config:cache 之后照样生效。
 */
return [
    // 总开关。false：写接口不再记历史，历史查询接口 404，前端「修改记录」入口隐藏（接口 404 时前端不显示）。
    'enabled' => filter_var(env('FORMS_HISTORY_ENABLED', true), FILTER_VALIDATE_BOOLEAN),

    // 保留天数。0 = 永久保留；> 0 时每条历史带 expire_at，Mongo TTL 索引到期自动删除。
    // 改了天数只影响之后写入的记录（已写入的按当时的天数到期）。
    'retention_days' => max(0, (int) env('FORMS_HISTORY_RETENTION_DAYS', 0)),

    // 单个值序列化后超过多少字符就截断（并在记录里标 before_truncated / after_truncated）
    'max_value_chars' => 2000,

    // 子表逐行比较最多读多少行；超过只记各子表的行数变化，不逐行比
    'max_lines' => 2000,

    // 一条历史里最多记多少个子表单元格的变化（超出的只计数）
    'max_cell_changes' => 200,

    // 查询接口每页上限
    'max_per_page' => 50,
];
