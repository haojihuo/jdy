package com.qrstudio.qrcode;

import static org.mockito.ArgumentMatchers.any;
import static org.mockito.ArgumentMatchers.anyLong;
import static org.mockito.ArgumentMatchers.anyString;
import static org.mockito.Mockito.mock;
import static org.mockito.Mockito.never;
import static org.mockito.Mockito.verify;
import static org.mockito.Mockito.when;

import com.qrstudio.common.ApiException;
import com.qrstudio.integration.cube.client.CubeSystemAppClient;
import com.qrstudio.integration.cube.dto.CubeFormDataSourceDto;
import com.qrstudio.integration.cube.dto.CubeFormInstanceDto;
import com.qrstudio.qrconfig.entity.QrConfig;
import com.qrstudio.qrconfig.mapper.QrConfigMapper;
import com.qrstudio.qrconfig.mapper.QrConfigTargetRecordMapper;
import com.qrstudio.tenant.context.TenantContext;
import java.util.LinkedHashMap;
import java.util.List;
import java.util.Map;
import java.util.concurrent.ExecutorService;
import java.util.concurrent.Executors;
import org.junit.jupiter.api.AfterEach;
import org.junit.jupiter.api.BeforeEach;
import org.junit.jupiter.api.Test;
import org.springframework.http.HttpStatus;

class QrCodeBackfillIssueValidationTest {

    private final QrConfigMapper configMapper = mock(QrConfigMapper.class);
    private final QrCodeIssueService qrCodeIssueService = mock(QrCodeIssueService.class);
    private final CubeSystemAppClient cubeSystemAppClient = mock(CubeSystemAppClient.class);
    private ExecutorService pool;
    private QrCodeBackfillService service;

    @BeforeEach
    void setUp() {
        pool = Executors.newSingleThreadExecutor();
        service = new QrCodeBackfillService(
                configMapper,
                mock(QrConfigTargetRecordMapper.class),
                cubeSystemAppClient,
                qrCodeIssueService,
                new QrRecordIssueGuard(cubeSystemAppClient),
                pool::execute);
        TenantContext.setCompanyId(1L);
        CubeFormDataSourceDto form = new CubeFormDataSourceDto();
        form.setColumnId(2L);
        form.setDefinitionId(9L);
        when(cubeSystemAppClient.listFormsBySystem(anyString(), anyLong(), anyLong(), anyLong()))
                .thenReturn(List.of(form));
        when(qrCodeIssueService.findPreviewableBySourceRecordIds(anyLong(), any())).thenReturn(List.of());
    }

    @AfterEach
    void tearDown() {
        pool.shutdownNow();
        TenantContext.clear();
    }

    @Test
    void printBackfillSkipsMissingRecordAndEmptySourceField() {
        when(configMapper.selectById(7L)).thenReturn(fieldConfig());
        when(cubeSystemAppClient.getFormInstanceDetail(
                        anyString(), anyLong(), anyLong(), anyLong(), anyLong(), anyLong(), anyString()))
                .thenAnswer(invocation -> {
                    String recordId = invocation.getArgument(6);
                    if ("missing".equals(recordId)) {
                        throw new ApiException(HttpStatus.NOT_FOUND, "CUBE_RECORD_NOT_FOUND", "业务数据已删除");
                    }
                    return instance(recordId, Map.of("field-1", ""));
                });

        service.enqueueRecordIds(7L, 1, 1L, 2L, "Bearer t", List.of("missing", "empty"));

        verify(qrCodeIssueService, never()).getOrIssueCode(any(), any(), anyString());
    }

    @Test
    void printBackfillIssuesZeroAndFalse() {
        when(configMapper.selectById(7L)).thenReturn(fieldConfig());
        when(cubeSystemAppClient.getFormInstanceDetail(
                        anyString(), anyLong(), anyLong(), anyLong(), anyLong(), anyLong(), anyString()))
                .thenAnswer(invocation -> {
                    String recordId = invocation.getArgument(6);
                    Object value = "zero".equals(recordId) ? 0 : Boolean.FALSE;
                    Map<String, Object> values = new LinkedHashMap<>();
                    values.put("field-1", value);
                    return instance(recordId, values);
                });

        service.enqueueRecordIds(7L, 1, 1L, 2L, "Bearer t", List.of("zero", "no"));

        verify(qrCodeIssueService).getOrIssueCode(any(), any(), org.mockito.ArgumentMatchers.eq("zero"));
        verify(qrCodeIssueService).getOrIssueCode(any(), any(), org.mockito.ArgumentMatchers.eq("no"));
    }

    private static QrConfig fieldConfig() {
        QrConfig config = new QrConfig();
        config.setId(7L);
        config.setStatus("enabled");
        config.setVersion(1);
        config.setGenerationMode("field");
        config.setSourceSystemId("20");
        config.setSourceFormId("2");
        config.setSourceFieldId("field-1");
        config.setSourceFieldName("设备编号");
        return config;
    }

    private static CubeFormInstanceDto instance(String recordId, Map<String, Object> values) {
        CubeFormInstanceDto instance = new CubeFormInstanceDto();
        instance.setMongoInstanceId(recordId);
        instance.setDefinitionId(9L);
        instance.setRootValues(new LinkedHashMap<>(values));
        return instance;
    }
}
