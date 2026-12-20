package com.qrstudio.tenant.provision;

import org.flywaydb.core.Flyway;
import org.springframework.stereotype.Service;

/**
 * 在津点云企业库中执行 QRStudio 自己的租户迁移。
 *
 * <p>企业库为 QRStudio 与津点云共用，因此这里只做两件受限的事：</p>
 * <ul>
 *   <li>迁移历史独立记在 {@code qr_flyway_schema_history}，绝不读写津点云的
 *       {@code flyway_schema_history}</li>
 *   <li>{@code baselineOnMigrate} 打开：企业库里已有津点云的表，首次执行时按空基线建立
 *       QRStudio 自己的历史表，再补齐 {@code classpath:db/migration/tenant} 下的版本</li>
 * </ul>
 *
 * <p>迁移脚本只创建 {@code qr_} 前缀的表，不改动津点云已有表。</p>
 */
@Service
public class TenantDatabaseMigrationService {

    static final String TENANT_MIGRATION_LOCATION = "classpath:db/migration/tenant";
    static final String TENANT_HISTORY_TABLE = "qr_flyway_schema_history";
    static final String TENANT_BASELINE_VERSION = "0";

    public void migrate(String jdbcUrl, String username, String password) {
        configure(jdbcUrl, username, password).migrate();
    }

    Flyway configure(String jdbcUrl, String username, String password) {
        if (jdbcUrl == null || !jdbcUrl.startsWith("jdbc:mysql://")) {
            throw new IllegalArgumentException("企业库 JDBC 地址必须是 MySQL 地址");
        }

        return Flyway.configure()
            .dataSource(jdbcUrl, username, password)
            .locations(TENANT_MIGRATION_LOCATION)
            .table(TENANT_HISTORY_TABLE)
            .baselineOnMigrate(true)
            .baselineVersion(TENANT_BASELINE_VERSION)
            .validateOnMigrate(true)
            .connectRetries(3)
            .load();
    }
}
