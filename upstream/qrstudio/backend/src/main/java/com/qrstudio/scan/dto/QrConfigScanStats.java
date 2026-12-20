package com.qrstudio.scan.dto;

/**
 * 二维码配置维度的扫码统计聚合结果。
 */
public class QrConfigScanStats {

    private Long configId;
    private Long successScanCount;
    private Long abnormalScanCount;
    private Long totalScanCount;

    public Long getConfigId() {
        return configId;
    }

    public void setConfigId(Long configId) {
        this.configId = configId;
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
