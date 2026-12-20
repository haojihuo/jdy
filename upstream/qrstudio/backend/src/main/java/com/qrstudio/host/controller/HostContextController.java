package com.qrstudio.host.controller;

import com.qrstudio.auth.AuthContext;
import com.qrstudio.auth.AuthPrincipal;
import com.qrstudio.common.ApiException;
import com.qrstudio.config.QrStudioProperties;
import com.qrstudio.host.QrInternalPermissions;
import java.util.LinkedHashMap;
import java.util.Map;
import org.springframework.http.HttpStatus;
import org.springframework.web.bind.annotation.GetMapping;
import org.springframework.web.bind.annotation.RequestMapping;
import org.springframework.web.bind.annotation.RequestParam;
import org.springframework.web.bind.annotation.RestController;

/**
 * 宿主嵌入时的上下文与内部功能码。
 * <p>{@code auth.enabled=true} 时须已通过 Filter 的统一外部认证；未认证不返回内部功能码。</p>
 */
@RestController
@RequestMapping("/api/v1")
public class HostContextController {

    private final QrStudioProperties properties;

    public HostContextController(QrStudioProperties properties) {
        this.properties = properties;
    }

    @GetMapping("/context")
    public Map<String, Object> context(
            @RequestParam(required = false) String source,
            @RequestParam(required = false) String systemId,
            @RequestParam(required = false) String formId) {
        requireEnteredIfAuthEnabled();

        Map<String, Object> body = new LinkedHashMap<>();
        AuthPrincipal principal = AuthContext.getPrincipal();
        if (principal != null) {
            body.put("tenantId", String.valueOf(principal.getCompanyId()));
            body.put("companyId", principal.getCompanyId());
            body.put("userId", principal.getUserId());
            body.put("username", principal.getUsername());
            body.put("companyName", principal.getCompanyName());
        } else {
            // auth 关闭时的本地骨架
            body.put("tenantId", "local");
        }
        body.put("timezone", "Asia/Shanghai");
        body.put("featureFlags", Map.of("barcode", false));
        body.put("source", source == null ? "" : source);
        body.put("systemId", systemId == null ? "" : systemId);
        body.put("formId", formId == null ? "" : formId);
        return body;
    }

    /**
     * 已进门用户的管理端内部功能码（非津点云权限模块镜像）。
     */
    @GetMapping("/me/permissions")
    public Map<String, Object> permissions() {
        requireEnteredIfAuthEnabled();
        return Map.of("permissionCodes", QrInternalPermissions.ENTERED_CODES);
    }

    private void requireEnteredIfAuthEnabled() {
        if (!properties.getAuth().isEnabled()) {
            return;
        }
        if (AuthContext.getPrincipal() == null) {
            throw new ApiException(
                    HttpStatus.UNAUTHORIZED,
                    "UNAUTHENTICATED",
                    "未登录或登录已失效，无法获取权限");
        }
    }
}
