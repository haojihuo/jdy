package com.qrstudio.auth;

import static org.junit.jupiter.api.Assertions.assertFalse;
import static org.junit.jupiter.api.Assertions.assertTrue;

import org.junit.jupiter.api.Test;
import org.springframework.mock.web.MockHttpServletRequest;

class AuthPathMatcherTest {

    @Test
    void publicPaths() {
        assertTrue(AuthPathMatcher.isPublic("/q/abc"));
        assertTrue(AuthPathMatcher.isPublic("/q/abc/image"));
        assertTrue(AuthPathMatcher.isPublic("/scan-preview/expired"));
        assertTrue(AuthPathMatcher.isPublic("/actuator/health"));
        assertTrue(AuthPathMatcher.isPublic("/api/v1/auth/bootstrap"));
        assertTrue(AuthPathMatcher.isPublic("/api/v1/auth/me"));
        assertTrue(AuthPathMatcher.isPublic("/api/v1/auth/logout"));
        assertFalse(AuthPathMatcher.isPublic("/api/internal/v1/resource-events"));
        assertFalse(AuthPathMatcher.isPublic("/api/internal"));
        assertFalse(AuthPathMatcher.isPublic("/api/internal/v1/other"));
    }

    @Test
    void managementPathsNotPublic() {
        assertFalse(AuthPathMatcher.isPublic("/api/v1/qr-configs"));
        assertFalse(AuthPathMatcher.isPublic("/api/v1/cube/systems"));
        assertFalse(AuthPathMatcher.isPublic("/api/v1/me/permissions"));
        assertFalse(AuthPathMatcher.isPublic("/api/v1/context"));
        assertFalse(AuthPathMatcher.isPublic("/api/v1/qr-configs/1/qr-codes"));
    }

    @Test
    void onlyListedAddressesArePublic() {
        for (String path : new String[] {"/q", "/q/", "/q/a/b", "/q/a/image/x", "/scan-preview", "/scan-preview/a/b",
                "/actuator", "/actuator/env", "/actuator/health/x", "/api/v1/auth", "/api/v1/auth/", "/api/v1/auth/other",
                "/api/v1/auth/me/x", "/api/v1/scan/field-codes", "/api/v1/scan/field-codes/a/b", "/Q/abc", ""}) {
            assertFalse(AuthPathMatcher.isPublic(path), path);
        }
    }

    /** 第一个是浏览器发来的原文，第二个是 Tomcat 规范化后的路径。 */
    @Test
    void messyAddressesNeedLogin() {
        String[][] cases = {
            {"/api/v1/auth/..;/qr-configs", "/api/v1/qr-configs"},
            {"/api/v1/auth/%2e%2e/qr-configs", "/api/v1/qr-configs"},
            {"/api/v1/auth/../qr-configs", "/api/v1/qr-configs"},
            {"/q/..;/api/v1/qr-configs", "/api/v1/qr-configs"},
            {"/q/%2E%2E/api/v1/qr-configs", "/api/v1/qr-configs"},
            {"/q/%252e%252e/api/v1/qr-configs", "/q/%2e%2e/api/v1/qr-configs"},
            {"/q/abc;x=1", "/q/abc"},
            {"/q//abc", "/q/abc"},
            {"/q/abc\\x", "/q/abc/x"},
            {"/api/v1/auth/me", "/api/v1/qr-configs"},
            {"/internal/market/..;/api/v1/qr-configs", "/internal/api/v1/qr-configs"},
        };
        for (String[] c : cases) {
            assertFalse(AuthPathMatcher.isPublic(request(c[0], c[1])), c[0]);
        }
        assertTrue(AuthPathMatcher.isPublic(request("/q/abc", "/q/abc")));
        assertTrue(AuthPathMatcher.isPublic(request("/api/v1/auth/me", "/api/v1/auth/me")));
    }

    private static MockHttpServletRequest request(String raw, String normalized) {
        MockHttpServletRequest request = new MockHttpServletRequest("GET", raw);
        request.setServletPath(normalized);
        return request;
    }
}
