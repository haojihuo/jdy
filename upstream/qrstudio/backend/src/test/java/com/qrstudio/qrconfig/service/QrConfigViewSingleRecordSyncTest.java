package com.qrstudio.qrconfig.service;

import static org.junit.jupiter.api.Assertions.assertEquals;
import static org.junit.jupiter.api.Assertions.assertTrue;
import static org.mockito.ArgumentMatchers.any;
import static org.mockito.ArgumentMatchers.anyLong;
import static org.mockito.ArgumentMatchers.eq;
import static org.mockito.Mockito.mock;
import static org.mockito.Mockito.never;
import static org.mockito.Mockito.verify;
import static org.mockito.Mockito.when;

import com.baomidou.mybatisplus.core.MybatisConfiguration;
import com.baomidou.mybatisplus.core.metadata.TableInfoHelper;
import com.fasterxml.jackson.databind.ObjectMapper;
import com.qrstudio.auth.service.AuthService;
import com.qrstudio.integration.cube.service.CubeSystemService;
import com.qrstudio.qrcode.QrCodeBackfillService;
import com.qrstudio.qrcode.QrCodeIssueService;
import com.qrstudio.qrconfig.dto.QrConfigUpsertRequest;
import com.qrstudio.qrconfig.dto.QrConfigUpsertRequest.TargetRecordRequest;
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
import java.util.ArrayList;
import java.util.List;
import java.util.Objects;
import org.apache.ibatis.builder.MapperBuilderAssistant;
import org.junit.jupiter.api.AfterEach;
import org.junit.jupiter.api.BeforeEach;
import org.junit.jupiter.api.Test;
import org.mockito.ArgumentCaptor;
import org.springframework.mock.web.MockHttpServletRequest;
import org.springframework.web.context.request.RequestContextHolder;
import org.springframework.web.context.request.ServletRequestAttributes;

class QrConfigViewSingleRecordSyncTest {

    private final QrConfigMapper configMapper = mock(QrConfigMapper.class);
    private final QrConfigDisplayFieldMapper displayFieldMapper = mock(QrConfigDisplayFieldMapper.class);
    private final QrConfigTargetRecordMapper targetRecordMapper = mock(QrConfigTargetRecordMapper.class);
    private final QrCodeIssueService qrCodeIssueService = mock(QrCodeIssueService.class);
    private final QrCodeBackfillService qrCodeBackfillService = mock(QrCodeBackfillService.class);
    private final List<QrConfigTargetRecord> storedRecords = new ArrayList<>();
    private long nextBindingId = 10L;
    private QrConfigService service;

    @BeforeEach
    void setUp() {
        TableInfoHelper.initTableInfo(
                new MapperBuilderAssistant(new MybatisConfiguration(), ""), QrConfig.class);
        TableInfoHelper.initTableInfo(
                new MapperBuilderAssistant(new MybatisConfiguration(), ""), QrConfigDisplayField.class);
        TableInfoHelper.initTableInfo(
                new MapperBuilderAssistant(new MybatisConfiguration(), ""), QrConfigTargetRecord.class);
        service = new QrConfigService(
                configMapper,
                displayFieldMapper,
                targetRecordMapper,
                mock(QrCodeMapper.class),
                mock(QrDataSourceMapper.class),
                new ObjectMapper(),
                qrCodeIssueService,
                qrCodeBackfillService,
                mock(ScanLogService.class),
                mock(ConfigOperationLogService.class),
                mock(CubeSystemService.class),
                mock(AuthService.class),
                mock(com.qrstudio.qrconfig.dependency.ResourceDependencyValidationService.class),
                null,
                null);
        TenantContext.setCompanyId(1L);
        RequestContextHolder.setRequestAttributes(
                new ServletRequestAttributes(new MockHttpServletRequest()));
        when(displayFieldMapper.selectList(any())).thenReturn(List.of());
        when(qrCodeIssueService.listPreviewableByConfigId(anyLong())).thenReturn(List.of());
        when(configMapper.updateById(any(QrConfig.class))).thenReturn(1);
        when(targetRecordMapper.selectList(any())).thenAnswer(invocation -> new ArrayList<>(storedRecords));
        when(targetRecordMapper.insert(any(QrConfigTargetRecord.class))).thenAnswer(invocation -> {
            QrConfigTargetRecord row = invocation.getArgument(0);
            if (row.getId() == null) {
                row.setId(nextBindingId++);
            }
            storedRecords.add(row);
            return 1;
        });
        when(targetRecordMapper.updateById(any(QrConfigTargetRecord.class))).thenAnswer(invocation -> {
            QrConfigTargetRecord row = invocation.getArgument(0);
            for (int i = 0; i < storedRecords.size(); i++) {
                if (Objects.equals(storedRecords.get(i).getId(), row.getId())) {
                    storedRecords.set(i, row);
                    return 1;
                }
            }
            return 0;
        });
        when(targetRecordMapper.deleteById(any(java.io.Serializable.class))).thenAnswer(invocation -> {
            Long id = ((Number) invocation.getArgument(0)).longValue();
            return storedRecords.removeIf(row -> Objects.equals(row.getId(), id)) ? 1 : 0;
        });
    }

