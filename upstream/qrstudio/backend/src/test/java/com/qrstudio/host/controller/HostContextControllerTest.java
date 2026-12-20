package com.qrstudio.host.controller;

import static org.junit.jupiter.api.Assertions.assertEquals;
import static org.junit.jupiter.api.Assertions.assertThrows;
import static org.junit.jupiter.api.Assertions.assertTrue;

import com.qrstudio.auth.AuthContext;
import com.qrstudio.auth.AuthPrincipal;
import com.qrstudio.common.ApiException;
import com.qrstudio.config.QrStudioProperties;
import java.util.List;
import java.util.Map;
import org.junit.jupiter.api.AfterEach;
import org.junit.jupiter.api.Test;
import org.springframework.http.HttpStatus;

class HostContextControllerTest {

    @AfterEach
    void clearAuth() {
        AuthContext.clear();
    }

    @Test
    void permissionsRejectsUnauthenticatedWhenAuthEnabled() {
        HostContextController controller = controller(true);

        ApiException ex = assertThrows(ApiException.class, controller::permissions);
        assertEquals(HttpStatus.UNAUTHORIZED, ex.getStatus());
        assertEquals("UNAUTHENTICATED", ex.getCode());
    }

    @Test
    void permissionsReturnsInternalCodesWhenEntered() {
        HostContextController controller = controller(true);
        AuthContext.setPrincipal(new AuthPrincipal(12L, 34L, "alice", "Acme", "fp"));

        Map<String, Object> body = controller.permissions();
        @SuppressWarnings("unchecked")
        List<String> codes = (List<String>) body.get("permissionCodes");

        assertEquals(
                List.of("view", "create", "edit", "enable", "disable", "delete", "download"),
                codes);
    }

    @Test
    void contextEnrichesFromPrincipal() {
        HostContextController controller = controller(true);
        AuthContext.setPrincipal(new AuthPrincipal(12L, 34L, "alice", "Acme", "fp"));

        Map<String, Object> body = controller.context("host", "9", "10");

        assertEquals("34", body.get("tenantId"));
        assertEquals(34L, body.get("companyId"));
        assertEquals(12L, body.get("userId"));
        assertEquals("alice", body.get("username"));
        assertEquals("Acme", body.get("companyName"));
        assertEquals("host", body.get("source"));
        assertEquals("9", body.get("systemId"));
        assertEquals("10", body.get("formId"));
    }

    @Test
    void contextRejectsUnauthenticatedWhenAuthEnabled() {
        HostContextController controller = controller(true);

        ApiException ex = assertThrows(ApiException.class, () -> controller.context(null, null, null));
        assertEquals("UNAUTHENTICATED", ex.getCode());
    }

    @Test
    void permissionsAvailableWithoutPrincipalWhenAuthDisabled() {
        Map<String, Object> body = controller(false).permissions();
        @SuppressWarnings("unchecked")
        List<String> codes = (List<String>) body.get("permissionCodes");
        assertEquals(7, codes.size());
        assertTrue(codes.contains("create"));
    }

    @Test
    void contextFallsBackToLocalSkeletonWhenAuthDisabled() {
        Map<String, Object> body = controller(false).context("host", null, null);
        assertEquals("local", body.get("tenantId"));
        assertEquals("host", body.get("source"));
    }

    private static HostContextController controller(boolean authEnabled) {
        QrStudioProperties properties = new QrStudioProperties();
        properties.getAuth().setEnabled(authEnabled);
        return new HostContextController(properties);
    }
}
