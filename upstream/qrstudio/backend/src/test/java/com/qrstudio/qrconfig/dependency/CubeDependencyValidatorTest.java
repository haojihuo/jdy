package com.qrstudio.qrconfig.dependency;

import static org.junit.jupiter.api.Assertions.assertEquals;
import static org.junit.jupiter.api.Assertions.assertTrue;
import static org.mockito.ArgumentMatchers.any;
import static org.mockito.ArgumentMatchers.anyInt;
import static org.mockito.ArgumentMatchers.anyLong;
import static org.mockito.ArgumentMatchers.eq;
import static org.mockito.ArgumentMatchers.isNull;
import static org.mockito.Mockito.times;
import static org.mockito.Mockito.verify;
import static org.mockito.Mockito.when;

import com.qrstudio.common.ApiException;
import com.qrstudio.config.QrStudioProperties;
import com.qrstudio.integration.cube.client.CubeSystemAppClient;
import com.qrstudio.integration.cube.dto.CubeDisplayFieldDto;
import com.qrstudio.integration.cube.dto.CubeFormDataSourceDto;
import com.qrstudio.integration.cube.dto.CubeFormInstanceDto;
import com.qrstudio.integration.cube.dto.CubeSystemAppDto;
import com.qrstudio.qrconfig.dependency.DependencyCheckInput.DisplayFieldRef;
import java.util.List;
import org.junit.jupiter.api.BeforeEach;
import org.junit.jupiter.api.Test;
import org.junit.jupiter.api.extension.ExtendWith;
import org.mockito.Mock;
import org.mockito.junit.jupiter.MockitoExtension;
import org.springframework.http.HttpStatus;

@ExtendWith(MockitoExtension.class)
class CubeDependencyValidatorTest {

    @Mock
    private CubeSystemAppClient cubeSystemAppClient;

    private QrStudioProperties properties;
    private CubeDependencyValidator validator;

    @BeforeEach
    void setUp() {
        properties = new QrStudioProperties();
        properties.getCube().setEnabled(true);
        validator = new CubeDependencyValidator(cubeSystemAppClient, properties);
    }

    @Test
    void systemEntryDetectsMissingSystem() {
        when(cubeSystemAppClient.listSystemApps(eq("Bearer t"), eq(1L), isNull())).thenReturn(List.of());

        DependencyCheckInput input = baseInput("system_entry", "entry", false);
        DependencyCheckResult result = validateBackground(input);

        assertEquals(DependencyCheckCode.SYSTEM_NOT_FOUND, result.code());
        assertEquals("系统不存在", result.reason());
    }

    @Test
    void personalizedSystemMissingBecomesNotAccessible() {
        when(cubeSystemAppClient.listSystemApps(eq("Bearer t"), eq(1L), isNull()))
                .thenReturn(List.of(system(9L)));
        when(cubeSystemAppClient.listAccessibleSystemApps(eq("Bearer t"), eq(1L), eq(7L), isNull()))
                .thenReturn(List.of());

        DependencyCheckInput input = baseInput("system_entry", "entry", false);
        DependencyCheckResult result = validateAsUser(input);

        assertEquals(DependencyCheckCode.SYSTEM_NOT_ACCESSIBLE, result.code());
        assertEquals("当前账号无权访问该系统", result.reason());
    }

    @Test
    void personalizedDeletedSystemBecomesNotFound() {
        when(cubeSystemAppClient.listSystemApps(eq("Bearer t"), eq(1L), isNull())).thenReturn(List.of());

        DependencyCheckInput input = baseInput("system_entry", "entry", false);
        DependencyCheckResult result = validateAsUser(input);

        assertEquals(DependencyCheckCode.SYSTEM_NOT_FOUND, result.code());
        assertEquals("系统不存在", result.reason());
    }

