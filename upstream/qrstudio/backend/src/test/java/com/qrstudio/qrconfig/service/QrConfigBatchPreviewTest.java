package com.qrstudio.qrconfig.service;

import static org.junit.jupiter.api.Assertions.assertEquals;
import static org.junit.jupiter.api.Assertions.assertNull;
import static org.junit.jupiter.api.Assertions.assertThrows;
import static org.mockito.ArgumentMatchers.any;
import static org.mockito.ArgumentMatchers.anyLong;
import static org.mockito.ArgumentMatchers.anyString;
import static org.mockito.ArgumentMatchers.eq;
import static org.mockito.ArgumentMatchers.nullable;
import static org.mockito.Mockito.mock;
import static org.mockito.Mockito.never;
import static org.mockito.Mockito.verify;
import static org.mockito.Mockito.when;

import com.baomidou.mybatisplus.core.MybatisConfiguration;
import com.baomidou.mybatisplus.core.metadata.TableInfoHelper;
import com.fasterxml.jackson.databind.ObjectMapper;
import com.qrstudio.auth.service.AuthService;
import com.qrstudio.common.ApiException;
import com.qrstudio.integration.cube.service.CubeSystemService;
import com.qrstudio.qrcode.QrCodeBackfillService;
import com.qrstudio.qrcode.QrCodeIssueService;
import com.qrstudio.qrcode.QrRecordIssueGuard;
import com.qrstudio.qrcode.QrRecordIssueGuard.Rejection;
import com.qrstudio.qrconfig.entity.QrCode;
import com.qrstudio.qrconfig.entity.QrConfig;
import com.qrstudio.qrconfig.mapper.QrCodeMapper;
import com.qrstudio.qrconfig.mapper.QrConfigDisplayFieldMapper;
import com.qrstudio.qrconfig.mapper.QrConfigMapper;
import com.qrstudio.qrconfig.mapper.QrConfigTargetRecordMapper;
import com.qrstudio.qrconfig.mapper.QrDataSourceMapper;
import com.qrstudio.scan.service.ScanLogService;
import com.qrstudio.tenant.context.TenantContext;
import java.lang.reflect.Field;
import java.util.List;
import java.util.Map;
import org.apache.ibatis.builder.MapperBuilderAssistant;
import org.junit.jupiter.api.AfterEach;
import org.junit.jupiter.api.BeforeEach;
import org.junit.jupiter.api.Test;
import org.springframework.http.HttpStatus;

class QrConfigBatchPreviewTest {

    private final QrConfigMapper configMapper = mock(QrConfigMapper.class);
    private final QrCodeIssueService qrCodeIssueService = mock(QrCodeIssueService.class);
    private final CubeSystemService cubeSystemService = mock(CubeSystemService.class);
    private final QrCodeBackfillService qrCodeBackfillService = mock(QrCodeBackfillService.class);
    private final QrRecordIssueGuard recordIssueGuard = mock(QrRecordIssueGuard.class);
    private QrConfigService service;

    @BeforeEach
    void setUp() {
        service = new QrConfigService(
                configMapper,
                mock(QrConfigDisplayFieldMapper.class),
                mock(QrConfigTargetRecordMapper.class),
                mock(QrCodeMapper.class),
                mock(QrDataSourceMapper.class),
                new ObjectMapper(),
                qrCodeIssueService,
                qrCodeBackfillService,
                mock(ScanLogService.class),
                mock(ConfigOperationLogService.class),
                cubeSystemService,
                mock(AuthService.class),
                mock(com.qrstudio.qrconfig.dependency.ResourceDependencyValidationService.class),
                recordIssueGuard,
                null);
        TenantContext.setCompanyId(1L);
    }

    @AfterEach
    void tearDown() {
        TenantContext.clear();
    }

