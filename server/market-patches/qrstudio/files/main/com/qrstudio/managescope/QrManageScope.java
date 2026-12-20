package com.qrstudio.managescope;

import jakarta.servlet.http.HttpServletRequest;
import java.util.Set;
import org.springframework.util.StringUtils;
import org.springframework.web.context.request.RequestContextHolder;
import org.springframework.web.context.request.ServletRequestAttributes;

/**
 * jdy2-qr-scope（XL，RG-1）：登录人在二维码管理里的范围。数据来自网关 GET /api/v1/auth/manage-scope?for=qr。
 *
 * @param superAdmin 企业超管，不受限
 * @param maintain   有表单设计器的维护权限
 * @param design     可搭建的系统
 * @param enter      能进的系统（含可搭建的）
 */
public record QrManageScope(boolean superAdmin, boolean maintain, Set<String> design, Set<String> enter) {

    static final String ATTRIBUTE = QrManageScope.class.getName();

    /** 新建、修改、启停、删除、改跳转地址：和表单设计器一致。系统已经删掉的不在任何人的范围里，只剩超管。 */
    public boolean canManage(String systemId) {
        return superAdmin || maintain && StringUtils.hasText(systemId) && design.contains(systemId.trim());
    }

    /** 查看：能进那个系统。表单可不可见另外查。 */
    public boolean canEnter(String systemId) {
        return superAdmin || StringUtils.hasText(systemId) && (enter.contains(systemId.trim()) || design.contains(systemId.trim()));
    }

    /** 列表里「系统已删除」的码只给超管看。没接津点云（本地开发、单元测试）时没有范围，保持上游行为。 */
    public static boolean hideDeletedSystems() {
        if (!(RequestContextHolder.getRequestAttributes() instanceof ServletRequestAttributes attributes)) {
            return false;
        }
        HttpServletRequest request = attributes.getRequest();
        return request.getAttribute(ATTRIBUTE) instanceof QrManageScope scope && !scope.superAdmin();
    }
}
