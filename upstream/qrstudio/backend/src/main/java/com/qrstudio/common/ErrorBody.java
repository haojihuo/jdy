package com.qrstudio.common;

import java.util.Map;

/**
 * 与 frontend/js/api.js 对齐的错误体：message / code / traceId / fieldErrors。
 */
public record ErrorBody(
        String message,
        String code,
        String traceId,
        Map<String, String> fieldErrors
) {
    public static ErrorBody of(String message, String code, String traceId) {
        return new ErrorBody(message, code, traceId, null);
    }
}
