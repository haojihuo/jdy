package com.qrstudio.scan.controller;

import static org.mockito.ArgumentMatchers.any;
import static org.mockito.ArgumentMatchers.eq;
import static org.mockito.Mockito.verify;
import static org.mockito.Mockito.when;
import static org.springframework.test.web.servlet.request.MockMvcRequestBuilders.get;
import static org.springframework.test.web.servlet.result.MockMvcResultMatchers.content;
import static org.springframework.test.web.servlet.result.MockMvcResultMatchers.status;

import com.qrstudio.scan.service.ScanResolveService;
import org.junit.jupiter.api.Test;
import org.springframework.beans.factory.annotation.Autowired;
import org.springframework.boot.test.autoconfigure.web.servlet.AutoConfigureMockMvc;
import org.springframework.boot.test.autoconfigure.web.servlet.WebMvcTest;
import org.springframework.boot.test.mock.mockito.MockBean;
import org.springframework.http.MediaType;
import org.springframework.http.ResponseEntity;
import org.springframework.test.context.TestPropertySource;
import org.springframework.test.web.servlet.MockMvc;

/**
 * 公开扫码 HTTP 层冒烟：不连 MySQL，验证路由委派到 ScanResolveService。
 */
@WebMvcTest(controllers = ScanController.class)
@AutoConfigureMockMvc(addFilters = false)
@TestPropertySource(properties = "qrstudio.auth.enabled=false")
class ScanControllerWebTest {

    @Autowired
    private MockMvc mockMvc;

    @MockBean
    private ScanResolveService scanResolveService;

    @Test
    void resolveDelegatesToService() throws Exception {
        when(scanResolveService.resolve(eq("abc123"), any()))
                .thenReturn(ResponseEntity.ok()
                        .contentType(MediaType.TEXT_HTML)
                        .body("<html>ok</html>"));

        mockMvc.perform(get("/q/abc123"))
                .andExpect(status().isOk())
                .andExpect(content().string("<html>ok</html>"));

        verify(scanResolveService).resolve(eq("abc123"), any());
    }

    @Test
    void imageDelegatesToService() throws Exception {
        when(scanResolveService.image(eq("abc123"), eq(200)))
                .thenReturn(ResponseEntity.ok()
                        .contentType(MediaType.IMAGE_PNG)
                        .body(new byte[] {1, 2, 3}));

        mockMvc.perform(get("/q/abc123/image").param("size", "200"))
                .andExpect(status().isOk())
                .andExpect(content().contentType(MediaType.IMAGE_PNG));

        verify(scanResolveService).image("abc123", 200);
    }
}
