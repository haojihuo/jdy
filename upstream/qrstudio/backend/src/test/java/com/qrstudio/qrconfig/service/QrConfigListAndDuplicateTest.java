package com.qrstudio.qrconfig.service;

import static org.junit.jupiter.api.Assertions.assertEquals;
import static org.junit.jupiter.api.Assertions.assertFalse;
import static org.junit.jupiter.api.Assertions.assertNotNull;
import static org.junit.jupiter.api.Assertions.assertNull;
import static org.junit.jupiter.api.Assertions.assertTrue;
import static org.mockito.ArgumentMatchers.any;
import static org.mockito.ArgumentMatchers.anyLong;
import static org.mockito.Mockito.mock;
import static org.mockito.Mockito.never;
import static org.mockito.Mockito.verify;
import static org.mockito.Mockito.when;

import com.fasterxml.jackson.databind.ObjectMapper;
import com.baomidou.mybatisplus.core.MybatisConfiguration;
import com.baomidou.mybatisplus.core.metadata.TableInfoHelper;
import com.qrstudio.auth.service.AuthService;
import com.qrstudio.common.ApiException;
import com.qrstudio.common.PageResult;
import com.qrstudio.integration.cube.service.CubeSystemService;
import com.qrstudio.qrcode.QrCodeBackfillService;
import com.qrstudio.qrcode.QrCodeIssueService;
import com.qrstudio.qrconfig.dto.QrConfigResponse;
import com.qrstudio.qrconfig.dto.QrConfigUpsertRequest;
import com.qrstudio.qrconfig.dto.QrConfigValidateResponse;
import com.qrstudio.qrconfig.dto.QrConfigUpsertRequest.DisplayFieldRequest;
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
import com.baomidou.mybatisplus.extension.plugins.pagination.Page;
import jakarta.servlet.http.HttpServletRequest;
import java.util.List;
import java.util.Optional;
import java.util.Set;
import org.apache.ibatis.builder.MapperBuilderAssistant;
import org.junit.jupiter.api.AfterEach;
import org.junit.jupiter.api.BeforeEach;
import org.junit.jupiter.api.Test;
import org.springframework.mock.web.MockHttpServletRequest;
import org.springframework.web.context.request.RequestContextHolder;
import org.springframework.web.context.request.ServletRequestAttributes;

class QrConfigListAndDuplicateTest {

    private final QrConfigMapper configMapper = mock(QrConfigMapper.class);
    private final QrConfigDisplayFieldMapper displayFieldMapper = mock(QrConfigDisplayFieldMapper.class);
    private final QrConfigTargetRecordMapper targetRecordMapper = mock(QrConfigTargetRecordMapper.class);
    private final QrCodeIssueService qrCodeIssueService = mock(QrCodeIssueService.class);
    private final CubeSystemService cubeSystemService = mock(CubeSystemService.class);
    private QrConfigService service;

