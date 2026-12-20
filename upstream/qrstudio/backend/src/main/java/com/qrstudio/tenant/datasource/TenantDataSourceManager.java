package com.qrstudio.tenant.datasource;

import com.qrstudio.common.ApiException;
import com.qrstudio.tenant.provision.DatabaseProvisionProperties;
import com.qrstudio.tenant.provision.TenantJdbcUrls;
import com.zaxxer.hikari.HikariDataSource;
import java.util.Map;
import java.util.concurrent.ConcurrentHashMap;
import javax.sql.DataSource;
import org.springframework.beans.factory.annotation.Qualifier;
import org.springframework.http.HttpStatus;
import org.springframework.jdbc.core.JdbcTemplate;
import org.springframework.stereotype.Component;

/**
 * 按企业懒加载并缓存租户库连接池。
 *
 * <p>租户元数据（库名、状态）始终查 QRStudio 主库，主库用 {@code QR_DB_*} 账号；
 * 租户库是津点云的 {@code company_{companyId}}，用独立的 {@code QR_TENANT_DB_*} 账号连接。</p>
 */
@Component
public class TenantDataSourceManager {

    private final JdbcTemplate registryJdbcTemplate;
    private final DatabaseProvisionProperties databaseProperties;
    private final Map<Long, DataSource> cache = new ConcurrentHashMap<>();

    public TenantDataSourceManager(
            @Qualifier("registryJdbcTemplate") JdbcTemplate registryJdbcTemplate,
            DatabaseProvisionProperties databaseProperties) {
        this.registryJdbcTemplate = registryJdbcTemplate;
        this.databaseProperties = databaseProperties;
    }

    public DataSource resolve(long companyId) {
        return cache.computeIfAbsent(companyId, this::createDataSource);
    }

    public void evict(long companyId) {
        DataSource removed = cache.remove(companyId);
        if (removed instanceof HikariDataSource hikari) {
            hikari.close();
        }
    }

    private DataSource createDataSource(long companyId) {
        Map<String, Object> row;
        try {
            row = registryJdbcTemplate.queryForMap(
                    """
                    SELECT database_name, provision_status
                      FROM qr_tenant
                     WHERE company_id = ?
                       AND deleted_at IS NULL
                    """,
                    companyId);
        } catch (org.springframework.dao.EmptyResultDataAccessException ex) {
            throw new ApiException(HttpStatus.NOT_FOUND, "TENANT_NOT_FOUND", "企业尚未开通或已停用二维码库");
        }

        String status = String.valueOf(row.get("provision_status"));
        if (!"ready".equalsIgnoreCase(status)) {
            throw new ApiException(
                    HttpStatus.CONFLICT,
                    "TENANT_NOT_READY",
                    "企业库尚未就绪，当前状态=" + status);
        }

        // 库名以主库登记为准；登记值由 provisioning 写入，固定为 company_{companyId}。
        String databaseName = String.valueOf(row.get("database_name"));
        String jdbcUrl = TenantJdbcUrls.resolve(databaseProperties.getTenantJdbcUrlTemplate(), databaseName);

        HikariDataSource dataSource = new HikariDataSource();
        dataSource.setPoolName("qrstudio-tenant-" + companyId);
        dataSource.setJdbcUrl(jdbcUrl);
        dataSource.setUsername(databaseProperties.getTenantUsername());
        dataSource.setPassword(databaseProperties.getTenantPassword());
        dataSource.setMaximumPoolSize(5);
        dataSource.setMinimumIdle(0);
        return dataSource;
    }
}
