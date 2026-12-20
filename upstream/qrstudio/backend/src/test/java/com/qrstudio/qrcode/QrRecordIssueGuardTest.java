package com.qrstudio.qrcode;

import static org.junit.jupiter.api.Assertions.assertEquals;
import static org.junit.jupiter.api.Assertions.assertFalse;
import static org.junit.jupiter.api.Assertions.assertNull;
import static org.junit.jupiter.api.Assertions.assertTrue;
import static org.mockito.ArgumentMatchers.any;
import static org.mockito.ArgumentMatchers.anyLong;
import static org.mockito.ArgumentMatchers.anyString;
import static org.mockito.Mockito.mock;
import static org.mockito.Mockito.times;
import static org.mockito.Mockito.verify;
import static org.mockito.Mockito.when;

import com.qrstudio.common.ApiException;
import com.qrstudio.integration.cube.client.CubeSystemAppClient;
import com.qrstudio.integration.cube.dto.CubeFormDataSourceDto;
import com.qrstudio.integration.cube.dto.CubeFormInstanceDto;
import com.qrstudio.qrconfig.entity.QrConfig;
import java.util.LinkedHashMap;
import java.util.List;
import java.util.Map;
import org.junit.jupiter.api.BeforeEach;
import org.junit.jupiter.api.Test;
import org.springframework.http.HttpStatus;

class QrRecordIssueGuardTest {

    private final CubeSystemAppClient cubeSystemAppClient = mock(CubeSystemAppClient.class);
    private QrRecordIssueGuard guard;

    @BeforeEach
    void setUp() {
        guard = new QrRecordIssueGuard(cubeSystemAppClient);
        CubeFormDataSourceDto form = new CubeFormDataSourceDto();
        form.setColumnId(2L);
        form.setDefinitionId(9L);
        when(cubeSystemAppClient.listFormsBySystem(anyString(), anyLong(), anyLong(), anyLong()))
                .thenReturn(List.of(form));
    }

    @Test
    void zeroAndFalseArePresentValues() {
        assertFalse(QrRecordIssueGuard.isBlankSourceValue(0));
        assertFalse(QrRecordIssueGuard.isBlankSourceValue(0L));
        assertFalse(QrRecordIssueGuard.isBlankSourceValue(0.0d));
        assertFalse(QrRecordIssueGuard.isBlankSourceValue(Boolean.FALSE));
        assertFalse(QrRecordIssueGuard.isBlankSourceValue("0"));
        assertFalse(QrRecordIssueGuard.isBlankSourceValue("false"));
        assertTrue(QrRecordIssueGuard.isBlankSourceValue(null));
        assertTrue(QrRecordIssueGuard.isBlankSourceValue("  "));
        assertTrue(QrRecordIssueGuard.isBlankSourceValue(List.of()));
        assertTrue(QrRecordIssueGuard.isBlankSourceValue(Map.of()));
    }

    @Test
    void missingRecordIsRejected() {
        when(cubeSystemAppClient.getFormInstanceDetail(
                        anyString(), anyLong(), anyLong(), anyLong(), anyLong(), anyLong(), anyString()))
                .thenThrow(new ApiException(HttpStatus.NOT_FOUND, "CUBE_RECORD_NOT_FOUND", "业务数据已删除"));

        QrRecordIssueGuard.Rejection rejection = guard.check(fieldConfig(), "missing", "Bearer t", 1L, 2L);

        assertEquals(HttpStatus.NOT_FOUND, rejection.status());
        assertEquals(QrRecordIssueGuard.RECORD_NOT_FOUND, rejection.code());
        assertEquals("业务数据不存在或已删除", rejection.message());
    }

    @Test
    void emptySourceFieldNamesTheField() {
        when(cubeSystemAppClient.getFormInstanceDetail(
                        anyString(), anyLong(), anyLong(), anyLong(), anyLong(), anyLong(), anyString()))
                .thenReturn(instance(Map.of("field-1", "  ")));

        QrRecordIssueGuard.Rejection rejection = guard.check(fieldConfig(), "record-1", "Bearer t", 1L, 2L);

        assertEquals(HttpStatus.UNPROCESSABLE_ENTITY, rejection.status());
        assertEquals(QrRecordIssueGuard.SOURCE_FIELD_EMPTY, rejection.code());
        assertEquals("编码来源字段“设备编号”为空，不能生成二维码", rejection.message());
    }

    @Test
    void numericZeroCanBeIssued() {
        when(cubeSystemAppClient.getFormInstanceDetail(
                        anyString(), anyLong(), anyLong(), anyLong(), anyLong(), anyLong(), anyString()))
                .thenReturn(instance(Map.of("field-1", 0)));

        assertNull(guard.check(fieldConfig(), "record-1", "Bearer t", 1L, 2L));
    }