    @Test
    void systemEntryPassesWhenSystemExists() {
        when(cubeSystemAppClient.listSystemApps(eq("Bearer t"), eq(1L), isNull())).thenReturn(List.of(system(9L)));

        DependencyCheckInput input = baseInput("system_entry", "entry", false);
        DependencyCheckResult result = validateBackground(input);

        assertTrue(result.isNormal());
    }

    @Test
    void formMissingBecomesAbnormal() {
        when(cubeSystemAppClient.listSystemApps(any(), any(), isNull())).thenReturn(List.of(system(9L)));
        when(cubeSystemAppClient.listFormsBySystem(any(), any(), isNull(), eq(9L))).thenReturn(List.of());

        DependencyCheckInput input = baseInput("create", "entry", true);
        input.setFormId("100");
        DependencyCheckResult result = validateBackground(input);

        assertEquals(DependencyCheckCode.FORM_NOT_FOUND, result.code());
        assertEquals("关联表单已删除", result.reason());
    }

    @Test
    void personalizedFormMissingBecomesNotVisible() {
        when(cubeSystemAppClient.listSystemApps(any(), any(), isNull())).thenReturn(List.of(system(9L)));
        when(cubeSystemAppClient.listAccessibleSystemApps(any(), any(), eq(7L), isNull()))
                .thenReturn(List.of(system(9L)));
        when(cubeSystemAppClient.listVisibleColumnTree(any(), any(), eq(7L), eq(9L))).thenReturn(List.of());
        when(cubeSystemAppClient.listFormsBySystem(any(), any(), eq(7L), eq(9L)))
                .thenReturn(List.of(form(100L, "enabled")));

        DependencyCheckInput input = baseInput("create", "entry", true);
        input.setFormId("100");
        DependencyCheckResult result = validateAsUser(input);

        assertEquals(DependencyCheckCode.FORM_NOT_VISIBLE, result.code());
        assertEquals("当前账号无权访问该表单", result.reason());
    }

    @Test
    void personalizedSoftDeletedFormBecomesNotFound() {
        when(cubeSystemAppClient.listSystemApps(any(), any(), isNull())).thenReturn(List.of(system(9L)));
        when(cubeSystemAppClient.listAccessibleSystemApps(any(), any(), eq(7L), isNull()))
                .thenReturn(List.of(system(9L)));
        when(cubeSystemAppClient.listFormsBySystem(any(), any(), eq(7L), eq(9L))).thenReturn(List.of());

        DependencyCheckInput input = baseInput("create", "entry", true);
        input.setFormId("100");
        DependencyCheckResult result = validateAsUser(input);

        assertEquals(DependencyCheckCode.FORM_NOT_FOUND, result.code());
        assertEquals("关联表单已删除", result.reason());
    }

    @Test
    void formDisabledBecomesAbnormal() {
        when(cubeSystemAppClient.listSystemApps(any(), any(), isNull())).thenReturn(List.of(system(9L)));
        CubeFormDataSourceDto form = form(100L, "disabled");
        when(cubeSystemAppClient.listFormsBySystem(any(), any(), isNull(), eq(9L))).thenReturn(List.of(form));

        DependencyCheckInput input = baseInput("create", "entry", true);
        input.setFormId("100");
        DependencyCheckResult result = validateBackground(input);

        assertEquals(DependencyCheckCode.FORM_DISABLED, result.code());
        assertEquals("关联表单已停用", result.reason());
    }

    @Test
    void sourceFieldMissingBecomesAbnormal() {
        when(cubeSystemAppClient.listSystemApps(any(), any(), isNull())).thenReturn(List.of(system(9L)));
        when(cubeSystemAppClient.listFormsBySystem(any(), any(), isNull(), eq(9L)))
                .thenReturn(List.of(form(100L, "enabled")));
        when(cubeSystemAppClient.listDisplayFields(any(), any(), isNull(), eq(9L), eq(100L), any()))
                .thenReturn(List.of());

        DependencyCheckInput input = baseInput("view", "field", true);
        input.setFormId("100");
        input.setSourceFieldId("field-1");
        input.setSourceFieldName("设备编号");
        DependencyCheckResult result = validateBackground(input);

        assertEquals(DependencyCheckCode.FIELD_NOT_FOUND, result.code());
        assertEquals("编码来源字段已删除", result.reason());
    }

