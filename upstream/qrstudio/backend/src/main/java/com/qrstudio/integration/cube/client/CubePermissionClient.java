package com.qrstudio.integration.cube.client;

import com.fasterxml.jackson.databind.JsonNode;
import com.qrstudio.common.ApiException;
import com.qrstudio.config.QrStudioProperties;
import com.qrstudio.integration.cube.dto.CubeAdminPermEffectiveDto;
import com.qrstudio.integration.cube.dto.CubeMemberMenuEffectiveDto;
import com.qrstudio.tenant.context.TenantContextFilter;
import java.util.Optional;
import java.util.function.Consumer;
import org.slf4j.Logger;
import org.slf4j.LoggerFactory;
import org.springframework.http.HttpHeaders;
import org.springframework.http.HttpStatus;
import org.springframework.http.MediaType;
import org.springframework.http.client.SimpleClientHttpRequestFactory;
import org.springframework.stereotype.Component;
import org.springframework.util.StringUtils;
import org.springframework.web.client.RestClient;
import org.springframework.web.client.RestClientResponseException;

/**
 * 旧版津点云进门权限只读调用（admin-perm / 菜单）。
 *
 * <p>认证主链路已改为统一外部认证，本客户端仅供 {@link com.qrstudio.integration.cube.service.CubePermissionService}
 * 兼容保留，不再被 {@code AuthService} 调用。</p>
 */
@Deprecated(forRemoval = false)
@Component
public class CubePermissionClient {

    private static final Logger log = LoggerFactory.getLogger(CubePermissionClient.class);

    private final QrStudioProperties properties;
    private final RestClient.Builder restClientBuilder;

    public CubePermissionClient(QrStudioProperties properties, RestClient.Builder restClientBuilder) {
        this.properties = properties;
        this.restClientBuilder = restClientBuilder;
    }

    public Optional<CubeAdminPermEffectiveDto> fetchAdminPermEffective(
            String authorizationHeader, long companyId, long userId) {
        ensureReady(authorizationHeader, companyId);
        try {
            CubeAdminPermEffectiveDto body = buildClient().get()
                    .uri(uriBuilder -> uriBuilder
                            .path("/api/v1/internal/admin-perm/effective")
                            .queryParam("user_id", userId)
                            .build())
                    .headers(authHeaders(authorizationHeader, companyId))
                    .accept(MediaType.APPLICATION_JSON)
                    .retrieve()
                    .body(CubeAdminPermEffectiveDto.class);
            return Optional.ofNullable(body);
        } catch (RestClientResponseException ex) {
            int status = ex.getStatusCode().value();
            if (status == 404 || status == 501) {
                log.info("internal/admin-perm/effective 未开放 status={}，将回退 users/menu", status);
                return Optional.empty();
            }
            throw mapUpstream(ex, "管理员权限");
        } catch (ApiException ex) {
            throw ex;
        } catch (RuntimeException ex) {
            log.warn("internal/admin-perm/effective 调用异常", ex);
            throw new ApiException(
                    HttpStatus.BAD_GATEWAY,
                    "CUBE_UPSTREAM_ERROR",
                    "获取津点云管理员权限失败，请稍后重试");
        }
    }

    public Optional<CubeMemberMenuEffectiveDto> fetchMemberMenuEffective(
            String authorizationHeader, long companyId, long userId) {
        ensureReady(authorizationHeader, companyId);
        try {
            CubeMemberMenuEffectiveDto body = buildClient().get()
                    .uri(uriBuilder -> uriBuilder
                            .path("/api/v1/internal/member-menu-grants/effective")
                            .queryParam("user_id", userId)
                            .build())
                    .headers(authHeaders(authorizationHeader, companyId))
                    .accept(MediaType.APPLICATION_JSON)
                    .retrieve()
                    .body(CubeMemberMenuEffectiveDto.class);
            return Optional.ofNullable(body);
        } catch (RestClientResponseException ex) {
            int status = ex.getStatusCode().value();
            if (status == 404 || status == 501) {
                log.info("internal/member-menu-grants/effective 未开放 status={}，将回退 users/menu", status);
                return Optional.empty();
            }
            throw mapUpstream(ex, "员工菜单授权");
        } catch (ApiException ex) {
            throw ex;
        } catch (RuntimeException ex) {
            log.warn("internal/member-menu-grants/effective 调用异常", ex);
            throw new ApiException(
                    HttpStatus.BAD_GATEWAY,
                    "CUBE_UPSTREAM_ERROR",
                    "获取津点云员工菜单授权失败，请稍后重试");
        }
    }

