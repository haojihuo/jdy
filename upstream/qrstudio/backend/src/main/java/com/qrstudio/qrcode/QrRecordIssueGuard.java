package com.qrstudio.qrcode;

import com.qrstudio.common.ApiException;
import com.qrstudio.integration.cube.client.CubeSystemAppClient;
import com.qrstudio.integration.cube.dto.CubeFormDataSourceDto;
import com.qrstudio.integration.cube.dto.CubeFormInstanceDto;
import com.qrstudio.qrconfig.entity.QrConfig;
import java.util.ArrayList;
import java.util.Collection;
import java.util.LinkedHashMap;
import java.util.List;
import java.util.Map;
import org.springframework.http.HttpStatus;
import org.springframework.stereotype.Service;
import org.springframework.util.StringUtils;

/**
 * 签发前确认业务记录仍在，且字段码的编码来源字段有值。
 * 数字 0 和布尔 false 算有效值。
 */
@Service
public class QrRecordIssueGuard {

    public static final String RECORD_NOT_FOUND = "RECORD_NOT_FOUND";
    public static final String SOURCE_FIELD_EMPTY = "SOURCE_FIELD_EMPTY";

    private final CubeSystemAppClient cubeSystemAppClient;

    public QrRecordIssueGuard(CubeSystemAppClient cubeSystemAppClient) {
        this.cubeSystemAppClient = cubeSystemAppClient;
    }

    /**
     * 可以签发时返回 null。记录不存在、编码字段为空，或上游暂时失败时返回拒绝原因。
     */
    public Rejection check(
            QrConfig config,
            String recordId,
            String authorization,
            Long companyId,
            Long userId) {
        if (!StringUtils.hasText(recordId)) {
            return new Rejection(HttpStatus.BAD_REQUEST, "TARGET_RECORD_REQUIRED", "请选择业务数据");
        }
        return checkAll(config, List.of(recordId.trim()), authorization, companyId, userId).get(recordId.trim());
    }

    /**
     * 同一批记录只查询一次表单定义，再按记录拉取详情。
     * 返回值只包含不能签发的记录。
     */
    public Map<String, Rejection> checkAll(
            QrConfig config,
            List<String> recordIds,
            String authorization,
            Long companyId,
            Long userId) {
        Map<String, Rejection> rejected = new LinkedHashMap<>();
        if (recordIds == null || recordIds.isEmpty()) {
            return rejected;
        }
        Rejection shared = sharedRejection(config, authorization, companyId, userId);
        if (shared != null) {
            for (String recordId : recordIds) {
                if (StringUtils.hasText(recordId)) {
                    rejected.put(recordId.trim(), shared);
                }
            }
            return rejected;
        }
        long systemId = parsePositiveLong(config.getSourceSystemId());
        long formId = parsePositiveLong(config.getSourceFormId());
        try {
            CubeFormDataSourceDto form = findForm(authorization, companyId, userId, systemId, formId);
            if (form == null || form.getDefinitionId() == null) {
                return rejectAll(recordIds, new Rejection(
                        HttpStatus.NOT_FOUND, "FORM_NOT_FOUND", "关联表单不存在，不能生成二维码"));
            }
            for (String recordId : recordIds) {
                if (!StringUtils.hasText(recordId)) {
                    continue;
                }
                String normalized = recordId.trim();
                Rejection rejection = checkInstance(
                        config, form, normalized, authorization, companyId, userId, systemId, formId);
                if (rejection != null) {
                    rejected.put(normalized, rejection);
                }
            }
            return rejected;
        } catch (ApiException ex) {
            return rejectAll(recordIds, toRejection(ex));
        }
    }

    private Rejection checkInstance(
            QrConfig config,
            CubeFormDataSourceDto form,
            String recordId,
            String authorization,
            Long companyId,
            Long userId,
            long systemId,
            long formId) {
        try {
            CubeFormInstanceDto instance = cubeSystemAppClient.getFormInstanceDetail(
                    authorization,
                    companyId,
                    userId,
                    form.getDefinitionId(),
                    systemId,
                    formId,
                    recordId);
            if (instance == null) {
                return recordMissing();
            }
            if ("field".equals(config.getGenerationMode()) && isBlankSourceValue(sourceValue(instance, config))) {
                return new Rejection(
                        HttpStatus.UNPROCESSABLE_ENTITY,
                        SOURCE_FIELD_EMPTY,
                        "编码来源字段“" + sourceFieldLabel(config) + "”为空，不能生成二维码");
            }
            return null;
        } catch (ApiException ex) {
            return toRejection(ex);
        }
    }

    private static Rejection sharedRejection(
            QrConfig config, String authorization, Long companyId, Long userId) {
        if (config == null || config.getId() == null) {
            return new Rejection(HttpStatus.BAD_REQUEST, "INVALID_CONFIG", "配置无效");
        }
        if (parsePositiveLong(config.getSourceSystemId()) == null
                || parsePositiveLong(config.getSourceFormId()) == null) {
            return new Rejection(HttpStatus.UNPROCESSABLE_ENTITY, "MISSING_FORM", "该配置缺少有效的系统或表单，不能生成二维码");
        }
        if (!StringUtils.hasText(authorization) || companyId == null || userId == null) {
            return new Rejection(HttpStatus.BAD_REQUEST, "MISSING_AUTHORIZATION", "缺少登录信息，无法校验业务数据");
        }
        return null;
    }

