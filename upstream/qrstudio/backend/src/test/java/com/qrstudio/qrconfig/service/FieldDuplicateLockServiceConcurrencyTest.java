package com.qrstudio.qrconfig.service;

import static org.junit.jupiter.api.Assertions.assertEquals;
import static org.junit.jupiter.api.Assertions.assertTrue;

import com.qrstudio.common.ApiException;
import com.qrstudio.integration.cube.service.CubeSystemService;
import com.qrstudio.qrcode.QrCodeBackfillService;
import com.qrstudio.qrconfig.dto.QrConfigResponse;
import com.qrstudio.qrconfig.dto.QrConfigUpsertRequest;
import com.qrstudio.tenant.context.TenantContext;
import java.sql.Connection;
import java.sql.DriverManager;
import java.sql.SQLException;
import java.util.ArrayList;
import java.util.List;
import java.util.concurrent.CyclicBarrier;
import java.util.concurrent.ExecutorService;
import java.util.concurrent.Executors;
import java.util.concurrent.Future;
import javax.sql.DataSource;
import org.junit.jupiter.api.AfterEach;
import org.junit.jupiter.api.Test;
import org.junit.jupiter.api.condition.EnabledIf;
import org.springframework.beans.factory.annotation.Autowired;
import org.springframework.beans.factory.annotation.Qualifier;
import org.springframework.boot.test.context.SpringBootTest;
import org.springframework.boot.test.mock.mockito.MockBean;
import org.springframework.jdbc.core.JdbcTemplate;

/**
 * 通过真实的 {@link QrConfigService} 和数据库事务，并发创建用途不同、字段身份按编码兼容的字段码。
 */
@SpringBootTest
@EnabledIf("databaseReachable")
class FieldDuplicateLockServiceConcurrencyTest {

    private static final String KEY_A = "field-lock-purpose-a";
    private static final String KEY_B = "field-lock-code-b";

    @Autowired
    private QrConfigService qrConfigService;

    @Autowired
    private DataSource dataSource;

    @Autowired
    @Qualifier("registryJdbcTemplate")
    private JdbcTemplate registryJdbcTemplate;

    @MockBean
    private CubeSystemService cubeSystemService;

    @MockBean
    private QrCodeBackfillService qrCodeBackfillService;

    private Long companyId;

    @AfterEach
    void cleanup() throws Exception {
        if (companyId == null) {
            return;
        }
        TenantContext.setCompanyId(companyId);
        try (Connection connection = dataSource.getConnection()) {
            deleteCreatedRows(connection);
        } finally {
            TenantContext.clear();
        }
    }

    @Test
    void differentPurposeAndCompatibleFieldCodeCreateOnlyOneConfig() throws Exception {
        companyId = registryJdbcTemplate.queryForObject(
                """
                SELECT company_id
                  FROM qr_tenant
                 WHERE provision_status = 'ready'
                   AND deleted_at IS NULL
                 ORDER BY company_id
                 LIMIT 1
                """,
                Long.class);
        TenantContext.setCompanyId(companyId);
        try (Connection connection = dataSource.getConnection()) {
            deleteCreatedRows(connection);
        }

        CyclicBarrier start = new CyclicBarrier(2);
        ExecutorService pool = Executors.newFixedThreadPool(2);
        try {
            Future<Object> first = pool.submit(() -> create(companyId, "view", "field-a", "shared-code", KEY_A, start));
            Future<Object> second = pool.submit(() -> create(
                    companyId, "view_list", "field-b", "shared-code", KEY_B, start));
            List<Object> results = List.of(first.get(), second.get());
            long created = results.stream().filter(QrConfigResponse.class::isInstance).count();
            long duplicates = results.stream()
                    .filter(ApiException.class::isInstance)
                    .map(ApiException.class::cast)
                    .filter(ex -> "DUPLICATE_CONFIG".equals(ex.getCode()))
                    .count();
            assertEquals(1, created);
            assertEquals(1, duplicates);
            TenantContext.setCompanyId(companyId);
            try (Connection connection = dataSource.getConnection()) {
                assertEquals(1, countConfigs(connection));
            }
        } finally {
            pool.shutdownNow();
            TenantContext.clear();
        }
    }

