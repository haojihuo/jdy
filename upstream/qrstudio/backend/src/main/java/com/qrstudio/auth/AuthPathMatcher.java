package com.qrstudio.auth;

import com.qrstudio.market.MarketInternalPaths;
import jakarta.servlet.http.HttpServletRequest;
import java.util.Set;
import java.util.regex.Pattern;

/**
 * 不带登录也能访问的地址，逐条写死；没列在这里的一律要登录。
 *
 * <p>jdy2 2026-12-24：以前拿 getRequestURI() 的原文按前缀放行，{@code /api/v1/auth/..;/qr-configs}、
 * {@code /q/%2e%2e/api/v1/qr-configs} 这类写法会跳过登录检查。现在地址必须规整（没有编码、分号、反斜杠、
 * 双斜杠、点段，并且和容器规范化后的路径一致），而且要整条对上才放行。</p>
 */
public final class AuthPathMatcher {

    /** 登录三个口（各自验令牌）、健康检查两个口。加新的公开接口时在这里加整条地址，不要写前缀。 */
    private static final Set<String> EXACT = Set.of(
            "/api/v1/auth/bootstrap", "/api/v1/auth/me", "/api/v1/auth/logout",
            "/actuator/health", "/actuator/info");

    /** 扫码短链、短链图片、扫码演示页、字段码详情（用扫码人自己的登录凭证，服务里自己验）。 */
    private static final Pattern WITH_CODE = Pattern.compile(
            "/q/[A-Za-z0-9_-]+(/image)?|/scan-preview/[A-Za-z0-9_-]+|/api/v1/scan/field-codes/[A-Za-z0-9_-]+");

    private AuthPathMatcher() {
    }

    public static boolean isPublic(HttpServletRequest request) {
        return MarketInternalPaths.isCanonical(request) && isPublic(pathOf(request));
    }

    /** path 是去掉 context-path 的完整路径，不带查询串。过滤器里用上面那个，不要拿 getRequestURI() 直接传进来。 */
    public static boolean isPublic(String path) {
        if (path == null) {
            return false;
        }
        // jdy2-market: MG —— 市场内部口不走津点云 Bearer：口令、企业头由先执行的 MarketInternalTokenFilter 校验
        return MarketInternalPaths.matches(path) || EXACT.contains(path) || WITH_CODE.matcher(path).matches();
    }

    private static String pathOf(HttpServletRequest request) {
        String contextPath = request.getContextPath() == null ? "" : request.getContextPath();
        return request.getRequestURI().substring(contextPath.length());
    }
}
