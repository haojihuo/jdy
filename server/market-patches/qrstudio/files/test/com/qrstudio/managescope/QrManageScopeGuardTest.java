package com.qrstudio.managescope;

import static org.assertj.core.api.Assertions.assertThat;
import static org.mockito.ArgumentMatchers.any;
import static org.mockito.ArgumentMatchers.anyLong;
import static org.mockito.ArgumentMatchers.eq;
import static org.mockito.Mockito.mock;
import static org.mockito.Mockito.never;
import static org.mockito.Mockito.verify;
import static org.mockito.Mockito.when;
import static org.springframework.test.web.servlet.request.MockMvcRequestBuilders.*;
import static org.springframework.test.web.servlet.result.MockMvcResultMatchers.status;

import com.qrstudio.common.ApiException;
import com.qrstudio.common.GlobalExceptionHandler;
import com.qrstudio.integration.cube.service.CubeSystemService;
import com.qrstudio.qrconfig.controller.QrConfigController;
import com.qrstudio.qrconfig.entity.QrConfig;
import com.qrstudio.qrconfig.mapper.QrConfigMapper;
import com.qrstudio.qrconfig.service.QrConfigService;
import java.util.List;
import java.util.Optional;
import java.util.Set;
import org.junit.jupiter.api.BeforeEach;
import org.junit.jupiter.api.Test;
import org.mockito.ArgumentCaptor;
import org.springframework.beans.factory.ObjectProvider;
import org.springframework.http.HttpStatus;
import org.springframework.http.MediaType;
import org.springframework.mock.web.MockHttpServletRequest;
import org.springframework.test.web.servlet.MockMvc;
import org.springframework.test.web.servlet.request.MockHttpServletRequestBuilder;
import org.springframework.test.web.servlet.setup.MockMvcBuilders;
import org.springframework.web.context.request.RequestContextHolder;
import org.springframework.web.context.request.ServletRequestAttributes;

/** XL / RG-1：二维码管理按所属系统核对。1 号码在系统 1（表单 11），2 号在系统 2，9 号的系统已删除。 */
class QrManageScopeGuardTest {

    private final QrConfigService service = mock(QrConfigService.class);
    private final QrManageScopeClient client = mock(QrManageScopeClient.class);
    private final CubeSystemService cube = mock(CubeSystemService.class);
    private MockMvc mvc;

    @BeforeEach
    void setUp() {
        QrConfigMapper mapper = mock(QrConfigMapper.class);
        when(mapper.selectById(1L)).thenReturn(config("1", "11"));
        when(mapper.selectById(2L)).thenReturn(config("2", "21"));
        when(mapper.selectById(9L)).thenReturn(config("99", null));
        when(client.enabled()).thenReturn(true);
        @SuppressWarnings("unchecked")
        ObjectProvider<QrManageScopeClient> provider = mock(ObjectProvider.class);
        when(provider.getIfAvailable()).thenReturn(client);
        when(provider.getObject()).thenReturn(client);
        QrManageScopeGuard guard = new QrManageScopeGuard(provider, mapper, cube);
        mvc = MockMvcBuilders.standaloneSetup(new QrConfigController(service)).addInterceptors(guard)
                .setControllerAdvice(new GlobalExceptionHandler(), new QrManageScopeGuard.BodyAdvice(guard)).build();
    }

    private static QrConfig config(String system, String form) {
        QrConfig config = new QrConfig();
        config.setSourceSystemId(system);
        config.setSourceFormId(form);
        return config;
    }

    private void as(boolean superAdmin, boolean maintain, Set<String> design, Set<String> enter) {
        when(client.fetch(any())).thenReturn(new QrManageScope(superAdmin, maintain, design, enter));
    }

    private int call(MockHttpServletRequestBuilder builder) throws Exception {
        return mvc.perform(builder.contentType(MediaType.APPLICATION_JSON)).andReturn().getResponse().getStatus();
    }

    private static String body(String system) {
        return "{\"name\":\"n\",\"generationMode\":\"fixed\",\"purpose\":\"external\",\"expiryPolicy\":\"permanent\",\"systemId\":\"" + system + "\",\"jumpUrl\":\"https://example.com\",\"version\":1}";
    }

    @Test
    void adminOfSystemOneCannotTouchSystemTwo() throws Exception {
        as(false, true, Set.of("1"), Set.of("1"));
        for (String path : List.of("/2", "/2/scan-logs", "/2/qr-codes", "/2/config-logs", "/2/", "/%32")) {
            assertThat(call(get(java.net.URI.create("/api/v1/qr-configs" + path)))).as(path).isIn(403, 404);
        }
        for (String path : List.of("/2/preview", "/2/preview-batch", "/2/enable", "/2/disable")) {
            assertThat(call(post("/api/v1/qr-configs" + path).content("{\"recordIds\":[\"1\"]}"))).as(path).isEqualTo(403);
        }
        assertThat(call(put("/api/v1/qr-configs/2").content(body("1")))).isEqualTo(403);
        assertThat(call(delete("/api/v1/qr-configs/2"))).isEqualTo(403);
        assertThat(call(post("/api/v1/qr-configs").content(body("2")))).isEqualTo(403);
        assertThat(call(put("/api/v1/qr-configs/1").content(body("2")))).as("不能把码搬到别的系统").isEqualTo(403);
        verify(service, never()).detail(anyLong());
        verify(service, never()).remove(anyLong(), any());
        verify(service, never()).update(anyLong(), any());
        verify(service, never()).create(any(), any());
    }

