package com.qrstudio.auth.service;

import com.qrstudio.auth.AuthContext;
import com.qrstudio.auth.AuthIdentityCache;
import com.qrstudio.auth.AuthPrincipal;
import com.qrstudio.auth.AuthTokenFingerprint;
import com.qrstudio.auth.dto.AuthUserResponse;
import com.qrstudio.common.ApiException;
import com.qrstudio.config.QrStudioProperties;
import com.qrstudio.tenant.provision.TenantDatabaseProvisionService;
import com.qrstudio.integration.cube.client.CubeAuthClient;
import com.qrstudio.integration.cube.dto.CubeExternalAuthContextDto;
import jakarta.servlet.http.HttpServletRequest;
import org.springframework.http.HttpStatus;
import org.springframework.stereotype.Service;
import org.springframework.util.StringUtils;
import org.springframework.web.context.request.RequestContextHolder;
import org.springframework.web.context.request.ServletRequestAttributes;

/**
 * 直接复用津点云 Token：调用统一外部认证 {@code /api/v1/external-auth/context} 校验身份与入口权限，
 * 不建二维码 Session、不写 Cookie。
 * <p>绝不调用津点云 {@code /auth/login}。</p>
 */
@Service
public class AuthService {

    private final QrStudioProperties properties;
    private final CubeAuthClient cubeAuthClient;
    private final AuthIdentityCache identityCache;
    private final TenantDatabaseProvisionService tenantProvisionService;

    public AuthService(
            QrStudioProperties properties,
            CubeAuthClient cubeAuthClient,
            AuthIdentityCache identityCache,
            TenantDatabaseProvisionService tenantProvisionService) {
        this.properties = properties;
        this.cubeAuthClient = cubeAuthClient;
        this.identityCache = identityCache;
        this.tenantProvisionService = tenantProvisionService;
    }

    /**
     * 校验 Token 身份，并确认当前用户允许进入二维码应用，返回当前用户。
     */
    public AuthPrincipal authenticate(String authorizationHeader) {
        ensureAuthEnabled();
        String authorization = requireAuthorization(authorizationHeader);
        String fingerprint = AuthTokenFingerprint.fromAuthorization(authorization);

        AuthPrincipal cached = identityCache.get(fingerprint).orElse(null);
        if (cached != null) {
            return cached;
        }

        CubeExternalAuthContextDto context;
        try {
            context = cubeAuthClient.fetchExternalAuthContext(
                    authorization, properties.getAuth().getAppCode());
        } catch (ApiException ex) {
            identityCache.invalidate(fingerprint);
            throw ex;
        }

        long userId = context.getUserId() == null ? 0L : context.getUserId();
        if (userId <= 0) {
            identityCache.invalidate(fingerprint);
            throw new ApiException(
                    HttpStatus.UNAUTHORIZED,
                    "CUBE_UNAUTHORIZED",
                    "津点云登录已失效或身份无效，请重新登录后重试");
        }
        long companyId = requireCompanyId(context.getCompanyId());

        AuthPrincipal principal = new AuthPrincipal(
                userId,
                companyId,
                context.getUsername(),
                context.getCompanyName(),
                fingerprint);

        // 认证成功后才允许触发企业库初始化；不依赖前端/请求头的 X-Company-Id。
        // ensureProvisioned 内部会基于 qr_tenant.provision_status 决定是否需要复用 provision。
        tenantProvisionService.ensureProvisioned(principal.getCompanyId(), principal.getCompanyName());

        identityCache.put(fingerprint, principal);
        return principal;
    }

    public AuthUserResponse bootstrap(String authorizationHeader) {
        return AuthUserResponse.from(authenticate(authorizationHeader));
    }

    public AuthUserResponse currentUser(String authorizationHeader) {
        return AuthUserResponse.from(authenticate(authorizationHeader));
    }

    /**
     * 对删除、启停等破坏性操作重新校验二维码模块权限。
     *
     * <p>页面打开后权限可能被管理员撤销，不能只相信进入页面时的结果；该校验不检查
     * CUBE 系统/表单权限，避免把二维码配置管理操作绑定到资源可见性。</p>
     */
    public void assertCurrentQrStudioPermission() {
        if (!properties.getAuth().isEnabled()) {
            return;
        }
        AuthPrincipal principal = AuthContext.getPrincipal();
        if (principal == null) {
            throw new ApiException(HttpStatus.UNAUTHORIZED, "UNAUTHENTICATED", "当前登录已失效，请重新登录");
        }
        cubeAuthClient.fetchExternalAuthContext(
                currentAuthorization(), properties.getAuth().getAppCode());
    }

    /**
     * 使当前 Token 的短时身份缓存失效；不调用津点云注销。
     */
    public void logout(String authorizationHeader) {
        ensureAuthEnabled();
        if (!StringUtils.hasText(authorizationHeader)
                && !StringUtils.hasText(properties.getCube().getLocalBearerToken())) {
            return;
        }
        try {
            String authorization = requireAuthorization(authorizationHeader);
            identityCache.invalidate(AuthTokenFingerprint.fromAuthorization(authorization));
        } catch (ApiException | IllegalArgumentException ignored) {
            // 无有效 Token 时 logout 视为成功
        }
    }

    private void ensureAuthEnabled() {
        if (!properties.getAuth().isEnabled()) {
            throw new ApiException(
                    HttpStatus.SERVICE_UNAVAILABLE,
                    "AUTH_DISABLED",
                    "二维码登录尚未开启，请在配置中启用 qrstudio.auth.enabled");
        }
    }

    String requireAuthorization(String authorizationHeader) {
        if (StringUtils.hasText(authorizationHeader)) {
            return authorizationHeader.trim();
        }
        String localToken = properties.getCube().getLocalBearerToken();
        if (StringUtils.hasText(localToken)) {
            String token = localToken.trim();
            return token.regionMatches(true, 0, "Bearer ", 0, 7) ? token : "Bearer " + token;
        }
        throw new ApiException(
                HttpStatus.UNAUTHORIZED,
                "MISSING_HOST_TOKEN",
                "缺少登录 Token，无法进入二维码");
    }

    /** 从当前 HTTP 请求恢复宿主 Token；本地开发模式允许回退到配置中的本地 Token。 */
    private String currentAuthorization() {
        ServletRequestAttributes attributes =
                (ServletRequestAttributes) RequestContextHolder.getRequestAttributes();
        HttpServletRequest request = attributes == null ? null : attributes.getRequest();
        String header = request == null ? null : request.getHeader("Authorization");
        return requireAuthorization(header);
    }

    private static long requireCompanyId(Long companyId) {
        if (companyId == null || companyId <= 0) {
            throw new ApiException(
                    HttpStatus.FORBIDDEN,
                    "MISSING_COMPANY_ID",
                    "当前登录未绑定企业，无法进入二维码");
        }
        return companyId;
    }
}