    @Test
    void previewBatchUsesLocalCodesWithoutCubeAccessCheck() {
        QrConfig config = new QrConfig();
        config.setId(7L);
        config.setStatus("enabled");
        config.setPurpose("view_single");
        when(configMapper.selectById(7L)).thenReturn(config);

        QrCode first = code(11L, "record-1", "code-1");
        QrCode second = code(12L, "record-2", "code-2");
        when(qrCodeIssueService.findPreviewableBySourceRecordIds(7L, List.of("record-1", "record-2")))
                .thenReturn(List.of(first, second));
        when(qrCodeIssueService.buildScanUrl("code-1")).thenReturn("https://qr.test/q/code-1");
        when(qrCodeIssueService.buildScanUrl("code-2")).thenReturn("https://qr.test/q/code-2");

        Map<String, Object> response = service.previewBatch(7L, List.of("record-1", "record-2"));

        @SuppressWarnings("unchecked")
        List<Map<String, Object>> items = (List<Map<String, Object>>) response.get("items");
        assertEquals(2, items.size());
        assertEquals("record-1", items.get(0).get("recordId"));
        assertEquals("https://qr.test/q/code-1", items.get(0).get("payload"));
        assertEquals("https://qr.test/q/code-1", items.get(0).get("url"));
        assertEquals("code-1", items.get(0).get("shortCode"));
        assertNull(items.get(0).get("previewStatus"));
        verify(qrCodeIssueService).findPreviewableBySourceRecordIds(7L, List.of("record-1", "record-2"));
        verify(cubeSystemService, never()).assertConfigDataReadAccess(any(), anyString(), anyString());
    }

    @Test
    void disabledOrAbnormalConfigStillReturnsLocalCodesForPreview() {
        QrConfig config = new QrConfig();
        config.setId(7L);
        config.setStatus("disabled");
        config.setPurpose("view_single");
        when(configMapper.selectById(7L)).thenReturn(config);

        QrCode code = code(11L, "record-1", "code-1");
        when(qrCodeIssueService.findPreviewableBySourceRecordIds(7L, List.of("record-1")))
                .thenReturn(List.of(code));
        when(qrCodeIssueService.buildScanUrl("code-1")).thenReturn("https://qr.test/q/code-1");

        Map<String, Object> response = service.previewBatch(7L, List.of("record-1"));

        @SuppressWarnings("unchecked")
        List<Map<String, Object>> items = (List<Map<String, Object>>) response.get("items");
        assertEquals("https://qr.test/q/code-1", items.get(0).get("payload"));
        assertNull(items.get(0).get("previewStatus"));
        assertNull(items.get(0).get("errorCode"));
        verify(cubeSystemService, never()).assertConfigDataReadAccess(any(), anyString(), anyString());
    }

    @Test
    void previewBatchMarksCodeAsLoadingBeforeAsyncBackfillCompletes() {
        QrConfig config = new QrConfig();
        config.setId(7L);
        config.setStatus("enabled");
        config.setPurpose("view_single");
        when(configMapper.selectById(7L)).thenReturn(config);
        when(qrCodeIssueService.findPreviewableBySourceRecordIds(7L, List.of("record-1")))
                .thenReturn(List.of());

        Map<String, Object> response = service.previewBatch(7L, List.of("record-1"));

        @SuppressWarnings("unchecked")
        List<Map<String, Object>> items = (List<Map<String, Object>>) response.get("items");
        assertEquals("record-1", items.get(0).get("recordId"));
        assertEquals("QR_LOADING", items.get(0).get("errorCode"));
        assertEquals("二维码加载中", items.get(0).get("errorMessage"));
        verify(qrCodeIssueService, never()).issueOne(any(), any(), any());
        verify(cubeSystemService, never()).assertConfigDataReadAccess(any(), anyString(), anyString());
    }

    @Test
    void issueFieldCodesReturnsReadyCodesWithoutEnqueue() {
        QrConfig config = new QrConfig();
        config.setId(7L);
        config.setStatus("enabled");
        config.setGenerationMode("field");
        config.setVersion(3);
        when(configMapper.selectById(7L)).thenReturn(config);

        QrCode first = code(11L, "record-1", "code-1");
        QrCode second = code(12L, "record-2", "code-2");
        when(qrCodeIssueService.findPreviewableBySourceRecordIds(7L, List.of("record-1", "record-2")))
                .thenReturn(List.of(first, second));
        when(qrCodeIssueService.buildScanUrl("code-1")).thenReturn("https://qr.test/q/code-1");
        when(qrCodeIssueService.buildScanUrl("code-2")).thenReturn("https://qr.test/q/code-2");

        Map<String, Object> response = service.issueFieldCodes(7L, List.of("record-1", "record-2"));

        @SuppressWarnings("unchecked")
        List<Map<String, Object>> items = (List<Map<String, Object>>) response.get("items");
        assertEquals(2, items.size());
        assertEquals("7", response.get("qrConfigId"));
        assertEquals("https://qr.test/q/code-1", items.get(0).get("payload"));
        assertEquals("https://qr.test/q/code-1", items.get(0).get("qrUrl"));
        assertEquals("https://qr.test/q/code-2", items.get(1).get("payload"));
        assertEquals(true, response.get("ready"));
        assertEquals(0, response.get("missingCount"));
        verify(qrCodeIssueService, never()).getOrIssueFieldCode(any(), any());
        verify(qrCodeBackfillService, never()).enqueueRecordIds(
                any(Long.class), any(), any(Long.class), any(), any(), any());
    }

