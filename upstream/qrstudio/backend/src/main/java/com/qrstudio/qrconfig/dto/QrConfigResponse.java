package com.qrstudio.qrconfig.dto;

import java.util.ArrayList;
import java.util.LinkedHashMap;
import java.util.List;
import java.util.Map;

/**
 * 二维码配置接口返回结构。
 */
public class QrConfigResponse {

    private String id;
    private Integer version;
    private String name;
    private String systemId;
    private String systemName;
    private String formId;
    private String formName;
    private String generationMode;
    private String sourceFieldId;
    private String sourceFieldName;
    private String sourceFieldCode;
    private String purpose;
    private String status;
    private String abnormalReason;
    private String creatorName;
    private String createdAt;
    /** 兼容旧客户端：等同于 successScanCount。 */
    private Long scanCount;
    private Long successScanCount;
    private Long abnormalScanCount;
    private Long totalScanCount;
    private String expiryPolicy;
    private Integer validDays;
    private String expiresAt;
    private String jumpUrl;
    /** 主预览短码（入口码 / 首条可展示码），列表与详情均返回，便于前端立即渲染。 */
    private String shortCode;
    /** 主预览扫码 URL。 */
    private String url;
    /** 打印模板标准字段：entrance / form_edit / view_data / redirect。字段码通常为空。 */
    private String scanAction;
    /** 打印模板标准字段：list / record。 */
    private String viewMode;
    /** 是否可用于打印模板系统字段二维码区域（字段码、入口码数据列表、入口码表单编辑）。 */
    private Boolean printTemplateAvailable;
    private List<Map<String, Object>> displayFields = new ArrayList<>();
    private List<Map<String, Object>> targetRecords = new ArrayList<>();
    /** 已签发的短码实例（入口码创建后返回；字段码本步可能为空）。 */
    private List<Map<String, Object>> qrCodes = new ArrayList<>();

    public String getId() {
        return id;
    }

    public void setId(String id) {
        this.id = id;
    }

    public Integer getVersion() {
        return version;
    }

    public void setVersion(Integer version) {
        this.version = version;
    }

    public String getName() {
        return name;
    }

    public void setName(String name) {
        this.name = name;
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

    public String getGenerationMode() {
        return generationMode;
    }

    public void setGenerationMode(String generationMode) {
        this.generationMode = generationMode;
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

    public String getPurpose() {
        return purpose;
    }

    public void setPurpose(String purpose) {
        this.purpose = purpose;
    }

    public String getStatus() {
        return status;
    }

    public void setStatus(String status) {
        this.status = status;
    }

    public String getAbnormalReason() {
        return abnormalReason;
    }

    public void setAbnormalReason(String abnormalReason) {
        this.abnormalReason = abnormalReason;
    }

    public String getCreatorName() {
        return creatorName;
    }

    public void setCreatorName(String creatorName) {
        this.creatorName = creatorName;
    }

    public String getCreatedAt() {
        return createdAt;
    }

    public void setCreatedAt(String createdAt) {
        this.createdAt = createdAt;
    }

    public Long getScanCount() {
        return scanCount;
    }

    public void setScanCount(Long scanCount) {
        this.scanCount = scanCount;
    }

    public Long getSuccessScanCount() {
        return successScanCount;
    }

    public void setSuccessScanCount(Long successScanCount) {
        this.successScanCount = successScanCount;
    }

    public Long getAbnormalScanCount() {
        return abnormalScanCount;
    }

    public void setAbnormalScanCount(Long abnormalScanCount) {
        this.abnormalScanCount = abnormalScanCount;
    }

    public Long getTotalScanCount() {
        return totalScanCount;
    }

    public void setTotalScanCount(Long totalScanCount) {
        this.totalScanCount = totalScanCount;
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

    public String getJumpUrl() {
        return jumpUrl;
    }

    public void setJumpUrl(String jumpUrl) {
        this.jumpUrl = jumpUrl;
    }

    public String getShortCode() {
        return shortCode;
    }

    public void setShortCode(String shortCode) {
        this.shortCode = shortCode;
    }

    public String getUrl() {
        return url;
    }

    public void setUrl(String url) {
        this.url = url;
    }

    public String getScanAction() {
        return scanAction;
    }

    public void setScanAction(String scanAction) {
        this.scanAction = scanAction;
    }

    public String getViewMode() {
        return viewMode;
    }

    public void setViewMode(String viewMode) {
        this.viewMode = viewMode;
    }

    public Boolean getPrintTemplateAvailable() {
        return printTemplateAvailable;
    }

    public void setPrintTemplateAvailable(Boolean printTemplateAvailable) {
        this.printTemplateAvailable = printTemplateAvailable;
    }

    public List<Map<String, Object>> getDisplayFields() {
        return displayFields;
    }

    public void setDisplayFields(List<Map<String, Object>> displayFields) {
        this.displayFields = displayFields;
    }

    public List<Map<String, Object>> getTargetRecords() {
        return targetRecords;
    }

    public void setTargetRecords(List<Map<String, Object>> targetRecords) {
        this.targetRecords = targetRecords;
    }

    public List<Map<String, Object>> getQrCodes() {
        return qrCodes;
    }

    public void setQrCodes(List<Map<String, Object>> qrCodes) {
        this.qrCodes = qrCodes == null ? new ArrayList<>() : qrCodes;
    }

    public static Map<String, Object> displayField(String label, String type, String value) {
        return displayField(label, type, value, null, null);
    }

    public static Map<String, Object> displayField(
            String label,
            String type,
            String value,
            String sourceFieldId,
            String sourceFieldName) {
        Map<String, Object> map = new LinkedHashMap<>();
        map.put("label", label);
        map.put("type", type);
        map.put("value", value);
        if (sourceFieldId != null) {
            map.put("sourceFieldId", sourceFieldId);
        }
        if (sourceFieldName != null) {
            map.put("sourceFieldName", sourceFieldName);
        }
        return map;
    }

    public static Map<String, Object> targetRecord(String id, String name) {
        return targetRecord(id, name, null, null);
    }

    public static Map<String, Object> targetRecord(String id, String name, String shortCode, String url) {
        Map<String, Object> map = new LinkedHashMap<>();
        map.put("id", id);
        map.put("name", name);
        if (shortCode != null) {
            map.put("shortCode", shortCode);
        }
        if (url != null) {
            map.put("url", url);
            map.put("payload", url);
        }
        return map;
    }
}
