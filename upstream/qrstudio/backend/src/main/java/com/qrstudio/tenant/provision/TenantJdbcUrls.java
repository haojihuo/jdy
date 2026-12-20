package com.qrstudio.tenant.provision;

import java.util.Locale;

/**
 * 由库名和配置模板拼出租户库 JDBC 地址。
 *
 * <p>企业库由津点云 company-service 创建，QRStudio 只连接已存在的库，
 * 因此这里显式拒绝带自动建库参数的连接串。</p>
 */
public final class TenantJdbcUrls {

    private static final String MYSQL_PREFIX = "jdbc:mysql://";
    private static final String AUTO_CREATE_FLAG = "createdatabaseifnotexist=true";

    private TenantJdbcUrls() {
    }

    public static String resolve(String urlTemplate, String databaseName) {
        if (urlTemplate == null || urlTemplate.isBlank()) {
            throw new IllegalStateException("未配置 qrstudio.database.tenant-jdbc-url-template");
        }
        if (databaseName == null || databaseName.isBlank()) {
            throw new IllegalArgumentException("租户库名称不能为空");
        }
        String url = String.format(Locale.ROOT, urlTemplate, databaseName);
        if (!url.startsWith(MYSQL_PREFIX)) {
            throw new IllegalStateException("租户库 JDBC 地址必须是 MySQL 地址");
        }
        if (url.toLowerCase(Locale.ROOT).replace(" ", "").contains(AUTO_CREATE_FLAG)) {
            throw new IllegalStateException(
                    "租户库连接串禁止开启 createDatabaseIfNotExist：企业库由津点云创建");
        }
        return url;
    }
}
