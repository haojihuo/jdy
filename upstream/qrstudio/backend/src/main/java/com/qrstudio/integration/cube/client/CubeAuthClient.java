package com.qrstudio.integration.cube.client;

import com.qrstudio.common.ApiException;
import com.qrstudio.config.QrStudioProperties;
import com.qrstudio.integration.cube.dto.CubeAuthMeDto;
import com.qrstudio.integration.cube.dto.CubeExternalAuthContextDto;
import java.util.Map;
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
 * 津点云身份只读调用。
 * <p>认证主链路使用 {@code POST /api/v1/external-auth/context}；
 * {@link #fetchMe} 仅兼容保留。绝不能调用 /auth/login，以免顶掉宿主页面 Token。</p>
 */
@Component
public class CubeAuthClient {

    private static final Logger log = LoggerFactory.getLogger(CubeAuthClient.class);

    private final QrStudioProperties properties;
    private final RestClient.Builder restClientBuilder;

    public CubeAuthClient(QrStudioProperties properties, RestClient.Builder restClientBuilder) {
        this.properties = properties;
        this.restClientBuilder = restClientBuilder;
    }

    /**
     * 用当前 Bearer Token 拉取津点云 {@code GET /api/v1/auth/me} 身份。
     * 兼容保留；认证主链路已改用 {@link #fetchExternalAuthContext}。
     *
     * @param authorizationHeader 完整 {@code Authorization} 头，例如 {@code Bearer xxx}
     */
    @Deprecated(forRemoval = false)
    public CubeAuthMeDto fetchMe(String authorizationHeader) {
        ensureReady(authorizationHeader);
        try {
            RestClient client = buildClient();
            CubeAuthMeDto body = client.get()
                    .uri("/api/v1/auth/me")
                    .headers(authHeaders(authorizationHeader))
                    .accept(MediaType.APPLICATION_JSON)
                    .retrieve()
                    .body(CubeAuthMeDto.class);
            if (body == null || body.getUserId() == null || body.getUserId() <= 0) {
                throw new ApiException(
                        HttpStatus.UNAUTHORIZED,
                        "CUBE_UNAUTHORIZED",
                        "津点云登录已失效或身份无效，请重新登录后重试");
            }
            return body;
        } catch (RestClientResponseException ex) {
            log.warn(
                    "CUBE auth/me 上游失败 status={} body={}",
                    ex.getStatusCode().value(),
                    truncate(ex.getResponseBodyAsString()));
            throw mapUpstream(ex);
        } catch (ApiException ex) {
            throw ex;
        } catch (RuntimeException ex) {
            log.warn("CUBE auth/me 调用异常", ex);
            throw new ApiException(
                    HttpStatus.BAD_GATEWAY,
                    "CUBE_UPSTREAM_ERROR",
                    "调用津点云身份接口失败，请稍后重试");
        }
    }

    /**
     * 调用津点云统一外部系统认证接口，复用当前登录 Token 并校验应用入口权限。
     *
     * <p>该接口不会执行登录或生成津点云 Token，避免把宿主页面的登录会话顶掉。</p>
     */
    public CubeExternalAuthContextDto fetchExternalAuthContext(
            String authorizationHeader, String appCode) {
        ensureReady(authorizationHeader);
        if (!StringUtils.hasText(appCode)) {
            throw new ApiException(
                    HttpStatus.SERVICE_UNAVAILABLE,
                    "EXTERNAL_APP_NOT_CONFIGURED",
                    "未配置外部系统应用编码");
        }
        try {
            CubeExternalAuthContextDto body = buildClient().post()
                    .uri("/api/v1/external-auth/context")
                    .headers(authHeaders(authorizationHeader))
                    .contentType(MediaType.APPLICATION_JSON)
                    .accept(MediaType.APPLICATION_JSON)
                    .body(Map.of("app_code", appCode.trim()))
                    .retrieve()
                    .body(CubeExternalAuthContextDto.class);
            if (body == null || !Boolean.TRUE.equals(body.getAllowed())) {
                throw new ApiException(
                        HttpStatus.FORBIDDEN,
                        "NO_QR_PERMISSION",
                        "当前用户无权访问二维码系统");
            }
            if (body.getUserId() == null || body.getUserId() <= 0
                    || body.getCompanyId() == null || body.getCompanyId() <= 0) {
                throw new ApiException(
                        HttpStatus.UNAUTHORIZED,
                        "CUBE_UNAUTHORIZED",
                        "津点云登录身份无效，请重新登录后重试");
            }
            return body;
        } catch (RestClientResponseException ex) {
            log.warn(
                    "CUBE external auth context 上游失败 status={} body={}",
                    ex.getStatusCode().value(),
                    truncate(ex.getResponseBodyAsString()));
            throw mapUpstream(ex);
        } catch (ApiException ex) {
            throw ex;
        } catch (RuntimeException ex) {
            log.warn("CUBE external auth context 调用异常", ex);
            throw new ApiException(
                    HttpStatus.BAD_GATEWAY,
                    "CUBE_UPSTREAM_ERROR",
                    "调用津点云统一认证接口失败，请稍后重试");
        }
    }

    private void ensureReady(String authorizationHeader) {
        QrStudioProperties.Cube cube = properties.getCube();
        if (!cube.isEnabled()) {
            throw new ApiException(
                    HttpStatus.SERVICE_UNAVAILABLE,
                    "CUBE_DISABLED",
                    "津点云对接未开启，无法校验登录身份");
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
                    "缺少登录 Token，无法校验津点云身份");
        }
    }

    private static Consumer<HttpHeaders> authHeaders(String authorizationHeader) {
        return headers -> headers.set(HttpHeaders.AUTHORIZATION, authorizationHeader.trim());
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

    private static ApiException mapUpstream(RestClientResponseException ex) {
        int status = ex.getStatusCode().value();
        String body = ex.getResponseBodyAsString();
        if (status == 403 && body.contains("EXTERNAL_APP_FORBIDDEN")) {
            return new ApiException(
                    HttpStatus.FORBIDDEN,
                    "NO_QR_PERMISSION",
                    "当前用户无权访问二维码系统");
        }
        if (status == 403 && body.contains("EXTERNAL_APP_NOT_REGISTERED")) {
            return new ApiException(
                    HttpStatus.SERVICE_UNAVAILABLE,
                    "EXTERNAL_APP_NOT_CONFIGURED",
                    "津点云尚未配置二维码外部应用");
        }
        // 网关偶发把 users-service 未认证透传成 500 + {"message":"Unauthenticated"}
        if (status == 401 || status == 403 || isUnauthenticatedBody(body)) {
            return new ApiException(
                    HttpStatus.UNAUTHORIZED,
                    "CUBE_UNAUTHORIZED",
                    "津点云登录已失效或无权限，请重新登录后重试");
        }
        if (status == 503 || status == 501) {
            return new ApiException(
                    HttpStatus.BAD_GATEWAY,
                    "CUBE_UNAVAILABLE",
                    "津点云系统服务暂不可用，请稍后重试");
        }
        return new ApiException(
                HttpStatus.BAD_GATEWAY,
                "CUBE_UPSTREAM_ERROR",
                "获取津点云身份失败，请稍后重试");
    }

    private static boolean isUnauthenticatedBody(String body) {
        if (!StringUtils.hasText(body)) {
            return false;
        }
        String text = body.trim();
        return text.contains("Unauthenticated")
                || text.contains("Missing or invalid Authorization header");
    }

    private static String truncate(String value) {
        if (!StringUtils.hasText(value)) {
            return "";
        }
        String text = value.trim();
        return text.length() <= 300 ? text : text.substring(0, 300);
    }
}