    @Test
    void displayFieldMissingBecomesAbnormal() {
        when(cubeSystemAppClient.listSystemApps(any(), any(), isNull())).thenReturn(List.of(system(9L)));
        when(cubeSystemAppClient.listFormsBySystem(any(), any(), isNull(), eq(9L)))
                .thenReturn(List.of(form(100L, "enabled")));
        CubeDisplayFieldDto source = field("field-1", "设备编号");
        when(cubeSystemAppClient.listDisplayFields(any(), any(), isNull(), eq(9L), eq(100L), any()))
                .thenReturn(List.of(source));

        DependencyCheckInput input = baseInput("view", "field", true);
        input.setFormId("100");
        input.setSourceFieldId("field-1");
        input.setDisplayFields(List.of(new DisplayFieldRef("field-gone", "安装位置")));
        DependencyCheckResult result = validateBackground(input);

        assertEquals(DependencyCheckCode.FIELD_NOT_FOUND, result.code());
        assertEquals("展示字段安装位置已删除", result.reason());
    }

    @Test
    void timeoutDoesNotMarkMissing() {
        when(cubeSystemAppClient.listSystemApps(any(), any(), isNull()))
                .thenThrow(new ApiException(HttpStatus.BAD_GATEWAY, "CUBE_UPSTREAM_ERROR", "timeout"));

        DependencyCheckInput input = baseInput("system_entry", "entry", false);
        DependencyCheckResult result = validateBackground(input);

        assertEquals(DependencyCheckCode.TEMPORARILY_UNAVAILABLE, result.code());
        assertTrue(result.reason().contains("暂时无法校验"));
    }

    @Test
    void batchCacheDeduplicatesRemoteCalls() {
        when(cubeSystemAppClient.listSystemApps(any(), any(), isNull())).thenReturn(List.of(system(9L)));
        when(cubeSystemAppClient.listFormsBySystem(any(), any(), isNull(), eq(9L)))
                .thenReturn(List.of(form(100L, "enabled")));

        DependencyLookupCache cache = new DependencyLookupCache();
        DependencyCheckInput first = baseInput("create", "entry", true);
        first.setFormId("100");
        DependencyCheckInput second = baseInput("view_list", "entry", true);
        second.setFormId("100");

        assertTrue(validateBackground(first, cache).isNormal());
        assertTrue(validateBackground(second, cache).isNormal());

        verify(cubeSystemAppClient, times(1)).listSystemApps(any(), any(), isNull());
        verify(cubeSystemAppClient, times(1)).listFormsBySystem(any(), any(), isNull(), eq(9L));
    }

    @Test
    void viewListDoesNotQueryBusinessRecords() {
        when(cubeSystemAppClient.listSystemApps(any(), any(), isNull())).thenReturn(List.of(system(9L)));
        when(cubeSystemAppClient.listFormsBySystem(any(), any(), isNull(), eq(9L)))
                .thenReturn(List.of(form(100L, "enabled")));

        DependencyCheckInput input = baseInput("view_list", "entry", true);
        input.setFormId("100");
        input.setTargetRecordIds(List.of("gone-1", "gone-2"));
        DependencyCheckResult result = validateBackground(input);

        assertTrue(result.isNormal());
        verify(cubeSystemAppClient, times(0))
                .listFormInstancesAll(any(), any(), any(), anyLong(), any(), any(), anyInt());
        verify(cubeSystemAppClient, times(0))
                .getFormInstanceDetail(any(), any(), any(), anyLong(), anyLong(), anyLong(), any());
    }

