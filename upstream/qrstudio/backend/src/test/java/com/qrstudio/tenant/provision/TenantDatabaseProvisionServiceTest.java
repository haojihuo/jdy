package com.qrstudio.tenant.provision;

import static org.junit.jupiter.api.Assertions.assertEquals;
import static org.junit.jupiter.api.Assertions.assertThrows;
import static org.junit.jupiter.api.Assertions.assertTrue;
import static org.mockito.ArgumentMatchers.anyLong;
import static org.mockito.ArgumentMatchers.anyString;
import static org.mockito.ArgumentMatchers.contains;
import static org.mockito.ArgumentMatchers.eq;
import static org.mockito.Mockito.doNothing;
import static org.mockito.Mockito.doThrow;
import static org.mockito.Mockito.never;
import static org.mockito.Mockito.verify;
import static org.mockito.Mockito.when;

import com.qrstudio.common.ApiException;
import java.util.Map;
import org.junit.jupiter.api.BeforeEach;
import org.junit.jupiter.api.Test;
import org.junit.jupiter.api.extension.ExtendWith;
import org.mockito.ArgumentCaptor;
import org.mockito.Mock;
import org.mockito.junit.jupiter.MockitoExtension;
import org.springframework.dao.EmptyResultDataAccessException;
import org.springframework.jdbc.core.JdbcTemplate;
import org.springframework.http.HttpStatus;

@ExtendWith(MockitoExtension.class)
class TenantDatabaseProvisionServiceTest {

    @Mock
    private JdbcTemplate registryJdbcTemplate;
    @Mock
    private TenantDatabaseMigrationService migrationService;
    @Mock
    private TenantDatabaseChecker databaseChecker;

    private TenantDatabaseProvisionService service;
    private DatabaseProvisionProperties provisionProperties;

    @BeforeEach
    void setUp() {
        provisionProperties = new DatabaseProvisionProperties();
        provisionProperties.setTenantJdbcUrlTemplate("jdbc:mysql://127.0.0.1:3306/%s");
        // 租户库账号与主库 QR_DB_* 账号独立
        provisionProperties.setTenantUsername("qr_tenant_user");
        provisionProperties.setTenantPassword("tenant-pwd");

        service =
                new TenantDatabaseProvisionService(
                        registryJdbcTemplate,
                        migrationService,
                        databaseChecker,
                        provisionProperties);
    }

    @Test
    void tenantDatabaseNameAlwaysUsesCompanyPrefix() {
        assertEquals("company_", provisionProperties.getTenantDatabasePrefix());
        assertEquals("company_1", provisionProperties.tenantDatabaseName(1L));
        assertEquals("company_4", provisionProperties.tenantDatabaseName(4L));
    }

    @Test
    void ensureProvisionedWhenReady_noMigrationAgain() {
        long companyId = 12L;
        when(registryJdbcTemplate.queryForMap(anyString(), eq(companyId)))
                .thenReturn(registration("ready", "company_12"));

        service.ensureProvisioned(companyId, "any");
        service.ensureProvisioned(companyId, "any");

        verify(migrationService, never()).migrate(anyString(), anyString(), anyString());
        verify(databaseChecker, never()).assertAvailable(anyString(), anyString(), anyString());
    }

    @Test
    void ensureProvisionedWhenMissing_connectsExistingCompanyDatabaseAndMigrates() {
        long companyId = 4L;
        when(registryJdbcTemplate.queryForMap(anyString(), eq(companyId)))
                .thenThrow(new EmptyResultDataAccessException(1));

        service.ensureProvisioned(companyId, "本地津点云企业");

        // 只连接已有库并迁移，绝不建库
        verify(databaseChecker)
                .assertAvailable(
                        "jdbc:mysql://127.0.0.1:3306/company_4", "qr_tenant_user", "tenant-pwd");
        verify(migrationService)
                .migrate("jdbc:mysql://127.0.0.1:3306/company_4", "qr_tenant_user", "tenant-pwd");
        // 原先的 CREATE DATABASE 走 JdbcTemplate.execute，这里必须不再发生
        verify(registryJdbcTemplate, never()).execute(anyString());
    }

    @Test
    void ensureProvisionedRegistersCompanyDatabaseName() {
        long companyId = 1L;
        when(registryJdbcTemplate.queryForMap(anyString(), eq(companyId)))
                .thenThrow(new EmptyResultDataAccessException(1));

        service.ensureProvisioned(companyId, "津点云一号");

        verify(registryJdbcTemplate)
                .update(
                        contains("INSERT INTO qr_tenant"),
                        eq(companyId),
                        anyString(),
                        eq("津点云一号"),
                        eq("company_1"));
    }

