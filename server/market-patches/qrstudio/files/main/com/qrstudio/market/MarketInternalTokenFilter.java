package com.qrstudio.market;

import com.fasterxml.jackson.databind.ObjectMapper;
import com.qrstudio.tenant.context.TenantContext;
import jakarta.servlet.FilterChain;
import jakarta.servlet.ServletException;
import jakarta.servlet.http.HttpServletRequest;
import jakarta.servlet.http.HttpServletResponse;
import java.io.IOException;
import java.net.InetAddress;
import java.nio.charset.StandardCharsets;
import java.security.MessageDigest;
import java.security.NoSuchAlgorithmException;
import java.util.List;
import java.util.Map;
import java.util.regex.Pattern;
import org.springframework.beans.factory.annotation.Value;
import org.springframework.core.Ordered;
import org.springframework.core.annotation.Order;
import org.springframework.http.HttpStatus;
import org.springframework.http.MediaType;
import org.springframework.stereotype.Component;
import org.springframework.web.filter.OncePerRequestFilter;

/**
 * jdy2-market: MG —— 应用市场内部口令过滤器（M3 §3.5 E3 方案 B：服务口令，不中转用户 token）。
 *
 * <p>只管 {@link MarketInternalPaths#PREFIX} 前缀；其他路径原样放行给上游的 AuthTokenFilter（津点云 Bearer）。
 * 排在 AuthTokenFilter（HIGHEST+10）和 TenantContextFilter（HIGHEST+20）之前：先在这里把口令、企业头验完，
 * 补丁后的 AuthPathMatcher 才把这个前缀当「不需要 Bearer」，TenantContextFilter 再按 X-Company-Id 切租户库。</p>
 *
 * <p>校验顺序（每一步不过就停）：
 * <ol>
 *   <li>路径不干净（编码 / 点段 / 分号 / 原文与规范化不一致）→ 404</li>
 *   <li>带反代头（X-Forwarded-*、X-Real-IP、Forwarded）或来源不是本机 → 404：这些口只给本机 installer，
 *       nginx 5174 的 {@code /qr/} 会把公网请求转到 9218，靠反代头把它们挡在门外（照 partner-notify 的做法）</li>
 *   <li>服务端没配口令（{@code jdy2.market.token} / 环境变量 {@code QRSTUDIO_MARKET_TOKEN} 为空）→ 403 MARKET_TOKEN_NOT_CONFIGURED</li>
 *   <li>没带或口令不对 → 403 FORBIDDEN（常量时间比较）</li>
 *   <li>X-Company-Id 缺失或不是正整数 → 422 VALIDATION_FAILED；企业只认这个头，请求体 / 查询串里的 company_id 一律不看</li>
 * </ol>
 */
@Component
@Order(Ordered.HIGHEST_PRECEDENCE + 5)
public class MarketInternalTokenFilter extends OncePerRequestFilter {

    public static final String TOKEN_HEADER = "X-Market-Internal-Token";
    public static final String COMPANY_HEADER = "X-Company-Id";
    public static final String USER_HEADER = "X-User-Id";
    public static final String SERVICE_HEADER = "X-Service-Name";
    public static final String ATTR_COMPANY_ID = MarketInternalTokenFilter.class.getName() + ".companyId";
    public static final String ATTR_USER_ID = MarketInternalTokenFilter.class.getName() + ".userId";

    /** 出现任一即视为经过反代（公网来的），直接 404。 */
    static final List<String> PROXY_HEADERS = List.of(
            "X-Forwarded-For", "X-Real-IP", "X-Forwarded-Host", "X-Forwarded-Prefix",
            "X-Forwarded-Proto", "X-Forwarded-Port", "Forwarded");

    private static final Pattern POSITIVE_ID = Pattern.compile("[1-9][0-9]{0,17}");
    private static final Pattern NON_NEGATIVE_ID = Pattern.compile("0|[1-9][0-9]{0,17}");

    private final byte[] expectedDigest;
    private final ObjectMapper objectMapper;

