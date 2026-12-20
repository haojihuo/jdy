package com.qrstudio.qrconfig.service;

import static org.junit.jupiter.api.Assertions.assertEquals;
import static org.mockito.ArgumentMatchers.any;
import static org.mockito.ArgumentMatchers.eq;
import static org.mockito.Mockito.mock;
import static org.mockito.Mockito.verify;
import static org.mockito.Mockito.when;

import com.fasterxml.jackson.databind.ObjectMapper;
import com.baomidou.mybatisplus.core.MybatisConfiguration;
import com.baomidou.mybatisplus.core.metadata.TableInfoHelper;
import com.qrstudio.auth.service.AuthService;
import com.qrstudio.integration.cube.service.CubeSystemService;
import com.qrstudio.qrcode.QrCodeBackfillService;
import com.qrstudio.qrcode.QrCodeIssueService;
import com.qrstudio.qrconfig.entity.QrConfig;
import com.qrstudio.qrconfig.mapper.QrCodeMapper;
import com.qrstudio.qrconfig.mapper.QrConfigDisplayFieldMapper;
import com.qrstudio.qrconfig.mapper.QrConfigMapper;
import com.qrstudio.qrconfig.mapper.QrConfigTargetRecordMapper;
import com.qrstudio.qrconfig.mapper.QrDataSourceMapper;
import com.qrstudio.scan.dto.QrConfigScanStats;
import com.qrstudio.scan.service.ScanLogService;
import com.qrstudio.tenant.context.TenantContext;
import jakarta.servlet.http.HttpServletRequest;
import java.util.List;
import java.util.Map;
import java.util.Optional;
import java.util.Set;
import org.apache.ibatis.builder.MapperBuilderAssistant;
import org.junit.jupiter.api.AfterEach;
import org.junit.jupiter.api.BeforeEach;
import org.junit.jupiter.api.Test;
import org.springframework.mock.web.MockHttpServletRequest;
import org.springframework.web.context.request.RequestContextHolder;
import org.springframework.web.context.request.ServletRequestAttributes;

class QrConfigStatsTest {

    private final QrConfigMapper configMapper = mock(QrConfigMapper.class);
    private final CubeSystemService cubeSystemService = mock(CubeSystemService.class);
    private final ScanLogService scanLogService = mock(ScanLogService.class);
    private QrConfigService service;

    @BeforeEach
    void setUp() {
        // 无 Spring 容器时需手动初始化实体列缓存，否则 LambdaQueryWrapper.select 会失败。
        TableInfoHelper.initTableInfo(
                new MapperBuilderAssistant(new MybatisConfiguration(), ""), QrConfig.class);
        service = new QrConfigService(
                configMapper,
                mock(QrConfigDisplayFieldMapper.class),
                mock(QrConfigTargetRecordMapper.class),
                mock(QrCodeMapper.class),
                mock(QrDataSourceMapper.class),
                new ObjectMapper(),
                mock(QrCodeIssueService.class),
                mock(QrCodeBackfillService.class),
                scanLogService,
                mock(ConfigOperationLogService.class),
                cubeSystemService,
                mock(AuthService.class),
                mock(com.qrstudio.qrconfig.dependency.ResourceDependencyValidationService.class),
                null,
                null);
        TenantContext.setCompanyId(1L);
        RequestContextHolder.setRequestAttributes(
                new ServletRequestAttributes(new MockHttpServletRequest()));
    }

    @AfterEach
    void tearDown() {
        TenantContext.clear();
        RequestContextHolder.resetRequestAttributes();
    }

    @Test
    void statsAggregatesOnlyConfigurationsInVisibleFormScope() {
        when(cubeSystemService.listAccessibleSystemIds(any(HttpServletRequest.class)))
                .thenReturn(Optional.of(Set.of("system-1")));
        when(cubeSystemService.listExistingSystemIds(any(HttpServletRequest.class)))
                .thenReturn(Optional.of(Set.of("system-1")));
        when(cubeSystemService.listVisibleFormIds(any(HttpServletRequest.class), eq("system-1")))
                .thenReturn(Optional.of(Set.of("form-visible")));
        when(configMapper.selectCount(any())).thenReturn(1L);
        QrConfig visibleForm = config(1L, "system-1", "form-visible");
        QrConfig hiddenForm = config(2L, "system-1", "form-hidden");
        QrConfig visibleConfig = config(101L, "system-1", "form-visible");
        // resolveConfiguredMissingSystemIds + applyVisibleConfigScope，在 total/enabled/scopedIds 各走一轮
        when(configMapper.selectList(any()))
                .thenReturn(
                        List.of(visibleForm, hiddenForm),
                        List.of(visibleForm, hiddenForm),
                        List.of(visibleForm, hiddenForm),
                        List.of(visibleForm, hiddenForm),
                        List.of(visibleForm, hiddenForm),
                        List.of(visibleForm, hiddenForm),
                        List.of(visibleConfig));
        QrConfigScanStats scanStats = scanStats(101L, 5L, 2L, 8L);
        when(scanLogService.aggregateByConfigIds(List.of(101L))).thenReturn(Map.of(101L, scanStats));

        Map<String, Object> result = service.stats();

        assertEquals(1L, result.get("total"));
        assertEquals(1L, result.get("enabled"));
        assertEquals(5L, result.get("successScanCount"));
        assertEquals(2L, result.get("abnormalScanCount"));
        assertEquals(8L, result.get("totalScanCount"));
        verify(scanLogService).aggregateByConfigIds(List.of(101L));
    }

    private static QrConfig config(long id, String systemId, String formId) {
        QrConfig config = new QrConfig();
        config.setId(id);
        config.setSourceSystemId(systemId);
        config.setSourceFormId(formId);
        return config;
    }

    private static QrConfigScanStats scanStats(long configId, long success, long abnormal, long total) {
        QrConfigScanStats result = new QrConfigScanStats();
        result.setConfigId(configId);
        result.setSuccessScanCount(success);
        result.setAbnormalScanCount(abnormal);
        result.setTotalScanCount(total);
        return result;
    }
}
