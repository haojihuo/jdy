package com.qrstudio.qrconfig.service;

import static org.junit.jupiter.api.Assertions.assertEquals;

import java.sql.Connection;
import java.sql.DriverManager;
import java.sql.PreparedStatement;
import java.sql.ResultSet;
import java.sql.SQLException;
import java.sql.Statement;
import java.util.ArrayList;
import java.util.List;
import java.util.UUID;
import java.util.concurrent.CyclicBarrier;
import java.util.concurrent.ExecutorService;
import java.util.concurrent.Executors;
import java.util.concurrent.Future;
import org.junit.jupiter.api.Assumptions;
import org.junit.jupiter.api.Test;

/**
 * 真实 MySQL 上验证：不同连接用同一把命名锁包住“先查后插”，只会留下一行。
 * 没有数据库时跳过。
 */
class BusinessDuplicateLockConcurrencyTest {

    @Test
    void differentSessionsSharingLockInsertOnlyOneRow() throws Exception {
        String url = System.getenv().getOrDefault(
                "QR_DB_URL",
                "jdbc:mysql://127.0.0.1:3306/qrstudio_registry"
                        + "?useUnicode=true&characterEncoding=utf8&serverTimezone=Asia/Shanghai"
                        + "&allowPublicKeyRetrieval=true&useSSL=false&connectTimeout=3000&socketTimeout=15000");
        String user = System.getenv().getOrDefault("QR_DB_USERNAME", "root");
        String password = System.getenv().getOrDefault("QR_DB_PASSWORD", "");
        DriverManager.setLoginTimeout(3);
        String table = "qr_dup_lock_" + UUID.randomUUID().toString().replace("-", "").substring(0, 12);
        String lockName = "qrdup:concurrency-test";
        try (Connection setup = DriverManager.getConnection(url, user, password)) {
            try (Statement statement = setup.createStatement()) {
                statement.execute("CREATE TABLE " + table + " ("
                        + "id INT PRIMARY KEY AUTO_INCREMENT,"
                        + "client_request_id VARCHAR(64) NOT NULL)");
            }
            ExecutorService pool = Executors.newFixedThreadPool(2);
            try {
                CyclicBarrier start = new CyclicBarrier(2);
                List<Future<String>> tasks = new ArrayList<>();
                for (String key : List.of("key-a", "key-b")) {
                    tasks.add(pool.submit(() -> insertIfAbsent(url, user, password, table, lockName, key, start)));
                }
                List<String> results = new ArrayList<>();
                for (Future<String> task : tasks) {
                    results.add(task.get());
                }
                assertEquals(1, results.stream().filter("created"::equals).count());
                assertEquals(1, results.stream().filter("duplicate"::equals).count());
                try (Connection check = DriverManager.getConnection(url, user, password)) {
                    assertEquals(1, countRows(check, table));
                }
            } finally {
                pool.shutdownNow();
            }
        } catch (SQLException ex) {
            Assumptions.assumeTrue(false, "MySQL 不可用，跳过业务判重并发验证: " + ex.getMessage());
        } finally {
            try (Connection cleanup = DriverManager.getConnection(url, user, password);
                    Statement statement = cleanup.createStatement()) {
                statement.execute("DROP TABLE IF EXISTS " + table);
            } catch (SQLException ignored) {
                // 连不上库时没有探针表需要清理
            }
        }
    }

    private static String insertIfAbsent(
            String url,
            String user,
            String password,
            String table,
            String lockName,
            String key,
            CyclicBarrier start) throws Exception {
        start.await();
        try (Connection connection = DriverManager.getConnection(url, user, password)) {
            connection.setAutoCommit(false);
            connection.setTransactionIsolation(Connection.TRANSACTION_REPEATABLE_READ);
            if (lockResult(connection, "SELECT GET_LOCK(?, 10)", lockName) != 1) {
                throw new IllegalStateException("没有获得业务判重锁");
            }
            try {
                boolean exists;
                try (PreparedStatement statement = connection.prepareStatement(
                        "SELECT id FROM " + table + " LIMIT 1")) {
                    try (ResultSet rows = statement.executeQuery()) {
                        exists = rows.next();
                    }
                }
                if (exists) {
                    connection.commit();
                    return "duplicate";
                }
                try (PreparedStatement statement = connection.prepareStatement(
                        "INSERT INTO " + table + " (client_request_id) VALUES (?)")) {
                    statement.setString(1, key);
                    statement.executeUpdate();
                }
                connection.commit();
                return "created";
            } finally {
                lockResult(connection, "SELECT RELEASE_LOCK(?)", lockName);
            }
        }
    }

    private static int lockResult(Connection connection, String sql, String name) throws SQLException {
        try (PreparedStatement statement = connection.prepareStatement(sql)) {
            statement.setString(1, name);
            try (ResultSet rows = statement.executeQuery()) {
                if (!rows.next() || rows.getObject(1) == null) {
                    return 0;
                }
                return rows.getInt(1);
            }
        }
    }

    private static int countRows(Connection connection, String table) throws SQLException {
        try (Statement statement = connection.createStatement();
                ResultSet rows = statement.executeQuery("SELECT COUNT(*) FROM " + table)) {
            rows.next();
            return rows.getInt(1);
        }
    }
}