    public MarketInternalTokenFilter(
            @Value("${jdy2.market.token:${QRSTUDIO_MARKET_TOKEN:}}") String token,
            ObjectMapper objectMapper) {
        String trimmed = token == null ? "" : token.trim();
        // 只留摘要，不在内存里多留一份明文；空口令 = 未配置，一律拒绝
        this.expectedDigest = trimmed.isEmpty() ? null : sha256(trimmed);
        this.objectMapper = objectMapper;
    }

    @Override
    protected boolean shouldNotFilter(HttpServletRequest request) {
        return !MarketInternalPaths.touches(request);
    }

    @Override
    protected void doFilterInternal(HttpServletRequest request, HttpServletResponse response, FilterChain chain)
            throws ServletException, IOException {
        if (!MarketInternalPaths.isCanonical(request) || cameThroughProxy(request) || !fromLoopback(request)) {
            write(response, HttpStatus.NOT_FOUND, "NOT_FOUND", "Not Found", null);
            return;
        }
        if (expectedDigest == null) {
            write(response, HttpStatus.FORBIDDEN, "MARKET_TOKEN_NOT_CONFIGURED", "二维码服务未配置市场内部口令", null);
            return;
        }
        String provided = request.getHeader(TOKEN_HEADER);
        if (provided == null || provided.isBlank()
                || !MessageDigest.isEqual(expectedDigest, sha256(provided.trim()))) {
            write(response, HttpStatus.FORBIDDEN, "FORBIDDEN", "市场内部口令无效", null);
            return;
        }
        String rawCompany = request.getHeader(COMPANY_HEADER);
        if (rawCompany == null || !POSITIVE_ID.matcher(rawCompany.trim()).matches()) {
            write(response, HttpStatus.UNPROCESSABLE_ENTITY, "VALIDATION_FAILED", "缺少或无效的 X-Company-Id",
                    Map.of("errors", Map.of(COMPANY_HEADER, List.of("必须是正整数"))));
            return;
        }
        String rawUser = request.getHeader(USER_HEADER);
        long userId = 0L;
        if (rawUser != null && !rawUser.isBlank()) {
            if (!NON_NEGATIVE_ID.matcher(rawUser.trim()).matches()) {
                write(response, HttpStatus.UNPROCESSABLE_ENTITY, "VALIDATION_FAILED", "无效的 X-User-Id",
                        Map.of("errors", Map.of(USER_HEADER, List.of("必须是非负整数"))));
                return;
            }
            userId = Long.parseLong(rawUser.trim());
        }
        long companyId = Long.parseLong(rawCompany.trim());
        request.setAttribute(ATTR_COMPANY_ID, companyId);
        request.setAttribute(ATTR_USER_ID, userId);
        // TenantContextFilter 随后也会按同一个头写入；这里先写一次，保证不依赖它的实现细节
        TenantContext.setCompanyId(companyId);
        try {
            chain.doFilter(request, response);
        } finally {
            TenantContext.clear();
        }
    }

    private static boolean cameThroughProxy(HttpServletRequest request) {
        for (String header : PROXY_HEADERS) {
            if (request.getHeader(header) != null) {
                return true;
            }
        }
        return false;
    }

    /** 9218 本来只绑 127.0.0.1；再查一次来源，防将来有人把 server.address 改成 0.0.0.0。 */
    private static boolean fromLoopback(HttpServletRequest request) {
        String remote = request.getRemoteAddr();
        if (remote == null || remote.isBlank()) {
            return false;
        }
        try {
            return InetAddress.getByName(remote).isLoopbackAddress();
        } catch (Exception ex) {
            return false;
        }
    }

    private static byte[] sha256(String value) {
        try {
            return MessageDigest.getInstance("SHA-256").digest(value.getBytes(StandardCharsets.UTF_8));
        } catch (NoSuchAlgorithmException ex) {
            throw new IllegalStateException(ex);
        }
    }

    private void write(HttpServletResponse response, HttpStatus status, String code, String message, Object data)
            throws IOException {
        response.setStatus(status.value());
        response.setCharacterEncoding("UTF-8");
        response.setContentType(MediaType.APPLICATION_JSON_VALUE);
        objectMapper.writeValue(response.getWriter(), MarketResponse.error(code, message, data));
    }
}
