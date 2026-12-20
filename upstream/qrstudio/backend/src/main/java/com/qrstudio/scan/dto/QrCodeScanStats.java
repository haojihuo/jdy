package com.qrstudio.scan.dto;

/** 单个二维码实例的扫码聚合结果。 */
public class QrCodeScanStats {

    private Long qrCodeId;
    private Long successScanCount;
    private Long abnormalScanCount;
    private Long totalScanCount;

    public Long getQrCodeId() {
        return qrCodeId;
    }

    public void setQrCodeId(Long qrCodeId) {
        this.qrCodeId = qrCodeId;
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
