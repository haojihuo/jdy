package com.qrstudio.scan.service;

import static org.junit.jupiter.api.Assertions.assertEquals;
import static org.junit.jupiter.api.Assertions.assertTrue;
import static org.mockito.ArgumentMatchers.any;
import static org.mockito.ArgumentMatchers.anyInt;
import static org.mockito.ArgumentMatchers.anyString;
import static org.mockito.ArgumentMatchers.eq;
import static org.mockito.ArgumentMatchers.isNull;
import static org.mockito.Mockito.doThrow;
import static org.mockito.Mockito.never;
import static org.mockito.Mockito.verify;
import static org.mockito.Mockito.when;

import com.qrstudio.config.QrStudioProperties;
import com.qrstudio.qrcode.QrCodeIssueService;
import com.qrstudio.qrcode.QrImageGenerator;
import com.qrstudio.qrcode.ShortCodeRouteRepository;
import com.qrstudio.qrcode.ShortCodeRouteRepository.ShortCodeRoute;
import com.qrstudio.qrconfig.entity.QrCode;
import com.qrstudio.qrconfig.entity.QrConfig;
import com.qrstudio.qrconfig.mapper.QrCodeMapper;
import com.qrstudio.qrconfig.mapper.QrConfigMapper;
import com.qrstudio.tenant.context.TenantContext;
import jakarta.servlet.http.HttpServletRequest;
import java.time.LocalDateTime;
import org.junit.jupiter.api.AfterEach;
import org.junit.jupiter.api.BeforeEach;
import org.junit.jupiter.api.Test;
import org.junit.jupiter.api.extension.ExtendWith;
import org.mockito.Mock;
import org.mockito.junit.jupiter.MockitoExtension;
import org.springframework.http.HttpStatus;
import org.springframework.http.ResponseEntity;

@ExtendWith(MockitoExtension.class)
class ScanResolveServiceTest {

    @Mock
    private ShortCodeRouteRepository shortCodeRouteRepository;
    @Mock
    private QrCodeMapper qrCodeMapper;
    @Mock
    private QrConfigMapper qrConfigMapper;
    @Mock
    private QrCodeIssueService qrCodeIssueService;
    @Mock
    private QrImageGenerator qrImageGenerator;
    @Mock
    private ScanLogService scanLogService;
    @Mock
    private HttpServletRequest request;

    private ScanResolveService service;
    private QrStudioProperties properties;

    @BeforeEach
    void setUp() {
        properties = new QrStudioProperties();
        properties.getMobileH5().setOrigin("http://127.0.0.1:5173");
        service = new ScanResolveService(
                shortCodeRouteRepository,
                qrCodeMapper,
                qrConfigMapper,
                qrCodeIssueService,
                qrImageGenerator,
                scanLogService,
                properties);
    }

    @AfterEach
    void tearDown() {
        TenantContext.clear();
    }

    @Test
    void frozenCompanyScanIsGone() {
        CompanyHoldClient hold = org.mockito.Mockito.mock(CompanyHoldClient.class);
        when(hold.isHeld(1L)).thenReturn(true);
        service.setCompanyHold(hold);
        when(shortCodeRouteRepository.find("abc123")).thenReturn(new ShortCodeRoute("abc123", 1L, 100L));

        ResponseEntity<String> response = service.resolve("abc123", request);

        assertEquals(HttpStatus.GONE, response.getStatusCode());
        org.mockito.Mockito.verifyNoInteractions(qrCodeMapper, qrConfigMapper, scanLogService);
    }

    @Test
    void successLogFailureDoesNotBreakScanResponse() {
        QrCode code = activeCode(100L, 10L, "abc123");
        QrConfig config = enabledConfig(10L);
        when(shortCodeRouteRepository.find("abc123"))
                .thenReturn(new ShortCodeRoute("abc123", 1L, 100L));
        when(qrCodeMapper.selectById(100L)).thenReturn(code);
        when(qrConfigMapper.selectById(10L)).thenReturn(config);
        doThrow(new RuntimeException("db down"))
                .when(scanLogService)
                .recordSuccess(any(), any(), any(), anyInt());

        ResponseEntity<String> response = service.resolve("abc123", request);

        assertEquals(HttpStatus.OK, response.getStatusCode());
        assertTrue(response.getBody().contains("业务跳转准备中"));
        assertTrue(response.getBody().contains("二维码有效"));
    }

