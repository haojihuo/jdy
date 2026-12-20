package com.qrstudio.tenant.context;

/**
 * 当前请求的企业上下文。未设置时数据源走注册库。
 *
 * <p>权威来源：认证开启后由津点云 Token 身份（{@code AuthContext}）经 {@link TenantContextFilter} 写入；
 * {@code X-Company-Id} 仅辅助校验，不能覆盖认证身份。未启用认证时仍可从请求头写入以便联调。</p>
 */
public final class TenantContext {

    private static final ThreadLocal<Long> COMPANY_ID = new ThreadLocal<>();

    private TenantContext() {
    }

    public static void setCompanyId(Long companyId) {
        COMPANY_ID.set(companyId);
    }

    public static Long getCompanyId() {
        return COMPANY_ID.get();
    }

    public static void clear() {
        COMPANY_ID.remove();
    }
}
