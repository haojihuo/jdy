package com.qrstudio.auth;

/**
 * 当前请求已通过津点云统一外部认证、允许进入二维码应用的用户。
 * <p>不持久化；不持有完整 Token，仅保留指纹便于短时缓存键。</p>
 */
public final class AuthPrincipal {

    private final long userId;
    private final long companyId;
    private final String username;
    private final String companyName;
    private final String tokenFingerprint;

    public AuthPrincipal(
            long userId,
            long companyId,
            String username,
            String companyName,
            String tokenFingerprint) {
        this.userId = userId;
        this.companyId = companyId;
        this.username = username == null ? "" : username;
        this.companyName = companyName == null ? "" : companyName;
        this.tokenFingerprint = tokenFingerprint;
    }

    public long getUserId() {
        return userId;
    }

    public long getCompanyId() {
        return companyId;
    }

    public String getUsername() {
        return username;
    }

    public String getCompanyName() {
        return companyName;
    }

    public String getTokenFingerprint() {
        return tokenFingerprint;
    }
}
