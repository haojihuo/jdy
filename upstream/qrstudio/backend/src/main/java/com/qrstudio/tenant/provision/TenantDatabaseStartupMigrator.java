package com.qrstudio.tenant.provision;

import com.qrstudio.tenant.datasource.TenantDataSourceManager;
import java.util.List;
import java.util.Map;
import org.slf4j.Logger;
import org.slf4j.LoggerFactory;
import org.springframework.beans.factory.annotation.Qualifier;
import org.springframework.boot.ApplicationArguments;
import org.springframework.boot.ApplicationRunner;
import org.springframework.core.annotation.Order;
import org.springframework.jdbc.core.JdbcTemplate;
import org.springframework.stereotype.Component;

/**
 * 后端启动后，对已登记企业的津点云企业库补齐 QRStudio 缺失的 {@code qr_} 表迁移。
 *
 * <p>处理 {@code ready} 与 {@code failed}：失败企业下次启动可重试；迁移失败会把该企业标为
 * {@code failed}，切库层拒绝访问，避免继续使用旧表结构。库名一律按 {@code company_{companyId}}
 * 推导，历史登记的独立库（{@code qr_company_*}）会在这里被改指向津点云企业库；旧库本身不删除。</p>
 */
@Component
@Order(TenantDatabaseStartupMigrator.ORDER)
public class TenantDatabaseStartupMigrator implements ApplicationRunner {

    static final int ORDER = 100;

    private static final Logger log = LoggerFactory.getLogger(TenantDatabaseStartupMigrator.class);

    private final JdbcTemplate registryJdbcTemplate;
    private final TenantDatabaseMigrationService migrationService;
    private final TenantDatabaseChecker databaseChecker;
    private final DatabaseProvisionProperties databaseProperties;
    private final TenantDataSourceManager tenantDataSourceManager;

    public TenantDatabaseStartupMigrator(
            @Qualifier("registryJdbcTemplate") JdbcTemplate registryJdbcTemplate,
            TenantDatabaseMigrationService migrationService,
            TenantDatabaseChecker databaseChecker,
            DatabaseProvisionProperties databaseProperties,
            TenantDataSourceManager tenantDataSourceManager) {
        this.registryJdbcTemplate = registryJdbcTemplate;
        this.migrationService = migrationService;
        this.databaseChecker = databaseChecker;
        this.databaseProperties = databaseProperties;
        this.tenantDataSourceManager = tenantDataSourceManager;
    }

    @Override
    public void run(ApplicationArguments args) {
        List<Map<String, Object>> tenants = registryJdbcTemplate.queryForList(
                """
                SELECT company_id
                  FROM qr_tenant
                 WHERE provision_status IN ('ready', 'failed')
                   AND deleted_at IS NULL
                 ORDER BY company_id
                """);

        if (tenants.isEmpty()) {
            log.info("启动企业库迁移：当前没有待迁移企业，跳过");
            return;
        }

        int successCount = 0;
        int failureCount = 0;
        log.info("启动企业库迁移：共 {} 个企业", tenants.size());

        for (Map<String, Object> tenant : tenants) {
            long companyId = ((Number) tenant.get("company_id")).longValue();
            String databaseName = databaseProperties.tenantDatabaseName(companyId);
            try {
                String jdbcUrl =
                        TenantJdbcUrls.resolve(databaseProperties.getTenantJdbcUrlTemplate(), databaseName);
                databaseChecker.assertAvailable(
                        jdbcUrl,
                        databaseProperties.getTenantUsername(),
                        databaseProperties.getTenantPassword());
                migrationService.migrate(
                        jdbcUrl,
                        databaseProperties.getTenantUsername(),
                        databaseProperties.getTenantPassword());
                markReady(companyId, databaseName);
                tenantDataSourceManager.evict(companyId);
                successCount++;
                log.info("企业库迁移成功：companyId={}, database={}", companyId, databaseName);
            } catch (Exception exception) {
                markFailed(companyId, exception);
                tenantDataSourceManager.evict(companyId);
                failureCount++;
                log.error(
                        "企业库迁移失败，已标记为不可用：companyId={}, database={}",
                        companyId,
                        databaseName,
                        exception);
            }
        }

        if (failureCount == 0) {
            log.info("启动企业库迁移完成：成功 {}", successCount);
        } else {
            log.warn("启动企业库迁移完成：成功 {}, 失败 {}（失败企业不可访问）", successCount, failureCount);
        }
    }

    private void markReady(long companyId, String databaseName) {
        registryJdbcTemplate.update(
                """
                UPDATE qr_tenant
                   SET provision_status = 'ready',
                       provision_error = NULL,
                       database_name = ?,
                       updated_at = CURRENT_TIMESTAMP(3)
                 WHERE company_id = ?
                """,
                databaseName,
                companyId);
    }

    private void markFailed(long companyId, Exception exception) {
        registryJdbcTemplate.update(
                """
                UPDATE qr_tenant
                   SET provision_status = 'failed',
                       provision_error = ?,
                       updated_at = CURRENT_TIMESTAMP(3)
                 WHERE company_id = ?
                """,
                safeErrorMessage(exception),
                companyId);
    }

    private static String safeErrorMessage(Exception exception) {
        String message = exception.getMessage();
        if (message == null || message.isBlank()) {
            message = exception.getClass().getSimpleName();
        }
        return message.length() <= 1000 ? message : message.substring(0, 1000);
    }
}
