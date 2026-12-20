package com.qrstudio.tenant.provision;

import com.qrstudio.common.ApiException;
import java.util.Map;
import java.util.concurrent.ConcurrentHashMap;
import java.util.UUID;
import java.util.regex.Pattern;
import org.slf4j.Logger;
import org.slf4j.LoggerFactory;
import org.springframework.dao.EmptyResultDataAccessException;
import org.springframework.beans.factory.annotation.Qualifier;
import org.springframework.jdbc.core.JdbcTemplate;
import org.springframework.stereotype.Service;
import org.springframework.http.HttpStatus;

/**
 * 在津点云已创建的企业库 {@code company_{companyId}} 中初始化 QRStudio 自己的 {@code qr_} 表。
 *
 * <p>该服务不创建、不删除任何数据库：企业库由津点云 company-service 负责。QRStudio 只做三件事：
 * 探测企业库是否存在且可连接、执行自己的租户 Flyway 迁移、在主库 {@code qr_tenant} 中登记
 * {@code database_name=company_{companyId}} 与 {@code provision_status=ready}。</p>
 */
@Service
public class TenantDatabaseProvisionService {

    private static final Logger log = LoggerFactory.getLogger(TenantDatabaseProvisionService.class);
    private static final Pattern SAFE_DATABASE_NAME = Pattern.compile("[a-zA-Z0-9_]+");
    private static final String SAFE_TENANT_NAME_PREFIX = "津点云企业-";
    private static final String TENANT_PROVISION_IN_PROGRESS_CODE = "TENANT_PROVISION_IN_PROGRESS";
    private static final String TENANT_PROVISION_FAILED_CODE = "TENANT_PROVISION_FAILED";
    private static final String TENANT_DATABASE_MISSING_CODE = "TENANT_DATABASE_MISSING";
    private static final String TENANT_DATABASE_UNREACHABLE_CODE = "TENANT_DATABASE_UNREACHABLE";

    private final JdbcTemplate registryJdbcTemplate;
    private final TenantDatabaseMigrationService migrationService;
    private final TenantDatabaseChecker databaseChecker;
    private final DatabaseProvisionProperties properties;

    /**
     * 避免同一 JVM 内并发重复迁移：同 companyId 同一时刻只允许一个线程初始化。
     *
     * <p>跨实例幂等依赖 Flyway 的天然幂等能力，这里只处理同进程并发。</p>
     */
    private final ConcurrentHashMap<Long, Object> provisionLocks = new ConcurrentHashMap<>();

    public TenantDatabaseProvisionService(
        @Qualifier("registryJdbcTemplate") JdbcTemplate registryJdbcTemplate,
        TenantDatabaseMigrationService migrationService,
        TenantDatabaseChecker databaseChecker,
        DatabaseProvisionProperties properties
    ) {
        this.registryJdbcTemplate = registryJdbcTemplate;
        this.migrationService = migrationService;
        this.databaseChecker = databaseChecker;
        this.properties = properties;
    }

    /**
     * 确保当前 companyId 的二维码表已在津点云企业库中就绪。
     *
     * <ul>
     *   <li>已 ready 且登记库名就是 {@code company_{companyId}}：直接返回</li>
     *   <li>无记录 / failed / 登记的仍是旧独立库名：连接企业库并执行 QRStudio 迁移</li>
     *   <li>creating、pending：短时等待；超时返回明确错误</li>
     * </ul>
     */
    public void ensureProvisioned(long companyId, String tenantName) {
        if (companyId <= 0) {
            throw new IllegalArgumentException("companyId 必须为正整数");
        }
        String safeTenantName = (tenantName == null || tenantName.isBlank())
                ? (SAFE_TENANT_NAME_PREFIX + companyId)
                : tenantName.trim();
        String expectedDatabaseName = properties.tenantDatabaseName(companyId);

        Object lock = provisionLocks.computeIfAbsent(companyId, k -> new Object());
        synchronized (lock) {
            TenantRegistration registration = readRegistration(companyId);
            if (registration == null || registration.isFailed()) {
                tryInitialize(companyId, safeTenantName);
                return;
            }
            if (registration.isReady()) {
                if (expectedDatabaseName.equals(registration.databaseName())) {
                    return;
                }
                // 历史上登记的是独立二维码库（qr_company_*），改指向津点云企业库并补建 qr_ 表。
                log.info(
                        "租户库指向切换：companyId={}, 旧库={}, 新库={}",
                        companyId,
                        registration.databaseName(),
                        expectedDatabaseName);
                tryInitialize(companyId, safeTenantName);
                return;
            }

            // creating/pending 等：短时等待，避免触发上层通用 500。
            waitUntilReadyOrFailed(companyId, safeTenantName);
        }
    }