    @Test
    void viewSingleChecksEachRecordViaDetailApi() {
        when(cubeSystemAppClient.listSystemApps(any(), any(), isNull())).thenReturn(List.of(system(9L)));
        when(cubeSystemAppClient.listFormsBySystem(any(), any(), isNull(), eq(9L)))
                .thenReturn(List.of(form(100L, "enabled")));
        when(cubeSystemAppClient.getFormInstanceDetail(
                        eq("Bearer t"), eq(1L), isNull(), eq(55L), eq(9L), eq(100L), eq("alive-1")))
                .thenReturn(new CubeFormInstanceDto());
        when(cubeSystemAppClient.getFormInstanceDetail(
                        eq("Bearer t"), eq(1L), isNull(), eq(55L), eq(9L), eq(100L), eq("alive-2")))
                .thenReturn(new CubeFormInstanceDto());

        DependencyCheckInput input = baseInput("view_single", "entry", true);
        input.setFormId("100");
        input.setStrictTargetRecords(false);
        input.setTargetRecordIds(List.of("alive-1", "alive-2"));

        DependencyCheckResult result = validateBackground(input);

        assertTrue(result.isNormal());
        verify(cubeSystemAppClient, times(0))
                .listFormInstancesAll(any(), any(), any(), anyLong(), any(), any(), anyInt());
        verify(cubeSystemAppClient, times(2))
                .getFormInstanceDetail(any(), any(), any(), anyLong(), anyLong(), anyLong(), any());
    }

    @Test
    void viewSingleAllRecordsMissingMarksRecordNotFound() {
        when(cubeSystemAppClient.listSystemApps(any(), any(), isNull())).thenReturn(List.of(system(9L)));
        when(cubeSystemAppClient.listFormsBySystem(any(), any(), isNull(), eq(9L)))
                .thenReturn(List.of(form(100L, "enabled")));
        when(cubeSystemAppClient.getFormInstanceDetail(any(), any(), any(), anyLong(), anyLong(), anyLong(), any()))
                .thenThrow(new ApiException(HttpStatus.NOT_FOUND, "CUBE_RECORD_NOT_FOUND", "业务数据不存在"));

        DependencyCheckInput input = baseInput("view_single", "entry", true);
        input.setFormId("100");
        input.setStrictTargetRecords(false);
        input.setTargetRecordIds(List.of("gone-1", "gone-2"));

        DependencyCheckResult result = validateBackground(input);
        assertEquals(DependencyCheckCode.RECORD_NOT_FOUND, result.code());
        assertEquals("关联业务数据已全部删除", result.reason());
        assertEquals(List.of("gone-1", "gone-2"), result.missingRecordIds());
    }

    @Test
    void viewSinglePartialRecordsMissingReturnsPartialRecordMissing() {
        when(cubeSystemAppClient.listSystemApps(any(), any(), isNull())).thenReturn(List.of(system(9L)));
        when(cubeSystemAppClient.listFormsBySystem(any(), any(), isNull(), eq(9L)))
                .thenReturn(List.of(form(100L, "enabled")));
        when(cubeSystemAppClient.getFormInstanceDetail(
                        eq("Bearer t"), eq(1L), isNull(), eq(55L), eq(9L), eq(100L), eq("alive-1")))
                .thenReturn(new CubeFormInstanceDto());
        when(cubeSystemAppClient.getFormInstanceDetail(
                        eq("Bearer t"), eq(1L), isNull(), eq(55L), eq(9L), eq(100L), eq("gone-2")))
                .thenThrow(new ApiException(HttpStatus.NOT_FOUND, "CUBE_RECORD_NOT_FOUND", "业务数据不存在"));

        DependencyCheckInput input = baseInput("view_single", "entry", true);
        input.setFormId("100");
        input.setStrictTargetRecords(false);
        input.setTargetRecordIds(List.of("alive-1", "gone-2"));

        DependencyCheckResult result = validateBackground(input);
        assertEquals(DependencyCheckCode.PARTIAL_RECORD_MISSING, result.code());
        assertEquals(List.of("gone-2"), result.missingRecordIds());
    }