    @Test
    void issueFieldCodesEnqueuesMissingRecordsWithoutSyncIssue() {
        QrConfig config = new QrConfig();
        config.setId(7L);
        config.setStatus("enabled");
        config.setGenerationMode("field");
        config.setVersion(3);
        when(configMapper.selectById(7L)).thenReturn(config);
        when(qrCodeIssueService.findPreviewableBySourceRecordIds(7L, List.of("record-1", "record-2")))
                .thenReturn(List.of());

        Map<String, Object> response = service.issueFieldCodes(7L, List.of("record-1", "record-2"));

        @SuppressWarnings("unchecked")
        List<Map<String, Object>> items = (List<Map<String, Object>>) response.get("items");
        assertEquals("QR_LOADING", items.get(0).get("errorCode"));
        assertEquals("二维码正在生成中", items.get(0).get("errorMessage"));
        assertEquals(false, response.get("ready"));
        assertEquals(2, response.get("missingCount"));
        verify(qrCodeIssueService, never()).getOrIssueFieldCode(any(), any());
        verify(qrCodeBackfillService).enqueueRecordIds(
                eq(7L), eq(3), eq(1L), nullable(Long.class), nullable(String.class), eq(List.of("record-1", "record-2")));
    }

    @Test
    void issueFieldCodesAllRejectedIsNotReady() {
        when(configMapper.selectById(7L)).thenReturn(fieldConfig());
        when(qrCodeIssueService.findPreviewableBySourceRecordIds(7L, List.of("missing", "empty")))
                .thenReturn(List.of());
        when(recordIssueGuard.checkAll(any(), any(), nullable(String.class), any(), nullable(Long.class)))
                .thenReturn(Map.of(
                        "missing", new Rejection(
                                HttpStatus.NOT_FOUND, QrRecordIssueGuard.RECORD_NOT_FOUND, "业务数据不存在或已删除"),
                        "empty", new Rejection(
                                HttpStatus.UNPROCESSABLE_ENTITY,
                                QrRecordIssueGuard.SOURCE_FIELD_EMPTY,
                                "编码来源字段“设备编号”为空，不能生成二维码")));

        Map<String, Object> response = service.issueFieldCodes(7L, List.of("missing", "empty"));

        @SuppressWarnings("unchecked")
        List<Map<String, Object>> items = (List<Map<String, Object>>) response.get("items");
        assertEquals("RECORD_NOT_FOUND", items.get(0).get("errorCode"));
        assertNull(items.get(0).get("payload"));
        assertEquals("SOURCE_FIELD_EMPTY", items.get(1).get("errorCode"));
        assertNull(items.get(1).get("payload"));
        assertEquals(false, response.get("ready"));
        assertEquals(0, response.get("missingCount"));
        verify(qrCodeBackfillService, never()).enqueueRecordIds(
                any(Long.class), any(), any(Long.class), any(), any(), any());
    }

