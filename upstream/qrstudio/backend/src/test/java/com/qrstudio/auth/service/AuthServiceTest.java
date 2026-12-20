package com.qrstudio.auth.service;

import static org.junit.jupiter.api.Assertions.assertEquals;
import static org.junit.jupiter.api.Assertions.assertThrows;
import static org.mockito.ArgumentMatchers.eq;
import static org.mockito.Mockito.times;
import static org.mockito.Mockito.verify;
import static org.mockito.Mockito.when;

import com.qrstudio.auth.AuthIdentityCache;
import com.qrstudio.auth.AuthPrincipal;
import com.qrstudio.auth.dto.AuthUserResponse;
import com.qrstudio.common.ApiException;
import com.qrstudio.config.QrStudioProperties;
import com.qrstudio.integration.cube.client.CubeAuthClient;
import com.qrstudio.integration.cube.dto.CubeExternalAuthContextDto;
import com.qrstudio.tenant.provision.TenantDatabaseProvisionService;
import org.junit.jupiter.api.BeforeEach;
import org.junit.jupiter.api.Test;
import org.junit.jupiter.api.extension.ExtendWith;
import org.mockito.Mock;
import org.mockito.junit.jupiter.MockitoExtension;
import org.springframework.http.HttpStatus;

@ExtendWith(MockitoExtension.class)
class AuthServiceTest {

    @Mock
    private CubeAuthClient cubeAuthClient;

    private QrStudioProperties properties;
    private AuthIdentityCache identityCache;
    private AuthService service;
    @Mock
    private TenantDatabaseProvisionService tenantProvisionService;

    @BeforeEach
    void setUp() {
        properties = new QrStudioProperties();
        properties.getAuth().setEnabled(true);
        properties.getAuth().setIdentityCacheTtlSeconds(30);
        identityCache = new AuthIdentityCache(properties);
        service = new AuthService(properties, cubeAuthClient, identityCache, tenantProvisionService);
    }

    @Test
    void bootstrapReturnsUserWhenAllowed() {
        when(cubeAuthClient.fetchExternalAuthContext("Bearer tok", "qrstudio"))
                .thenReturn(context(12L, 34L, "alice"));

        AuthUserResponse user = service.bootstrap("Bearer tok");

        assertEquals(12L, user.getUserId());
        assertEquals(34L, user.getCompanyId());
        assertEquals("alice", user.getUsername());
    }

    @Test
    void bootstrapDeniedWithoutPermission() {
        when(cubeAuthClient.fetchExternalAuthContext("Bearer tok", "qrstudio"))
                .thenThrow(new ApiException(HttpStatus.FORBIDDEN, "NO_QR_PERMISSION", "no"));

        ApiException ex = assertThrows(ApiException.class, () -> service.bootstrap("Bearer tok"));
        assertEquals("NO_QR_PERMISSION", ex.getCode());
    }

    @Test
    void authenticateCachesByFingerprint() {
        when(cubeAuthClient.fetchExternalAuthContext("Bearer tok", "qrstudio"))
                .thenReturn(context(12L, 34L, "alice"));

        service.authenticate("Bearer tok");
        service.authenticate("Bearer tok");

        verify(cubeAuthClient, times(1)).fetchExternalAuthContext("Bearer tok", "qrstudio");
        verify(tenantProvisionService, times(1)).ensureProvisioned(eq(34L), eq(""));
    }

    @Test
    void logoutInvalidatesCache() {
        when(cubeAuthClient.fetchExternalAuthContext("Bearer tok", "qrstudio"))
                .thenReturn(context(12L, 34L, "alice"));
        service.authenticate("Bearer tok");

        service.logout("Bearer tok");
        service.authenticate("Bearer tok");

        verify(cubeAuthClient, times(2)).fetchExternalAuthContext("Bearer tok", "qrstudio");
    }

    @Test
    void missingCompanyRejected() {
        when(cubeAuthClient.fetchExternalAuthContext("Bearer tok", "qrstudio"))
                .thenReturn(context(12L, null, "alice"));

        ApiException ex = assertThrows(ApiException.class, () -> service.bootstrap("Bearer tok"));
        assertEquals("MISSING_COMPANY_ID", ex.getCode());
    }

    @Test
    void missingTokenRejectedWithoutLocalBearer() {
        ApiException ex = assertThrows(ApiException.class, () -> service.bootstrap(null));
        assertEquals("MISSING_HOST_TOKEN", ex.getCode());
    }

    @Test
    void localBearerFallback() {
        properties.getCube().setLocalBearerToken("local-tok");
        when(cubeAuthClient.fetchExternalAuthContext("Bearer local-tok", "qrstudio"))
                .thenReturn(context(12L, 34L, "alice"));

        AuthPrincipal principal = service.authenticate(null);
        assertEquals(12L, principal.getUserId());
    }

    private static CubeExternalAuthContextDto context(Long userId, Long companyId, String username) {
        CubeExternalAuthContextDto dto = new CubeExternalAuthContextDto();
        dto.setAppCode("qrstudio");
        dto.setAllowed(true);
        dto.setUserId(userId);
        dto.setCompanyId(companyId);
        dto.setUsername(username);
        return dto;
    }
}
