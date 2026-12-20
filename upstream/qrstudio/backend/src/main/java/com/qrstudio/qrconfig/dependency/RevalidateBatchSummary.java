package com.qrstudio.qrconfig.dependency;

/**
 * 单企业（或一批）依赖复检结果摘要，供定时任务日志使用。
 */
public record RevalidateBatchSummary(int checked, int markedAbnormal, int temporarilyUnavailable) {

    public static RevalidateBatchSummary empty() {
        return new RevalidateBatchSummary(0, 0, 0);
    }

    public RevalidateBatchSummary merge(RevalidateBatchSummary other) {
        if (other == null) {
            return this;
        }
        return new RevalidateBatchSummary(
                checked + other.checked,
                markedAbnormal + other.markedAbnormal,
                temporarilyUnavailable + other.temporarilyUnavailable);
    }
}
