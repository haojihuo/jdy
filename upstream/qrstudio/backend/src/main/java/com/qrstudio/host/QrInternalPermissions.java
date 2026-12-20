package com.qrstudio.host;

import java.util.List;

/**
 * 已通过津点云统一外部认证后的二维码管理端内部功能码。
 * <p>表示「能进管理端后的按钮能力」，不是津点云权限树镜像，也不替代 CUBE 系统/表单/数据权限。</p>
 */
public final class QrInternalPermissions {

    public static final List<String> ENTERED_CODES = List.of(
            "view", "create", "edit", "enable", "disable", "delete", "download");

    private QrInternalPermissions() {
    }
}
