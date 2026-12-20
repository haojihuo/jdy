package com.qrstudio.qrconfig.dependency;

import java.util.ArrayList;
import java.util.List;

/**
 * 一次依赖校验所需的配置快照，与具体存储实体解耦。
 */
public class DependencyCheckInput {

    private String adapterCode;
    private String systemId;
    private String formId;
    private boolean requiresForm;
    private String generationMode;
    private String purpose;
    private String sourceFieldId;
    private String sourceFieldName;
    private List<DisplayFieldRef> displayFields = new ArrayList<>();
    /** 仅 view_single：已绑定的业务数据 ID。view_list 不传，不做业务数据存在性校验。 */
    private List<String> targetRecordIds = new ArrayList<>();
    /**
     * true：任一绑定数据缺失即失败（保存/启用）。
     * false：全部缺失才算配置级异常；部分缺失返回 {@code PARTIAL_RECORD_MISSING} 供清理。
     */
    private boolean strictTargetRecords;

    public String getAdapterCode() {
        return adapterCode;
    }

    public void setAdapterCode(String adapterCode) {
        this.adapterCode = adapterCode;
    }

    public String getSystemId() {
        return systemId;
    }

    public void setSystemId(String systemId) {
        this.systemId = systemId;
    }

    public String getFormId() {
        return formId;
    }

    public void setFormId(String formId) {
        this.formId = formId;
    }

    public boolean isRequiresForm() {
        return requiresForm;
    }

    public void setRequiresForm(boolean requiresForm) {
        this.requiresForm = requiresForm;
    }

    public String getGenerationMode() {
        return generationMode;
    }

    public void setGenerationMode(String generationMode) {
        this.generationMode = generationMode;
    }

    public String getPurpose() {
        return purpose;
    }

    public void setPurpose(String purpose) {
        this.purpose = purpose;
    }

    public String getSourceFieldId() {
        return sourceFieldId;
    }

    public void setSourceFieldId(String sourceFieldId) {
        this.sourceFieldId = sourceFieldId;
    }

    public String getSourceFieldName() {
        return sourceFieldName;
    }

    public void setSourceFieldName(String sourceFieldName) {
        this.sourceFieldName = sourceFieldName;
    }

    public List<DisplayFieldRef> getDisplayFields() {
        return displayFields;
    }

    public void setDisplayFields(List<DisplayFieldRef> displayFields) {
        this.displayFields = displayFields == null ? new ArrayList<>() : displayFields;
    }

    public List<String> getTargetRecordIds() {
        return targetRecordIds;
    }

    public void setTargetRecordIds(List<String> targetRecordIds) {
        this.targetRecordIds = targetRecordIds == null ? new ArrayList<>() : targetRecordIds;
    }

    public boolean isStrictTargetRecords() {
        return strictTargetRecords;
    }

    public void setStrictTargetRecords(boolean strictTargetRecords) {
        this.strictTargetRecords = strictTargetRecords;
    }

    public record DisplayFieldRef(String fieldId, String fieldName) {
    }
}