    @Test
    void issueFieldCodesMixesReadyCodeAndValidationFailure() {
        when(configMapper.selectById(7L)).thenReturn(fieldConfig());
        when(qrCodeIssueService.findPreviewableBySourceRecordIds(7L, List.of("ready", "missing")))
                .thenReturn(List.of(code(1L, "ready", "code-ready")));
        when(qrCodeIssueService.buildScanUrl("code-ready")).thenReturn("https://qr.test/q/code-ready");
        when(recordIssueGuard.checkAll(any(), any(), nullable(String.class), any(), nullable(Long.class)))
                .thenReturn(Map.of(
                        "missing", new Rejection(
                                HttpStatus.NOT_FOUND, QrRecordIssueGuard.RECORD_NOT_FOUND, "业务数据不存在或已删除")));

        Map<String, Object> response = service.issueFieldCodes(7L, List.of("ready", "missing"));

        @SuppressWarnings("unchecked")
        List<Map<String, Object>> items = (List<Map<String, Object>>) response.get("items");
        assertEquals("https://qr.test/q/code-ready", items.get(0).get("payload"));
        assertNull(items.get(0).get("errorCode"));
        assertEquals("RECORD_NOT_FOUND", items.get(1).get("errorCode"));
        assertNull(items.get(1).get("payload"));
        assertEquals(false, response.get("ready"));
        assertEquals(0, response.get("missingCount"));
        verify(qrCodeBackfillService, never()).enqueueRecordIds(
                any(Long.class), any(), any(Long.class), any(), any(), any());
    }

    @Test
    void issueFieldCodesMixesValidationFailureAndLoading() {
        when(configMapper.selectById(7L)).thenReturn(fieldConfig());
        when(qrCodeIssueService.findPreviewableBySourceRecordIds(7L, List.of("missing", "pending")))
                .thenReturn(List.of());
        when(recordIssueGuard.checkAll(any(), any(), nullable(String.class), any(), nullable(Long.class)))
                .thenReturn(Map.of(
                        "missing", new Rejection(
                                HttpStatus.NOT_FOUND, QrRecordIssueGuard.RECORD_NOT_FOUND, "业务数据不存在或已删除")));

        Map<String, Object> response = service.issueFieldCodes(7L, List.of("missing", "pending"));

        @SuppressWarnings("unchecked")
        List<Map<String, Object>> items = (List<Map<String, Object>>) response.get("items");
        assertEquals("RECORD_NOT_FOUND", items.get(0).get("errorCode"));
        assertNull(items.get(0).get("payload"));
        assertEquals("QR_LOADING", items.get(1).get("errorCode"));
        assertEquals("二维码正在生成中", items.get(1).get("errorMessage"));
        assertEquals(false, response.get("ready"));
        assertEquals(1, response.get("missingCount"));
        verify(qrCodeBackfillService).enqueueRecordIds(
                eq(7L), eq(3), eq(1L), nullable(Long.class), nullable(String.class), eq(List.of("pending")));
    }

    @Test
    void existingCodeIsRejectedWhenRecordDeletedOrSourceFieldCleared() {
        when(configMapper.selectById(7L)).thenReturn(fieldConfig());
        when(qrCodeIssueService.findPreviewableBySourceRecordIds(7L, List.of("deleted", "cleared")))
                .thenReturn(List.of(code(1L, "deleted", "code-deleted"), code(2L, "cleared", "code-cleared")));
        when(qrCodeIssueService.buildScanUrl(anyString())).thenReturn("https://qr.test/q/should-not-print");
        when(recordIssueGuard.checkAll(any(), any(), nullable(String.class), any(), nullable(Long.class)))
                .thenReturn(Map.of(
                        "deleted", new Rejection(
                                HttpStatus.NOT_FOUND, QrRecordIssueGuard.RECORD_NOT_FOUND, "业务数据不存在或已删除"),
                        "cleared", new Rejection(
                                HttpStatus.UNPROCESSABLE_ENTITY,
                                QrRecordIssueGuard.SOURCE_FIELD_EMPTY,
                                "编码来源字段“设备编号”为空，不能生成二维码")));

        Map<String, Object> response = service.issueFieldCodes(7L, List.of("deleted", "cleared"));

        @SuppressWarnings("unchecked")
        List<Map<String, Object>> items = (List<Map<String, Object>>) response.get("items");
        assertEquals("RECORD_NOT_FOUND", items.get(0).get("errorCode"));
        assertEquals("业务数据不存在或已删除", items.get(0).get("errorMessage"));
        assertNull(items.get(0).get("payload"));
        assertNull(items.get(0).get("shortCode"));
        assertEquals("SOURCE_FIELD_EMPTY", items.get(1).get("errorCode"));
        assertEquals("编码来源字段“设备编号”为空，不能生成二维码", items.get(1).get("errorMessage"));
        assertNull(items.get(1).get("payload"));
        assertNull(items.get(1).get("shortCode"));
        assertEquals(false, response.get("ready"));
        assertEquals(0, response.get("missingCount"));
        verify(qrCodeBackfillService, never()).enqueueRecordIds(
                any(Long.class), any(), any(Long.class), any(), any(), any());
        verify(qrCodeIssueService, never()).buildScanUrl(anyString());
    }

