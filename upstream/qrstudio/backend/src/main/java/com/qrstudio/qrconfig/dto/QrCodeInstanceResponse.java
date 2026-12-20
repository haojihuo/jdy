package com.qrstudio.qrconfig.dto;

/** 配置下实际签发的二维码实例，供配置详情逐码查看。 */
public class QrCodeInstanceResponse {

    private String id;
    private String shortCode;
    private String url;
    private String sourceRecordId;
    private String recordLabel;
    private String status;
    private String invalidReason;
    private String generatedAt;
    private String lastScannedAt;
    private Long successScanCount;
    private Long abnormalScanCount;
    private Long totalScanCount;

    public String getId() {
        return id;
    }

    public void setId(String id) {
        this.id = id;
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

    public String getSourceRecordId() {
        return sourceRecordId;
    }

    public void setSourceRecordId(String sourceRecordId) {
        this.sourceRecordId = sourceRecordId;
    }

    public String getRecordLabel() {
        return recordLabel;
    }

    public void setRecordLabel(String recordLabel) {
        this.recordLabel = recordLabel;
    }

    public String getStatus() {
        return status;
    }

    public void setStatus(String status) {
        this.status = status;
    }

    public String getInvalidReason() {
        return invalidReason;
    }

    public void setInvalidReason(String invalidReason) {
        this.invalidReason = invalidReason;
    }

    public String getGeneratedAt() {
        return generatedAt;
    }

    public void setGeneratedAt(String generatedAt) {
        this.generatedAt = generatedAt;
    }

    public String getLastScannedAt() {
        return lastScannedAt;
    }

    public void setLastScannedAt(String lastScannedAt) {
        this.lastScannedAt = lastScannedAt;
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
}