    /**
     * 连接已有企业库并执行 QRStudio 租户迁移，成功后登记为 ready。
     */
    private void initialize(long companyId, String tenantName) {
        String databaseName = properties.tenantDatabaseName(companyId);
        assertSafeDatabaseName(databaseName);
        String jdbcUrl = TenantJdbcUrls.resolve(properties.getTenantJdbcUrlTemplate(), databaseName);

        registryJdbcTemplate.update(
            """
            INSERT INTO qr_tenant (
                company_id, tenant_key, tenant_name, database_name,
                provision_status, created_at, updated_at
            ) VALUES (?, ?, ?, ?, 'pending', CURRENT_TIMESTAMP(3), CURRENT_TIMESTAMP(3))
            ON DUPLICATE KEY UPDATE
                tenant_name = VALUES(tenant_name),
                database_name = VALUES(database_name),
                deleted_at = NULL,
                updated_at = CURRENT_TIMESTAMP(3)
            """,
            companyId,
            UUID.randomUUID().toString().replace("-", "").substring(0, 20),
            tenantName.trim(),
            databaseName
        );

        registryJdbcTemplate.update(
            """
            UPDATE qr_tenant
               SET provision_status = 'creating',
                   provision_error = NULL,
                   deleted_at = NULL,
                   updated_at = CURRENT_TIMESTAMP(3)
             WHERE company_id = ?
            """,
            companyId
        );

        try {
            databaseChecker.assertAvailable(
                jdbcUrl, properties.getTenantUsername(), properties.getTenantPassword());
            migrationService.migrate(
                jdbcUrl, properties.getTenantUsername(), properties.getTenantPassword());

            registryJdbcTemplate.update(
                """
                UPDATE qr_tenant
                   SET provision_status = 'ready',
                       provision_error = NULL,
                       deleted_at = NULL,
                       provisioned_at = COALESCE(provisioned_at, CURRENT_TIMESTAMP(3)),
                       updated_at = CURRENT_TIMESTAMP(3)
                 WHERE company_id = ?
                """,
                companyId
            );
        } catch (RuntimeException exception) {
            registryJdbcTemplate.update(
                """
                UPDATE qr_tenant
                   SET provision_status = 'failed',
                       provision_error = ?,
                       updated_at = CURRENT_TIMESTAMP(3)
                 WHERE company_id = ?
                """,
                safeErrorMessage(exception),
                companyId
            );
            throw toApiException(databaseName, exception);
        }
    }

    /**
     * 把内部异常翻译成前端可读的错误码，不暴露 JDBC 地址、账号和堆栈。
     */
    private static ApiException toApiException(String databaseName, RuntimeException exception) {
        if (exception instanceof TenantDatabaseUnavailableException unavailable) {
            if (unavailable.isMissing()) {
                return new ApiException(
                        HttpStatus.SERVICE_UNAVAILABLE,
                        TENANT_DATABASE_MISSING_CODE,
                        "津点云企业库 " + databaseName + " 不存在，请先在津点云确认该企业已创建");
            }
            return new ApiException(
                    HttpStatus.SERVICE_UNAVAILABLE,
                    TENANT_DATABASE_UNREACHABLE_CODE,
                    "无法连接津点云企业库 " + databaseName + "，请检查网络与数据库账号");
        }
        return new ApiException(
                HttpStatus.SERVICE_UNAVAILABLE,
                TENANT_PROVISION_FAILED_CODE,
                "企业二维码表初始化失败，请稍后重试");
    }

    private void assertSafeDatabaseName(String databaseName) {
        if (!SAFE_DATABASE_NAME.matcher(databaseName).matches() || databaseName.length() > 64) {
            throw new IllegalArgumentException("企业数据库名称不合法");
        }
    }

    private String safeErrorMessage(Exception exception) {
        String message = exception.getMessage();
        if (message == null || message.isBlank()) {
            message = exception.getClass().getSimpleName();
        }
        return message.length() <= 1000 ? message : message.substring(0, 1000);
    }

    private TenantRegistration readRegistration(long companyId) {
        try {
            Map<String, Object> row = registryJdbcTemplate.queryForMap(
                    """
                    SELECT provision_status, database_name
                      FROM qr_tenant
                     WHERE company_id = ?
                       AND deleted_at IS NULL
                    """,
                    companyId);
            return new TenantRegistration(
                    stringValue(row.get("provision_status")), stringValue(row.get("database_name")));
        } catch (EmptyResultDataAccessException ex) {
            return null;
        }
    }

    private static String stringValue(Object raw) {
        return raw == null ? null : String.valueOf(raw);
    }

    private void tryInitialize(long companyId, String tenantName) {
        try {
            initialize(companyId, tenantName);
        } catch (ApiException ex) {
            log.error("企业二维码表初始化失败：companyId={}, code={}", companyId, ex.getCode(), ex);
            throw ex;
        } catch (RuntimeException ex) {
            log.error("企业二维码表初始化失败：companyId={}, tenantName={}", companyId, tenantName, ex);
            throw new ApiException(
                    HttpStatus.SERVICE_UNAVAILABLE,
                    TENANT_PROVISION_FAILED_CODE,
                    "企业二维码表初始化失败，请稍后重试");
        }
    }

    private void waitUntilReadyOrFailed(long companyId, String tenantName) {
        int maxAttempts = 50; // 最多等待约 10s（50 * 200ms）
        String expectedDatabaseName = properties.tenantDatabaseName(companyId);
        for (int attempt = 0; attempt < maxAttempts; attempt++) {
            TenantRegistration registration = readRegistration(companyId);
            if (registration == null || registration.isFailed()) {
                // 记录被清理/回滚或迁移失败，按缺失逻辑补齐
                tryInitialize(companyId, tenantName);
                return;
            }
            if (registration.isReady() && expectedDatabaseName.equals(registration.databaseName())) {
                return;
            }
            if (registration.isReady()) {
                tryInitialize(companyId, tenantName);
                return;
            }
            try {
                Thread.sleep(200);
            } catch (InterruptedException ignored) {
                Thread.currentThread().interrupt();
                break;
            }
        }
        throw new ApiException(
                HttpStatus.SERVICE_UNAVAILABLE,
                TENANT_PROVISION_IN_PROGRESS_CODE,
                "企业二维码表正在初始化中，请稍后再试");
    }

    private record TenantRegistration(String provisionStatus, String databaseName) {

        boolean isReady() {
            return "ready".equalsIgnoreCase(provisionStatus);
        }

        boolean isFailed() {
            return "failed".equalsIgnoreCase(provisionStatus);
        }
    }
}
