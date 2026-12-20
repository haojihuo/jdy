package com.qrstudio.auth;

import static org.junit.jupiter.api.Assertions.assertEquals;
import static org.junit.jupiter.api.Assertions.assertNull;
import static org.junit.jupiter.api.Assertions.assertTrue;
import static org.mockito.ArgumentMatchers.anyString;
import static org.mockito.Mockito.never;
import static org.mockito.Mockito.verify;
import static org.mockito.Mockito.when;

import com.fasterxml.jackson.databind.ObjectMapper;
import com.qrstudio.auth.service.AuthService;
import com.qrstudio.common.ApiException;
import com.qrstudio.config.QrStudioProperties;
import jakarta.servlet.FilterChain;
import org.junit.jupiter.api.AfterEach;
import org.junit.jupiter.api.BeforeEach;
import org.junit.jupiter.api.Test;
import org.junit.jupiter.api.extension.ExtendWith;
import org.mockito.Mock;
import org.mockito.junit.jupiter.MockitoExtension;
import org.springframework.http.HttpStatus;
import org.springframework.mock.web.MockHttpServletRequest;
import org.springframework.mock.web.MockHttpServletResponse;

@ExtendWith(MockitoExtension.class)
class AuthTokenFilterTest {

    @Mock
    private AuthService authService;
    @Mock
    private FilterChain filterChain;

    private AuthTokenFilter filter;

    @BeforeEach
    void setUp() {
        QrStudioProperties properties = new QrStudioProperties();
        properties.getAuth().setEnabled(true);
        filter = new AuthTokenFilter(authService, properties, new ObjectMapper());
    }

    @AfterEach
    void tearDown() {
        AuthContext.clear();
    }

    @Test
    void rejectsMissingToken() throws Exception {
        when(authService.authenticate(null))
                .thenThrow(new ApiException(HttpStatus.UNAUTHORIZED, "MISSING_HOST_TOKEN", "缺 Token"));

        MockHttpServletRequest request = new MockHttpServletRequest("GET", "/api/v1/qr-configs");
        MockHttpServletResponse response = new MockHttpServletResponse();

        filter.doFilter(request, response, filterChain);

        assertEquals(401, response.getStatus());
        assertTrue(response.getContentAsString().contains("MISSING_HOST_TOKEN"));
        verify(filterChain, never()).doFilter(request, response);
    }

    @Test
    void rejectsNoPermission() throws Exception {
        when(authService.authenticate("Bearer tok"))
                .thenThrow(new ApiException(HttpStatus.FORBIDDEN, "NO_QR_PERMISSION", "无权限"));

        MockHttpServletRequest request = new MockHttpServletRequest("GET", "/api/v1/qr-configs");
        request.addHeader("Authorization", "Bearer tok");
        MockHttpServletResponse response = new MockHttpServletResponse();

        filter.doFilter(request, response, filterChain);

        assertEquals(403, response.getStatus());
        assertTrue(response.getContentAsString().contains("NO_QR_PERMISSION"));
    }

    @Test
    void setsAuthContextDuringChain() throws Exception {
        when(authService.authenticate("Bearer tok"))
                .thenReturn(new AuthPrincipal(12L, 34L, "alice", "Acme", "fp"));

        MockHttpServletRequest request = new MockHttpServletRequest("GET", "/api/v1/qr-configs");
        request.addHeader("Authorization", "Bearer tok");
        MockHttpServletResponse response = new MockHttpServletResponse();

        FilterChain assertingChain = (req, res) -> {
            assertEquals(12L, AuthContext.getUserId());
            assertEquals(34L, AuthContext.getCompanyId());
        };

        filter.doFilter(request, response, assertingChain);
        assertNull(AuthContext.getPrincipal());
    }

    @Test
    void skipsPublicPaths() throws Exception {
        MockHttpServletRequest request = new MockHttpServletRequest("GET", "/q/abc123");
        MockHttpServletResponse response = new MockHttpServletResponse();

        filter.doFilter(request, response, filterChain);

        verify(filterChain).doFilter(request, response);
        verify(authService, never()).authenticate(anyString());
    }

    @Test
    void skipsCorsPreflightOptions() throws Exception {
        MockHttpServletRequest request = new MockHttpServletRequest("OPTIONS", "/api/v1/context");
        MockHttpServletResponse response = new MockHttpServletResponse();

        filter.doFilter(request, response, filterChain);

        verify(filterChain).doFilter(request, response);
        verify(authService, never()).authenticate(anyString());
    }
}
