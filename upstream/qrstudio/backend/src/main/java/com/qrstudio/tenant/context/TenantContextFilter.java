package com.qrstudio.tenant.context;

import com.fasterxml.jackson.databind.ObjectMapper;
import com.qrstudio.auth.AuthContext;
import com.qrstudio.auth.AuthPrincipal;
import com.qrstudio.common.ErrorBody;
import jakarta.servlet.FilterChain;
import jakarta.servlet.ServletException;
import jakarta.servlet.http.HttpServletRequest;
import jakarta.servlet.http.HttpServletResponse;
import java.io.IOException;
import org.springframework.core.Ordered;
import org.springframework.core.annotation.Order;
import org.springframework.http.HttpStatus;
import org.springframework.http.MediaType;
import org.springframework.stereotype.Component;
import org.springframework.web.filter.OncePerRequestFilter;

/**
 * 写入租户上下文；请求结束务必清理，避免线程复用串库。
 *
 * <ul>
 *   <li>存在 {@link AuthContext}：companyId 以津点云身份为准；
 *       请求头 {@code X-Company-Id} 仅作辅助校验，不一致则拒绝。</li>
 *   <li>无认证上下文（未启用认证、公开路径、auth 接口）：可从请求头写入以便联调/扫码路由。</li>
 * </ul>
 */
@Component
@Order(Ordered.HIGHEST_PRECEDENCE + 20)
public class TenantContextFilter extends OncePerRequestFilter {

    public static final String COMPANY_ID_HEADER = "X-Company-Id";
    public static final String USER_ID_HEADER = "X-User-Id";

    private final ObjectMapper objectMapper;

    public TenantContextFilter(ObjectMapper objectMapper) {
        this.objectMapper = objectMapper;
    }

    @Override
    protected void doFilterInternal(
            HttpServletRequest request,
            HttpServletResponse response,
            FilterChain filterChain) throws ServletException, IOException {
        try {
            AuthPrincipal principal = AuthContext.getPrincipal();
            if (principal != null) {
                if (!applyAuthTenant(request, response, principal)) {
                    return;
                }
            } else if (!applyHeaderTenant(request, response)) {
                return;
            }
            filterChain.doFilter(request, response);
        } finally {
            TenantContext.clear();
        }
    }

    private boolean applyAuthTenant(
            HttpServletRequest request, HttpServletResponse response, AuthPrincipal principal) throws IOException {
        long authCompanyId = principal.getCompanyId();
        TenantContext.setCompanyId(authCompanyId);

        String raw = request.getHeader(COMPANY_ID_HEADER);
        if (raw == null || raw.isBlank()) {
            return true;
        }
        long headerCompanyId;
        try {
            headerCompanyId = Long.parseLong(raw.trim());
        } catch (NumberFormatException ex) {
            writeError(response, HttpStatus.BAD_REQUEST, "INVALID_COMPANY_ID", "X-Company-Id 格式无效");
            return false;
        }
        if (headerCompanyId <= 0) {
            writeError(response, HttpStatus.BAD_REQUEST, "INVALID_COMPANY_ID", "X-Company-Id 必须为正整数");
            return false;
        }
        if (headerCompanyId != authCompanyId) {
            writeError(
                    response,
                    HttpStatus.FORBIDDEN,
                    "COMPANY_MISMATCH",
                    "请求企业与当前登录企业不一致");
            return false;
        }
        return true;
    }

    private boolean applyHeaderTenant(HttpServletRequest request, HttpServletResponse response) throws IOException {
        String raw = request.getHeader(COMPANY_ID_HEADER);
        if (raw == null || raw.isBlank()) {
            return true;
        }
        long companyId;
        try {
            companyId = Long.parseLong(raw.trim());
        } catch (NumberFormatException ex) {
            writeError(response, HttpStatus.BAD_REQUEST, "INVALID_COMPANY_ID", "X-Company-Id 格式无效");
            return false;
        }
        if (companyId <= 0) {
            writeError(response, HttpStatus.BAD_REQUEST, "INVALID_COMPANY_ID", "X-Company-Id 必须为正整数");
            return false;
        }
        TenantContext.setCompanyId(companyId);
        return true;
    }

    private void writeError(HttpServletResponse response, HttpStatus status, String code, String message)
            throws IOException {
        response.setStatus(status.value());
        response.setCharacterEncoding("UTF-8");
        response.setContentType(MediaType.APPLICATION_JSON_VALUE);
        objectMapper.writeValue(response.getWriter(), ErrorBody.of(message, code, null));
    }
}
