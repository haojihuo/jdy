package com.qrstudio.auth;

/**
 * 当前请求的认证上下文（由 {@link AuthTokenFilter} 写入）。
 * <p>直接复用津点云 Token，无二维码自建 Session。</p>
 */
public final class AuthContext {

    private static final ThreadLocal<AuthPrincipal> PRINCIPAL = new ThreadLocal<>();

    private AuthContext() {
    }

    public static void setPrincipal(AuthPrincipal principal) {
        PRINCIPAL.set(principal);
    }

    public static AuthPrincipal getPrincipal() {
        return PRINCIPAL.get();
    }

    public static Long getUserId() {
        AuthPrincipal principal = PRINCIPAL.get();
        return principal == null ? null : principal.getUserId();
    }

    public static Long getCompanyId() {
        AuthPrincipal principal = PRINCIPAL.get();
        return principal == null ? null : principal.getCompanyId();
    }

    public static String operatorIdOr(String fallback) {
        Long userId = getUserId();
        if (userId == null) {
            return fallback;
        }
        return String.valueOf(userId);
    }

    public static String operatorNameOr(String fallback) {
        AuthPrincipal principal = PRINCIPAL.get();
        if (principal == null) {
            return fallback;
        }
        String name = principal.getUsername();
        return name == null || name.isBlank() ? fallback : name;
    }

    public static void clear() {
        PRINCIPAL.remove();
    }
}
