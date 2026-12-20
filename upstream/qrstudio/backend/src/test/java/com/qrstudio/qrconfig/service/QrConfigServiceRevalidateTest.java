package com.qrstudio.qrconfig.service;

import static org.junit.jupiter.api.Assertions.assertEquals;
import static org.mockito.ArgumentMatchers.any;
import static org.mockito.ArgumentMatchers.eq;
import static org.mockito.Mockito.mock;
import static org.mockito.Mockito.verify;
import static org.mockito.Mockito.when;

import com.fasterxml.jackson.databind.ObjectMapper;
import com.qrstudio.auth.service.AuthService;
import com.qrstudio.common.PageResult;
import com.qrstudio.integration.cube.service.CubeSystemService;
import com.qrstudio.qrcode.QrCodeBackfillService;
import com.qrstudio.qrcode.QrCodeIssueService;
import com.qrstudio.qrconfig.dependency.ResourceDependencyValidationService;
import com.qrstudio.qrconfig.mapper.QrCodeMapper;
import com.qrstudio.qrconfig.mapper.QrConfigDisplayFieldMapper;
import com.qrstudio.qrconfig.mapper.QrConfigMapper;
import com.qrstudio.qrconfig.mapper.QrConfigTargetRecordMapper;
import com.qrstudio.qrconfig.mapper.QrDataSourceMapper;
import com.qrstudio.scan.service.ScanLogService;
import com.qrstudio.tenant.context.TenantContext;
import java.util.List;
import java.util.Map;
import org.junit.jupiter.api.AfterEach;
import org.junit.jupiter.api.BeforeEach;
import org.junit.jupiter.api.Test;
import org.springframework.mock.web.MockHttpServletRequest;

class QrConfigServiceRevalidateTest {

    private final ResourceDependencyValidationService dependencyValidationService =
            mock(ResourceDependencyValidationService.class);
    private QrConfigService service;

    @BeforeEach
    void setUp() {
        service = new QrConfigService(
                mock(QrConfigMapper.class),
                mock(QrConfigDisplayFieldMapper.class),
                mock(QrConfigTargetRecordMapper.class),
                mock(QrCodeMapper.class),
                mock(QrDataSourceMapper.class),
                new ObjectMapper(),
                mock(QrCodeIssueService.class),
                mock(QrCodeBackfillService.class),
                mock(ScanLogService.class),
                mock(ConfigOperationLogService.class),
                mock(CubeSystemService.class),
                mock(AuthService.class),
                dependencyValidationService,
                null,
                null);
        TenantContext.setCompanyId(1L);
    }

    @AfterEach
    void tearDown() {
        TenantContext.clear();
    }

    @Test
    void revalidateDelegatesToDependencyValidationService() {
        MockHttpServletRequest request = new MockHttpServletRequest();
        Map<String, Object> item = new java.util.LinkedHashMap<>();
        item.put("id", "6");
        item.put("version", 2);
        item.put("status", "abnormal");
        item.put("abnormalReason", "系统不存在");
        item.put("checkCode", null);
        item.put("checkMessage", null);
        item.put("prunedRecords", 0);
        PageResult<Map<String, Object>> expected = new PageResult<>(List.of(item), 1);
        when(dependencyValidationService.revalidate(eq(List.of("6", "3")), any()))
                .thenReturn(expected);

        PageResult<Map<String, Object>> page = service.revalidate(List.of("6", "3"), request);

        assertEquals(1, page.total());
        assertEquals("abnormal", page.items().get(0).get("status"));
        verify(dependencyValidationService).revalidate(List.of("6", "3"), request);
    }
}
