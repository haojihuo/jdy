package com.qrstudio.tenant.provision;

import static org.junit.jupiter.api.Assertions.assertDoesNotThrow;
import static org.junit.jupiter.api.Assertions.assertEquals;
import static org.junit.jupiter.api.Assertions.assertThrows;

import com.qrstudio.common.ApiException;
import java.nio.file.Files;
import java.nio.file.Path;
import java.sql.Connection;
import java.sql.DriverManager;
import java.sql.ResultSet;
import java.sql.Statement;
import org.junit.jupiter.api.BeforeEach;
import org.junit.jupiter.api.Test;
import org.junit.jupiter.api.condition.EnabledIfEnvironmentVariable;
import org.springframework.jdbc.core.JdbcTemplate;
import org.springframework.jdbc.datasource.DriverManagerDataSource;

/**
 * jdy2-qr-heal：首次建表中断后的自愈，用真 MySQL 测。
 * 要给环境变量 QR_HEAL_DB（库名前缀，账号对 前缀_% 有全部权限）、QR_HEAL_USER、QR_HEAL_PASS；没给就跳过。
 */
@EnabledIfEnvironmentVariable(named = "QR_HEAL_DB", matches = "wrap_.+")
class TenantFirstInitRecoveryTest {

    private static final String PREFIX = System.getenv("QR_HEAL_DB") + "_";
    private static final String USER = System.getenv("QR_HEAL_USER");
    private static final String PASS = System.getenv("QR_HEAL_PASS");
    private static final String OPTS = "?useSSL=false&allowPublicKeyRetrieval=true&serverTimezone=Asia/Shanghai";
    private static final long CID = 9L;
    private static final String TENANT = url(PREFIX + "company_" + CID);
    private static final String HISTORY = "qr_flyway_schema_history";

    private final TenantDatabaseMigrationService migration = new TenantDatabaseMigrationService();

    private static String url(String db) {
        return "jdbc:mysql://127.0.0.1:3306/" + db + OPTS;
    }

