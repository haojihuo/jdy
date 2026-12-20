package com.qrstudio.tenant.datasource;

import static org.junit.jupiter.api.Assertions.assertEquals;
import static org.junit.jupiter.api.Assertions.assertNotEquals;
import static org.junit.jupiter.api.Assertions.assertThrows;
import static org.junit.jupiter.api.Assertions.assertTrue;
import static org.mockito.ArgumentMatchers.anyString;
import static org.mockito.ArgumentMatchers.eq;
import static org.mockito.Mockito.when;

import com.qrstudio.common.ApiException;
import com.qrstudio.tenant.provision.DatabaseProvisionProperties;
import com.zaxxer.hikari.HikariDataSource;
import java.util.Map;
import javax.sql.DataSource;
import org.junit.jupiter.api.BeforeEach;
import org.junit.jupiter.api.Test;
import org.junit.jupiter.api.extension.ExtendWith;
import org.mockito.Mock;
import org.mockito.junit.jupiter.MockitoExtension;
import org.springframework.boot.autoconfigure.jdbc.DataSourceProperties;
import org.springframework.dao.EmptyResultDataAccessException;
import org.springframework.jdbc.core.JdbcTemplate;

@ExtendWith(MockitoExtension.class)
class TenantDataSourceManagerTest {

    @Mock
    private JdbcTemplate registryJdbcTemplate;

    private DatabaseProvisionProperties databaseProperties;
    private TenantDataSourceManager manager;

    @BeforeEach
    void setUp() {
        databaseProperties = new DatabaseProvisionProperties();
        databaseProperties.setTenantJdbcUrlTemplate("jdbc:mysql://10.0.0.9:3306/%s?useSSL=false");
        databaseProperties.setTenantUsername("qr_tenant_user");
        databaseProperties.setTenantPassword("tenant-pwd");

        manager = new TenantDataSourceManager(registryJdbcTemplate, databaseProperties);
    }

    @Test
    void connectsRegisteredCompanyDatabaseWithTenantCredentials() {
        when(registryJdbcTemplate.queryForMap(anyString(), eq(4L)))
                .thenReturn(Map.of("database_name", "company_4", "provision_status", "ready"));

        DataSource dataSource = manager.resolve(4L);

        HikariDataSource hikari = (HikariDataSource) dataSource;
        assertEquals("jdbc:mysql://10.0.0.9:3306/company_4?useSSL=false", hikari.getJdbcUrl());
        assertEquals("qr_tenant_user", hikari.getUsername());

        // 主库账号来自 QR_DB_*，与租户库账号相互独立
        DataSourceProperties registryProperties = new DataSourceProperties();
        registryProperties.setUsername("qr_registry_user");
        registryProperties.setPassword("registry-pwd");
        assertNotEquals(registryProperties.getUsername(), hikari.getUsername());
        assertNotEquals(registryProperties.getPassword(), hikari.getPassword());

        manager.evict(4L);
    }

    @Test
    void rejectsAutoCreateDatabaseUrlTemplate() {
        databaseProperties.setTenantJdbcUrlTemplate(
                "jdbc:mysql://10.0.0.9:3306/%s?createDatabaseIfNotExist=true");
        when(registryJdbcTemplate.queryForMap(anyString(), eq(1L)))
                .thenReturn(Map.of("database_name", "company_1", "provision_status", "ready"));

        IllegalStateException ex =
                assertThrows(IllegalStateException.class, () -> manager.resolve(1L));
        assertTrue(ex.getMessage().contains("createDatabaseIfNotExist"));
    }

    @Test
    void unknownTenantReportsNotFound() {
        when(registryJdbcTemplate.queryForMap(anyString(), eq(5L)))
                .thenThrow(new EmptyResultDataAccessException(1));

        ApiException ex = assertThrows(ApiException.class, () -> manager.resolve(5L));
        assertEquals("TENANT_NOT_FOUND", ex.getCode());
    }

    @Test
    void notReadyTenantIsRejected() {
        when(registryJdbcTemplate.queryForMap(anyString(), eq(6L)))
                .thenReturn(Map.of("database_name", "company_6", "provision_status", "creating"));

        ApiException ex = assertThrows(ApiException.class, () -> manager.resolve(6L));
        assertEquals("TENANT_NOT_READY", ex.getCode());
    }
}
