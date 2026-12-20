package com.qrstudio.qrconfig.support;

import org.springframework.util.StringUtils;

/**
 * 打印模板侧读取配置时使用的标准扫码语义字段。
 */
public final class QrConfigPrintMetadata {

    public record Values(String scanAction, String viewMode, boolean printTemplateAvailable) {
    }

    private QrConfigPrintMetadata() {
    }

    /**
     * 根据生成方式与用途推导打印侧标准字段。
     *
     * <p>历史 {@code purpose=view} 在入口码模式下按数据列表兼容处理。</p>
     */
    public static Values from(String generationMode, String purpose) {
        if (!StringUtils.hasText(generationMode)) {
            return new Values(null, null, false);
        }
        String mode = generationMode.trim();
        String rawPurpose = purpose == null ? "" : purpose.trim();
        if ("field".equals(mode)) {
            return new Values(null, null, true);
        }
        if (!"entry".equals(mode)) {
            return new Values(null, null, false);
        }
        String normalizedPurpose = "view".equals(rawPurpose) ? "view_list" : rawPurpose;
        return switch (normalizedPurpose) {
            case "system_entry" -> new Values("entrance", null, false);
            case "create" -> new Values("form_edit", null, true);
            case "view_list" -> new Values("view_data", "list", true);
            case "view_single" -> new Values("view_data", "record", false);
            case "jump" -> new Values("redirect", null, false);
            default -> new Values(null, null, false);
        };
    }

    /** entry 模式下 view 与 view_list 视为同一种数据列表语义。 */
    public static String normalizeEntryPurpose(String purpose) {
        if ("view".equals(purpose)) {
            return "view_list";
        }
        return purpose;
    }
}
