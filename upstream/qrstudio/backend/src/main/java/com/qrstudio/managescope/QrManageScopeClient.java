package com.qrstudio.managescope;

import com.fasterxml.jackson.databind.JsonNode;
import com.qrstudio.auth.AuthContext;
import com.qrstudio.auth.AuthTokenFingerprint;
import com.qrstudio.common.ApiException;
import com.qrstudio.config.QrStudioProperties;
import com.qrstudio.tenant.context.TenantContext;
import java.util.HashSet;
import java.util.Map;
import java.util.Objects;
import java.util.Set;
import java.util.concurrent.ConcurrentHashMap;
import org.slf4j.Logger;
import org.slf4j.LoggerFactory;
import org.springframework.http.HttpHeaders;
import org.springframework.http.HttpStatus;
import org.springframework.http.client.SimpleClientHttpRequestFactory;
import org.springframework.stereotype.Component;
import org.springframework.util.StringUtils;
import org.springframework.web.client.RestClient;

/** jdy2-qr-scope：拿登录人自己的凭证问网关他能管什么，记 15 秒。问不到就报错，不放行。 */
@Component
public class QrManageScopeClient {

    private static final Logger log = LoggerFactory.getLogger(QrManageScopeClient.class);
    private static final long TTL_MILLIS = 15_000L;
    private static final int MAX_ENTRIES = 1000;

    private record Entry(QrManageScope scope, long expiresAt) {
    }

    private final QrStudioProperties properties;
    private final RestClient.Builder restClientBuilder;
    private final Map<String, Entry> cache = new ConcurrentHashMap<>();

    public QrManageScopeClient(QrStudioProperties properties, RestClient.Builder restClientBuilder) {
        this.properties = properties;
        this.restClientBuilder = restClientBuilder;
    }

    public boolean enabled() {
        return properties.getCube().isEnabled();
    }

    public QrManageScope fetch(String authorization) {
        String token = StringUtils.hasText(authorization) ? authorization.trim()
                : StringUtils.hasText(properties.getCube().getLocalBearerToken())
                        ? "Bearer " + properties.getCube().getLocalBearerToken().trim() : "";
        if (token.isEmpty()) {
            throw new ApiException(HttpStatus.UNAUTHORIZED, "UNAUTHORIZED", "请先登录");
        }
        Long companyId = TenantContext.getCompanyId();
        String key = AuthTokenFingerprint.fromAuthorization(token) + ":" + companyId;
        long now = System.currentTimeMillis();
        Entry hit = cache.get(key);
        if (hit != null && hit.expiresAt() > now) {
            return hit.scope();
        }
        JsonNode body;
        try {
            body = client().get().uri("/api/v1/auth/manage-scope?for=qr")
                    .header(HttpHeaders.AUTHORIZATION, token)
                    .header(HttpHeaders.ACCEPT, "application/json")
                    .retrieve().body(JsonNode.class);
        } catch (RuntimeException ex) {
            log.warn("jdy2-qr-scope：问不到管理范围 {}", ex.getMessage());
            throw unavailable();
        }
        // 范围必须就是这个人、这家企业的，否则当作没问到
        if (body == null || !body.path("super").isBoolean() || companyId == null
                || body.path("company_id").asLong() != companyId
                || AuthContext.getUserId() != null && !Objects.equals(body.path("user_id").asLong(), AuthContext.getUserId())) {
            log.warn("jdy2-qr-scope：管理范围的内容对不上，按没问到处理");
            throw unavailable();
        }
        QrManageScope scope = new QrManageScope(body.path("super").asBoolean(false), body.path("maintain").asBoolean(false),
                ids(body.path("design_ids")), ids(body.path("enter_ids")));
        if (cache.size() >= MAX_ENTRIES) {
            cache.values().removeIf(entry -> entry.expiresAt() <= now);
            if (cache.size() >= MAX_ENTRIES) {
                cache.clear();
            }
        }
        cache.put(key, new Entry(scope, now + TTL_MILLIS));
        return scope;
    }

    private static ApiException unavailable() {
        return new ApiException(HttpStatus.BAD_GATEWAY, "MANAGE_SCOPE_UNAVAILABLE", "暂时无法核对权限，请稍后再试");
    }

    private static Set<String> ids(JsonNode node) {
        Set<String> out = new HashSet<>();
        node.forEach(item -> out.add(item.asText()));
        return Set.copyOf(out);
    }

    private RestClient client() {
        QrStudioProperties.Cube cube = properties.getCube();
        SimpleClientHttpRequestFactory factory = new SimpleClientHttpRequestFactory();
        factory.setConnectTimeout(Math.max(cube.getConnectTimeoutMs(), 500));
        factory.setReadTimeout(Math.max(cube.getReadTimeoutMs(), 500));
        String baseUrl = cube.getBaseUrl().trim();
        return restClientBuilder.clone()
                .baseUrl(baseUrl.endsWith("/") ? baseUrl.substring(0, baseUrl.length() - 1) : baseUrl)
                .requestFactory(factory).build();
    }
}
