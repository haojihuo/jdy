package com.qrstudio.auth;

/**
 * 免 Session 强制校验的公开路径（管理端仍由各 Controller 自行处理 auth）。
 */
public final class AuthPathMatcher {

    private AuthPathMatcher() {
    }

    public static boolean isPublic(String requestUri) {
        if (requestUri == null || requestUri.isBlank()) {
            return false;
        }
        String path = stripQuery(requestUri);
        // jdy2-market: MG —— 市场内部口（/internal/market/**）不走津点云 Bearer：口令、企业头由先执行的
        // MarketInternalTokenFilter（HIGHEST_PRECEDENCE+5）校验，两处用同一个 MarketInternalPaths.matches()
        if (com.qrstudio.market.MarketInternalPaths.matches(path)) {
            return true;
        }
        if (path.startsWith("/q/") || path.equals("/q")) {
            return true;
        }
        if (path.startsWith("/scan-preview/") || path.equals("/scan-preview")) {
            return true;
        }
        if (path.startsWith("/actuator/") || path.equals("/actuator")) {
            return true;
        }
        if (path.startsWith("/api/v1/auth/") || path.equals("/api/v1/auth")) {
            return true;
        }
        // 字段码详情用扫码人自己的登录凭证，不走二维码管理端权限。
        if (path.startsWith("/api/v1/scan/field-codes/") || path.equals("/api/v1/scan/field-codes")) {
            return true;
        }
        return false;
    }

    private static String stripQuery(String uri) {
        int q = uri.indexOf('?');
        return q >= 0 ? uri.substring(0, q) : uri;
    }
}
