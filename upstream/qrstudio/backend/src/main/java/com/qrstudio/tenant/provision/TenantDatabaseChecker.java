package com.qrstudio.tenant.provision;

import java.sql.Connection;
import java.sql.DriverManager;
import java.sql.SQLException;
import org.springframework.stereotype.Service;

/**
 * 探测津点云企业库是否存在且可连接。只读连接，不执行任何 DDL。
 */
@Service
public class TenantDatabaseChecker {

    /** MySQL ER_BAD_DB_ERROR：目标数据库不存在。 */
    private static final int ERROR_UNKNOWN_DATABASE = 1049;
    private static final int VALIDATE_TIMEOUT_SECONDS = 3;

    public void assertAvailable(String jdbcUrl, String username, String password) {
        try (Connection connection = DriverManager.getConnection(jdbcUrl, username, password)) {
            if (!connection.isValid(VALIDATE_TIMEOUT_SECONDS)) {
                throw new TenantDatabaseUnavailableException(false, "企业库连接不可用", null);
            }
        } catch (SQLException ex) {
            throw new TenantDatabaseUnavailableException(
                    ex.getErrorCode() == ERROR_UNKNOWN_DATABASE, describe(ex), ex);
        }
    }

    private static String describe(SQLException ex) {
        String message = ex.getMessage();
        return message == null || message.isBlank() ? ex.getClass().getSimpleName() : message;
    }
}