    @Test
    void adminOfSystemOneWorksAsBefore() throws Exception {
        as(false, true, Set.of("1"), Set.of("1"));
        assertThat(call(get("/api/v1/qr-configs/1"))).isEqualTo(200);
        assertThat(call(get("/api/v1/qr-configs/1/scan-logs"))).isEqualTo(200);
        assertThat(call(put("/api/v1/qr-configs/1").content(body("1")))).isEqualTo(200);
        assertThat(call(post("/api/v1/qr-configs/1/enable"))).isEqualTo(200);
        assertThat(call(post("/api/v1/qr-configs").content(body("1")))).isEqualTo(200);
        assertThat(call(delete("/api/v1/qr-configs/1"))).isEqualTo(204);
        assertThat(call(get("/api/v1/qr-configs"))).isEqualTo(200);
        assertThat(call(get("/api/v1/qr-configs/stats"))).isEqualTo(200);
    }

    @Test
    void viewerSeesVisibleFormsOnlyAndCannotChange() throws Exception {
        as(false, false, Set.of("1"), Set.of("1", "2"));
        when(cube.listVisibleFormIds(any(), eq("1"))).thenReturn(Optional.of(Set.of("11")));
        when(cube.listVisibleFormIds(any(), eq("2"))).thenReturn(Optional.of(Set.of("22")));
        assertThat(call(get("/api/v1/qr-configs/1"))).isEqualTo(200);
        assertThat(call(get("/api/v1/qr-configs/2"))).as("表单不可见").isEqualTo(403);
        assertThat(call(post("/api/v1/qr-configs/1/disable"))).as("没有维护权限").isEqualTo(403);
        assertThat(call(delete("/api/v1/qr-configs/1"))).isEqualTo(403);
        assertThat(call(post("/api/v1/qr-configs/2/print-payloads").content("{\"recordIds\":[\"1\"]}"))).as("打印取码按记录核对").isEqualTo(200);
    }

    @Test
    void deletedSystemIsForSuperAdminOnly() throws Exception {
        as(false, true, Set.of("1", "2"), Set.of("1", "2"));
        assertThat(call(get("/api/v1/qr-configs/9"))).isEqualTo(403);
        assertThat(call(delete("/api/v1/qr-configs/9"))).isEqualTo(403);
        as(true, true, Set.of(), Set.of());
        assertThat(call(get("/api/v1/qr-configs/9"))).isEqualTo(200);
        assertThat(call(delete("/api/v1/qr-configs/9"))).isEqualTo(204);
        assertThat(call(put("/api/v1/qr-configs/2").content(body("2")))).isEqualTo(200);
    }

    @Test
    @SuppressWarnings("unchecked")
    void revalidateKeepsVisibleIdsOnly() throws Exception {
        as(false, true, Set.of("1"), Set.of("1"));
        assertThat(call(post("/api/v1/qr-configs/revalidate").content("{\"ids\":[\"1\",\"2\",\"9\",\"x\"]}"))).isEqualTo(200);
        ArgumentCaptor<List<String>> ids = ArgumentCaptor.forClass(List.class);
        verify(service).revalidate(ids.capture(), any());
        assertThat(ids.getValue()).containsExactly("1");
    }

    @Test
    void scopeUnavailableRefuses() throws Exception {
        when(client.fetch(any())).thenThrow(new ApiException(HttpStatus.BAD_GATEWAY, "MANAGE_SCOPE_UNAVAILABLE", "x"));
        mvc.perform(get("/api/v1/qr-configs/1")).andExpect(status().isBadGateway());
        mvc.perform(delete("/api/v1/qr-configs/1")).andExpect(status().isBadGateway());
    }

    @Test
    void deletedSystemsAreHiddenFromListsExceptForSuperAdmin() {
        MockHttpServletRequest request = new MockHttpServletRequest();
        RequestContextHolder.setRequestAttributes(new ServletRequestAttributes(request));
        try {
            assertThat(QrManageScope.hideDeletedSystems()).isFalse();
            request.setAttribute(QrManageScope.ATTRIBUTE, new QrManageScope(false, true, Set.of("1"), Set.of("1")));
            assertThat(QrManageScope.hideDeletedSystems()).isTrue();
            request.setAttribute(QrManageScope.ATTRIBUTE, new QrManageScope(true, true, Set.of(), Set.of()));
            assertThat(QrManageScope.hideDeletedSystems()).isFalse();
        } finally {
            RequestContextHolder.resetRequestAttributes();
        }
    }
}