    @Test
    void disabledConfigReturnsMobileDisabledPage() {
        QrCode code = activeCode(100L, 10L, "abc123");
        QrConfig config = enabledConfig(10L);
        config.setStatus("disabled");
        when(shortCodeRouteRepository.find("abc123"))
                .thenReturn(new ShortCodeRoute("abc123", 1L, 100L));
        when(qrCodeMapper.selectById(100L)).thenReturn(code);
        when(qrConfigMapper.selectById(10L)).thenReturn(config);

        ResponseEntity<String> response = service.resolve("abc123", request);

        assertEquals(HttpStatus.FORBIDDEN, response.getStatusCode());
        assertTrue(response.getBody().contains("配置已停用"));
        verify(scanLogService).recordFailure(
                eq(100L), eq(10L), eq("CONFIG_DISABLED"), anyString(), eq(request), anyInt());
    }

    @Test
    void lockedModuleIsRefusedEvenWhenEnabled() {
        com.qrstudio.market.QrModuleLock lock = org.mockito.Mockito.mock(com.qrstudio.market.QrModuleLock.class);
        doThrow(new com.qrstudio.common.ApiException(HttpStatus.FORBIDDEN, "MODULE_LOCKED", "还没有开通")).when(lock).assertOpen(10L);
        service.setModuleLock(lock);
        QrCode code = activeCode(100L, 10L, "abc123");
        when(shortCodeRouteRepository.find("abc123")).thenReturn(new ShortCodeRoute("abc123", 1L, 100L));
        when(qrCodeMapper.selectById(100L)).thenReturn(code);
        when(qrConfigMapper.selectById(10L)).thenReturn(enabledConfig(10L));

        assertEquals(HttpStatus.FORBIDDEN, service.resolve("abc123", request).getStatusCode());
        verify(scanLogService).recordFailure(eq(100L), eq(10L), eq("MODULE_LOCKED"), anyString(), eq(request), anyInt());
    }

    @Test
    void sourceDeletedCodeReturnsAbnormalPage() {
        QrCode code = activeCode(100L, 10L, "abc123");
        code.setStatus("invalid");
        code.setInvalidReason(QrCodeIssueService.REASON_SOURCE_DELETED);
        QrConfig config = enabledConfig(10L);
        when(shortCodeRouteRepository.find("abc123"))
                .thenReturn(new ShortCodeRoute("abc123", 1L, 100L));
        when(qrCodeMapper.selectById(100L)).thenReturn(code);
        when(qrConfigMapper.selectById(10L)).thenReturn(config);

        ResponseEntity<String> response = service.resolve("abc123", request);

        assertEquals(HttpStatus.GONE, response.getStatusCode());
        assertTrue(response.getBody().contains("上游资源已删除"));
        verify(scanLogService).recordFailure(
                eq(100L), eq(10L), eq("SOURCE_DELETED"), anyString(), eq(request), anyInt());
    }

    @Test
    void disabledConfigTakesPriorityOverDeletedRecord() {
        QrCode code = activeCode(100L, 10L, "abc123");
        code.setStatus("invalid");
        code.setInvalidReason(QrCodeIssueService.REASON_RECORD_DELETED);
        QrConfig config = enabledConfig(10L);
        config.setStatus("disabled");
        when(shortCodeRouteRepository.find("abc123"))
                .thenReturn(new ShortCodeRoute("abc123", 1L, 100L));
        when(qrCodeMapper.selectById(100L)).thenReturn(code);
        when(qrConfigMapper.selectById(10L)).thenReturn(config);

        ResponseEntity<String> response = service.resolve("abc123", request);

        assertEquals(HttpStatus.FORBIDDEN, response.getStatusCode());
        assertTrue(response.getBody().contains("配置已停用"));
        verify(scanLogService).recordFailure(
                eq(100L), eq(10L), eq("CONFIG_DISABLED"), anyString(), eq(request), anyInt());
    }

