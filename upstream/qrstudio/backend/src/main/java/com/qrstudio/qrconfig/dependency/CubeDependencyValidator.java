package com.qrstudio.qrconfig.dependency;

import com.qrstudio.common.ApiException;
import com.qrstudio.config.QrStudioProperties;
import com.qrstudio.integration.cube.client.CubeSystemAppClient;
import com.qrstudio.integration.cube.dto.CubeDisplayFieldDto;
import com.qrstudio.integration.cube.dto.CubeFormDataSourceDto;
import com.qrstudio.integration.cube.dto.CubeSystemAppDto;
import com.qrstudio.integration.cube.service.CubeSystemService;
import com.qrstudio.qrconfig.dependency.DependencyCheckInput.DisplayFieldRef;
import java.util.ArrayList;
import java.util.List;
import java.util.Locale;
import java.util.Set;
import org.springframework.stereotype.Component;
import org.springframework.util.StringUtils;

/**
 * 津点云 CUBE 依赖校验：系统 / 表单 / 字段是否真实可用且对当前用户可见。
 *
 * <p>有 userId 时走 accessible / visible-tree；后台复检无 userId 时仅用全量存在性检查。</p>
 */
@Component
public class CubeDependencyValidator implements DependencyValidator {

    public static final String ADAPTER_CODE = "cube";

    private final CubeSystemAppClient cubeSystemAppClient;
    private final QrStudioProperties properties;

    public CubeDependencyValidator(CubeSystemAppClient cubeSystemAppClient, QrStudioProperties properties) {
        this.cubeSystemAppClient = cubeSystemAppClient;
        this.properties = properties;
    }

    @Override
    public String adapterCode() {
        return ADAPTER_CODE;
    }

