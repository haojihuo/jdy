package com.qrstudio.scan.service;

import com.qrstudio.common.ApiException;
import com.qrstudio.config.QrStudioProperties;
import com.qrstudio.qrconfig.entity.QrCode;
import com.qrstudio.qrconfig.entity.QrConfig;
import java.nio.charset.StandardCharsets;
import java.util.LinkedHashMap;
import java.util.Map;
import org.springframework.http.HttpStatus;
import org.springframework.util.StringUtils;

/**
 * 入口码扫码后的移动 H5 地址。cid 在 # 前，hash 使用对外路由，参数值只编码一次。
 */
final class UniappEntryUrl {

    private static final char[] HEX = "0123456789ABCDEF".toCharArray();

    private UniappEntryUrl() {
    }

    static String build(QrStudioProperties.MobileH5 mobileH5, long companyId, QrConfig config, QrCode code) {
        String origin = normalizeOrigin(mobileH5 == null ? null : mobileH5.getOrigin());
        if (!StringUtils.hasText(origin)) {
            throw missing("移动 H5 地址未配置，无法跳转");
        }
        if (companyId <= 0) {
            throw missing("缺少企业，无法跳转");
        }
        String purpose = config.getPurpose() == null ? "" : config.getPurpose().trim();
        String hashPath = hashPath(purpose, config, code);
        return assemble(origin, mobileH5.getDeployPath(), companyId, hashPath);
    }

    /** 字段码跳到现有单条查看页，并带上 qrType 与 shortCode，供手机端改调二维码详情接口。 */
    static String buildField(QrStudioProperties.MobileH5 mobileH5, long companyId, QrConfig config, QrCode code) {
        String origin = normalizeOrigin(mobileH5 == null ? null : mobileH5.getOrigin());
        if (!StringUtils.hasText(origin)) {
            throw missing("移动 H5 地址未配置，无法跳转");
        }
        if (companyId <= 0) {
            throw missing("缺少企业，无法跳转");
        }
        String systemId = trim(config.getSourceSystemId());
        String columnId = trim(config.getSourceFormId());
        String recordId = code == null ? "" : trim(code.getSourceRecordId());
        String shortCode = code == null ? "" : trim(code.getShortCode());
        require(systemId, "缺少系统，无法跳转");
        require(columnId, "缺少表单，无法跳转");
        require(recordId, "缺少业务数据，无法跳转");
        require(shortCode, "缺少短码，无法跳转");
        String hashPath = query("/pages/single/form/page", ordered(
                "systemId", systemId,
                "columnId", columnId,
                "mode", "view",
                "recordId", recordId,
                "kind", "form",
                "formType", "normal",
                "source", "cube",
                "qrType", "field",
                "shortCode", shortCode,
                "title", trim(config.getSourceFormName())));
        return assemble(origin, mobileH5.getDeployPath(), companyId, hashPath);
    }

    private static String assemble(String origin, String deployPath, long companyId, String hashPath) {
        return origin + normalizeDeployPath(deployPath) + "/?cid=" + encode(String.valueOf(companyId)) + "#" + hashPath;
    }

    private static String hashPath(String purpose, QrConfig config, QrCode code) {
        String systemId = trim(config.getSourceSystemId());
        String columnId = trim(config.getSourceFormId());
        String recordId = code == null ? "" : trim(code.getSourceRecordId());
        return switch (purpose) {
            case "system_entry" -> {
                require(systemId, "缺少系统，无法跳转");
                yield query("/pages/column/list", ordered(
                        "systemId", systemId,
                        "systemName", trim(config.getSourceSystemName())));
            }
            case "create" -> {
                require(systemId, "缺少系统，无法跳转");
                require(columnId, "缺少表单，无法跳转");
                yield query("/pages/single/form/page", ordered(
                        "systemId", systemId,
                        "columnId", columnId,
                        "mode", "create",
                        "kind", "form",
                        "formType", "normal",
                        "source", "cube",
                        "title", trim(config.getSourceFormName())));
            }
            case "view_single" -> {
                require(systemId, "缺少系统，无法跳转");
                require(columnId, "缺少表单，无法跳转");
                require(recordId, "缺少业务数据，无法跳转");
                yield query("/pages/single/form/page", ordered(
                        "systemId", systemId,
                        "columnId", columnId,
                        "mode", "view",
                        "recordId", recordId,
                        "kind", "form",
                        "formType", "normal",
                        "source", "cube",
                        "title", trim(config.getSourceFormName())));
            }
            default -> throw missing("当前入口码用途暂不支持跳转");
        };
    }

    private static Map<String, String> ordered(String... keyValues) {
        Map<String, String> params = new LinkedHashMap<>();
        for (int i = 0; i + 1 < keyValues.length; i += 2) {
            if (StringUtils.hasText(keyValues[i + 1])) {
                params.put(keyValues[i], keyValues[i + 1]);
            }
        }
        return params;
    }

    private static String query(String path, Map<String, String> params) {
        StringBuilder query = new StringBuilder();
        params.forEach((key, value) -> {
            if (query.length() > 0) {
                query.append('&');
            }
            query.append(encode(key)).append('=').append(encode(value));
        });
        return query.length() == 0 ? path : path + "?" + query;
    }

    /** 对齐 encodeURIComponent：每个值只编码一次，括号等保留字符不编码。 */
    static String encode(String raw) {
        byte[] bytes = raw.getBytes(StandardCharsets.UTF_8);
        StringBuilder out = new StringBuilder(bytes.length * 3);
        for (byte value : bytes) {
            int code = value & 0xff;
            if (isUnreserved(code)) {
                out.append((char) code);
            } else {
                out.append('%').append(HEX[code >>> 4]).append(HEX[code & 0x0f]);
            }
        }
        return out.toString();
    }

    private static boolean isUnreserved(int code) {
        return (code >= 'A' && code <= 'Z')
                || (code >= 'a' && code <= 'z')
                || (code >= '0' && code <= '9')
                || code == '-'
                || code == '_'
                || code == '.'
                || code == '!'
                || code == '~'
                || code == '*'
                || code == '\''
                || code == '('
                || code == ')';
    }

    private static String normalizeOrigin(String origin) {
        if (!StringUtils.hasText(origin)) {
            return "";
        }
        String trimmed = origin.trim();
        while (trimmed.endsWith("/")) {
            trimmed = trimmed.substring(0, trimmed.length() - 1);
        }
        return trimmed;
    }

    private static String normalizeDeployPath(String deployPath) {
        if (!StringUtils.hasText(deployPath)) {
            return "";
        }
        String trimmed = deployPath.trim();
        if (!trimmed.startsWith("/")) {
            trimmed = "/" + trimmed;
        }
        while (trimmed.endsWith("/")) {
            trimmed = trimmed.substring(0, trimmed.length() - 1);
        }
        return "/".equals(trimmed) ? "" : trimmed;
    }

    private static String trim(String value) {
        return StringUtils.hasText(value) ? value.trim() : "";
    }

    private static void require(String value, String message) {
        if (!StringUtils.hasText(value)) {
            throw missing(message);
        }
    }

    private static ApiException missing(String message) {
        return new ApiException(HttpStatus.BAD_REQUEST, "ENTRY_TARGET_MISSING", message);
    }
}