    @Test
    void ensureProvisionedWhenLegacyStandaloneDatabaseRegistered_repointsToCompanyDatabase() {
        long companyId = 7L;
        when(registryJdbcTemplate.queryForMap(anyString(), eq(companyId)))
                .thenReturn(registration("ready", "qr_company_7"));

        service.ensureProvisioned(companyId, "老企业");

        verify(migrationService)
                .migrate("jdbc:mysql://127.0.0.1:3306/company_7", "qr_tenant_user", "tenant-pwd");
        verify(registryJdbcTemplate)
                .update(
                        contains("INSERT INTO qr_tenant"),
                        eq(companyId),
                        anyString(),
                        anyString(),
                        eq("company_7"));
    }

    @Test
    void ensureProvisionedTenantNameBlank_usesFallbackName() {
        long companyId = 99L;
        when(registryJdbcTemplate.queryForMap(anyString(), eq(companyId)))
                .thenThrow(new EmptyResultDataAccessException(1));

        ArgumentCaptor<String> tenantNameCaptor = ArgumentCaptor.forClass(String.class);

        service.ensureProvisioned(companyId, " ");

        verify(registryJdbcTemplate)
                .update(
                        anyString(),
                        eq(companyId),
                        anyString(),
                        tenantNameCaptor.capture(),
                        eq("company_99"));
        assertEquals("津点云企业-99", tenantNameCaptor.getValue());
    }

    @Test
    void ensureProvisionedWhenCompanyDatabaseMissing_returnsExplicitError() {
        long companyId = 12L;
        when(registryJdbcTemplate.queryForMap(anyString(), eq(companyId)))
                .thenThrow(new EmptyResultDataAccessException(1));
        doThrow(new TenantDatabaseUnavailableException(true, "Unknown database 'company_12'", null))
                .when(databaseChecker)
                .assertAvailable(anyString(), anyString(), anyString());

        ApiException ex =
                assertThrows(ApiException.class, () -> service.ensureProvisioned(companyId, "x"));

        assertEquals(HttpStatus.SERVICE_UNAVAILABLE, ex.getStatus());
        assertEquals("TENANT_DATABASE_MISSING", ex.getCode());
        assertTrue(ex.getMessage().contains("company_12"));
        verify(migrationService, never()).migrate(anyString(), anyString(), anyString());
    }

    @Test
    void ensureProvisionedWhenCompanyDatabaseUnreachable_returnsExplicitError() {
        long companyId = 12L;
        when(registryJdbcTemplate.queryForMap(anyString(), eq(companyId)))
                .thenThrow(new EmptyResultDataAccessException(1));
        doThrow(new TenantDatabaseUnavailableException(false, "Communications link failure", null))
                .when(databaseChecker)
                .assertAvailable(anyString(), anyString(), anyString());

        ApiException ex =
                assertThrows(ApiException.class, () -> service.ensureProvisioned(companyId, "x"));

        assertEquals(HttpStatus.SERVICE_UNAVAILABLE, ex.getStatus());
        assertEquals("TENANT_DATABASE_UNREACHABLE", ex.getCode());
    }

    @Test
    void ensureProvisionedWhenMigrationFails_returnsExplicitError() {
        long companyId = 12L;
        when(registryJdbcTemplate.queryForMap(anyString(), eq(companyId)))
                .thenThrow(new EmptyResultDataAccessException(1));
        doNothing().when(databaseChecker).assertAvailable(anyString(), anyString(), anyString());
        doThrow(new RuntimeException("migrate failed"))
                .when(migrationService)
                .migrate(anyString(), anyString(), anyString());

        ApiException ex =
                assertThrows(ApiException.class, () -> service.ensureProvisioned(companyId, "x"));

        assertEquals(HttpStatus.SERVICE_UNAVAILABLE, ex.getStatus());
        assertEquals("TENANT_PROVISION_FAILED", ex.getCode());
        verify(registryJdbcTemplate)
                .update(contains("provision_status = 'failed'"), anyString(), eq(companyId));
    }

    @Test
    void ensureProvisionedRejectsAutoCreateDatabaseUrlTemplate() {
        provisionProperties.setTenantJdbcUrlTemplate(
                "jdbc:mysql://127.0.0.1:3306/%s?createDatabaseIfNotExist=true");
        when(registryJdbcTemplate.queryForMap(anyString(), anyLong()))
                .thenThrow(new EmptyResultDataAccessException(1));

        ApiException ex =
                assertThrows(ApiException.class, () -> service.ensureProvisioned(3L, "x"));

        assertEquals("TENANT_PROVISION_FAILED", ex.getCode());
        verify(migrationService, never()).migrate(anyString(), anyString(), anyString());
    }

    private static Map<String, Object> registration(String status, String databaseName) {
        return Map.of("provision_status", status, "database_name", databaseName);
    }
}
