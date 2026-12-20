package com.qrstudio.auth;

import static org.junit.jupiter.api.Assertions.assertEquals;
import static org.junit.jupiter.api.Assertions.assertNull;

import org.junit.jupiter.api.AfterEach;
import org.junit.jupiter.api.Test;

class AuthContextTest {

    @AfterEach
    void tearDown() {
        AuthContext.clear();
    }

    @Test
    void holdsCurrentPrincipal() {
        AuthContext.setPrincipal(new AuthPrincipal(9L, 8L, "bob", "公司B", "fp"));

        assertEquals(9L, AuthContext.getUserId());
        assertEquals(8L, AuthContext.getCompanyId());
        assertEquals("bob", AuthContext.getPrincipal().getUsername());

        AuthContext.clear();
        assertNull(AuthContext.getPrincipal());
    }

    @Test
    void operatorHelpersFallback() {
        assertEquals("dev-user", AuthContext.operatorIdOr("dev-user"));
        assertEquals("当前用户", AuthContext.operatorNameOr("当前用户"));

        AuthContext.setPrincipal(new AuthPrincipal(9L, 8L, "bob", "公司B", "fp"));
        assertEquals("9", AuthContext.operatorIdOr("dev-user"));
        assertEquals("bob", AuthContext.operatorNameOr("当前用户"));
    }
}
