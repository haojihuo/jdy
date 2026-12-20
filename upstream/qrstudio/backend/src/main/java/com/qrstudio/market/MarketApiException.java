package com.qrstudio.market;

import org.springframework.http.HttpStatus;

/** jdy2-market: MG —— 市场内部口的业务错误，带 data（如 VALIDATION_FAILED 的 errors）。 */
public class MarketApiException extends RuntimeException {

    private final HttpStatus status;
    private final String code;
    private final transient Object data;

    public MarketApiException(HttpStatus status, String code, String message, Object data) {
        super(message);
        this.status = status;
        this.code = code;
        this.data = data;
    }

    public MarketApiException(HttpStatus status, String code, String message) {
        this(status, code, message, null);
    }

    public HttpStatus getStatus() {
        return status;
    }

    public String getCode() {
        return code;
    }

    public Object getData() {
        return data;
    }
}
