package com.qrstudio.scan.service;

import static org.junit.jupiter.api.Assertions.assertEquals;
import static org.junit.jupiter.api.Assertions.assertNull;
import static org.mockito.ArgumentMatchers.any;
import static org.mockito.ArgumentMatchers.eq;
import static org.mockito.Mockito.mock;
import static org.mockito.Mockito.verify;
import static org.mockito.Mockito.when;

import com.qrstudio.qrconfig.entity.QrConfig;
import com.qrstudio.qrconfig.mapper.QrCodeMapper;
import com.qrstudio.qrconfig.mapper.QrConfigMapper;
import com.qrstudio.scan.dto.QrCodeScanStats;
import com.qrstudio.scan.dto.QrConfigScanStats;
import com.qrstudio.scan.mapper.QrScanLogMapper;
import java.util.Collection;
import java.util.List;
import java.util.Map;
import java.util.Set;
import org.mockito.ArgumentCaptor;
import org.junit.jupiter.api.Test;

class ScanLogServiceTest {

    @Test
    void mapsResultCodesForFrontend() {
        assertEquals("成功", ScanLogService.toDisplayResult(ScanLogService.RESULT_SUCCESS));
        assertEquals("无权限", ScanLogService.toDisplayResult("NO_PERMISSION"));
        assertEquals("需登录", ScanLogService.toDisplayResult("NEED_LOGIN"));
        assertEquals("二维码已过期", ScanLogService.toDisplayResult("QR_EXPIRED"));
        assertEquals("配置已停用", ScanLogService.toDisplayResult("CONFIG_DISABLED"));
        assertEquals("表单已停用", ScanLogService.toDisplayResult("FORM_DISABLED"));
        assertEquals("配置异常", ScanLogService.toDisplayResult("CONFIG_ABNORMAL"));
        assertEquals("上游资源已删除", ScanLogService.toDisplayResult("SOURCE_DELETED"));
        assertEquals("上游资源已删除", ScanLogService.toDisplayResult("RECORD_DELETED"));
        assertEquals("失败", ScanLogService.toDisplayResult("CONFIG_UPDATED"));
    }

    @Test
    void successNoteFollowsActualMobileTarget() {
        assertEquals("扫码成功，已打开手机端系统入口", ScanLogService.successMessage(config("entry", "system_entry")));
        assertEquals("扫码成功，已打开手机端表单新增页", ScanLogService.successMessage(config("entry", "create")));
        assertEquals("扫码成功，已打开手机端数据详情", ScanLogService.successMessage(config("entry", "view_single")));
        assertEquals("扫码成功，已打开手机端数据详情", ScanLogService.successMessage(config("field", "view")));
        assertEquals("扫码成功，已跳转外部链接", ScanLogService.successMessage(config("entry", "jump")));
        assertEquals("扫码成功，数据列表页尚未接入", ScanLogService.successMessage(config("entry", "view_list")));
        assertEquals(
                "扫码成功，已打开手机端数据详情",
                ScanLogService.displayNote(
                        ScanLogService.RESULT_SUCCESS,
                        ScanLogService.LEGACY_SUCCESS_NOTE,
                        ScanLogService.successMessage(config("field", "view"))));
        assertEquals(
                "无权查看该业务数据。",
                ScanLogService.displayNote("NO_PERMISSION", "无权查看该业务数据。", "扫码成功"));
    }

    @Test
    void mapsFrontendFilterLabels() {
        assertEquals(ScanLogService.RESULT_SUCCESS, ScanLogService.fromDisplayResult("成功"));
        assertEquals("FAILED_GROUP", ScanLogService.fromDisplayResult("失败"));
        assertNull(ScanLogService.fromDisplayResult(""));
    }

    @Test
    void aggregatesOnlyQrAbnormalResults() {
        QrScanLogMapper scanLogMapper = mock(QrScanLogMapper.class);
        ScanLogService service = new ScanLogService(
                scanLogMapper,
                mock(QrCodeMapper.class),
                mock(QrConfigMapper.class));
        QrConfigScanStats first = stats(11L, 8L, 2L, 12L);
        QrConfigScanStats second = stats(12L, 3L, 0L, 3L);
        when(scanLogMapper.aggregateByConfigIds(eq(List.of(11L, 12L)), any()))
                .thenReturn(List.of(first, second));

        Map<Long, QrConfigScanStats> result = service.aggregateByConfigIds(List.of(11L, 12L));

        assertEquals(8L, result.get(11L).getSuccessScanCount());
        assertEquals(2L, result.get(11L).getAbnormalScanCount());
        assertEquals(12L, result.get(11L).getTotalScanCount());
        assertEquals(3L, result.get(12L).getSuccessScanCount());
        ArgumentCaptor<Collection<String>> codes = ArgumentCaptor.forClass(Collection.class);
        verify(scanLogMapper).aggregateByConfigIds(eq(List.of(11L, 12L)), codes.capture());
        assertEquals(
                Set.of("CONFIG_ABNORMAL", "SOURCE_DELETED", "RECORD_DELETED", "QR_INVALID", "CONFIG_UPDATED"),
                Set.copyOf(codes.getValue()));
    }

    @Test
    void aggregatesQrCodeInstancesSeparately() {
        QrScanLogMapper scanLogMapper = mock(QrScanLogMapper.class);
        ScanLogService service = new ScanLogService(
                scanLogMapper,
                mock(QrCodeMapper.class),
                mock(QrConfigMapper.class));
        QrCodeScanStats first = qrCodeStats(101L, 4L, 1L, 6L);
        when(scanLogMapper.aggregateByQrCodeIds(eq(List.of(101L, 102L)), any()))
                .thenReturn(List.of(first));

        Map<Long, QrCodeScanStats> result = service.aggregateByQrCodeIds(List.of(101L, 102L));

        assertEquals(4L, result.get(101L).getSuccessScanCount());
        assertEquals(1L, result.get(101L).getAbnormalScanCount());
        assertEquals(6L, result.get(101L).getTotalScanCount());
        ArgumentCaptor<Collection<String>> codes = ArgumentCaptor.forClass(Collection.class);
        verify(scanLogMapper).aggregateByQrCodeIds(eq(List.of(101L, 102L)), codes.capture());
        assertEquals(
                Set.of("CONFIG_ABNORMAL", "SOURCE_DELETED", "RECORD_DELETED", "QR_INVALID", "CONFIG_UPDATED"),
                Set.copyOf(codes.getValue()));
    }

    private static QrConfig config(String mode, String purpose) {
        QrConfig config = new QrConfig();
        config.setGenerationMode(mode);
        config.setPurpose(purpose);
        return config;
    }

    private static QrConfigScanStats stats(long configId, long success, long abnormal, long total) {
        QrConfigScanStats result = new QrConfigScanStats();
        result.setConfigId(configId);
        result.setSuccessScanCount(success);
        result.setAbnormalScanCount(abnormal);
        result.setTotalScanCount(total);
        return result;
    }

    private static QrCodeScanStats qrCodeStats(long qrCodeId, long success, long abnormal, long total) {
        QrCodeScanStats result = new QrCodeScanStats();
        result.setQrCodeId(qrCodeId);
        result.setSuccessScanCount(success);
        result.setAbnormalScanCount(abnormal);
        result.setTotalScanCount(total);
        return result;
    }
}