    @BeforeEach
    void freshCompany() throws Exception {
        try (Connection c = DriverManager.getConnection(url(""), USER, PASS); Statement s = c.createStatement()) {
            for (String db : new String[] {PREFIX + "company_" + CID, PREFIX + "registry"}) {
                s.execute("DROP DATABASE IF EXISTS `" + db + "`");
                s.execute("CREATE DATABASE `" + db + "` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
            }
        }
        sql(TENANT, "CREATE TABLE users (id INT PRIMARY KEY)", "INSERT INTO users VALUES (1)",
                "CREATE TABLE qr_other (id INT PRIMARY KEY)");
    }

    private static void sql(String url, String... list) throws Exception {
        try (Connection c = DriverManager.getConnection(url, USER, PASS); Statement s = c.createStatement()) {
            for (String one : list) {
                s.execute(one);
            }
        }
    }

    private static String one(String url, String query) throws Exception {
        try (Connection c = DriverManager.getConnection(url, USER, PASS);
                Statement s = c.createStatement(); ResultSet r = s.executeQuery(query)) {
            return r.next() ? r.getString(1) : null;
        }
    }

    private void migrate() {
        migration.migrate(TENANT, USER, PASS);
    }

    /** 真的让首个版本执行到一半失败：第五张表的位置先被占住。失败后把占位的表拿掉，剩下的就是断线后的样子。 */
    private void interruptHalfway() throws Exception {
        sql(TENANT, "CREATE TABLE qr_code (id INT)");
        assertThrows(RuntimeException.class, this::migrate);
        sql(TENANT, "DROP TABLE qr_code");
        assertEquals("4", one(TENANT, "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE()"
                + " AND table_name IN ('qr_data_source','qr_config','qr_config_display_field','qr_config_target_record')"));
        assertEquals("1", one(TENANT, "SELECT COUNT(*) FROM " + HISTORY + " WHERE success=0"));
    }

    private void assertReady() throws Exception {
        assertEquals("2", one(TENANT, "SELECT COUNT(*) FROM " + HISTORY + " WHERE success=1 AND type='SQL'"));
        assertEquals("0", one(TENANT, "SELECT COUNT(*) FROM " + HISTORY + " WHERE success=0"));
        assertEquals("7", one(TENANT, "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE()"
                + " AND table_name IN ('" + String.join("','", "qr_data_source", "qr_config", "qr_config_display_field",
                        "qr_config_target_record", "qr_code", "qr_scan_log", "qr_config_operation_log") + "')"));
        assertEquals("1", one(TENANT, "SELECT COUNT(*) FROM users"));
        assertEquals("0", one(TENANT, "SELECT COUNT(*) FROM qr_other"));
    }

    private String snapshot() throws Exception {
        return one(TENANT, "SELECT GROUP_CONCAT(table_name,create_time ORDER BY table_name) FROM information_schema.tables WHERE table_schema=DATABASE()")
                + one(TENANT, "SELECT GROUP_CONCAT(installed_rank,IFNULL(version,'-'),success ORDER BY installed_rank) FROM " + HISTORY);
    }

    @Test
    void freshCompanyStillWorks() throws Exception {
        migrate();
        assertReady();
    }

    @Test
    void failedHalfway_emptyTables_rebuilds() throws Exception {
        interruptHalfway();
        assertDoesNotThrow(this::migrate);
        assertReady();
    }

    @Test
    void processKilledBeforeFailureWasRecorded_rebuilds() throws Exception {
        interruptHalfway();
        sql(TENANT, "DELETE FROM " + HISTORY + " WHERE success=0");
        assertDoesNotThrow(this::migrate);
        assertReady();
    }

    @Test
    void emptyHistoryWithEmptyTables_rebuilds() throws Exception {
        migrate();
        sql(TENANT, "DELETE FROM " + HISTORY);
        assertDoesNotThrow(this::migrate);
        assertReady();
    }

    /** 断在七张表都建完、默认数据源也写了之后的改表步骤。 */
    private void interruptAfterSeed() throws Exception {
        migrate();
        sql(TENANT, "DELETE FROM " + HISTORY + " WHERE version='2'", "UPDATE " + HISTORY + " SET success=0 WHERE version='1'");
    }

    @Test
    void failedAfterSeedRow_rebuilds() throws Exception {
        interruptAfterSeed();
        assertDoesNotThrow(this::migrate);
        assertReady();
        assertEquals("1", one(TENANT, "SELECT COUNT(*) FROM qr_data_source"));
    }

    @Test
    void seedRowChanged_nothingTouched() throws Exception {
        interruptAfterSeed();
        sql(TENANT, "UPDATE qr_data_source SET base_url='https://x.test'");
        String before = snapshot();
        assertThrows(RuntimeException.class, this::migrate);
        assertEquals("https://x.test", one(TENANT, "SELECT base_url FROM qr_data_source"));
        assertEquals(before, snapshot());
    }

    @Test
    void interruptedAgainWhileClearing_nextTimeRebuilds() throws Exception {
        interruptHalfway();
        sql(TENANT, "DROP TABLE qr_config_target_record", "DROP TABLE qr_config_display_field");
        assertDoesNotThrow(this::migrate);
        assertReady();
    }

    @Test
    void failedRecordWithoutTables_rebuilds() throws Exception {
        interruptHalfway();
        sql(TENANT, "SET foreign_key_checks=0", "DROP TABLE qr_config_target_record, qr_config_display_field, qr_config, qr_data_source");
        assertDoesNotThrow(this::migrate);
        assertReady();
    }

    @Test
    void anyData_nothingTouched() throws Exception {
        interruptHalfway();
        sql(TENANT, "SET foreign_key_checks=0", "SET sql_mode=''", "INSERT INTO qr_data_source () VALUES ()");
        String before = snapshot();
        assertThrows(RuntimeException.class, this::migrate);
        assertEquals("1", one(TENANT, "SELECT COUNT(*) FROM qr_data_source"));
        assertEquals(before, snapshot());
    }

    @Test
    void healthyCompanyWithEmptyTables_notRebuilt() throws Exception {
        migrate();
        String before = snapshot();
        migrate();
        assertEquals(before, snapshot());
    }

    @Test
    void laterVersionFailed_notTouched() throws Exception {
        migrate();
        sql(TENANT, "UPDATE " + HISTORY + " SET success=0 WHERE version='2'");
        String before = snapshot();
        assertThrows(RuntimeException.class, this::migrate);
        assertEquals(before, snapshot());
    }

    // ---- 登记停在「进行中」：服务在建表途中被重启 ----

    private TenantDatabaseProvisionService provision(int minutesAgo) throws Exception {
        try (Connection c = DriverManager.getConnection(url(PREFIX + "registry") + "&allowMultiQueries=true", USER, PASS);
                Statement s = c.createStatement()) {
            s.execute(Files.readString(Path.of("src/main/resources/db/migration/registry/V1__init_registry.sql")));
        }
        sql(url(PREFIX + "registry"), "INSERT INTO qr_tenant (company_id,tenant_key,tenant_name,database_name,provision_status,updated_at)"
                + " VALUES (" + CID + ",'k','n','company_" + CID + "','creating',CURRENT_TIMESTAMP(3) - INTERVAL " + minutesAgo + " MINUTE)");
        DatabaseProvisionProperties p = new DatabaseProvisionProperties();
        p.setTenantJdbcUrlTemplate("jdbc:mysql://127.0.0.1:3306/" + PREFIX + "%s" + OPTS);
        p.setTenantUsername(USER);
        p.setTenantPassword(PASS);
        return new TenantDatabaseProvisionService(
                new JdbcTemplate(new DriverManagerDataSource(url(PREFIX + "registry"), USER, PASS)),
                migration, new TenantDatabaseChecker(), p);
    }

    private String status() throws Exception {
        return one(url(PREFIX + "registry"), "SELECT provision_status FROM qr_tenant WHERE company_id=" + CID);
    }

    @Test
    void restartedWhileCreating_takesOverAndRebuilds() throws Exception {
        interruptHalfway();
        sql(TENANT, "DELETE FROM " + HISTORY + " WHERE success=0");
        assertDoesNotThrow(() -> provision(30).ensureProvisioned(CID, "n"));
        assertEquals("ready", status());
        assertReady();
    }

    @Test
    void stillCreatingElsewhere_notTakenOver() throws Exception {
        ApiException ex = assertThrows(ApiException.class, () -> provision(0).ensureProvisioned(CID, "n"));
        assertEquals("TENANT_PROVISION_IN_PROGRESS", ex.getCode());
        assertEquals("creating", status());
    }
}
