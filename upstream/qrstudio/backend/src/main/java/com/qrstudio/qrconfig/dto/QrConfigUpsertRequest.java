package com.qrstudio.qrconfig.dto;

import jakarta.validation.constraints.NotBlank;
import jakarta.validation.constraints.Size;
import java.util.ArrayList;
import java.util.List;

public class QrConfigUpsertRequest {

    @NotBlank
    @Size(max = 80)
    private String name;
    @NotBlank
    private String generationMode;
    @NotBlank
    private String purpose;
    @NotBlank
    private String systemId;
    private String systemName;
    private String formId;
    private String formName;
    private String sourceFieldId;
    private String sourceFieldName;
    /** 表单字段稳定编码，供打印模板按字段匹配配置。 */
    @Size(max = 128)
    private String sourceFieldCode;
    private String jumpUrl;
    @NotBlank
    private String expiryPolicy;
    private Integer validDays;
    private String expiresAt;
    private Integer version;
    /** 校验接口排除自身配置；创建/更新可忽略。 */
    private String excludeConfigId;
    private List<DisplayFieldRequest> displayFields = new ArrayList<>();
    private List<TargetRecordRequest> targetRecords = new ArrayList<>();

    public String getName() {
        return name;
    }

    public void setName(String name) {
        this.name = name;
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

    public String getSystemId() {
        return systemId;
    }

    public void setSystemId(String systemId) {
        this.systemId = systemId;
    }

    public String getSystemName() {
        return systemName;
    }

    public void setSystemName(String systemName) {
        this.systemName = systemName;
    }

    public String getFormId() {
        return formId;
    }

    public void setFormId(String formId) {
        this.formId = formId;
    }

    public String getFormName() {
        return formName;
    }

    public void setFormName(String formName) {
        this.formName = formName;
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

    public String getSourceFieldCode() {
        return sourceFieldCode;
    }

    public void setSourceFieldCode(String sourceFieldCode) {
        this.sourceFieldCode = sourceFieldCode;
    }

    public String getJumpUrl() {
        return jumpUrl;
    }

    public void setJumpUrl(String jumpUrl) {
        this.jumpUrl = jumpUrl;
    }

    public String getExpiryPolicy() {
        return expiryPolicy;
    }

    public void setExpiryPolicy(String expiryPolicy) {
        this.expiryPolicy = expiryPolicy;
    }

    public Integer getValidDays() {
        return validDays;
    }

    public void setValidDays(Integer validDays) {
        this.validDays = validDays;
    }

    public String getExpiresAt() {
        return expiresAt;
    }

    public void setExpiresAt(String expiresAt) {
        this.expiresAt = expiresAt;
    }

    public Integer getVersion() {
        return version;
    }

    public void setVersion(Integer version) {
        this.version = version;
    }

    public String getExcludeConfigId() {
        return excludeConfigId;
    }

    public void setExcludeConfigId(String excludeConfigId) {
        this.excludeConfigId = excludeConfigId;
    }

    public List<DisplayFieldRequest> getDisplayFields() {
        return displayFields;
    }

    public void setDisplayFields(List<DisplayFieldRequest> displayFields) {
        this.displayFields = displayFields == null ? new ArrayList<>() : displayFields;
    }

    public List<TargetRecordRequest> getTargetRecords() {
        return targetRecords;
    }

    public void setTargetRecords(List<TargetRecordRequest> targetRecords) {
        this.targetRecords = targetRecords == null ? new ArrayList<>() : targetRecords;
    }

    public static class DisplayFieldRequest {
        private String label;
        private String type;
        private String value;
        private String sourceFieldId;
        private String sourceFieldName;

        public String getLabel() {
            return label;
        }

        public void setLabel(String label) {
            this.label = label;
        }

        public String getType() {
            return type;
        }

        public void setType(String type) {
            this.type = type;
        }

        public String getValue() {
            return value;
        }

        public void setValue(String value) {
            this.value = value;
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
    }

    public static class TargetRecordRequest {
        private String id;
        private String name;

        public String getId() {
            return id;
        }

        public void setId(String id) {
            this.id = id;
        }

        public String getName() {
            return name;
        }

        public void setName(String name) {
            this.name = name;
        }
    }
}