    @AfterEach
    void tearDown() {
        TenantContext.clear();
        RequestContextHolder.resetRequestAttributes();
    }

    @Test
    void addingRecordKeepsExistingCodesAndOnlyBackfillsNew() {
        QrConfig config = viewSingleConfig();
        storedRecords.add(binding(1L, "A", "记录A", 0));
        storedRecords.add(binding(2L, "B", "记录B", 1));
        when(configMapper.selectById(8L)).thenReturn(config);

        service.updateInTransaction(8L, request("A", "B", "C"));

        verify(qrCodeIssueService, never()).invalidateActiveByConfigId(anyLong(), any());
        verify(qrCodeIssueService, never()).invalidateActiveBySourceRecordIds(anyLong(), any(), any());
        verify(qrCodeIssueService, never()).issueForConfig(any());
        verify(qrCodeBackfillService).backfill(eq(8L), eq(1), eq(1L), any(), any());
        assertEquals(List.of("A", "B", "C"), storedRecordIds());
        assertEquals(1L, storedRecords.get(0).getId());
        assertEquals(2L, storedRecords.get(1).getId());
    }

    @Test
    void removingRecordInvalidatesOnlyThatCode() {
        QrConfig config = viewSingleConfig();
        storedRecords.add(binding(1L, "A", "记录A", 0));
        storedRecords.add(binding(2L, "B", "记录B", 1));
        storedRecords.add(binding(3L, "C", "记录C", 2));
        when(configMapper.selectById(8L)).thenReturn(config);

        service.updateInTransaction(8L, request("A", "C"));

        @SuppressWarnings("unchecked")
        ArgumentCaptor<List<String>> removed = ArgumentCaptor.forClass(List.class);
        verify(qrCodeIssueService).invalidateActiveBySourceRecordIds(
                eq(8L), removed.capture(), eq(QrCodeIssueService.REASON_CONFIG_UPDATED));
        assertEquals(List.of("B"), removed.getValue());
        verify(qrCodeIssueService, never()).invalidateActiveByConfigId(anyLong(), any());
        verify(qrCodeBackfillService).backfill(eq(8L), eq(1), eq(1L), any(), any());
        assertEquals(List.of("A", "C"), storedRecordIds());
        assertEquals(1L, storedRecords.get(0).getId());
        assertEquals(3L, storedRecords.get(1).getId());
    }

    @Test
    void reorderOrRenameDoesNotReissue() {
        QrConfig config = viewSingleConfig();
        storedRecords.add(binding(1L, "A", "记录A", 0));
        storedRecords.add(binding(2L, "B", "记录B", 1));
        when(configMapper.selectById(8L)).thenReturn(config);

        QrConfigUpsertRequest renamed = request("B", "A");
        renamed.getTargetRecords().get(1).setName("记录A-改名");
        service.updateInTransaction(8L, renamed);

        verify(qrCodeIssueService, never()).invalidateActiveByConfigId(anyLong(), any());
        verify(qrCodeIssueService, never()).invalidateActiveBySourceRecordIds(anyLong(), any(), any());
        verify(qrCodeBackfillService).backfill(eq(8L), eq(1), eq(1L), any(), any());
        QrConfigTargetRecord recordA = storedRecords.stream()
                .filter(row -> "A".equals(row.getSourceRecordId()))
                .findFirst()
                .orElseThrow();
        QrConfigTargetRecord recordB = storedRecords.stream()
                .filter(row -> "B".equals(row.getSourceRecordId()))
                .findFirst()
                .orElseThrow();
        assertEquals(1L, recordA.getId());
        assertEquals(2L, recordB.getId());
        assertEquals(1, recordA.getSortOrder());
        assertEquals(0, recordB.getSortOrder());
        assertEquals("记录A-改名", recordA.getRecordLabel());
    }