    @Test
    void abnormalConfigReturnsReasonOnMobilePage() {
        QrCode code = activeCode(100L, 10L, "abc123");
        QrConfig config = enabledConfig(10L);
        config.setStatus("abnormal");
        config.setAbnormalReason("关联字段已删除");
        when(shortCodeRouteRepository.find("abc123"))
                .thenReturn(new ShortCodeRoute("abc123", 1L, 100L));
        when(qrCodeMapper.selectById(100L)).thenReturn(code);
        when(qrConfigMapper.selectById(10L)).thenReturn(config);

        ResponseEntity<String> response = service.resolve("abc123", request);

        assertEquals(HttpStatus.FORBIDDEN, response.getStatusCode());
        assertTrue(response.getBody().contains("配置异常"));
        assertTrue(response.getBody().contains("关联字段已删除"));
        verify(scanLogService).recordFailure(
                eq(100L), eq(10L), eq("CONFIG_ABNORMAL"), anyString(), eq(request), anyInt());
    }

    @Test
    void unknownShortCodeDoesNotWriteTenantScanLog() {
        when(shortCodeRouteRepository.find("missing")).thenReturn(null);

        ResponseEntity<String> response = service.resolve("missing", request);

        assertEquals(HttpStatus.NOT_FOUND, response.getStatusCode());
        verify(scanLogService, never()).recordFailure(
                any(), any(), anyString(), anyString(), any(), anyInt());
    }

    @Test
    void routeQrCodeIdMismatchReturnsNotFound() {
        when(shortCodeRouteRepository.find("abc123"))
                .thenReturn(new ShortCodeRoute("abc123", 1L, 100L));
        QrCode mismatched = activeCode(100L, 10L, "other");
        when(qrCodeMapper.selectById(100L)).thenReturn(mismatched);

        ResponseEntity<String> response = service.resolve("abc123", request);

        assertEquals(HttpStatus.NOT_FOUND, response.getStatusCode());
        verify(scanLogService).recordFailure(
                eq(100L), isNull(), eq("QR_NOT_FOUND"), anyString(), eq(request), anyInt());
    }

    @Test
    void jumpPurposeRedirectsToConfiguredUrl() {
        QrCode code = activeCode(100L, 10L, "abc123");
        QrConfig config = enabledConfig(10L);
        config.setPurpose("jump");
        config.setJumpUrl("https://www.baidu.com/");
        when(shortCodeRouteRepository.find("abc123"))
                .thenReturn(new ShortCodeRoute("abc123", 1L, 100L));
        when(qrCodeMapper.selectById(100L)).thenReturn(code);
        when(qrConfigMapper.selectById(10L)).thenReturn(config);

        ResponseEntity<String> response = service.resolve("abc123", request);

        assertEquals(HttpStatus.FOUND, response.getStatusCode());
        assertEquals("https://www.baidu.com/", response.getHeaders().getLocation().toString());
        verify(scanLogService).recordSuccess(eq(code), eq(config), eq(request), anyInt());
    }

    @Test
    void jumpPurposeWithInvalidUrlReturnsErrorPage() {
        QrCode code = activeCode(100L, 10L, "abc123");
        QrConfig config = enabledConfig(10L);
        config.setPurpose("jump");
        config.setJumpUrl("javascript:alert(1)");
        when(shortCodeRouteRepository.find("abc123"))
                .thenReturn(new ShortCodeRoute("abc123", 1L, 100L));
        when(qrCodeMapper.selectById(100L)).thenReturn(code);
        when(qrConfigMapper.selectById(10L)).thenReturn(config);

        ResponseEntity<String> response = service.resolve("abc123", request);

        assertEquals(HttpStatus.GONE, response.getStatusCode());
        assertTrue(response.getBody().contains("跳转链接无效"));
        verify(scanLogService).recordFailure(
                eq(100L), eq(10L), eq("JUMP_URL_INVALID"), anyString(), eq(request), anyInt());
        verify(scanLogService, never()).recordSuccess(any(), any(), any(), anyInt());
    }

    @Test
    void systemEntryRedirectsToColumnListWithEncodedName() {
        stubUsable("abc123", entry("system_entry", "12", null, "cy测试(新)"), activeCode(100L, 10L, "abc123"));

        ResponseEntity<String> response = service.resolve("abc123", request);

        assertEquals(HttpStatus.FOUND, response.getStatusCode());
        assertEquals(
                "http://127.0.0.1:5173/?cid=1#/pages/column/list?systemId=12&systemName=cy%E6%B5%8B%E8%AF%95(%E6%96%B0)",
                response.getHeaders().getFirst("Location"));
    }