    private Object create(
            long companyId,
            String purpose,
            String fieldId,
            String fieldCode,
            String idempotencyKey,
            CyclicBarrier start) throws Exception {
        TenantContext.setCompanyId(companyId);
        try {
            start.await();
            return qrConfigService.create(fieldRequest(purpose, fieldId, fieldCode), idempotencyKey);
        } catch (ApiException ex) {
            return ex;
        } finally {
            TenantContext.clear();
        }
    }

    private static QrConfigUpsertRequest fieldRequest(String purpose, String fieldId, String fieldCode) {
        QrConfigUpsertRequest request = new QrConfigUpsertRequest();
        request.setName("锁一致性字段码");
        request.setGenerationMode("field");
        request.setPurpose(purpose);
        request.setSystemId("lock-check-system");
        request.setSystemName("锁一致性");
        request.setFormId("lock-check-form");
        request.setFormName("锁一致性表单");
        request.setSourceFieldId(fieldId);
        request.setSourceFieldCode(fieldCode);
        request.setSourceFieldName("设备编号");
        request.setExpiryPolicy("form_disabled");
        QrConfigUpsertRequest.DisplayFieldRequest field = new QrConfigUpsertRequest.DisplayFieldRequest();
        field.setSourceFieldId("name");
        field.setSourceFieldName("姓名");
        field.setType("field_name");
        field.setLabel("姓名");
        request.setDisplayFields(List.of(field));
        return request;
    }

    private static void deleteCreatedRows(Connection connection) throws SQLException {
        try (var statement = connection.prepareStatement(
                "SELECT id FROM qr_config WHERE client_request_id IN (?, ?)")) {
            statement.setString(1, KEY_A);
            statement.setString(2, KEY_B);
            List<Long> ids = new ArrayList<>();
            try (var rows = statement.executeQuery()) {
                while (rows.next()) {
                    ids.add(rows.getLong(1));
                }
            }
            for (Long id : ids) {
                execute(connection, "DELETE FROM qr_config_operation_log WHERE config_id = ?", id);
                execute(connection, "DELETE FROM qr_config_display_field WHERE config_id = ?", id);
                execute(connection, "DELETE FROM qr_config_target_record WHERE config_id = ?", id);
                execute(connection, "DELETE FROM qr_code WHERE config_id = ?", id);
                execute(connection, "DELETE FROM qr_config WHERE id = ?", id);
            }
        }
    }

    private static void execute(Connection connection, String sql, long id) throws SQLException {
        try (var statement = connection.prepareStatement(sql)) {
            statement.setLong(1, id);
            statement.executeUpdate();
        }
    }

    private static int countConfigs(Connection connection) throws SQLException {
        try (var statement = connection.prepareStatement(
                "SELECT COUNT(*) FROM qr_config WHERE client_request_id IN (?, ?) AND deleted_at IS NULL")) {
            statement.setString(1, KEY_A);
            statement.setString(2, KEY_B);
            try (var rows = statement.executeQuery()) {
                assertTrue(rows.next());
                return rows.getInt(1);
            }
        }
    }

    static boolean databaseReachable() {
        String url = System.getenv().getOrDefault(
                "QR_DB_URL",
                "jdbc:mysql://127.0.0.1:3306/qrstudio_registry"
                        + "?useUnicode=true&characterEncoding=utf8&serverTimezone=Asia/Shanghai"
                        + "&allowPublicKeyRetrieval=true&useSSL=false&connectTimeout=3000&socketTimeout=5000");
        String user = System.getenv().getOrDefault("QR_DB_USERNAME", "root");
        String password = System.getenv().getOrDefault("QR_DB_PASSWORD", "");
        DriverManager.setLoginTimeout(3);
        try (Connection connection = DriverManager.getConnection(url, user, password)) {
            return connection.isValid(2);
        } catch (SQLException ex) {
            return false;
        }
    }
}
