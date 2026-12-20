package com.qrstudio.qrcode;

import org.springframework.beans.factory.annotation.Qualifier;
import org.springframework.jdbc.core.JdbcTemplate;
import org.springframework.stereotype.Repository;

/**
 * 注册库短码路由：公开扫码时先查短码对应企业，再切到企业库。
 */
@Repository
public class ShortCodeRouteRepository {

    private final JdbcTemplate registryJdbcTemplate;

    public ShortCodeRouteRepository(@Qualifier("registryJdbcTemplate") JdbcTemplate registryJdbcTemplate) {
        this.registryJdbcTemplate = registryJdbcTemplate;
    }

    public void insert(String shortCode, long companyId, long qrCodeId) {
        registryJdbcTemplate.update(
                """
                INSERT INTO qr_short_code_route (short_code, company_id, qr_code_id, created_at)
                VALUES (?, ?, ?, CURRENT_TIMESTAMP(3))
                """,
                shortCode,
                companyId,
                qrCodeId);
    }

    public ShortCodeRoute find(String shortCode) {
        try {
            return registryJdbcTemplate.queryForObject(
                    """
                    SELECT short_code, company_id, qr_code_id
                      FROM qr_short_code_route
                     WHERE short_code = ?
                    """,
                    (rs, rowNum) -> new ShortCodeRoute(
                            rs.getString("short_code"),
                            rs.getLong("company_id"),
                            rs.getLong("qr_code_id")),
                    shortCode);
        } catch (org.springframework.dao.EmptyResultDataAccessException ex) {
            return null;
        }
    }

    public void deleteByShortCode(String shortCode) {
        registryJdbcTemplate.update(
                "DELETE FROM qr_short_code_route WHERE short_code = ?",
                shortCode);
    }

    public record ShortCodeRoute(String shortCode, long companyId, long qrCodeId) {
    }
}