    @Override
    public DependencyCheckResult validate(
            DependencyCheckInput input,
            String auth,
            Long companyId,
            Long userId,
            DependencyLookupCache cache) {
        if (input == null || !StringUtils.hasText(input.getSystemId())) {
            return DependencyCheckResult.of(DependencyCheckCode.SYSTEM_NOT_FOUND, "系统不存在");
        }
        if (!properties.getCube().isEnabled()) {
            return DependencyCheckResult.of(
                    DependencyCheckCode.TEMPORARILY_UNAVAILABLE,
                    "暂时无法校验依赖，请稍后重试");
        }

        DependencyLookupCache lookup = cache == null ? new DependencyLookupCache() : cache;
        boolean personalized = userId != null && userId > 0;
        try {
            // 存在性用全量目录，权限用 accessible；避免「已删除」与「无权限」混淆。
            List<CubeSystemAppDto> allSystems = loadAllSystems(lookup, auth, companyId);
            CubeSystemAppDto system = findSystem(allSystems, input.getSystemId());
            if (system == null) {
                return DependencyCheckResult.of(DependencyCheckCode.SYSTEM_NOT_FOUND, "系统不存在");
            }
            if (personalized) {
                List<CubeSystemAppDto> accessible =
                        loadAccessibleSystems(lookup, auth, companyId, userId);
                if (findSystem(accessible, input.getSystemId()) == null) {
                    return DependencyCheckResult.of(
                            DependencyCheckCode.SYSTEM_NOT_ACCESSIBLE, "当前账号无权访问该系统");
                }
            }

            boolean needsForm = input.isRequiresForm() || "field".equals(input.getGenerationMode());
            if (!needsForm) {
                return DependencyCheckResult.normal();
            }
            if (!StringUtils.hasText(input.getFormId())) {
                return DependencyCheckResult.of(DependencyCheckCode.FORM_NOT_FOUND, "关联表单已删除");
            }

            long systemId = system.getId();
            long formId = parsePositiveLong(input.getFormId());
            if (formId <= 0) {
                return DependencyCheckResult.of(DependencyCheckCode.FORM_NOT_FOUND, "关联表单已删除");
            }

            // data-sources：软删栏目不会出现；可见树只用于权限，不用于「是否删除」。
            List<CubeFormDataSourceDto> catalogForms =
                    loadCatalogForms(lookup, auth, companyId, userId, systemId);
            CubeFormDataSourceDto form = findForm(catalogForms, formId);
            if (form == null) {
                return DependencyCheckResult.of(DependencyCheckCode.FORM_NOT_FOUND, "关联表单已删除");
            }
            if (personalized) {
                Set<Long> visible = loadVisibleFormIds(lookup, auth, companyId, userId, systemId);
                if (!visible.contains(formId)) {
                    return DependencyCheckResult.of(
                            DependencyCheckCode.FORM_NOT_VISIBLE, "当前账号无权访问该表单");
                }
            }
            if (isFormDisabled(form)) {
                return DependencyCheckResult.of(DependencyCheckCode.FORM_DISABLED, "关联表单已停用");
            }

            boolean needsFields = "field".equals(input.getGenerationMode())
                    || (input.getDisplayFields() != null && !input.getDisplayFields().isEmpty())
                    || StringUtils.hasText(input.getSourceFieldId());
            if (needsFields) {
                List<CubeDisplayFieldDto> fields =
                        loadFields(lookup, auth, companyId, userId, systemId, formId, form.getDefinitionId());

                if ("field".equals(input.getGenerationMode()) && StringUtils.hasText(input.getSourceFieldId())) {
                    if (!containsField(fields, input.getSourceFieldId(), input.getSourceFieldName())) {
                        return DependencyCheckResult.of(
                                DependencyCheckCode.FIELD_NOT_FOUND,
                                "编码来源字段已删除");
                    }
                }

                if (input.getDisplayFields() != null) {
                    for (DisplayFieldRef displayField : input.getDisplayFields()) {
                        if (displayField == null) {
                            continue;
                        }
                        if (!containsField(fields, displayField.fieldId(), displayField.fieldName())) {
                            String label = StringUtils.hasText(displayField.fieldName())
                                    ? displayField.fieldName().trim()
                                    : (StringUtils.hasText(displayField.fieldId())
                                            ? displayField.fieldId().trim()
                                            : "未知字段");
                            return DependencyCheckResult.of(
                                    DependencyCheckCode.FIELD_NOT_FOUND,
                                    "展示字段" + label + "已删除");
                        }
                    }
                }
            }

            // view_single：按配置中的 targetRecordIds，逐条调 instances/detail；
            // 200 存在，404 已删除；401/403/5xx/超时只返回暂时不可用。
            if ("view_single".equalsIgnoreCase(input.getPurpose())
                    && input.getTargetRecordIds() != null
                    && !input.getTargetRecordIds().isEmpty()) {
                if (form == null || form.getDefinitionId() == null || form.getDefinitionId() <= 0) {
                    return temporaryUnavailable();
                }
                List<String> targetIds = new ArrayList<>();
                for (String raw : input.getTargetRecordIds()) {
                    if (StringUtils.hasText(raw)) {
                        String id = raw.trim();
                        if (!id.isEmpty() && !targetIds.contains(id)) {
                            targetIds.add(id);
                        }
                    }
                }
                if (!targetIds.isEmpty()) {
                    List<String> missing = new ArrayList<>();
                    for (String recordId : targetIds) {
                        try {
                            cubeSystemAppClient.getFormInstanceDetail(
                                    auth,
                                    companyId,
                                    userId,
                                    form.getDefinitionId(),
                                    systemId,
                                    formId,
                                    recordId);
                        } catch (ApiException ex) {
                            if ("CUBE_RECORD_NOT_FOUND".equals(ex.getCode())) {
                                missing.add(recordId);
                                continue;
                            }
                            if (isTemporaryFailure(ex)) {
                                throw new DependencyCheckException(temporaryUnavailable());
                            }
                            throw ex;
                        }
                    }
                    if (missing.isEmpty()) {
                        return DependencyCheckResult.normal();
                    }
                    if (missing.size() >= targetIds.size()) {
                        return DependencyCheckResult.of(
                                DependencyCheckCode.RECORD_NOT_FOUND,
                                "关联业务数据已全部删除",
                                missing);
                    }
                    if (input.isStrictTargetRecords()) {
                        return DependencyCheckResult.of(
                                DependencyCheckCode.RECORD_NOT_FOUND,
                                "关联业务数据已部分删除");
                    }
                    return DependencyCheckResult.partialRecords(
                            missing,
                            "关联业务数据已部分删除");
                }
            }

            return DependencyCheckResult.normal();
        } catch (DependencyCheckException ex) {
            return ex.result();
        } catch (ApiException ex) {
            if (isTemporaryFailure(ex)) {
                return temporaryUnavailable();
            }
            throw ex;
        } catch (RuntimeException ex) {
            return temporaryUnavailable();
        }
    }

