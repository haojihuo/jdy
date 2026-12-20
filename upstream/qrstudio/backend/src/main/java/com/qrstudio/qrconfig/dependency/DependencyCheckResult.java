package com.qrstudio.qrconfig.dependency;

import java.util.List;

/**
 * 依赖校验结果：结果码 + 面向用户的原因文案。
 */
public record DependencyCheckResult(
        DependencyCheckCode code,
        String reason,
        List<String> missingRecordIds) {

    public static DependencyCheckResult normal() {
        return new DependencyCheckResult(DependencyCheckCode.NORMAL, null, List.of());
    }

    public static DependencyCheckResult of(DependencyCheckCode code, String reason) {
        return new DependencyCheckResult(code, reason, List.of());
    }

    public static DependencyCheckResult of(
            DependencyCheckCode code, String reason, List<String> missingRecordIds) {
        return new DependencyCheckResult(
                code,
                reason,
                missingRecordIds == null ? List.of() : List.copyOf(missingRecordIds));
    }

    public static DependencyCheckResult partialRecords(List<String> missingRecordIds, String reason) {
        return new DependencyCheckResult(
                DependencyCheckCode.PARTIAL_RECORD_MISSING,
                reason,
                missingRecordIds == null ? List.of() : List.copyOf(missingRecordIds));
    }

    public boolean isNormal() {
        return code == DependencyCheckCode.NORMAL;
    }

    public boolean isTemporarilyUnavailable() {
        return code == DependencyCheckCode.TEMPORARILY_UNAVAILABLE;
    }

    public boolean isPartialRecordMissing() {
        return code == DependencyCheckCode.PARTIAL_RECORD_MISSING;
    }

    /** 会导致配置整单标异常的资源缺失（不含部分业务数据缺失）。 */
    public boolean isResourceMissing() {
        return code == DependencyCheckCode.SYSTEM_NOT_FOUND
                || code == DependencyCheckCode.FORM_NOT_FOUND
                || code == DependencyCheckCode.FORM_DISABLED
                || code == DependencyCheckCode.FIELD_NOT_FOUND
                || code == DependencyCheckCode.RECORD_NOT_FOUND;
    }
}
