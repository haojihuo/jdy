package com.qrstudio.qrconfig.controller;

import static org.mockito.ArgumentMatchers.eq;
import static org.mockito.ArgumentMatchers.isNull;
import static org.mockito.Mockito.verify;
import static org.mockito.Mockito.when;
import static org.springframework.test.web.servlet.request.MockMvcRequestBuilders.get;
import static org.springframework.test.web.servlet.result.MockMvcResultMatchers.status;

import com.qrstudio.common.PageResult;
import com.qrstudio.qrconfig.service.QrConfigService;
import org.junit.jupiter.api.Test;
import org.springframework.beans.factory.annotation.Autowired;
import org.springframework.boot.test.autoconfigure.web.servlet.AutoConfigureMockMvc;
import org.springframework.boot.test.autoconfigure.web.servlet.WebMvcTest;
import org.springframework.boot.test.mock.mockito.MockBean;
import org.springframework.test.context.TestPropertySource;
import org.springframework.test.web.servlet.MockMvc;

@WebMvcTest(controllers = QrConfigController.class)
@AutoConfigureMockMvc(addFilters = false)
@TestPropertySource(properties = "qrstudio.auth.enabled=false")
class QrConfigControllerListTest {

    @Autowired
    private MockMvc mockMvc;

    @MockBean
    private QrConfigService qrConfigService;

    @Test
    void acceptsSnakeCaseSystemAndColumnQueryParams() throws Exception {
        when(qrConfigService.list(isNull(), eq("20"), eq("2"), isNull(), isNull(), isNull(), eq(1), eq(10)))
                .thenReturn(PageResult.empty());

        mockMvc.perform(get("/api/v1/qr-configs")
                        .param("system_id", "20")
                        .param("column_id", "2"))
                .andExpect(status().isOk());

        verify(qrConfigService).list(isNull(), eq("20"), eq("2"), isNull(), isNull(), isNull(), eq(1), eq(10));
    }
}
