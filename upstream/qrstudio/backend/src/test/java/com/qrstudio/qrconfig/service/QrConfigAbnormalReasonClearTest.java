package com.qrstudio.qrconfig.service;

import static org.junit.jupiter.api.Assertions.assertEquals;
import static org.junit.jupiter.api.Assertions.assertNull;
import static org.mockito.ArgumentMatchers.any;
import static org.mockito.Mockito.mock;
import static org.mockito.Mockito.when;

import com.baomidou.mybatisplus.core.MybatisConfiguration;
import com.baomidou.mybatisplus.core.metadata.TableFieldInfo;
import com.baomidou.mybatisplus.core.metadata.TableInfo;
import com.baomidou.mybatisplus.core.metadata.TableInfoHelper;
import com.baomidou.mybatisplus.annotation.FieldStrategy;
import com.fasterxml.jackson.databind.ObjectMapper;
import com.qrstudio.auth.service.AuthService;
import com.qrstudio.integration.cube.service.CubeSystemService;
import com.qrstudio.qrcode.QrCodeBackfillService;
import com.qrstudio.qrcode.QrCodeIssueService;
import com.qrstudio.qrconfig.dto.QrConfigResponse;
import com.qrstudio.qrconfig.dto.QrConfigUpsertRequest;
import com.qrstudio.qrconfig.entity.QrConfig;
import com.qrstudio.qrconfig.entity.QrConfigDisplayField;
import com.qrstudio.qrconfig.entity.QrConfigTargetRecord;
import com.qrstudio.qrconfig.mapper.QrCodeMapper;
import com.qrstudio.qrconfig.mapper.QrConfigDisplayFieldMapper;
import com.qrstudio.qrconfig.mapper.QrConfigMapper;
import com.qrstudio.qrconfig.mapper.QrConfigTargetRecordMapper;
import com.qrstudio.qrconfig.mapper.QrDataSourceMapper;
import com.qrstudio.scan.service.ScanLogService;
import com.qrstudio.tenant.context.TenantContext;
import java.util.List;
import org.apache.ibatis.builder.MapperBuilderAssistant;
import org.junit.jupiter.api.AfterEach;
import org.junit.jupiter.api.BeforeEach;
import org.junit.jupiter.api.Test;

class QrConfigAbnormalReasonClearTest {

    private final QrConfigMapper configMapper = mock(QrConfigMapper.class);
    private final QrConfigDisplayFieldMapper displayFieldMapper = mock(QrConfigDisplayFieldMapper.class);
    private final QrConfigTargetRecordMapper targetRecordMapper = mock(QrConfigTargetRecordMapper.class);
    private final QrCodeIssueService qrCodeIssueService = mock(QrCodeIssueService.class);
    private QrConfigService service;

    @BeforeEach
    void setUp() {
        init(QrConfig.class);
        init(QrConfigDisplayField.class);
        init(QrConfigTargetRecord.class);
        when(displayFieldMapper.selectList(any())).thenReturn(List.of());
        when(targetRecordMapper.selectList(any())).thenReturn(List.of());
        when(qrCodeIssueService.listPreviewableByConfigId(org.mockito.ArgumentMatchers.anyLong())).thenReturn(List.of());
        service = new QrConfigService(
                configMapper,
                displayFieldMapper,
                targetRecordMapper,
                mock(QrCodeMapper.class),
                mock(QrDataSourceMapper.class),
                new ObjectMapper(),
                qrCodeIssueService,
                mock(QrCodeBackfillService.class),
                mock(ScanLogService.class),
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
    void abnormalReasonUsesAlwaysUpdateStrategySoNullIsWritten() {
        TableInfo table = TableInfoHelper.getTableInfo(QrConfig.class);
        TableFieldInfo field = table.getFieldList().stream()
                .filter(item -> "abnormalReason".equals(item.getProperty()))
                .findFirst()
                .orElseThrow();
        assertEquals(FieldStrategy.ALWAYS, field.getUpdateStrategy());
    }

    @Test
    void repairingAbnormalConfigClearsReasonBeforeUpdate() {
        QrConfig existing = new QrConfig();
        existing.setId(6L);
        existing.setName("门禁入口");
        existing.setStatus("abnormal");
        existing.setAbnormalReason("关联业务数据已全部删除");
        existing.setVersion(2);
        existing.setGenerationMode("entry");
        existing.setPurpose("view_single");
        existing.setSourceSystemId("20");
        existing.setSourceFormId("2");
        existing.setExpiryPolicy("form_disabled");
        existing.setScanCount(0L);
        when(configMapper.selectById(6L)).thenReturn(existing);
        when(configMapper.updateById(any(QrConfig.class))).thenAnswer(invocation -> {
            QrConfig updating = invocation.getArgument(0);
            assertEquals("enabled", updating.getStatus());
            assertNull(updating.getAbnormalReason());
            return 1;
        });

        QrConfigUpsertRequest request = new QrConfigUpsertRequest();
        request.setName("门禁入口");
        request.setGenerationMode("entry");
        request.setPurpose("view_single");
        request.setSystemId("20");
        request.setSystemName("测试");
        request.setFormId("2");
        request.setFormName("设备明细");
        request.setExpiryPolicy("form_disabled");
        request.setVersion(2);
        QrConfigUpsertRequest.TargetRecordRequest record = new QrConfigUpsertRequest.TargetRecordRequest();
        record.setId("record-1");
        record.setName("有效记录");
        request.setTargetRecords(List.of(record));

        QrConfigResponse response = service.updateInTransaction(6L, request);

        assertEquals("enabled", response.getStatus());
        assertNull(response.getAbnormalReason());
    }

    private static void init(Class<?> entityClass) {
        TableInfoHelper.initTableInfo(new MapperBuilderAssistant(new MybatisConfiguration(), ""), entityClass);
    }
}