    @Test
    void changingExpiryStillInvalidatesAllActiveCodes() {
        QrConfig config = viewSingleConfig();
        storedRecords.add(binding(1L, "A", "记录A", 0));
        when(configMapper.selectById(8L)).thenReturn(config);

        QrConfigUpsertRequest request = request("A");
        request.setExpiryPolicy("permanent");
        service.updateInTransaction(8L, request);

        verify(qrCodeIssueService).invalidateActiveByConfigId(8L, QrCodeIssueService.REASON_CONFIG_UPDATED);
        verify(qrCodeBackfillService).backfill(eq(8L), eq(1), eq(1L), any(), any());
        verify(qrCodeIssueService, never()).invalidateActiveBySourceRecordIds(anyLong(), any(), any());
    }

    @Test
    void reselectingRemovedRecordDoesNotReuseBindingId() {
        QrConfig config = viewSingleConfig();
        storedRecords.add(binding(1L, "A", "记录A", 0));
        storedRecords.add(binding(2L, "B", "记录B", 1));
        when(configMapper.selectById(8L)).thenReturn(config);

        service.updateInTransaction(8L, request("A"));
        assertEquals(List.of("A"), storedRecordIds());

        service.updateInTransaction(8L, request("A", "B"));

        assertEquals(List.of("A", "B"), storedRecordIds());
        assertEquals(1L, storedRecords.get(0).getId());
        assertTrue(storedRecords.get(1).getId() > 2L);
        verify(qrCodeIssueService).invalidateActiveBySourceRecordIds(
                eq(8L), eq(List.of("B")), eq(QrCodeIssueService.REASON_CONFIG_UPDATED));
        verify(qrCodeBackfillService, org.mockito.Mockito.times(2))
                .backfill(eq(8L), eq(1), eq(1L), any(), any());
    }

    private QrConfig viewSingleConfig() {
        QrConfig config = new QrConfig();
        config.setId(8L);
        config.setName("查看单条");
        config.setGenerationMode("entry");
        config.setPurpose("view_single");
        config.setSourceSystemId("20");
        config.setSourceSystemName("设备管理系统");
        config.setSourceFormId("2");
        config.setSourceFormName("设备明细");
        config.setExpiryPolicy("form_disabled");
        config.setStatus("enabled");
        config.setVersion(1);
        config.setScanCount(0L);
        return config;
    }

    private QrConfigUpsertRequest request(String... recordIds) {
        QrConfigUpsertRequest request = new QrConfigUpsertRequest();
        request.setName("查看单条");
        request.setGenerationMode("entry");
        request.setPurpose("view_single");
        request.setSystemId("20");
        request.setSystemName("设备管理系统");
        request.setFormId("2");
        request.setFormName("设备明细");
        request.setExpiryPolicy("form_disabled");
        request.setVersion(1);
        List<TargetRecordRequest> records = new ArrayList<>();
        for (String recordId : recordIds) {
            TargetRecordRequest item = new TargetRecordRequest();
            item.setId(recordId);
            item.setName("记录" + recordId);
            records.add(item);
        }
        request.setTargetRecords(records);
        return request;
    }

    private static QrConfigTargetRecord binding(long id, String recordId, String label, int order) {
        QrConfigTargetRecord row = new QrConfigTargetRecord();
        row.setId(id);
        row.setConfigId(8L);
        row.setSourceRecordId(recordId);
        row.setRecordLabel(label);
        row.setSortOrder(order);
        return row;
    }

    private List<String> storedRecordIds() {
        return storedRecords.stream().map(QrConfigTargetRecord::getSourceRecordId).toList();
    }
}