    private static Rejection toRejection(ApiException ex) {
        if (HttpStatus.NOT_FOUND.equals(ex.getStatus()) || "CUBE_RECORD_NOT_FOUND".equals(ex.getCode())) {
            return recordMissing();
        }
        return new Rejection(ex.getStatus(), ex.getCode(), ex.getMessage());
    }

    private static Map<String, Rejection> rejectAll(List<String> recordIds, Rejection rejection) {
        Map<String, Rejection> rejected = new LinkedHashMap<>();
        for (String recordId : recordIds) {
            if (StringUtils.hasText(recordId)) {
                rejected.put(recordId.trim(), rejection);
            }
        }
        return rejected;
    }

    /** null、空白字符串、空集合为空；0、false、字符串 "0" 和 "false" 都不是空。 */
    public static boolean isBlankSourceValue(Object value) {
        if (value == null) {
            return true;
        }
        if (value instanceof Boolean || value instanceof Number) {
            return false;
        }
        if (value instanceof CharSequence text) {
            return !StringUtils.hasText(text.toString());
        }
        if (value instanceof Collection<?> items) {
            if (items.isEmpty()) {
                return true;
            }
            for (Object item : items) {
                if (!isBlankSourceValue(item)) {
                    return false;
                }
            }
            return true;
        }
        if (value instanceof Map<?, ?> map) {
            if (map.isEmpty()) {
                return true;
            }
            for (Object item : map.values()) {
                if (!isBlankSourceValue(item)) {
                    return false;
                }
            }
            return true;
        }
        return !StringUtils.hasText(String.valueOf(value));
    }

    private CubeFormDataSourceDto findForm(
            String authorization, Long companyId, Long userId, long systemId, long formId) {
        List<CubeFormDataSourceDto> forms = cubeSystemAppClient.listFormsBySystem(
                authorization, companyId, userId, systemId);
        if (forms == null) {
            return null;
        }
        for (CubeFormDataSourceDto form : forms) {
            if (form != null && form.getColumnId() != null && form.getColumnId() == formId) {
                return form;
            }
        }
        return null;
    }

    /**
     * 主表优先。主表没有该字段时读取子表：多行里任意一行不是空值即可生成。
     * 所有行都为空、没有行、或找不到字段，视为空。0 和 false 不是空。
     */
    private static Object sourceValue(CubeFormInstanceDto instance, QrConfig config) {
        Map<String, Object> root = instance.getRootValues();
        if (root != null && !root.isEmpty()) {
            if (contains(root, config.getSourceFieldId())) {
                return lookup(root, config.getSourceFieldId());
            }
            if (contains(root, config.getSourceFieldCode())) {
                return lookup(root, config.getSourceFieldCode());
            }
        }
        return subformCells(instance.getSubformValues(), config.getSourceFieldId(), config.getSourceFieldCode());
    }

    private static List<Object> subformCells(
            Map<String, List<Map<String, Object>>> subforms, String fieldId, String fieldCode) {
        List<Object> cells = new ArrayList<>();
        if (subforms == null || subforms.isEmpty()) {
            return cells;
        }
        for (List<Map<String, Object>> rows : subforms.values()) {
            if (rows == null) {
                continue;
            }
            for (Map<String, Object> row : rows) {
                if (row == null) {
                    continue;
                }
                if (contains(row, fieldId)) {
                    cells.add(lookup(row, fieldId));
                } else if (contains(row, fieldCode)) {
                    cells.add(lookup(row, fieldCode));
                }
            }
        }
        return cells;
    }

    private static boolean contains(Map<String, ?> values, String key) {
        if (!StringUtils.hasText(key)) {
            return false;
        }
        String trimmed = key.trim();
        if (values.containsKey(trimmed)) {
            return true;
        }
        for (String existing : values.keySet()) {
            if (existing != null && trimmed.equals(existing.trim())) {
                return true;
            }
        }
        return false;
    }

    private static Object lookup(Map<String, ?> values, String key) {
        String trimmed = key.trim();
        if (values.containsKey(trimmed)) {
            return values.get(trimmed);
        }
        for (String existing : values.keySet()) {
            if (existing != null && trimmed.equals(existing.trim())) {
                return values.get(existing);
            }
        }
        return null;
    }

    private static String sourceFieldLabel(QrConfig config) {
        if (StringUtils.hasText(config.getSourceFieldName())) {
            return config.getSourceFieldName().trim();
        }
        if (StringUtils.hasText(config.getSourceFieldCode())) {
            return config.getSourceFieldCode().trim();
        }
        if (StringUtils.hasText(config.getSourceFieldId())) {
            return config.getSourceFieldId().trim();
        }
        return "编码来源字段";
    }

    private static Rejection recordMissing() {
        return new Rejection(HttpStatus.NOT_FOUND, RECORD_NOT_FOUND, "业务数据不存在或已删除");
    }

    private static Long parsePositiveLong(String raw) {
        if (!StringUtils.hasText(raw)) {
            return null;
        }
        try {
            long value = Long.parseLong(raw.trim());
            return value > 0 ? value : null;
        } catch (NumberFormatException ex) {
            return null;
        }
    }

    public record Rejection(HttpStatus status, String code, String message) {
        public ApiException toException() {
            return new ApiException(status, code, message);
        }
    }
}
