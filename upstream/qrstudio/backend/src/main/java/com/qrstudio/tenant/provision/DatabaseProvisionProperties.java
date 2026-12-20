package com.qrstudio.tenant.provision;

import org.springframework.boot.context.properties.ConfigurationProperties;

/**
 * 租户库连接配置。
 *
 * <p>QRStudio 不再拥有独立的二维码租户库，所有环境统一复用津点云已创建的
 * {@code company_{companyId}}。库名前缀因此固定，不开放配置；QRStudio 也不创建数据库，
 * 只在已存在的企业库中维护自己的 {@code qr_} 表。</p>
 */
@ConfigurationProperties(prefix = "qrstudio.database")
public class DatabaseProvisionProperties {

    /** 津点云企业库固定命名规则，不允许被配置覆盖。 */
    public static final String TENANT_DATABASE_PREFIX = "company_";

    private String tenantJdbcUrlTemplate;
    private String tenantUsername;
    private String tenantPassword;

    public String getTenantJdbcUrlTemplate() {
        return tenantJdbcUrlTemplate;
    }

    public void setTenantJdbcUrlTemplate(String tenantJdbcUrlTemplate) {
        this.tenantJdbcUrlTemplate = tenantJdbcUrlTemplate;
    }

    public String getTenantUsername() {
        return tenantUsername;
    }

    public void setTenantUsername(String tenantUsername) {
        this.tenantUsername = tenantUsername;
    }

    public String getTenantPassword() {
        return tenantPassword;
    }

    public void setTenantPassword(String tenantPassword) {
        this.tenantPassword = tenantPassword;
    }

    public String getTenantDatabasePrefix() {
        return TENANT_DATABASE_PREFIX;
    }

    /** 按津点云命名规则推导企业库名。 */
    public String tenantDatabaseName(long companyId) {
        return TENANT_DATABASE_PREFIX + companyId;
    }
}