    @Test
    void createEntryRedirectsToFormPage() {
        QrConfig config = entry("create", "12", "8", null);
        config.setSourceFormName("高级字段");
        stubUsable("abc123", config, activeCode(100L, 10L, "abc123"));

        ResponseEntity<String> response = service.resolve("abc123", request);

        assertEquals(HttpStatus.FOUND, response.getStatusCode());
        assertEquals(
                "http://127.0.0.1:5173/?cid=1#/pages/single/form/page?systemId=12&columnId=8&mode=create&kind=form&formType=normal&source=cube&title=%E9%AB%98%E7%BA%A7%E5%AD%97%E6%AE%B5",
                response.getHeaders().getFirst("Location"));
        assertTrue(!response.getHeaders().getFirst("Location").contains("%25"));
    }

    @Test
    void viewSingleRedirectUsesQrCodeRecordId() {
        QrCode code = activeCode(100L, 10L, "abc123");
        code.setSourceRecordId("67890abcdef");
        stubUsable("abc123", entry("view_single", "12", "8", null), code);

        ResponseEntity<String> response = service.resolve("abc123", request);

        assertEquals(HttpStatus.FOUND, response.getStatusCode());
        String location = response.getHeaders().getFirst("Location");
        assertEquals(
                "http://127.0.0.1:5173/?cid=1#/pages/single/form/page?systemId=12&columnId=8&mode=view&recordId=67890abcdef&kind=form&formType=normal&source=cube",
                location);
        assertTrue(location.contains("?cid=1#"));
    }

    @Test
    void entryRedirectUsesDeployPathAndDoesNotDoubleEncode() {
        properties.getMobileH5().setDeployPath("/m");
        QrConfig config = entry("system_entry", "12", null, "高级字段");
        stubUsable("abc123", config, activeCode(100L, 10L, "abc123"));

        String location = service.resolve("abc123", request).getHeaders().getFirst("Location");

        assertEquals(
                "http://127.0.0.1:5173/m/?cid=1#/pages/column/list?systemId=12&systemName=%E9%AB%98%E7%BA%A7%E5%AD%97%E6%AE%B5",
                location);
        assertTrue(!location.contains("%25"));
    }

    @Test
    void missingEntryParamsStayOnErrorPage() {
        stubUsable("abc123", entry("create", "12", "", null), activeCode(100L, 10L, "abc123"));

        ResponseEntity<String> response = service.resolve("abc123", request);

        assertEquals(HttpStatus.BAD_REQUEST, response.getStatusCode());
        assertTrue(response.getBody().contains("缺少表单，无法跳转"));
        assertEquals(null, response.getHeaders().getFirst("Location"));
    }

    @Test
    void viewSingleWithoutRecordIdDoesNotRedirect() {
        stubUsable("abc123", entry("view_single", "12", "8", null), activeCode(100L, 10L, "abc123"));

        ResponseEntity<String> response = service.resolve("abc123", request);

        assertEquals(HttpStatus.BAD_REQUEST, response.getStatusCode());
        assertTrue(response.getBody().contains("缺少业务数据，无法跳转"));
    }

    @Test
    void missingSystemStaysOnErrorPage() {
        stubUsable("abc123", entry("system_entry", "", null, "系统"), activeCode(100L, 10L, "abc123"));

        ResponseEntity<String> response = service.resolve("abc123", request);

        assertEquals(HttpStatus.BAD_REQUEST, response.getStatusCode());
        assertTrue(response.getBody().contains("缺少系统，无法跳转"));
        assertEquals(null, response.getHeaders().getFirst("Location"));
        verify(scanLogService).recordFailure(
                eq(100L), eq(10L), eq("ENTRY_TARGET_MISSING"), anyString(), eq(request), anyInt());
    }

    @Test
    void blankMobileH5OriginStaysOnErrorPage() {
        properties.getMobileH5().setOrigin(" ");
        stubUsable("abc123", entry("system_entry", "12", null, "系统"), activeCode(100L, 10L, "abc123"));

        ResponseEntity<String> response = service.resolve("abc123", request);

        assertEquals(HttpStatus.BAD_REQUEST, response.getStatusCode());
        assertTrue(response.getBody().contains("移动 H5 地址未配置，无法跳转"));
        assertEquals(null, response.getHeaders().getFirst("Location"));
    }

