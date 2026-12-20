package com.qrstudio.integration.cube.service;

import com.fasterxml.jackson.databind.JsonNode;
import com.qrstudio.common.ApiException;
import com.qrstudio.config.QrStudioProperties;
import com.qrstudio.integration.cube.client.CubePermissionClient;
import com.qrstudio.integration.cube.dto.CubeAdminPermEffectiveDto;
import com.qrstudio.integration.cube.dto.CubeMemberMenuEffectiveDto;
import java.util.Locale;
import java.util.Optional;
import org.slf4j.Logger;
import org.slf4j.LoggerFactory;
import org.springframework.http.HttpStatus;
import org.springframework.stereotype.Service;
import org.springframework.util.StringUtils;

/**
 * 旧版二维码进门权限（admin-perm / 菜单路由）。
 *
 * <p>认证主链路已改为统一外部认证 {@code /api/v1/external-auth/context}，本类不再被
 * {@code AuthService} 调用，仅保留以便对照旧接口或应急回退。</p>
 */
@Deprecated(forRemoval = false)
@Service
public class CubePermissionService {

    private static final Logger log = LoggerFactory.getLogger(CubePermissionService.class);

    private final CubePermissionClient permissionClient;
    private final QrStudioProperties properties;

    public CubePermissionService(CubePermissionClient permissionClient, QrStudioProperties properties) {
        this.permissionClient = permissionClient;
        this.properties = properties;
    }

    /**
     * 无权限时抛出 {@code NO_QR_PERMISSION}。
     */
    public void assertCanEnterQrStudio(String authorizationHeader, long companyId, long userId) {
        String requiredPerm = trim(properties.getAuth().getRequiredPermission(), "qrCodeSettings");
        String requiredRoute = trim(properties.getAuth().getRequiredMenuRouteKey(), "basic-settings_qr-code");

        Optional<CubeAdminPermEffectiveDto> adminEffective =
                permissionClient.fetchAdminPermEffective(authorizationHeader, companyId, userId);
        if (adminEffective.isPresent()) {
            if (allowsByAdminEffective(adminEffective.get(), requiredPerm, authorizationHeader, companyId, userId, requiredRoute)) {
                return;
            }
            throw noPermission();
        }

        // 网关未开放 effective：users/menu 已是 MenuAssemblyService 按 effective 过滤后的结果
        JsonNode menu = permissionClient.fetchUsersMenu(authorizationHeader, companyId);
        if (menuContainsRoute(menu, requiredRoute)) {
            log.debug("进门权限通过 users/menu 回退校验 route={}", requiredRoute);
            return;
        }
        throw noPermission();
    }

    private boolean allowsByAdminEffective(
            CubeAdminPermEffectiveDto effective,
            String requiredPerm,
            String authorizationHeader,
            long companyId,
            long userId,
            String requiredRoute) {
        String level = effective.getPermissionLevel() == null
                ? ""
                : effective.getPermissionLevel().trim().toLowerCase(Locale.ROOT);
        if ("super_admin".equals(level)) {
            return true;
        }
        if ("admin".equals(level)) {
            return effective.getPermKeys() != null && effective.getPermKeys().stream()
                    .filter(StringUtils::hasText)
                    .anyMatch(key -> requiredPerm.equals(key.trim()));
        }
        if ("employee".equals(level)) {
            Optional<CubeMemberMenuEffectiveDto> member =
                    permissionClient.fetchMemberMenuEffective(authorizationHeader, companyId, userId);
            if (member.isPresent()) {
                return member.get().getRouteKeys() != null && member.get().getRouteKeys().stream()
                        .filter(StringUtils::hasText)
                        .anyMatch(key -> requiredRoute.equals(key.trim()));
            }
            JsonNode menu = permissionClient.fetchUsersMenu(authorizationHeader, companyId);
            return menuContainsRoute(menu, requiredRoute);
        }
        return false;
    }

    static boolean menuContainsRoute(JsonNode root, String routeKey) {
        if (root == null || !StringUtils.hasText(routeKey)) {
            return false;
        }
        JsonNode menus = root.has("menus") ? root.get("menus") : root;
        return walkMenu(menus, routeKey.trim());
    }

    private static boolean walkMenu(JsonNode node, String routeKey) {
        if (node == null || node.isNull()) {
            return false;
        }
        if (node.isArray()) {
            for (JsonNode child : node) {
                if (walkMenu(child, routeKey)) {
                    return true;
                }
            }
            return false;
        }
        if (node.isObject()) {
            JsonNode key = node.get("routeKey");
            if (key == null || key.isNull()) {
                key = node.get("route_key");
            }
            if (key != null && routeKey.equals(key.asText())) {
                return true;
            }
            return walkMenu(node.get("children"), routeKey);
        }
        return false;
    }

    private static ApiException noPermission() {
        return new ApiException(
                HttpStatus.FORBIDDEN,
                "NO_QR_PERMISSION",
                "当前账号无二维码访问权限");
    }

    private static String trim(String value, String fallback) {
        if (!StringUtils.hasText(value)) {
            return fallback;
        }
        return value.trim();
    }
}
