package com.qrstudio.market;

import jakarta.servlet.http.HttpServletRequest;

/**
 * jdy2-market: MG —— 应用市场内部口的路径约定（installer 调用，网关不对外转发）。
 *
 * <p>qrstudio 没有 context-path，监听 127.0.0.1:9218，所以完整路径就是 {@code /internal/market/**}。
 * 这里是唯一的前缀定义：{@link MarketInternalTokenFilter} 用它决定「要验市场口令」，
 * 补丁后的 {@code AuthPathMatcher} 用它决定「不走津点云 Bearer」。两处必须同一个判断，
 * 否则会出现「过了 Bearer 白名单却没验口令」的缝。</p>
 */
public final class MarketInternalPaths {

    public static final String PREFIX = "/internal/market";

    private MarketInternalPaths() {
    }

    /** 原样路径（可带查询串）是否落在市场前缀下；大小写敏感，与 Spring MVC 路由一致。 */
    public static boolean matches(String uri) {
        if (uri == null || uri.isEmpty()) {
            return false;
        }
        int q = uri.indexOf('?');
        String path = q >= 0 ? uri.substring(0, q) : uri;
        return path.equals(PREFIX) || path.startsWith(PREFIX + "/");
    }

    /**
     * 请求是否「碰到」市场前缀：原始 URI 或容器规范化后的 servletPath+pathInfo 任一命中都算。
     * <p>为什么两个都看：Tomcat 的 getRequestURI() 是未解码、未规范化的原文，而路由用的是规范化后的路径。
     * {@code /internal/market/%2e%2e/api/v1/qr-configs} 原文命中前缀、实际路由到管理端接口；
     * {@code /api/../internal/market/x} 正好相反。两种都要交给市场过滤器按 404 拒掉。</p>
     */
    public static boolean touches(HttpServletRequest request) {
        return matches(request.getRequestURI()) || matches(normalizedPath(request));
    }

    /**
     * 原始 URI 是否「干净」：不含编码、分号参数、反斜杠、重复斜杠、点段，且与容器规范化路径一致。
     * 不干净的一律当不存在（404），不去猜它想访问什么。
     */
    public static boolean isCanonical(HttpServletRequest request) {
        String raw = request.getRequestURI();
        if (raw == null || raw.isEmpty()) {
            return false;
        }
        if (raw.indexOf('%') >= 0 || raw.indexOf(';') >= 0 || raw.indexOf('\\') >= 0 || raw.contains("//")) {
            return false;
        }
        for (String segment : raw.split("/", -1)) {
            if (".".equals(segment) || "..".equals(segment)) {
                return false;
            }
        }
        String contextPath = request.getContextPath() == null ? "" : request.getContextPath();
        String withoutContext = raw.startsWith(contextPath) ? raw.substring(contextPath.length()) : raw;
        String normalized = normalizedPath(request);
        // 单测里的 MockHttpServletRequest 可能没有 servletPath/pathInfo，此时只能依赖上面的原文检查
        return normalized.isEmpty() || normalized.equals(withoutContext);
    }

    private static String normalizedPath(HttpServletRequest request) {
        String servletPath = request.getServletPath() == null ? "" : request.getServletPath();
        String pathInfo = request.getPathInfo() == null ? "" : request.getPathInfo();
        return servletPath + pathInfo;
    }
}
