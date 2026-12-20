package com.qrstudio.tenant.context;

import static org.junit.jupiter.api.Assertions.assertEquals;
import static org.junit.jupiter.api.Assertions.assertNull;
import static org.junit.jupiter.api.Assertions.assertTrue;

import com.fasterxml.jackson.databind.ObjectMapper;
import com.qrstudio.auth.AuthContext;
import com.qrstudio.auth.AuthPrincipal;
import jakarta.servlet.FilterChain;
import org.junit.jupiter.api.AfterEach;
import org.junit.jupiter.api.BeforeEach;
import org.junit.jupiter.api.Test;
import org.springframework.mock.web.MockHttpServletRequest;
import org.springframework.mock.web.MockHttpServletResponse;

class TenantContextFilterTest {

    private TenantContextFilter filter;

    @BeforeEach
    void setUp() {
        filter = new TenantContextFilter(new ObjectMapper());
    }

    @AfterEach
    void tearDown() {
        AuthContext.clear();
        TenantContext.clear();
    }

    @Test
    void authCompanyWinsAndHeaderMatchAllowed() throws Exception {
        AuthContext.setPrincipal(new AuthPrincipal(12L, 34L, "u", "c", "fp"));
        MockHttpServletRequest request = new MockHttpServletRequest();
        request.addHeader("X-Company-Id", "34");
        MockHttpServletResponse response = new MockHttpServletResponse();

        FilterChain chain = (req, res) -> assertEquals(34L, TenantContext.getCompanyId());
        filter.doFilter(request, response, chain);

        assertNull(TenantContext.getCompanyId());
    }

    @Test
    void rejectsHeaderMismatchWithAuth() throws Exception {
        AuthContext.setPrincipal(new AuthPrincipal(12L, 34L, "u", "c", "fp"));
        MockHttpServletRequest request = new MockHttpServletRequest();
        request.addHeader("X-Company-Id", "99");
        MockHttpServletResponse response = new MockHttpServletResponse();

        filter.doFilter(request, response, (req, res) -> {
        });

        assertEquals(403, response.getStatus());
        assertTrue(response.getContentAsString().contains("COMPANY_MISMATCH"));
    }

    @Test
    void headerUsedWhenNoAuth() throws Exception {
        MockHttpServletRequest request = new MockHttpServletRequest();
        request.addHeader("X-Company-Id", "7");
        MockHttpServletResponse response = new MockHttpServletResponse();

        FilterChain chain = (req, res) -> assertEquals(7L, TenantContext.getCompanyId());
        filter.doFilter(request, response, chain);
    }
}