    private List<CubeSystemAppDto> loadAllSystems(
            DependencyLookupCache lookup, String auth, Long companyId) {
        try {
            return lookup.systems(() -> cubeSystemAppClient.listSystemApps(auth, companyId, null));
        } catch (ApiException ex) {
            if ("CUBE_NOT_FOUND".equals(ex.getCode())) {
                throw new DependencyCheckException(
                        DependencyCheckResult.of(DependencyCheckCode.SYSTEM_NOT_FOUND, "系统不存在"));
            }
            if (isTemporaryFailure(ex)) {
                throw new DependencyCheckException(temporaryUnavailable());
            }
            throw ex;
        }
    }

    private List<CubeSystemAppDto> loadAccessibleSystems(
            DependencyLookupCache lookup, String auth, Long companyId, Long userId) {
        try {
            return lookup.accessibleSystems(
                    () -> cubeSystemAppClient.listAccessibleSystemApps(auth, companyId, userId, null));
        } catch (ApiException ex) {
            if (isTemporaryFailure(ex)) {
                throw new DependencyCheckException(temporaryUnavailable());
            }
            throw ex;
        }
    }

    private List<CubeFormDataSourceDto> loadCatalogForms(
            DependencyLookupCache lookup,
            String auth,
            Long companyId,
            Long userId,
            long systemId) {
        try {
            return lookup.forms(
                    systemId,
                    () -> cubeSystemAppClient.listFormsBySystem(auth, companyId, userId, systemId));
        } catch (ApiException ex) {
            if ("CUBE_NOT_FOUND".equals(ex.getCode())) {
                throw new DependencyCheckException(
                        DependencyCheckResult.of(DependencyCheckCode.FORM_NOT_FOUND, "关联表单已删除"));
            }
            if (isTemporaryFailure(ex)) {
                throw new DependencyCheckException(temporaryUnavailable());
            }
            throw ex;
        }
    }

    private Set<Long> loadVisibleFormIds(
            DependencyLookupCache lookup,
            String auth,
            Long companyId,
            Long userId,
            long systemId) {
        try {
            return lookup.visibleFormIds(
                    systemId,
                    () -> CubeSystemService.collectVisibleFormColumnIds(
                            cubeSystemAppClient.listVisibleColumnTree(auth, companyId, userId, systemId)));
        } catch (ApiException ex) {
            if (isTemporaryFailure(ex)) {
                throw new DependencyCheckException(temporaryUnavailable());
            }
            throw ex;
        }
    }

    private List<CubeDisplayFieldDto> loadFields(
            DependencyLookupCache lookup,
            String auth,
            Long companyId,
            Long userId,
            long systemId,
            long formId,
            Long definitionId) {
        try {
            return lookup.fields(
                    systemId,
                    formId,
                    () -> cubeSystemAppClient.listDisplayFields(
                            auth, companyId, userId, systemId, formId, definitionId));
        } catch (ApiException ex) {
            if ("CUBE_NOT_FOUND".equals(ex.getCode())) {
                throw new DependencyCheckException(
                        DependencyCheckResult.of(DependencyCheckCode.FIELD_NOT_FOUND, "编码来源字段已删除"));
            }
            if (isTemporaryFailure(ex)) {
                throw new DependencyCheckException(temporaryUnavailable());
            }
            throw ex;
        }
    }