    @Test
    void subformValue95IsPresentAndAllBlankRowsAreEmpty() {
        when(cubeSystemAppClient.getFormInstanceDetail(
                        anyString(), anyLong(), anyLong(), anyLong(), anyLong(), anyLong(), anyString()))
                .thenReturn(subformInstance(List.of(Map.of("field_4", "95"))));

        assertNull(guard.check(subformConfig(), "record-1", "Bearer t", 1L, 2L));

        when(cubeSystemAppClient.getFormInstanceDetail(
                        anyString(), anyLong(), anyLong(), anyLong(), anyLong(), anyLong(), anyString()))
                .thenReturn(subformInstance(List.of(
                        Map.of("field_4", ""),
                        Map.of("field_4", "  "))));

        QrRecordIssueGuard.Rejection empty = guard.check(subformConfig(), "record-1", "Bearer t", 1L, 2L);
        assertEquals(QrRecordIssueGuard.SOURCE_FIELD_EMPTY, empty.code());
    }

    @Test
    void subformMultiRowTreatsZeroAndFalseAsPresent() {
        Map<String, Object> blank = new LinkedHashMap<>();
        blank.put("field_4", "");
        Map<String, Object> zero = new LinkedHashMap<>();
        zero.put("field_4", 0);
        when(cubeSystemAppClient.getFormInstanceDetail(
                        anyString(), anyLong(), anyLong(), anyLong(), anyLong(), anyLong(), anyString()))
                .thenReturn(subformInstance(List.of(blank, zero)));
        assertNull(guard.check(subformConfig(), "record-1", "Bearer t", 1L, 2L));

        Map<String, Object> no = new LinkedHashMap<>();
        no.put("field_4", Boolean.FALSE);
        when(cubeSystemAppClient.getFormInstanceDetail(
                        anyString(), anyLong(), anyLong(), anyLong(), anyLong(), anyLong(), anyString()))
                .thenReturn(subformInstance(List.of(no)));
        assertNull(guard.check(subformConfig(), "record-1", "Bearer t", 1L, 2L));
    }

    @Test
    void batchCheckLoadsFormOnce() {
        when(cubeSystemAppClient.getFormInstanceDetail(
                        anyString(), anyLong(), anyLong(), anyLong(), anyLong(), anyLong(), anyString()))
                .thenReturn(instance(Map.of("field-1", "A-001")));

        Map<String, QrRecordIssueGuard.Rejection> rejected = guard.checkAll(
                fieldConfig(), List.of("record-1", "record-2"), "Bearer t", 1L, 2L);

        assertTrue(rejected.isEmpty());
        verify(cubeSystemAppClient, times(1)).listFormsBySystem(anyString(), anyLong(), anyLong(), anyLong());
        verify(cubeSystemAppClient, times(2)).getFormInstanceDetail(
                anyString(), anyLong(), anyLong(), anyLong(), anyLong(), anyLong(), anyString());
    }

    @Test
    void booleanFalseCanBeIssued() {
        Map<String, Object> values = new LinkedHashMap<>();
        values.put("device_no", Boolean.FALSE);
        when(cubeSystemAppClient.getFormInstanceDetail(
                        anyString(), anyLong(), anyLong(), anyLong(), anyLong(), anyLong(), anyString()))
                .thenReturn(instance(values));

        QrConfig config = fieldConfig();
        config.setSourceFieldId("missing-id");
        config.setSourceFieldCode("device_no");

        assertNull(guard.check(config, "record-1", "Bearer t", 1L, 2L));
    }

    private static QrConfig fieldConfig() {
        QrConfig config = new QrConfig();
        config.setId(7L);
        config.setGenerationMode("field");
        config.setSourceSystemId("20");
        config.setSourceFormId("2");
        config.setSourceFieldId("field-1");
        config.setSourceFieldName("设备编号");
        return config;
    }

    private static QrConfig subformConfig() {
        QrConfig config = fieldConfig();
        config.setSourceFieldId("field_4");
        config.setSourceFieldName("成绩.语文");
        return config;
    }

    private static CubeFormInstanceDto subformInstance(List<Map<String, Object>> rows) {
        CubeFormInstanceDto instance = new CubeFormInstanceDto();
        instance.setMongoInstanceId("record-1");
        instance.setDefinitionId(9L);
        instance.setRootValues(new LinkedHashMap<>());
        Map<String, List<Map<String, Object>>> subforms = new LinkedHashMap<>();
        subforms.put("field_1789018079929_faf81", rows);
        instance.setSubformValues(subforms);
        return instance;
    }

    private static CubeFormInstanceDto instance(Map<String, Object> values) {
        CubeFormInstanceDto instance = new CubeFormInstanceDto();
        instance.setMongoInstanceId("record-1");
        instance.setDefinitionId(9L);
        instance.setRootValues(new LinkedHashMap<>(values));
        return instance;
    }
}