    /**
     * 网关菜单树：已按 super_admin / admin perm_keys / employee route_keys 过滤。
     */
    public JsonNode fetchUsersMenu(String authorizationHeader, long companyId) {
        ensureReady(authorizationHeader, companyId);
        try {
            JsonNode body = buildClient().get()
                    .uri("/api/v1/users/menu")
                    .headers(authHeaders(authorizationHeader, companyId))
                    .accept(MediaType.APPLICATION_JSON)
                    .retrieve()
                    .body(JsonNode.class);
            if (body == null) {
                throw new ApiException(
                        HttpStatus.BAD_GATEWAY,
                        "CUBE_UPSTREAM_ERROR",
                        "津点云菜单接口返回为空");
            }
            return body;
        } catch (RestClientResponseException ex) {
            throw mapUpstream(ex, "菜单");
        } catch (ApiException ex) {
            throw ex;
        } catch (RuntimeException ex) {
            log.warn("users/menu 调用异常", ex);
            throw new ApiException(
                    HttpStatus.BAD_GATEWAY,
                    "CUBE_UPSTREAM_ERROR",
                    "获取津点云菜单失败，请稍后重试");
        }
    }

    private void ensureReady(String authorizationHeader, long companyId) {
        QrStudioProperties.Cube cube = properties.getCube();
        if (!cube.isEnabled()) {
            throw new ApiException(
                    HttpStatus.SERVICE_UNAVAILABLE,
                    "CUBE_DISABLED",
                    "津点云对接未开启，无法校验权限");
        }
        if (!StringUtils.hasText(cube.getBaseUrl())) {
            throw new ApiException(
                    HttpStatus.SERVICE_UNAVAILABLE,
                    "CUBE_NOT_CONFIGURED",
                    "CUBE 网关地址未配置");
        }
        if (!StringUtils.hasText(authorizationHeader)) {
            throw new ApiException(
                    HttpStatus.UNAUTHORIZED,
                    "MISSING_HOST_TOKEN",
                    "缺少登录 Token，无法校验权限");
        }
        if (companyId <= 0) {
            throw new ApiException(
                    HttpStatus.FORBIDDEN,
                    "MISSING_COMPANY_ID",
                    "当前登录未绑定企业，无法进入二维码");
        }
    }

    private static Consumer<HttpHeaders> authHeaders(String authorizationHeader, long companyId) {
        return headers -> {
            headers.set(HttpHeaders.AUTHORIZATION, authorizationHeader.trim());
            headers.set(TenantContextFilter.COMPANY_ID_HEADER, String.valueOf(companyId));
        };
    }

    private RestClient buildClient() {
        QrStudioProperties.Cube cube = properties.getCube();
        SimpleClientHttpRequestFactory factory = new SimpleClientHttpRequestFactory();
        factory.setConnectTimeout(Math.max(cube.getConnectTimeoutMs(), 500));
        factory.setReadTimeout(Math.max(cube.getReadTimeoutMs(), 500));
        String baseUrl = cube.getBaseUrl().trim();
        String normalized = baseUrl.endsWith("/") ? baseUrl.substring(0, baseUrl.length() - 1) : baseUrl;
        return restClientBuilder
                .clone()
                .baseUrl(normalized)
                .requestFactory(factory)
                .build();
    }

    private static ApiException mapUpstream(RestClientResponseException ex, String label) {
        int status = ex.getStatusCode().value();
        if (status == 401 || status == 403) {
            return new ApiException(
                    HttpStatus.UNAUTHORIZED,
                    "CUBE_UNAUTHORIZED",
                    "津点云登录已失效或无权限，请重新登录后重试");
        }
        return new ApiException(
                HttpStatus.BAD_GATEWAY,
                "CUBE_UPSTREAM_ERROR",
                "获取津点云" + label + "失败，请稍后重试");
    }
}
