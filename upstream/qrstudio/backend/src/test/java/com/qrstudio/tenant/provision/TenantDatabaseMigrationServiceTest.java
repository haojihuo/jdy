package com.qrstudio.tenant.provision;

import static org.junit.jupiter.api.Assertions.assertEquals;
import static org.junit.jupiter.api.Assertions.assertFalse;
import static org.junit.jupiter.api.Assertions.assertThrows;
import static org.junit.jupiter.api.Assertions.assertTrue;

import java.io.IOException;
import java.nio.charset.StandardCharsets;
import java.nio.file.Files;
import java.nio.file.Path;
import java.util.ArrayList;
import java.util.List;
import java.util.Locale;
import java.util.regex.Matcher;
import java.util.regex.Pattern;
import java.util.stream.Stream;
import org.flywaydb.core.api.configuration.Configuration;
import org.junit.jupiter.api.Test;

class TenantDatabaseMigrationServiceTest {

    private static final Path TENANT_MIGRATION_DIR =
            Path.of("src", "main", "resources", "db", "migration", "tenant");

    private final TenantDatabaseMigrationService service = new TenantDatabaseMigrationService();

    @Test
    void usesDedicatedHistoryTableSoCubeHistoryIsUntouched() {
        Configuration configuration =
                service.configure("jdbc:mysql://127.0.0.1:3306/company_1", "u", "p")
                        .getConfiguration();

        assertEquals("qr_flyway_schema_history", configuration.getTable());
        assertTrue(configuration.isBaselineOnMigrate(), "共用库首次迁移需要基线，否则 Flyway 会因非空库报错");
        assertEquals("0", configuration.getBaselineVersion().getVersion());
    }

    @Test
    void rejectsNonMysqlUrl() {
        assertThrows(
                IllegalArgumentException.class,
                () -> service.configure("jdbc:h2:mem:test", "u", "p"));
    }

    @Test
    void tenantScriptsOnlyTouchQrPrefixedTables() throws IOException {
        List<Path> scripts = tenantScripts();
        assertFalse(scripts.isEmpty(), "租户迁移脚本不应为空");

        Pattern tablePattern = Pattern.compile(
                "(?:CREATE\\s+TABLE|ALTER\\s+TABLE|DROP\\s+TABLE|INSERT\\s+INTO|TRUNCATE\\s+TABLE)"
                        + "(?:\\s+IF\\s+NOT\\s+EXISTS|\\s+IF\\s+EXISTS)?\\s+`?([A-Za-z0-9_]+)`?",
                Pattern.CASE_INSENSITIVE);

        for (Path script : scripts) {
            String sql = stripComments(Files.readString(script, StandardCharsets.UTF_8));
            String upper = sql.toUpperCase(Locale.ROOT);
            assertFalse(upper.contains("CREATE DATABASE"), script + " 不得创建数据库");
            assertFalse(upper.contains("DROP DATABASE"), script + " 不得删除数据库");
            assertFalse(upper.contains("FLYWAY_SCHEMA_HISTORY"), script + " 不得触碰迁移历史表");

            List<String> offenders = new ArrayList<>();
            Matcher matcher = tablePattern.matcher(sql);
            while (matcher.find()) {
                String table = matcher.group(1);
                if (!table.toLowerCase(Locale.ROOT).startsWith("qr_")) {
                    offenders.add(table);
                }
            }
            assertTrue(offenders.isEmpty(), script + " 只能操作 qr_ 前缀表，发现：" + offenders);
        }
    }

    private static String stripComments(String sql) {
        return sql.replaceAll("(?m)^\\s*--.*$", "");
    }

    private static List<Path> tenantScripts() throws IOException {
        try (Stream<Path> files = Files.list(TENANT_MIGRATION_DIR)) {
            return files.filter(path -> path.getFileName().toString().endsWith(".sql")).toList();
        }
    }
}