    @BeforeEach
    void setUp() {
        TableInfoHelper.initTableInfo(
                new MapperBuilderAssistant(new MybatisConfiguration(), ""), QrConfig.class);
        TableInfoHelper.initTableInfo(
                new MapperBuilderAssistant(new MybatisConfiguration(), ""), QrConfigDisplayField.class);
        TableInfoHelper.initTableInfo(
                new MapperBuilderAssistant(new MybatisConfiguration(), ""), QrConfigTargetRecord.class);
        when(displayFieldMapper.selectList(any())).thenReturn(List.of());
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
                cubeSystemService,
                mock(AuthService.class),
                mock(com.qrstudio.qrconfig.dependency.ResourceDependencyValidationService.class),
                null,
                null);
        TenantContext.setCompanyId(1L);
        RequestContextHolder.setRequestAttributes(
                new ServletRequestAttributes(new MockHttpServletRequest()));
        when(cubeSystemService.listAccessibleSystemIds(any(HttpServletRequest.class)))
                .thenReturn(Optional.empty());
        when(cubeSystemService.listExistingSystemIds(any(HttpServletRequest.class)))
                .thenReturn(Optional.empty());
        org.mockito.Mockito.doNothing()
                .when(cubeSystemService)
                .assertConfigResourceAccess(any(), any(), any(), any());
        when(qrCodeIssueService.findPrimaryPreviewableByConfigIds(any())).thenReturn(java.util.Map.of());
    }

    @Test
    void listKeepsLocalConfigsWhenUpstreamSystemDeleted() {
        // 有权系统为空目录中无 deleted-system，但本地仍有该系统配置 → 列表应保留。
        when(cubeSystemService.listAccessibleSystemIds(any(HttpServletRequest.class)))
                .thenReturn(Optional.of(Set.of("alive-system")));
        when(cubeSystemService.listExistingSystemIds(any(HttpServletRequest.class)))
                .thenReturn(Optional.of(Set.of("alive-system")));
        when(cubeSystemService.listVisibleFormIds(any(HttpServletRequest.class), any()))
                .thenReturn(Optional.of(Set.of("form-1")));

        QrConfig deletedSystemConfig = config(99L, "deleted-system", "form-x", "entry", "view_list");
        deletedSystemConfig.setName("已删系统配置");
        QrConfig aliveConfig = config(1L, "alive-system", "form-1", "entry", "view_list");
        aliveConfig.setName("正常配置");

        // missing 探测 + 表单可见性探测
        when(configMapper.selectList(any()))
                .thenReturn(
                        List.of(deletedSystemConfig, aliveConfig),
                        List.of(aliveConfig));

        Page<QrConfig> page = new Page<>(1, 10);
        page.setRecords(List.of(aliveConfig, deletedSystemConfig));
        page.setTotal(2);
        when(configMapper.selectPage(any(Page.class), any())).thenReturn(page);

        PageResult<QrConfigResponse> result = service.list(null, null, null, null, null, null, 1, 10);

        assertEquals(2, result.total());
        assertEquals(2, result.items().size());
        assertTrue(result.items().stream().anyMatch(item -> "99".equals(item.getId())));
    }

    @Test
    void listHidesConfigsForExistingButInaccessibleSystems() {
        when(cubeSystemService.listAccessibleSystemIds(any(HttpServletRequest.class)))
                .thenReturn(Optional.of(Set.of("mine")));
        when(cubeSystemService.listExistingSystemIds(any(HttpServletRequest.class)))
                .thenReturn(Optional.of(Set.of("mine", "others")));
        when(cubeSystemService.listVisibleFormIds(any(HttpServletRequest.class), any()))
                .thenReturn(Optional.of(Set.of("form-1")));

        QrConfig mine = config(1L, "mine", "form-1", "entry", "view_list");
        QrConfig others = config(2L, "others", "form-1", "entry", "view_list");
        when(configMapper.selectList(any()))
                .thenReturn(List.of(mine, others), List.of(mine));

        Page<QrConfig> page = new Page<>(1, 10);
        page.setRecords(List.of(mine));
        page.setTotal(1);
        when(configMapper.selectPage(any(Page.class), any())).thenReturn(page);

        PageResult<QrConfigResponse> result = service.list(null, null, null, null, null, null, 1, 10);

        assertEquals(1, result.total());
        assertEquals("1", result.items().get(0).getId());
    }

    @AfterEach
    void tearDown() {
        TenantContext.clear();
        RequestContextHolder.resetRequestAttributes();
    }

    @Test
    void listForDeviceManagementFormReturnsOnlyMatchingConfigsWithPrintFields() {
        QrConfig fieldConfig = config(6L, "20", "2", "field", "view_list");
        fieldConfig.setName("798465132");
        fieldConfig.setSourceFieldId("field-device-no");
        fieldConfig.setSourceFieldCode("device_no");
        QrConfig systemEntry = config(3L, "20", "2", "entry", "system_entry");
        systemEntry.setName("测试2");

        Page<QrConfig> page = new Page<>(1, 10);
        page.setRecords(List.of(fieldConfig, systemEntry));
        page.setTotal(2);
        when(configMapper.selectPage(any(Page.class), any())).thenReturn(page);

        PageResult<QrConfigResponse> result = service.list(null, "20", "2", null, null, null, 1, 10);

        assertEquals(2, result.total());
        assertEquals(2, result.items().size());

        QrConfigResponse field = result.items().stream()
                .filter(item -> "6".equals(item.getId()))
                .findFirst()
                .orElseThrow();
        assertEquals("field-device-no", field.getSourceFieldId());
        assertEquals("device_no", field.getSourceFieldCode());
        assertTrue(field.getPrintTemplateAvailable());
        assertNull(field.getScanAction());
        assertTrue(field.getQrCodes().isEmpty());

        QrConfigResponse entrance = result.items().stream()
                .filter(item -> "3".equals(item.getId()))
                .findFirst()
                .orElseThrow();
        assertEquals("entrance", entrance.getScanAction());
        assertFalse(entrance.getPrintTemplateAvailable());
        assertTrue(entrance.getQrCodes().isEmpty());
    }

    @Test
    void duplicateEntryCreateReturnsDuplicateConfig() {
        QrConfig existing = config(10L, "20", "2", "entry", "create");
        existing.setName("已有表单编辑");
        when(configMapper.selectList(any())).thenReturn(List.of(existing));

        QrConfigValidateResponse response = service.validate(createRequest("entry", "create", "20", "2", null, null));

        assertNotNull(response.getDuplicate());
        assertEquals("10", response.getDuplicate().get("id"));
    }

    @Test
    void duplicateEntryViewListTreatsLegacyViewAsSameSemantic() {
        QrConfig existing = config(11L, "20", "2", "entry", "view_list");
        existing.setName("已有数据列表");
        when(configMapper.selectList(any())).thenReturn(List.of(existing));

        QrConfigValidateResponse response = service.validate(createRequest("entry", "view", "20", "2", null, null));

        assertNotNull(response.getDuplicate());
    }

    @Test
    void duplicateFieldWithSameSourceFieldIdReturnsDuplicateConfig() {
        QrConfig existing = fieldConfig(6L, "field-1", "device_no");
        when(configMapper.selectList(any())).thenReturn(List.of(existing));

        QrConfigValidateResponse response = service.validate(
                createRequest("field", "view_list", "20", "2", "field-1", "other_code"));

        assertNotNull(response.getDuplicate());
        assertEquals("已有字段码", response.getDuplicate().get("name"));
    }

    @Test
    void duplicateFieldWithSameSourceFieldCodeReturnsDuplicateConfig() {
        QrConfig existing = fieldConfig(6L, "field-1", "device_no");
        when(configMapper.selectList(any())).thenReturn(List.of(existing));

        QrConfigValidateResponse response = service.validate(
                createRequest("field", "view_list", "20", "2", "field-2", "device_no"));

        assertNotNull(response.getDuplicate());
    }

    @Test
    void differentDisplayFieldAllowsAnotherFieldConfig() {
        QrConfig existing = fieldConfig(6L, "field-1", "device_no");
        when(configMapper.selectList(any())).thenReturn(List.of(existing));
        when(displayFieldMapper.selectList(any())).thenReturn(List.of(storedDisplay("name", "field_name", "姓名", 0)));

        QrConfigUpsertRequest request = createRequest("field", "view_list", "20", "2", "field-1", "device_no");
        request.setName("另一套展示");
        request.setDisplayFields(List.of(displayRequest("dept", "field_name", "部门", "部门")));

        assertNull(service.validate(request).getDuplicate());
    }

    @Test
    void differentCustomLabelModeOrOrderAllowsAnotherFieldConfig() {
        QrConfig existing = fieldConfig(6L, "field-1", "device_no");
        when(configMapper.selectList(any())).thenReturn(List.of(existing));
        when(displayFieldMapper.selectList(any())).thenReturn(List.of(
                storedDisplay("name", "field_name", "姓名", 0),
                storedDisplay("dept", "custom", "部门", 1)));

        QrConfigUpsertRequest renamed = createRequest("field", "view_list", "20", "2", "field-1", "device_no");
        renamed.setDisplayFields(List.of(
                displayRequest("name", "field_name", "姓名", "姓名"),
                displayRequest("dept", "custom", "所属部门", "部门")));
        assertNull(service.validate(renamed).getDuplicate());

        QrConfigUpsertRequest modeChanged = createRequest("field", "view_list", "20", "2", "field-1", "device_no");
        modeChanged.setDisplayFields(List.of(
                displayRequest("name", "custom", "姓名", "姓名"),
                displayRequest("dept", "custom", "部门", "部门")));
        assertNull(service.validate(modeChanged).getDuplicate());

        QrConfigUpsertRequest reordered = createRequest("field", "view_list", "20", "2", "field-1", "device_no");
        reordered.setDisplayFields(List.of(
                displayRequest("dept", "custom", "部门", "部门"),
                displayRequest("name", "field_name", "姓名", "姓名")));
        assertNull(service.validate(reordered).getDuplicate());
    }

    @Test
    void fieldNameModeIgnoresRenamedSourceLabel() {
        QrConfig existing = fieldConfig(6L, "field-1", "device_no");
        existing.setName("配置A");
        when(configMapper.selectList(any())).thenReturn(List.of(existing));
        when(displayFieldMapper.selectList(any())).thenReturn(List.of(
                storedDisplay("name", "field_name", "姓名", 0)));

        QrConfigUpsertRequest request = createRequest("field", "view_list", "20", "2", "field-1", "device_no");
        request.setName("配置B");
        request.setDisplayFields(List.of(displayRequest("name", "field_name", "学生姓名", "学生姓名")));

        assertNotNull(service.validate(request).getDuplicate());
        assertEquals("配置A", service.validate(request).getDuplicate().get("name"));
    }

    @Test
    void differentExpiryAllowsAnotherFieldConfig() {
        QrConfig existing = fieldConfig(6L, "field-1", "device_no");
        when(configMapper.selectList(any())).thenReturn(List.of(existing));

        QrConfigUpsertRequest request = createRequest("field", "view_list", "20", "2", "field-1", "device_no");
        request.setExpiryPolicy("permanent");

        assertNull(service.validate(request).getDuplicate());
    }

    @Test
    void sameFieldDisplayAndExpiryWithDifferentNameIsDuplicate() {
        QrConfig existing = fieldConfig(6L, "field-1", "device_no");
        existing.setName("旧名称");
        when(configMapper.selectList(any())).thenReturn(List.of(existing));
        when(displayFieldMapper.selectList(any())).thenReturn(List.of(storedDisplay("name", "custom", "编号", 0)));

        QrConfigUpsertRequest request = createRequest("field", "view_list", "20", "2", "field-1", "device_no");
        request.setName("新名称");
        request.setDisplayFields(List.of(displayRequest("name", "自定义名称", "编号", "姓名")));

        assertNotNull(service.validate(request).getDuplicate());
        assertEquals("旧名称", service.validate(request).getDuplicate().get("name"));
    }

    @Test
    void editingFieldConfigDoesNotTreatItselfAsDuplicate() {
        QrConfig existing = fieldConfig(6L, "field-1", "device_no");
        when(configMapper.selectList(any())).thenReturn(List.of(existing));
        when(displayFieldMapper.selectList(any())).thenReturn(List.of(storedDisplay("name", "field_name", "姓名", 0)));

        QrConfigUpsertRequest request = createRequest("field", "view_list", "20", "2", "field-1", "device_no");
        request.setExcludeConfigId("6");
        request.setDisplayFields(List.of(displayRequest("name", "field_name", "姓名", "姓名")));

        assertNull(service.validate(request).getDuplicate());
    }

    @Test
    void changingDisplayRulesKeepsPrintedCodeValid() {
        QrConfig existing = fieldConfig(6L, "field-1", "device_no");
        existing.setSourceFieldName("设备编号");
        when(configMapper.selectById(6L)).thenReturn(existing);
        when(configMapper.updateById(any(QrConfig.class))).thenReturn(1);
        when(qrCodeIssueService.listPreviewableByConfigId(anyLong())).thenReturn(List.of());
        when(targetRecordMapper.selectList(any())).thenReturn(List.of());

        QrConfigUpsertRequest request = createRequest("field", "view_list", "20", "2", "field-1", "device_no");
        request.setVersion(1);
        request.setSourceFieldName("设备编号");
        request.setDisplayFields(List.of(displayRequest("dept", "custom", "所属部门", "部门")));

        service.updateInTransaction(6L, request);

        verify(qrCodeIssueService, never()).invalidateActiveByConfigId(anyLong(), any());
    }

    @Test
    void differentSystemOrFormAllowsSamePurpose() {
        when(configMapper.selectList(any())).thenReturn(List.of());

        QrConfigValidateResponse erp = service.validate(createRequest("entry", "create", "15", "2", null, null));
        QrConfigValidateResponse device = service.validate(createRequest("entry", "create", "20", "2", null, null));

        assertNull(erp.getDuplicate());
        assertNull(device.getDuplicate());
    }

    @Test
    void renamingExistingConfigIsNotDuplicateConfig() {
        QrConfig existing = config(10L, "20", "2", "entry", "create");
        existing.setName("旧名称");
        when(configMapper.selectList(any())).thenReturn(List.of());

        QrConfigUpsertRequest request = createRequest("entry", "create", "20", "2", null, null);
        request.setName("新名称");
        request.setExcludeConfigId("10");

        assertNull(service.validate(request).getDuplicate());
    }

    private static QrConfigUpsertRequest createRequest(
            String mode,
            String purpose,
            String systemId,
            String formId,
            String sourceFieldId,
            String sourceFieldCode) {
        QrConfigUpsertRequest request = new QrConfigUpsertRequest();
        request.setName("测试配置");
        request.setGenerationMode(mode);
        request.setPurpose(purpose);
        request.setSystemId(systemId);
        request.setSystemName("设备管理系统");
        request.setFormId(formId);
        request.setFormName("设备明细");
        request.setSourceFieldId(sourceFieldId);
        request.setSourceFieldCode(sourceFieldCode);
        request.setExpiryPolicy("form_disabled");
        return request;
    }

    private static QrConfig fieldConfig(long id, String sourceFieldId, String sourceFieldCode) {
        QrConfig config = config(id, "20", "2", "field", "view_list");
        config.setName("已有字段码");
        config.setSourceFieldId(sourceFieldId);
        config.setSourceFieldCode(sourceFieldCode);
        config.setExpiryPolicy("form_disabled");
        return config;
    }

    private static DisplayFieldRequest displayRequest(String fieldId, String type, String label, String sourceName) {
        DisplayFieldRequest field = new DisplayFieldRequest();
        field.setSourceFieldId(fieldId);
        field.setType(type);
        field.setLabel(label);
        field.setSourceFieldName(sourceName);
        return field;
    }

    private static QrConfigDisplayField storedDisplay(String fieldId, String mode, String label, int order) {
        QrConfigDisplayField field = new QrConfigDisplayField();
        field.setSourceFieldId(fieldId);
        field.setItemType(mode);
        field.setDisplayLabel(label);
        field.setSourceFieldName(label);
        field.setSortOrder(order);
        return field;
    }

    private static QrConfig config(long id, String systemId, String formId, String mode, String purpose) {
        QrConfig config = new QrConfig();
        config.setId(id);
        config.setSourceSystemId(systemId);
        config.setSourceFormId(formId);
        config.setGenerationMode(mode);
        config.setPurpose(purpose);
        config.setStatus("enabled");
        config.setVersion(1);
        config.setScanCount(0L);
        return config;
    }
}