    private static DependencyCheckResult temporaryUnavailable() {
        return DependencyCheckResult.of(
                DependencyCheckCode.TEMPORARILY_UNAVAILABLE,
                "暂时无法校验依赖，请稍后重试");
    }

    private static boolean isTemporaryFailure(ApiException ex) {
        String code = ex.getCode();
        return "CUBE_UNAUTHORIZED".equals(code)
                || "NO_DATA_READ_PERMISSION".equals(code)
                || "MISSING_HOST_TOKEN".equals(code)
                || "MISSING_COMPANY_ID".equals(code)
                || "MISSING_USER_ID".equals(code)
                || "CUBE_NOT_CONFIGURED".equals(code)
                || "CUBE_UPSTREAM_ERROR".equals(code)
                || "CUBE_UNAVAILABLE".equals(code)
                || "CUBE_BAD_REQUEST".equals(code)
                || "CUBE_NOT_FOUND".equals(code)
                || "RECORDS_TOO_LARGE".equals(code)
                || "CUBE_DATA_INCONSISTENT".equals(code);
    }

    private static final class DependencyCheckException extends RuntimeException {
        private final DependencyCheckResult result;

        private DependencyCheckException(DependencyCheckResult result) {
            this.result = result;
        }

        private DependencyCheckResult result() {
            return result;
        }
    }

    private static CubeSystemAppDto findSystem(List<CubeSystemAppDto> systems, String systemId) {
        if (systems == null || !StringUtils.hasText(systemId)) {
            return null;
        }
        String needle = systemId.trim();
        for (CubeSystemAppDto system : systems) {
            if (system != null && system.getId() != null && needle.equals(String.valueOf(system.getId()))) {
                return system;
            }
        }
        return null;
    }

    private static CubeFormDataSourceDto findForm(List<CubeFormDataSourceDto> forms, long formId) {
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

    private static boolean isFormDisabled(CubeFormDataSourceDto form) {
        if (form == null || !StringUtils.hasText(form.getStatus())) {
            return false;
        }
        String status = form.getStatus().trim().toLowerCase(Locale.ROOT);
        return "disabled".equals(status)
                || "inactive".equals(status)
                || "停用".equals(form.getStatus().trim());
    }

    private static boolean containsField(List<CubeDisplayFieldDto> fields, String fieldId, String fieldName) {
        if (fields == null || fields.isEmpty()) {
            return false;
        }
        if (StringUtils.hasText(fieldId)) {
            String needle = fieldId.trim();
            for (CubeDisplayFieldDto field : fields) {
                if (field == null) {
                    continue;
                }
                if (StringUtils.hasText(field.getFieldId()) && needle.equals(field.getFieldId().trim())) {
                    return true;
                }
                if (StringUtils.hasText(field.getCode()) && needle.equals(field.getCode().trim())) {
                    return true;
                }
            }
            return false;
        }
        if (!StringUtils.hasText(fieldName)) {
            return false;
        }
        String name = fieldName.trim();
        for (CubeDisplayFieldDto field : fields) {
            if (field == null) {
                continue;
            }
            if (StringUtils.hasText(field.getLabel()) && name.equals(field.getLabel().trim())) {
                return true;
            }
            if (StringUtils.hasText(field.getDisplayPath()) && name.equals(field.getDisplayPath().trim())) {
                return true;
            }
            if (StringUtils.hasText(field.getCode()) && name.equals(field.getCode().trim())) {
                return true;
            }
        }
        return false;
    }

    private static long parsePositiveLong(String raw) {
        try {
            return Long.parseLong(raw.trim());
        } catch (Exception ex) {
            return -1L;
        }
    }
}
