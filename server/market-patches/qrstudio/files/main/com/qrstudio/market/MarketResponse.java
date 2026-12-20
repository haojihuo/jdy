package com.qrstudio.market;

/**
 * jdy2-market: MG —— 市场内部口统一返回 {@code {code, message, data}}（契约 15 §2）。
 * <p>qrstudio 自己的管理端接口返回 {@code {message, code, traceId}}，市场口不跟它，跟平台其他服务一致，
 * installer 才能用同一套解析。</p>
 */
public record MarketResponse(String code, String message, Object data) {

    public static final String OK = "OK";

    public static MarketResponse ok(Object data) {
        return new MarketResponse(OK, "ok", data);
    }

    public static MarketResponse error(String code, String message, Object data) {
        return new MarketResponse(code, message, data);
    }
}
