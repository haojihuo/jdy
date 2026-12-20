package com.qrstudio.auth.controller;

import static org.mockito.ArgumentMatchers.any;
import static org.mockito.ArgumentMatchers.eq;
import static org.mockito.Mockito.verify;
import static org.mockito.Mockito.when;
import static org.springframework.test.web.servlet.request.MockMvcRequestBuilders.get;
import static org.springframework.test.web.servlet.request.MockMvcRequestBuilders.post;
import static org.springframework.test.web.servlet.result.MockMvcResultMatchers.header;
import static org.springframework.test.web.servlet.result.MockMvcResultMatchers.jsonPath;
import static org.springframework.test.web.servlet.result.MockMvcResultMatchers.status;

import com.qrstudio.auth.dto.AuthUserResponse;
import com.qrstudio.auth.service.AuthService;
import com.qrstudio.common.ApiException;
import com.qrstudio.common.GlobalExceptionHandler;
import org.junit.jupiter.api.Test;
import org.springframework.beans.factory.annotation.Autowired;
import org.springframework.boot.test.autoconfigure.web.servlet.WebMvcTest;
import org.springframework.boot.test.mock.mockito.MockBean;
import org.springframework.context.annotation.Import;
import org.springframework.http.HttpHeaders;
import org.springframework.http.HttpStatus;
import org.springframework.test.context.TestPropertySource;
import org.springframework.test.web.servlet.MockMvc;

@WebMvcTest(controllers = AuthController.class)
@Import(GlobalExceptionHandler.class)
@TestPropertySource(properties = "qrstudio.auth.enabled=false")
class AuthControllerWebTest {

    @Autowired
    private MockMvc mockMvc;

    @MockBean
    private AuthService authService;

    @Test
    void bootstrapReturnsUserWithoutSessionCookie() throws Exception {
        AuthUserResponse user = new AuthUserResponse();
        user.setUserId(12L);
        user.setCompanyId(34L);
        user.setUsername("alice");
        user.setCompanyName("Acme");
        when(authService.bootstrap("Bearer tok")).thenReturn(user);

        mockMvc.perform(post("/api/v1/auth/bootstrap").header(HttpHeaders.AUTHORIZATION, "Bearer tok"))
                .andExpect(status().isOk())
                .andExpect(jsonPath("$.userId").value(12))
                .andExpect(jsonPath("$.companyId").value(34))
                .andExpect(header().doesNotExist(HttpHeaders.SET_COOKIE));
    }

    @Test
    void bootstrapNoPermissionMapsTo403() throws Exception {
        when(authService.bootstrap(any()))
                .thenThrow(new ApiException(HttpStatus.FORBIDDEN, "NO_QR_PERMISSION", "当前账号无二维码访问权限"));

        mockMvc.perform(post("/api/v1/auth/bootstrap").header(HttpHeaders.AUTHORIZATION, "Bearer tok"))
                .andExpect(status().isForbidden())
                .andExpect(jsonPath("$.code").value("NO_QR_PERMISSION"));
    }

    @Test
    void meUnauthorized() throws Exception {
        when(authService.currentUser(eq("Bearer tok")))
                .thenThrow(new ApiException(HttpStatus.UNAUTHORIZED, "CUBE_UNAUTHORIZED", "失效"));

        mockMvc.perform(get("/api/v1/auth/me").header(HttpHeaders.AUTHORIZATION, "Bearer tok"))
                .andExpect(status().isUnauthorized())
                .andExpect(jsonPath("$.code").value("CUBE_UNAUTHORIZED"));
    }

    @Test
    void logoutClearsIdentityCacheOnly() throws Exception {
        mockMvc.perform(post("/api/v1/auth/logout").header(HttpHeaders.AUTHORIZATION, "Bearer tok"))
                .andExpect(status().isOk())
                .andExpect(jsonPath("$.ok").value(true))
                .andExpect(header().doesNotExist(HttpHeaders.SET_COOKIE));

        verify(authService).logout("Bearer tok");
    }
}
