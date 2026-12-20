package com.qrstudio.qrconfig.dependency;

/**
 * 二维码配置依赖校验结果码。
 */
public enum DependencyCheckCode {
    NORMAL,
    SYSTEM_NOT_FOUND,
    /** 系统存在但对当前用户不可访问（accessible 未包含）。 */
    SYSTEM_NOT_ACCESSIBLE,
    FORM_NOT_FOUND,
    /** 表单未出现在当前用户 visible-tree。 */
    FORM_NOT_VISIBLE,
    FORM_DISABLED,
    FIELD_NOT_FOUND,
    /** 单条查看：绑定业务数据已全部删除。 */
    RECORD_NOT_FOUND,
    /** 单条查看：部分绑定业务数据已删除（配置可继续启用剩余码）。 */
    PARTIAL_RECORD_MISSING,
    TEMPORARILY_UNAVAILABLE
}
