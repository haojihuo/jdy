package com.qrstudio.qrconfig.support;

import java.util.LinkedHashMap;
import java.util.Map;
import org.springframework.util.StringUtils;

/**
 * 字段码展示名称模式。库内只存 field_name / custom。
 * 自定义名称只改变扫码标签，不改变取值字段。
 */
public final class DisplayFieldNameMode {

    public static final String FIELD_NAME = "field_name";
    public static final String CUSTOM = "custom";
    /** 迁移前的来源字段行。读取时按与 Flyway 相同的规则归类，保存时不再写回该值。 */
    public static final String LEGACY_FIELD = "field";

    private DisplayFieldNameMode() {
    }

    public static boolean isFieldNameRequest(String type) {
        return FIELD_NAME.equals(type) || "字段名称".equals(type);
    }

    public static boolean isCustomRequest(String type) {
        return CUSTOM.equals(type) || "自定义名称".equals(type);
    }

    public static boolean isAcceptedRequest(String type) {
        return isFieldNameRequest(type) || isCustomRequest(type);
    }

    /** 请求中的名称模式落到库内值。无法识别时返回 null。 */
    public static String storedMode(String type) {
        if (isCustomRequest(type)) {
            return CUSTOM;
        }
        if (isFieldNameRequest(type)) {
            return FIELD_NAME;
        }
        return null;
    }

    /**
     * 读取时的名称模式。
     * field_name / custom 原样使用；历史 field 按迁移规则归类；fixed 及其他值原样返回，不改写成正常模式。
     */
    public static String responseMode(String itemType, String displayLabel, String sourceFieldName) {
        if (FIELD_NAME.equals(itemType) || CUSTOM.equals(itemType)) {
            return itemType;
        }
        if (LEGACY_FIELD.equals(itemType)) {
            return classifyLegacyField(displayLabel, sourceFieldName);
        }
        return itemType == null ? "" : itemType;
    }

    /**
     * 与 V2 迁移相同：空白按空串处理，比较区分大小写。
     * 来源名称缺失且展示名称有值时为 custom；两边相同（含都为空）为 field_name。
     */
    public static String classifyLegacyField(String displayLabel, String sourceFieldName) {
        String label = trim(displayLabel);
        String source = trim(sourceFieldName);
        if (source.isEmpty() && !label.isEmpty()) {
            return CUSTOM;
        }
        if (label.equals(source)) {
            return FIELD_NAME;
        }
        return CUSTOM;
    }

    /** 扫码实际展示：来源字段、显示名称、顺序。名称模式本身不参与指纹。 */
    public static Map<String, Object> fingerprintItem(String fieldId, String label, int order) {
        Map<String, Object> item = new LinkedHashMap<>();
        item.put("fieldId", StringUtils.hasText(fieldId) ? fieldId.trim() : null);
        item.put("label", trim(label));
        item.put("order", order);
        return item;
    }

    public static String trim(String value) {
        return StringUtils.hasText(value) ? value.trim() : "";
    }
}
