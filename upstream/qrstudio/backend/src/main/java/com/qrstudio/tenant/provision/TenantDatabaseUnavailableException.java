package com.qrstudio.tenant.provision;

/**
 * 津点云企业库不存在或当前无法连接。
 *
 * <p>{@code missing=true} 表示库确实不存在（MySQL 1049），此时应由津点云侧确认企业是否已创建，
 * QRStudio 不会代为建库。</p>
 */
public class TenantDatabaseUnavailableException extends RuntimeException {

    private final boolean missing;

    public TenantDatabaseUnavailableException(boolean missing, String message, Throwable cause) {
        super(message, cause);
        this.missing = missing;
    }

    public boolean isMissing() {
        return missing;
    }
}