    @Test
    void issueFieldCodeRejectsEmptySourceFieldBeforeIssuing() throws Exception {
        TableInfoHelper.initTableInfo(new MapperBuilderAssistant(new MybatisConfiguration(), ""), QrConfig.class);
        useDirectTransaction(service);
        QrConfig config = fieldConfig();
        when(configMapper.selectById(7L)).thenReturn(config);
        when(recordIssueGuard.check(any(), eq("record-1"), nullable(String.class), any(), nullable(Long.class)))
                .thenReturn(new Rejection(
                        HttpStatus.UNPROCESSABLE_ENTITY,
                        QrRecordIssueGuard.SOURCE_FIELD_EMPTY,
                        "编码来源字段“设备编号”为空，不能生成二维码"));

        ApiException ex = assertThrows(ApiException.class, () -> service.issueFieldCode(7L, "record-1"));

        assertEquals(HttpStatus.UNPROCESSABLE_ENTITY, ex.getStatus());
        assertEquals("SOURCE_FIELD_EMPTY", ex.getCode());
        verify(qrCodeIssueService, never()).getOrIssueFieldCode(any(), any());
    }

    @Test
    void previewDoesNotIssueNewCodes() {
        QrConfig config = new QrConfig();
        config.setId(7L);
        config.setStatus("enabled");
        config.setPurpose("view_single");
        config.setGenerationMode("entry");
        when(configMapper.selectById(7L)).thenReturn(config);
        when(qrCodeIssueService.findFirstPreviewable(7L)).thenReturn(null);

        try {
            service.preview(7L, null);
        } catch (Exception ignored) {
            // expected QR_NOT_FOUND
        }
        verify(qrCodeIssueService, never()).issueOne(any(), any(), any());
        verify(cubeSystemService, never()).assertConfigDataReadAccess(any(), anyString(), anyString());
    }

    @Test
    void sourceDeletedCodeStillReturnsRenderablePayload() {
        QrConfig config = new QrConfig();
        config.setId(7L);
        config.setStatus("enabled");
        config.setPurpose("view_single");
        when(configMapper.selectById(7L)).thenReturn(config);

        QrCode deleted = code(12L, "record-2", "code-2");
        deleted.setStatus("invalid");
        deleted.setInvalidReason(QrCodeIssueService.REASON_SOURCE_DELETED);
        when(qrCodeIssueService.findPreviewableBySourceRecordIds(7L, List.of("record-2")))
                .thenReturn(List.of(deleted));
        when(qrCodeIssueService.buildScanUrl("code-2")).thenReturn("https://qr.test/q/code-2");

        Map<String, Object> response = service.previewBatch(7L, List.of("record-2"));
        @SuppressWarnings("unchecked")
        List<Map<String, Object>> items = (List<Map<String, Object>>) response.get("items");
        assertEquals("https://qr.test/q/code-2", items.get(0).get("payload"));
        assertNull(items.get(0).get("previewStatus"));
        assertNull(items.get(0).get("errorCode"));
    }

    private static QrConfig fieldConfig() {
        QrConfig config = new QrConfig();
        config.setId(7L);
        config.setStatus("enabled");
        config.setGenerationMode("field");
        config.setVersion(3);
        config.setSourceSystemId("20");
        config.setSourceFormId("2");
        config.setSourceFieldId("field-1");
        config.setSourceFieldName("设备编号");
        return config;
    }

    private static void useDirectTransaction(QrConfigService service) throws Exception {
        Field field = QrConfigService.class.getDeclaredField("self");
        field.setAccessible(true);
        field.set(service, service);
    }

    private static QrCode code(long id, String recordId, String shortCode) {
        QrCode code = new QrCode();
        code.setId(id);
        code.setSourceRecordId(recordId);
        code.setShortCode(shortCode);
        code.setStatus("active");
        return code;
    }
}