    @Test
    void disabledEntryStillShowsOriginalDisabledPage() {
        QrConfig config = entry("system_entry", "12", null, "系统");
        config.setStatus("disabled");
        stubUsable("abc123", config, activeCode(100L, 10L, "abc123"));

        ResponseEntity<String> response = service.resolve("abc123", request);

        assertEquals(HttpStatus.FORBIDDEN, response.getStatusCode());
        assertTrue(response.getBody().contains("配置已停用"));
        assertEquals(null, response.getHeaders().getFirst("Location"));
    }

    @Test
    void invalidEntryStillShowsOriginalInvalidPage() {
        QrCode code = activeCode(100L, 10L, "abc123");
        code.setStatus("invalid");
        code.setInvalidReason(QrCodeIssueService.REASON_RECORD_DELETED);
        stubUsable("abc123", entry("view_single", "12", "8", "系统"), code);

        ResponseEntity<String> response = service.resolve("abc123", request);

        assertEquals(HttpStatus.GONE, response.getStatusCode());
        assertTrue(response.getBody().contains("上游资源已删除"));
        assertEquals(null, response.getHeaders().getFirst("Location"));
    }

    @Test
    void expiredCodeStillShowsOriginalErrorPage() {
        QrCode code = activeCode(100L, 10L, "abc123");
        code.setExpiresAt(LocalDateTime.now().minusMinutes(1));
        stubUsable("abc123", entry("system_entry", "12", null, "系统"), code);

        ResponseEntity<String> response = service.resolve("abc123", request);

        assertEquals(HttpStatus.GONE, response.getStatusCode());
        assertTrue(response.getBody().contains("二维码已过期"));
        assertEquals(null, response.getHeaders().getFirst("Location"));
    }

    @Test
    void fieldCodeRedirectsToViewPageWithQrType() {
        QrConfig config = entry("view_single", "12", "8", "表单");
        config.setGenerationMode("field");
        QrCode code = activeCode(100L, 10L, "abc123");
        code.setSourceRecordId("rec-1");
        stubUsable("abc123", config, code);

        ResponseEntity<String> response = service.resolve("abc123", request);

        assertEquals(HttpStatus.FOUND, response.getStatusCode());
        assertEquals(
                "http://127.0.0.1:5173/?cid=1#/pages/single/form/page?systemId=12&columnId=8&mode=view&recordId=rec-1&kind=form&formType=normal&source=cube&qrType=field&shortCode=abc123",
                response.getHeaders().getFirst("Location"));
    }

    @Test
    void selectsCodeByRouteIdNotOnlyShortCode() {
        QrCode code = activeCode(100L, 10L, "abc123");
        QrConfig config = enabledConfig(10L);
        when(shortCodeRouteRepository.find("abc123"))
                .thenReturn(new ShortCodeRoute("abc123", 1L, 100L));
        when(qrCodeMapper.selectById(100L)).thenReturn(code);
        when(qrConfigMapper.selectById(10L)).thenReturn(config);

        ResponseEntity<String> response = service.resolve("abc123", request);

        assertEquals(HttpStatus.OK, response.getStatusCode());
        verify(qrCodeMapper).selectById(100L);
        verify(qrCodeMapper, never()).selectOne(any());
        verify(scanLogService).recordSuccess(eq(code), eq(config), eq(request), anyInt());
    }

    private void stubUsable(String shortCode, QrConfig config, QrCode code) {
        when(shortCodeRouteRepository.find(shortCode))
                .thenReturn(new ShortCodeRoute(shortCode, 1L, code.getId()));
        when(qrCodeMapper.selectById(code.getId())).thenReturn(code);
        when(qrConfigMapper.selectById(config.getId())).thenReturn(config);
    }

    private static QrConfig entry(String purpose, String systemId, String formId, String systemName) {
        QrConfig config = enabledConfig(10L);
        config.setGenerationMode("entry");
        config.setPurpose(purpose);
        config.setSourceSystemId(systemId);
        config.setSourceFormId(formId);
        config.setSourceSystemName(systemName);
        return config;
    }

    private static QrCode activeCode(long id, long configId, String shortCode) {
        QrCode code = new QrCode();
        code.setId(id);
        code.setConfigId(configId);
        code.setShortCode(shortCode);
        code.setStatus("active");
        return code;
    }

    private static QrConfig enabledConfig(long id) {
        QrConfig config = new QrConfig();
        config.setId(id);
        config.setStatus("enabled");
        return config;
    }
}