    @Test
    void viewSingleDetailTemporaryFailureDoesNotMarkMissing() {
        when(cubeSystemAppClient.listSystemApps(any(), any(), isNull())).thenReturn(List.of(system(9L)));
        when(cubeSystemAppClient.listFormsBySystem(any(), any(), isNull(), eq(9L)))
                .thenReturn(List.of(form(100L, "enabled")));
        when(cubeSystemAppClient.getFormInstanceDetail(any(), any(), any(), anyLong(), anyLong(), anyLong(), any()))
                .thenThrow(new ApiException(HttpStatus.BAD_GATEWAY, "CUBE_UPSTREAM_ERROR", "timeout"));

        DependencyCheckInput input = baseInput("view_single", "entry", true);
        input.setFormId("100");
        input.setStrictTargetRecords(false);
        input.setTargetRecordIds(List.of("alive-1", "gone-2"));

        DependencyCheckResult result = validateBackground(input);
        assertEquals(DependencyCheckCode.TEMPORARILY_UNAVAILABLE, result.code());
        assertTrue(result.reason().contains("暂时无法校验"));
    }

    @Test
    void viewSingleForbiddenDoesNotMarkMissing() {
        when(cubeSystemAppClient.listSystemApps(any(), any(), isNull())).thenReturn(List.of(system(9L)));
        when(cubeSystemAppClient.listFormsBySystem(any(), any(), isNull(), eq(9L)))
                .thenReturn(List.of(form(100L, "enabled")));
        when(cubeSystemAppClient.getFormInstanceDetail(any(), any(), any(), anyLong(), anyLong(), anyLong(), any()))
                .thenThrow(new ApiException(
                        HttpStatus.FORBIDDEN, "NO_DATA_READ_PERMISSION", "当前账号无权读取该表单数据"));

        DependencyCheckInput input = baseInput("view_single", "entry", true);
        input.setFormId("100");
        input.setStrictTargetRecords(false);
        input.setTargetRecordIds(List.of("alive-1"));

        DependencyCheckResult result = validateBackground(input);
        assertEquals(DependencyCheckCode.TEMPORARILY_UNAVAILABLE, result.code());
    }

    private DependencyCheckResult validateBackground(DependencyCheckInput input) {
        return validateBackground(input, new DependencyLookupCache());
    }

    private DependencyCheckResult validateBackground(DependencyCheckInput input, DependencyLookupCache cache) {
        return validator.validate(input, "Bearer t", 1L, null, cache);
    }

    private DependencyCheckResult validateAsUser(DependencyCheckInput input) {
        return validator.validate(input, "Bearer t", 1L, 7L, new DependencyLookupCache());
    }

    private static DependencyCheckInput baseInput(String purpose, String mode, boolean requiresForm) {
        DependencyCheckInput input = new DependencyCheckInput();
        input.setAdapterCode("cube");
        input.setSystemId("9");
        input.setPurpose(purpose);
        input.setGenerationMode(mode);
        input.setRequiresForm(requiresForm);
        return input;
    }

    private static CubeSystemAppDto system(long id) {
        CubeSystemAppDto dto = new CubeSystemAppDto();
        dto.setId(id);
        dto.setName("系统" + id);
        return dto;
    }

    private static CubeFormDataSourceDto form(long id, String status) {
        CubeFormDataSourceDto dto = new CubeFormDataSourceDto();
        dto.setColumnId(id);
        dto.setName("表单" + id);
        dto.setStatus(status);
        dto.setDefinitionId(55L);
        return dto;
    }

    private static CubeDisplayFieldDto field(String id, String label) {
        CubeDisplayFieldDto dto = new CubeDisplayFieldDto();
        dto.setFieldId(id);
        dto.setLabel(label);
        dto.setSelectable(true);
        return dto;
    }
}
