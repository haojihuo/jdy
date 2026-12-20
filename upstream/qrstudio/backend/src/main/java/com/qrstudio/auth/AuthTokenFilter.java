package com.qrstudio.auth;

import com.fasterxml.jackson.databind.ObjectMapper;
import com.qrstudio.auth.service.AuthService;
import com.qrstudio.common.ApiException;
import com.qrstudio.common.ErrorBody;
import com.qrstudio.config.QrStudioProperties;
import jakarta.servlet.FilterChain;
import jakarta.servlet.ServletException;
import jakarta.servlet.http.HttpServletRequest;
import jakarta.servlet.http.HttpServletResponse;
import java.io.IOException;
import org.springframework.boot.autoconfigure.condition.ConditionalOnProperty;
import org.springframework.core.Ordered;
import org.springframework.core.annotation.Order;
import org.springframework.http.HttpHeaders;
import org.springframework.http.HttpStatus;
import org.springframework.http.MediaType;
import org.springframework.stereotype.Component;
import org.springframework.util.StringUtils;
import org.springframework.web.filter.OncePerRequestFilter;

/**
 * 管理端请求：用当前津点云 Bearer 调统一外部认证接口，写入 {@link AuthContext}。
 * <p>无二维码 Session / Cookie。须排在 {@link com.qrstudio.tenant.context.TenantContextFilter} 之前。</p>
 */
@Component
@Order(Ordered.HIGHEST_PRECEDENCE + 10)
@ConditionalOnProperty(prefix = "qrstudio.auth", name = "enabled", havingValue = "true")
public class AuthTokenFilter extends OncePerRequestFilter {

    private final AuthService authService;
    private final QrStudioProperties properties;
    private final ObjectMapper objectMapper;

    public AuthTokenFilter(AuthService authService, QrStudioProperties properties, ObjectMapper objectMapper) {
        this.authService = authService;
        this.properties = properties;
        this.objectMapper = objectMapper;
    }

    @Override
    protected boolean shouldNotFilter(HttpServletRequest request) {
        // CORS 预检不带 Token，必须放行（真正鉴权由后续 GET/POST 完成）
        if ("OPTIONS".equalsIgnoreCase(request.getMethod())) {
            return true;
        }
        return AuthPathMatcher.isPublic(request.getRequestURI());
    }

    @Override
    protected void doFilterInternal(
            HttpServletRequest request,
            HttpServletResponse response,
            FilterChain filterChain) throws ServletException, IOException {
        try {
            String authorization = resolveAuthorization(request);
            AuthPrincipal principal;
            try {
                principal = authService.authenticate(authorization);
            } catch (ApiException ex) {
                writeError(
                        response,
                        ex.getStatus() == null ? HttpStatus.UNAUTHORIZED : ex.getStatus(),
                        ex.getCode() == null ? "CUBE_UNAUTHORIZED" : ex.getCode(),
                        ex.getMessage() == null ? "认证失败" : ex.getMessage());
                return;
            }
            AuthContext.setPrincipal(principal);
            filterChain.doFilter(request, response);
        } finally {
            AuthContext.clear();
        }
    }

    private String resolveAuthorization(HttpServletRequest request) {
        String header = request.getHeader(HttpHeaders.AUTHORIZATION);
        if (StringUtils.hasText(header)) {
            return header.trim();
        }
        String localToken = properties.getCube().getLocalBearerToken();
        if (StringUtils.hasText(localToken)) {
            String token = localToken.trim();
            return token.regionMatches(true, 0, "Bearer ", 0, 7) ? token : "Bearer " + token;
        }
        return null;
    }

    private void writeError(HttpServletResponse response, HttpStatus status, String code, String message)
            throws IOException {
        response.setStatus(status.value());
        response.setCharacterEncoding("UTF-8");
        response.setContentType(MediaType.APPLICATION_JSON_VALUE);
        objectMapper.writeValue(response.getWriter(), ErrorBody.of(message, code, null));
    }
}
