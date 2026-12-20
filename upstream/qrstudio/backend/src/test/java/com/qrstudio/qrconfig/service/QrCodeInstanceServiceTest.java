package com.qrstudio.qrconfig.service;

import static org.junit.jupiter.api.Assertions.assertEquals;
import static org.mockito.ArgumentMatchers.any;
import static org.mockito.Mockito.mock;
import static org.mockito.Mockito.verify;
import static org.mockito.Mockito.when;

import com.baomidou.mybatisplus.extension.plugins.pagination.Page;
import com.fasterxml.jackson.databind.ObjectMapper;
import com.qrstudio.auth.service.AuthService;
import com.qrstudio.common.PageResult;
import com.qrstudio.integration.cube.service.CubeSystemService;
import com.qrstudio.qrcode.QrCodeBackfillService;
import com.qrstudio.qrcode.QrCodeIssueService;
import com.qrstudio.qrconfig.dto.QrCodeInstanceResponse;
import com.qrstudio.qrconfig.entity.QrCode;
import com.qrstudio.qrconfig.entity.QrConfig;
import com.qrstudio.qrconfig.entity.QrConfigTargetRecord;
import com.qrstudio.qrconfig.mapper.QrCodeMapper;
import com.qrstudio.qrconfig.mapper.QrConfigDisplayFieldMapper;
import com.qrstudio.qrconfig.mapper.QrConfigMapper;
import com.qrstudio.qrconfig.mapper.QrConfigTargetRecordMapper;
import com.qrstudio.qrconfig.mapper.QrDataSourceMapper;
import com.qrstudio.scan.dto.QrCodeScanStats;
import com.qrstudio.scan.service.ScanLogService;
import com.qrstudio.tenant.context.TenantContext;
import java.time.LocalDateTime;
import java.util.List;
import java.util.Map;
import org.junit.jupiter.api.AfterEach;
import org.junit.jupiter.api.BeforeEach;
import org.junit.jupiter.api.Test;

class QrCodeInstanceServiceTest {

    private final QrConfigMapper configMapper = mock(QrConfigMapper.class);
    private final QrCodeMapper qrCodeMapper = mock(QrCodeMapper.class);
    private final QrConfigTargetRecordMapper targetRecordMapper = mock(QrConfigTargetRecordMapper.class);
    private final ScanLogService scanLogService = mock(ScanLogService.class);
    private QrConfigService service;

    @BeforeEach
    void setUp() {
        QrCodeIssueService issueService = mock(QrCodeIssueService.class);
        when(issueService.buildScanUrl(any())).thenAnswer(invocation -> "https://q.example/" + invocation.getArgument(0));
        service = new QrConfigService(
                configMapper,
                mock(QrConfigDisplayFieldMapper.class),
                targetRecordMapper,
                qrCodeMapper,
                mock(QrDataSourceMapper.class),
                new ObjectMapper(),
                issueService,
                mock(QrCodeBackfillService.class),
                scanLogService,
                mock(ConfigOperationLogService.class),
                mock(CubeSystemService.class),
                mock(AuthService.class),
                mock(com.qrstudio.qrconfig.dependency.ResourceDependencyValidationService.class),
                null,
                null);
        TenantContext.setCompanyId(1L);
    }

    @AfterEach
    void tearDown() {
        TenantContext.clear();
    }

    @Test
    void returnsEachQrCodeWithItsOwnScanStatistics() {
        QrConfig config = new QrConfig();
        config.setId(10L);
        when(configMapper.selectById(10L)).thenReturn(config);

        QrCode first = code(101L, 501L, "record-1", "first", "active", 9L);
        QrCode second = code(102L, null, null, "entry", "invalid", 2L);
        when(qrCodeMapper.selectPage(any(Page.class), any())).thenAnswer(invocation -> {
            Page<QrCode> page = invocation.getArgument(0);
            page.setRecords(List.of(first, second));
            page.setTotal(2L);
            return page;
        });

        QrConfigTargetRecord target = new QrConfigTargetRecord();
        target.setId(501L);
        target.setSourceRecordId("record-1");
        target.setRecordLabel("空压机");
        when(targetRecordMapper.selectList(any())).thenReturn(List.of(target));
        when(scanLogService.aggregateByQrCodeIds(List.of(101L, 102L))).thenReturn(Map.of(
                101L, stats(101L, 5L, 2L, 8L)));

        PageResult<QrCodeInstanceResponse> result = service.qrCodeInstances(10L, 1, 10);

        assertEquals(2L, result.total());
        assertEquals("空压机", result.items().get(0).getRecordLabel());
        assertEquals(5L, result.items().get(0).getSuccessScanCount());
        assertEquals(2L, result.items().get(0).getAbnormalScanCount());
        assertEquals(8L, result.items().get(0).getTotalScanCount());
        assertEquals("入口二维码", result.items().get(1).getRecordLabel());
        assertEquals(2L, result.items().get(1).getSuccessScanCount());
        assertEquals(0L, result.items().get(1).getAbnormalScanCount());
        assertEquals(2L, result.items().get(1).getTotalScanCount());
        verify(scanLogService).aggregateByQrCodeIds(List.of(101L, 102L));
    }

    private static QrCode code(
            long id,
            Long targetRecordId,
            String sourceRecordId,
            String shortCode,
            String status,
            long scanCount) {
        QrCode code = new QrCode();
        code.setId(id);
        code.setTargetRecordId(targetRecordId);
        code.setSourceRecordId(sourceRecordId);
        code.setShortCode(shortCode);
        code.setStatus(status);
        code.setScanCount(scanCount);
        code.setGeneratedAt(LocalDateTime.of(2026, 8, 10, 12, 0));
        return code;
    }

    private static QrCodeScanStats stats(long qrCodeId, long success, long abnormal, long total) {
        QrCodeScanStats result = new QrCodeScanStats();
        result.setQrCodeId(qrCodeId);
        result.setSuccessScanCount(success);
        result.setAbnormalScanCount(abnormal);
        result.setTotalScanCount(total);
        return result;
    }
}
