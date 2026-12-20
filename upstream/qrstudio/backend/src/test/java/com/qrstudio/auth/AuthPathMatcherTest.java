package com.qrstudio.auth;

import static org.junit.jupiter.api.Assertions.assertFalse;
import static org.junit.jupiter.api.Assertions.assertTrue;

import org.junit.jupiter.api.Test;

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
}
