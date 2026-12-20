package com.qrstudio.qrconfig.service;

import static org.junit.jupiter.api.Assertions.assertEquals;
import static org.junit.jupiter.api.Assertions.assertFalse;
import static org.junit.jupiter.api.Assertions.assertTrue;

import java.sql.Connection;
import java.sql.DriverManager;
import java.sql.PreparedStatement;
import java.sql.ResultSet;
import java.sql.SQLException;
import java.sql.Statement;
import java.util.UUID;
import org.junit.jupiter.api.Test;
import org.junit.jupiter.api.Assumptions;

/**
 * 用真实 MySQL 确认可重复读下的幂等冲突：
 * 唯一索引能看见已提交的键，同一事务里的回查仍停在旧快照。
 * 数据库不可用时跳过，不把连不上库当成业务失败。
 */
class IdempotencyRepeatableReadIsolationTest {

    @Test
    void repeatableReadSnapshotMissesRowThatUniqueIndexAlreadySees() throws Exception {
        String url = System.getenv().getOrDefault(
                "QR_DB_URL",
                "jdbc:mysql://127.0.0.1:3306/qrstudio_registry"
                        + "?useUnicode=true&characterEncoding=utf8&serverTimezone=Asia/Shanghai"
                        + "&allowPublicKeyRetrieval=true&useSSL=false&connectTimeout=3000&socketTimeout=5000");
        String user = System.getenv().getOrDefault("QR_DB_USERNAME", "root");
        String password = System.getenv().getOrDefault("QR_DB_PASSWORD", "");
        DriverManager.setLoginTimeout(3);
        String table = "qr_idem_probe_" + UUID.randomUUID().toString().replace("-", "").substring(0, 12);
        try (Connection setup = DriverManager.getConnection(url, user, password)) {
            try (Statement statement = setup.createStatement()) {
                statement.execute("CREATE TABLE " + table + " ("
                        + "id INT PRIMARY KEY AUTO_INCREMENT,"
                        + "client_request_id VARCHAR(64) NOT NULL,"
                        + "UNIQUE KEY uk_probe (client_request_id))");
            }
            try (Connection winner = DriverManager.getConnection(url, user, password);
                    Connection loser = DriverManager.getConnection(url, user, password)) {
                winner.setTransactionIsolation(Connection.TRANSACTION_REPEATABLE_READ);
                loser.setTransactionIsolation(Connection.TRANSACTION_REPEATABLE_READ);
                winner.setAutoCommit(false);
                loser.setAutoCommit(false);
                assertFalse(exists(loser, table, "same-key"));
                insert(winner, table, "same-key");
                winner.commit();
                boolean duplicate = false;
                try {
                    insert(loser, table, "same-key");
                    loser.commit();
                } catch (SQLException ex) {
                    duplicate = ex.getErrorCode() == 1062 || String.valueOf(ex.getMessage()).contains("Duplicate");
                }
                assertTrue(duplicate, "后到的插入应被唯一索引拒绝");
                assertFalse(exists(loser, table, "same-key"), "同一可重复读事务回查不到已提交的行");
                try (Connection fresh = DriverManager.getConnection(url, user, password)) {
                    assertTrue(exists(fresh, table, "same-key"), "新事务应读到已提交的配置");
                }
            }
        } catch (SQLException ex) {
            Assumptions.assumeTrue(false, "MySQL 不可用，跳过隔离级别验证: " + ex.getMessage());
        } finally {
            try (Connection cleanup = DriverManager.getConnection(url, user, password);
                    Statement statement = cleanup.createStatement()) {
                statement.execute("DROP TABLE IF EXISTS " + table);
            } catch (SQLException ignored) {
                // 连不上库时没有探针表需要清理
            }
        }
    }

    private static void insert(Connection connection, String table, String key) throws SQLException {
        try (PreparedStatement statement = connection.prepareStatement(
                "INSERT INTO " + table + " (client_request_id) VALUES (?)")) {
            statement.setString(1, key);
            statement.executeUpdate();
        }
    }

    private static boolean exists(Connection connection, String table, String key) throws SQLException {
        try (PreparedStatement statement = connection.prepareStatement(
                "SELECT id FROM " + table + " WHERE client_request_id = ?")) {
            statement.setString(1, key);
            try (ResultSet rows = statement.executeQuery()) {
                return rows.next();
            }
        }
    }
}
