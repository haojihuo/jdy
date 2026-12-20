package com.qrstudio.tenant.provision;

import java.sql.Connection;
import java.sql.DriverManager;
import java.sql.ResultSet;
import java.sql.SQLException;
import java.sql.Statement;
import java.util.ArrayList;
import java.util.List;
import org.slf4j.Logger;
import org.slf4j.LoggerFactory;
import org.springframework.jdbc.core.JdbcTemplate;

/**
 * jdy2-qr-heal：企业库首次建二维码表时中断（断线、服务被重启），会留下建了一半的表和失败记录，
 * 之后每次打开都报「企业二维码表初始化失败」。这里只处理这一种情况：
 *
 * <ul>
 *   <li>有二维码自己的迁移历史表，但一个版本都没成功过，并且留有表或失败记录</li>
 *   <li>二维码的表全空（脚本自带的那一行默认数据源不算）：清掉这些表和历史表，随后由 Flyway 从头建</li>
 *   <li>任何一张表有数据：什么都不动，只写告警日志，等人处理</li>
 * </ul>
 *
 * <p>只认首个版本建的七张表和二维码自己的历史表，其他表一律不碰。</p>
 */
final class TenantFirstInitRecovery {

    private static final Logger log = LoggerFactory.getLogger(TenantFirstInitRecovery.class);
    private static final String HISTORY = TenantDatabaseMigrationService.TENANT_HISTORY_TABLE;
    /** V1__init_tenant.sql 建的表，子表在前。 */
    static final List<String> TABLES = List.of(
            "qr_config_operation_log",
            "qr_scan_log",
            "qr_code",
            "qr_config_target_record",
            "qr_config_display_field",
            "qr_config",
            "qr_data_source");
    /** 建表脚本自己写进 qr_data_source 的那一行默认数据源，原样没动过的不算数据。 */
    private static final String SEED_ROW = "`id` = 1 AND `source_type` = 'cube' AND `source_code` = 'cube_main'"
            + " AND `source_name` = '津点云CUBE' AND `adapter_code` = 'cube' AND `auth_type` <=> 'host_token' AND `enabled` = 1"
            + " AND `external_tenant_id` IS NULL AND `base_url` IS NULL AND `secret_ref` IS NULL AND `extra_config` IS NULL"
            + " AND `last_check_at` IS NULL AND `last_error` IS NULL AND `updated_at` = `created_at`";
    /** 正常建表几秒就完；登记停在「进行中」超过这么久，说明当时的进程已经没了。 */
    private static final int STALE_MINUTES = 2;

    private TenantFirstInitRecovery() {
    }

    /** 迁移前调用。检查或清理失败都不往外抛，交给后面的迁移照原样报错。 */
    static void beforeMigrate(String jdbcUrl, String username, String password) {
        try (Connection connection = DriverManager.getConnection(jdbcUrl, username, password);
                Statement st = connection.createStatement()) {
            List<String> existing = existingTables(st);
            if (!existing.remove(HISTORY) || count(st, "`" + HISTORY + "` WHERE `success` = 1 AND `type` <> 'BASELINE'") > 0) {
                return; // 从没开始过，或已经成功建过：都不归这里管
            }
            if (existing.isEmpty() && count(st, "`" + HISTORY + "` WHERE `success` = 0") == 0) {
                return;
            }
            clearIfEmpty(st, existing, connection.getCatalog());
        } catch (SQLException ex) {
            log.warn("二维码首次建表中断检查没做成，按原流程继续：{}", ex.getMessage());
        }
    }

    private static void clearIfEmpty(Statement st, List<String> existing, String database) throws SQLException {
        for (String table : existing) {
            String rows = "qr_data_source".equals(table) ? "`qr_data_source` WHERE NOT (" + SEED_ROW + ")" : "`" + table + "`";
            if (count(st, rows) > 0) {
                log.error("告警：企业库 {} 的二维码首次建表没完成，但表 {} 里有数据，没有自动重建，需要人工处理", database, table);
                return;
            }
        }
        // 没建好的企业进不了二维码功能，这时不会有人往里写。子表先删、历史表最后删：中途再断，下次还能接着清
        st.execute("SET SESSION lock_wait_timeout = 5");
        for (String table : TABLES) {
            if (existing.contains(table)) {
                st.execute("DROP TABLE `" + table + "`");
            }
        }
        st.execute("DROP TABLE `" + HISTORY + "`");
        log.warn("企业库 {} 的二维码首次建表上次中断，{} 张空表已清掉，重新建", database, existing.size());
    }

    private static List<String> existingTables(Statement st) throws SQLException {
        List<String> found = new ArrayList<>();
        try (ResultSet rs = st.executeQuery(
                "SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE()"
                        + " AND table_type = 'BASE TABLE' AND table_name IN ('" + HISTORY + "','"
                        + String.join("','", TABLES) + "')")) {
            while (rs.next()) {
                found.add(rs.getString(1));
            }
        }
        return found;
    }

    private static long count(Statement st, String from) throws SQLException {
        try (ResultSet rs = st.executeQuery("SELECT COUNT(*) FROM " + from)) {
            rs.next();
            return rs.getLong(1);
        }
    }

    /** 登记停在「进行中」太久：改记为失败，由抢到的这一个请求重新建。没抢到或还不够久返回 false。 */
    static boolean takeOverStale(JdbcTemplate registry, long companyId) {
        return registry.update(
                """
                UPDATE qr_tenant
                   SET provision_status = 'failed',
                       provision_error = '上次建表没有完成，重新建',
                       updated_at = CURRENT_TIMESTAMP(3)
                 WHERE company_id = ?
                   AND provision_status IN ('pending', 'creating')
                   AND updated_at < CURRENT_TIMESTAMP(3) - INTERVAL %d MINUTE
                """.formatted(STALE_MINUTES),
                companyId) == 1;
    }
}
