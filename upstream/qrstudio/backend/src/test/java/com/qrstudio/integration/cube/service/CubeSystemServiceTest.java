package com.qrstudio.integration.cube.service;

import static org.junit.jupiter.api.Assertions.assertEquals;
import static org.junit.jupiter.api.Assertions.assertFalse;
import static org.junit.jupiter.api.Assertions.assertNull;
import static org.junit.jupiter.api.Assertions.assertThrows;
import static org.junit.jupiter.api.Assertions.assertTrue;
import static org.mockito.ArgumentMatchers.any;
import static org.mockito.ArgumentMatchers.eq;
import static org.mockito.ArgumentMatchers.isNull;
import static org.mockito.Mockito.times;
import static org.mockito.Mockito.verify;
import static org.mockito.Mockito.when;

import com.qrstudio.common.ApiException;
import com.qrstudio.common.PageResult;
import com.qrstudio.config.QrStudioProperties;
import com.qrstudio.integration.cube.client.CubeSystemAppClient;
import com.qrstudio.integration.cube.client.CubeSystemAppClient.FormInstanceBatch;
import com.qrstudio.integration.cube.dto.CubeColumnTreeNodeDto;
import com.qrstudio.integration.cube.dto.CubeDisplayFieldDto;
import com.qrstudio.integration.cube.dto.CubeFormDataSourceDto;
import com.qrstudio.integration.cube.dto.CubeFormInstanceDto;
import com.qrstudio.integration.cube.dto.CubeFormInstancesResponse;
import com.qrstudio.integration.cube.dto.CubePublishAccessDto;
import com.qrstudio.integration.cube.dto.CubeSystemAppDto;
import com.qrstudio.tenant.context.TenantContext;
import java.util.LinkedHashMap;
import java.util.List;
import java.util.Map;
import java.util.Set;
import org.junit.jupiter.api.AfterEach;
import org.junit.jupiter.api.Test;
import org.junit.jupiter.api.extension.ExtendWith;
import org.mockito.ArgumentCaptor;
import org.mockito.Mock;
import org.mockito.junit.jupiter.MockitoExtension;
import org.springframework.mock.web.MockHttpServletRequest;

@ExtendWith(MockitoExtension.class)
class CubeSystemServiceTest {

    @Mock
    private CubeSystemAppClient cubeSystemAppClient;

    @AfterEach
    void clearTenant() {
        TenantContext.clear();
    }

    @Test
    void disabledReturnsEmptyWithoutCallingUpstream() {
        QrStudioProperties properties = new QrStudioProperties();
        properties.getCube().setEnabled(false);
        CubeSystemService service = new CubeSystemService(cubeSystemAppClient, properties);

        PageResult<Map<String, Object>> page = service.listSystems(new MockHttpServletRequest(), null);

        assertEquals(0, page.total());
        assertTrue(page.items().isEmpty());
    }

    @Test
    void mapsAccessibleAppsToFrontendItems() {
        QrStudioProperties properties = new QrStudioProperties();
        properties.getCube().setEnabled(true);
        CubeSystemService service = new CubeSystemService(cubeSystemAppClient, properties);

        CubeSystemAppDto app = new CubeSystemAppDto();
        app.setId(3L);
        app.setName("测试系统 CC");
        app.setCode("app_3");
        when(cubeSystemAppClient.listAccessibleSystemApps(any(), any(), eq(7L), isNull()))
                .thenReturn(List.of(app));

        MockHttpServletRequest request = authedRequest();
        PageResult<Map<String, Object>> page = service.listSystems(request, null);

        assertEquals(1, page.total());
        assertEquals("3", page.items().get(0).get("id"));
        assertEquals("测试系统 CC", page.items().get(0).get("name"));
        assertEquals("app_3", page.items().get(0).get("code"));

        ArgumentCaptor<String> authCaptor = ArgumentCaptor.forClass(String.class);
        ArgumentCaptor<Long> companyCaptor = ArgumentCaptor.forClass(Long.class);
        ArgumentCaptor<Long> userCaptor = ArgumentCaptor.forClass(Long.class);
        verify(cubeSystemAppClient)
                .listAccessibleSystemApps(authCaptor.capture(), companyCaptor.capture(), userCaptor.capture(), isNull());
        assertEquals("Bearer tok-1", authCaptor.getValue());
        assertEquals(1L, companyCaptor.getValue());
        assertEquals(7L, userCaptor.getValue());
    }

    @Test
    void mapsAccessibleAppsToSystemIdsForQrConfigFiltering() {
        QrStudioProperties properties = new QrStudioProperties();
        properties.getCube().setEnabled(true);
        CubeSystemService service = new CubeSystemService(cubeSystemAppClient, properties);

        CubeSystemAppDto first = new CubeSystemAppDto();
        first.setId(3L);
        CubeSystemAppDto duplicate = new CubeSystemAppDto();
        duplicate.setId(3L);
        CubeSystemAppDto second = new CubeSystemAppDto();
        second.setId(8L);
        when(cubeSystemAppClient.listAccessibleSystemApps(any(), any(), eq(7L), isNull()))
                .thenReturn(List.of(first, duplicate, second));

        Set<String> ids = service.listAccessibleSystemIds(authedRequest()).orElseThrow();

        assertEquals(Set.of("3", "8"), ids);
    }

    @Test
    void listExistingSystemIdsUsesFullCatalogWithoutUserFilter() {
        QrStudioProperties properties = new QrStudioProperties();
        properties.getCube().setEnabled(true);
        CubeSystemService service = new CubeSystemService(cubeSystemAppClient, properties);

        CubeSystemAppDto first = new CubeSystemAppDto();
        first.setId(3L);
        CubeSystemAppDto second = new CubeSystemAppDto();
        second.setId(9L);
        when(cubeSystemAppClient.listSystemApps(any(), any(), isNull()))
                .thenReturn(List.of(first, second));

        Set<String> ids = service.listExistingSystemIds(authedRequest()).orElseThrow();

        assertEquals(Set.of("3", "9"), ids);
    }

    @Test
    void mapsVisibleFormsToFormIdsForQrConfigFiltering() {
        QrStudioProperties properties = new QrStudioProperties();
        properties.getCube().setEnabled(true);
        CubeSystemService service = new CubeSystemService(cubeSystemAppClient, properties);

        stubAccessibleSystem(3L);
        when(cubeSystemAppClient.listVisibleColumnTree(any(), any(), any(), eq(3L)))
                .thenReturn(List.of(formNode(10L), formNode(11L)));
        CubeFormDataSourceDto first = new CubeFormDataSourceDto();
        first.setColumnId(10L);
        CubeFormDataSourceDto second = new CubeFormDataSourceDto();
        second.setColumnId(11L);
        when(cubeSystemAppClient.listFormsBySystem(any(), any(), any(), eq(3L)))
                .thenReturn(List.of(first, second));

        Set<String> ids = service.listVisibleFormIds(authedRequest(), "3").orElseThrow();

        assertEquals(Set.of("10", "11"), ids);
    }

    @Test
    void disabledCubeDoesNotForceQrConfigSystemFiltering() {
        QrStudioProperties properties = new QrStudioProperties();
        properties.getCube().setEnabled(false);
        CubeSystemService service = new CubeSystemService(cubeSystemAppClient, properties);

        assertTrue(service.listAccessibleSystemIds(new MockHttpServletRequest()).isEmpty());
    }

    @Test
    void fallsBackToLocalBearerToken() {
        QrStudioProperties properties = new QrStudioProperties();
        properties.getCube().setEnabled(true);
        properties.getCube().setLocalBearerToken("local-token");
        CubeSystemService service = new CubeSystemService(cubeSystemAppClient, properties);
        when(cubeSystemAppClient.listAccessibleSystemApps(eq("Bearer local-token"), isNull(), eq(7L), eq("仓")))
                .thenReturn(List.of());

        MockHttpServletRequest request = new MockHttpServletRequest();
        request.addHeader("X-User-Id", "7");
        service.listSystems(request, "仓");

        verify(cubeSystemAppClient).listAccessibleSystemApps("Bearer local-token", null, 7L, "仓");
    }

    @Test
    void resolveAuthorizationPrefersRequestHeader() {
        QrStudioProperties properties = new QrStudioProperties();
        properties.getCube().setLocalBearerToken("local-token");
        CubeSystemService service = new CubeSystemService(cubeSystemAppClient, properties);
        MockHttpServletRequest request = new MockHttpServletRequest();
        request.addHeader("Authorization", "Bearer from-host");

        assertEquals("Bearer from-host", service.resolveAuthorization(request));
        assertEquals("Bearer local-token", service.resolveAuthorization(null));
    }

    @Test
    void resolveCompanyIdPrefersTenantContext() {
        QrStudioProperties properties = new QrStudioProperties();
        CubeSystemService service = new CubeSystemService(cubeSystemAppClient, properties);
        TenantContext.setCompanyId(9L);
        MockHttpServletRequest request = new MockHttpServletRequest();
        request.addHeader("X-Company-Id", "1");

        assertEquals(9L, service.resolveCompanyId(request));
        TenantContext.clear();
        assertEquals(1L, service.resolveCompanyId(request));
        assertNull(service.resolveCompanyId(null));
    }

    @Test
    void resolveCompanyIdIgnoresHeaderWhenAuthEnabled() {
        QrStudioProperties properties = new QrStudioProperties();
        properties.getAuth().setEnabled(true);
        CubeSystemService service = new CubeSystemService(cubeSystemAppClient, properties);
        MockHttpServletRequest request = new MockHttpServletRequest();
        request.addHeader("X-Company-Id", "1");

        assertNull(service.resolveCompanyId(request));

        TenantContext.setCompanyId(9L);
        assertEquals(9L, service.resolveCompanyId(request));
    }

    @Test
    void mapsFormsUsingVisibleTreeIntersection() {
        QrStudioProperties properties = new QrStudioProperties();
        properties.getCube().setEnabled(true);
        CubeSystemService service = new CubeSystemService(cubeSystemAppClient, properties);

        stubAccessibleSystem(3L);
        when(cubeSystemAppClient.listVisibleColumnTree(eq("Bearer tok-1"), eq(1L), eq(7L), eq(3L)))
                .thenReturn(List.of(formNode(10L)));
        CubeFormDataSourceDto form = new CubeFormDataSourceDto();
        form.setColumnId(10L);
        form.setName("请假单");
        form.setDefinitionId(3L);
        form.setHasDefinition(true);
        form.setNodeType("form");
        when(cubeSystemAppClient.listFormsBySystem(eq("Bearer tok-1"), eq(1L), eq(7L), eq(3L)))
                .thenReturn(List.of(form));

        PageResult<Map<String, Object>> page = service.listForms(authedRequest(), "3");

        assertEquals(1, page.total());
        assertEquals("10", page.items().get(0).get("id"));
        assertEquals("请假单", page.items().get(0).get("name"));
        assertEquals("3", page.items().get(0).get("definitionId"));
        assertEquals(true, page.items().get(0).get("hasDefinition"));
        assertEquals("form", page.items().get(0).get("nodeType"));
    }

    @Test
    void mapsFormsFromVisibleTreeWhenDataSourcesEmpty() {
        QrStudioProperties properties = new QrStudioProperties();
        properties.getCube().setEnabled(true);
        CubeSystemService service = new CubeSystemService(cubeSystemAppClient, properties);

        stubAccessibleSystem(3L);
        CubeColumnTreeNodeDto named = formNode(10L);
        named.setName("入库单");
        named.setCode("inbound");
        when(cubeSystemAppClient.listVisibleColumnTree(eq("Bearer tok-1"), eq(1L), eq(7L), eq(3L)))
                .thenReturn(List.of(named));
        when(cubeSystemAppClient.listFormsBySystem(eq("Bearer tok-1"), eq(1L), eq(7L), eq(3L)))
                .thenReturn(List.of());

        PageResult<Map<String, Object>> page = service.listForms(authedRequest(), "3");

        assertEquals(1, page.total());
        assertEquals("10", page.items().get(0).get("id"));
        assertEquals("入库单", page.items().get(0).get("name"));
        assertEquals("inbound", page.items().get(0).get("code"));
    }

    @Test
    void listFormsReusesAccessibleAndCatalogCache() {
        QrStudioProperties properties = new QrStudioProperties();
        properties.getCube().setEnabled(true);
        CubeSystemService service = new CubeSystemService(cubeSystemAppClient, properties);

        stubAccessibleSystem(3L);
        when(cubeSystemAppClient.listVisibleColumnTree(any(), any(), any(), eq(3L)))
                .thenReturn(List.of(formNode(10L)));
        CubeFormDataSourceDto form = new CubeFormDataSourceDto();
        form.setColumnId(10L);
        form.setName("请假单");
        when(cubeSystemAppClient.listFormsBySystem(any(), any(), any(), eq(3L)))
                .thenReturn(List.of(form));

        service.listSystems(authedRequest(), null);
        PageResult<Map<String, Object>> first = service.listForms(authedRequest(), "3");
        PageResult<Map<String, Object>> second = service.listForms(authedRequest(), "3");

        assertEquals(1, first.total());
        assertEquals(1, second.total());
        verify(cubeSystemAppClient, times(1)).listAccessibleSystemApps(any(), any(), any(), isNull());
        verify(cubeSystemAppClient, times(1)).listVisibleColumnTree(any(), any(), any(), eq(3L));
        verify(cubeSystemAppClient, times(1)).listFormsBySystem(any(), any(), any(), eq(3L));
    }

    @Test
    void disabledFormsReturnsEmpty() {
        QrStudioProperties properties = new QrStudioProperties();
        properties.getCube().setEnabled(false);
        CubeSystemService service = new CubeSystemService(cubeSystemAppClient, properties);

        PageResult<Map<String, Object>> page = service.listForms(new MockHttpServletRequest(), "3");

        assertEquals(0, page.total());
        assertTrue(page.items().isEmpty());
    }

    @Test
    void mapsDisplayFieldsForFrontend() {
        QrStudioProperties properties = new QrStudioProperties();
        properties.getCube().setEnabled(true);
        CubeSystemService service = new CubeSystemService(cubeSystemAppClient, properties);

        stubAccessibleSystem(3L);
        when(cubeSystemAppClient.listVisibleColumnTree(any(), any(), any(), eq(3L)))
                .thenReturn(List.of(formNode(10L)));
        when(cubeSystemAppClient.listFormsBySystem(any(), any(), any(), eq(3L)))
                .thenReturn(List.of());
        CubeDisplayFieldDto selectable = new CubeDisplayFieldDto();
        selectable.setFieldId("field_1");
        selectable.setCode("record_field_1");
        selectable.setLabel("客户编码");
        selectable.setType("input_text");
        selectable.setSelectable(true);
        CubeDisplayFieldDto container = new CubeDisplayFieldDto();
        container.setFieldId("field_subform_1");
        container.setLabel("明细");
        container.setType("subform");
        container.setSelectable(false);
        when(cubeSystemAppClient.listDisplayFields(
                        eq("Bearer tok-1"), eq(1L), eq(7L), eq(3L), eq(10L), isNull()))
                .thenReturn(List.of(selectable, container));

        PageResult<Map<String, Object>> page = service.listFields(authedRequest(), "10", "3");

        assertEquals(2, page.total());
        assertEquals("field_1", page.items().get(0).get("id"));
        assertEquals("record_field_1", page.items().get(0).get("code"));
        assertEquals("客户编码", page.items().get(0).get("name"));
        assertEquals("input_text", page.items().get(0).get("controlType"));
        assertEquals(true, page.items().get(0).get("qrSupported"));
        assertEquals("enabled", page.items().get(0).get("status"));
        assertEquals(false, page.items().get(1).get("qrSupported"));
        assertEquals("disabled", page.items().get(1).get("status"));
        verify(cubeSystemAppClient)
                .listDisplayFields("Bearer tok-1", 1L, 7L, 3L, 10L, null);
    }

    @Test
    void listFieldsForFlowFormUsesDefinitionId() {
        QrStudioProperties properties = new QrStudioProperties();
        properties.getCube().setEnabled(true);
        CubeSystemService service = new CubeSystemService(cubeSystemAppClient, properties);

        stubAccessibleSystem(3L);
        CubeColumnTreeNodeDto flowNode = formNode(20L);
        flowNode.setNodeType("flow_form");
        flowNode.setName("请假审批");
        when(cubeSystemAppClient.listVisibleColumnTree(any(), any(), any(), eq(3L)))
                .thenReturn(List.of(flowNode));
        CubeFormDataSourceDto flowForm = new CubeFormDataSourceDto();
        flowForm.setColumnId(20L);
        flowForm.setName("请假审批");
        flowForm.setNodeType("flow_form");
        flowForm.setDefinitionId(88L);
        flowForm.setHasDefinition(true);
        when(cubeSystemAppClient.listFormsBySystem(any(), any(), any(), eq(3L)))
                .thenReturn(List.of(flowForm));
        CubeDisplayFieldDto field = new CubeDisplayFieldDto();
        field.setFieldId("f1");
        field.setLabel("申请人");
        field.setType("input_text");
        field.setSelectable(true);
        when(cubeSystemAppClient.listDisplayFields(
                        eq("Bearer tok-1"), eq(1L), eq(7L), eq(3L), eq(20L), eq(88L)))
                .thenReturn(List.of(field));

        PageResult<Map<String, Object>> forms = service.listForms(authedRequest(), "3");
        assertEquals("flow_form", forms.items().get(0).get("nodeType"));
        assertEquals("88", forms.items().get(0).get("definitionId"));
        assertEquals(true, forms.items().get(0).get("hasDefinition"));

        PageResult<Map<String, Object>> fields =
                service.listFields(authedRequest(), "20", "3", "88");
        assertEquals(1, fields.total());
        assertEquals("申请人", fields.items().get(0).get("name"));
        verify(cubeSystemAppClient)
                .listDisplayFields("Bearer tok-1", 1L, 7L, 3L, 20L, 88L);
    }

    @Test
    void listFieldsWithoutDefinitionKeepsSystemAndColumnMode() {
        QrStudioProperties properties = new QrStudioProperties();
        properties.getCube().setEnabled(true);
        CubeSystemService service = new CubeSystemService(cubeSystemAppClient, properties);

        stubAccessibleSystem(3L);
        when(cubeSystemAppClient.listVisibleColumnTree(any(), any(), any(), eq(3L)))
                .thenReturn(List.of(formNode(10L)));
        CubeFormDataSourceDto form = new CubeFormDataSourceDto();
        form.setColumnId(10L);
        form.setName("普通表单");
        form.setNodeType("form");
        form.setDefinitionId(12L);
        form.setHasDefinition(true);
        when(cubeSystemAppClient.listFormsBySystem(any(), any(), any(), eq(3L)))
                .thenReturn(List.of(form));
        when(cubeSystemAppClient.listDisplayFields(
                        eq("Bearer tok-1"), eq(1L), eq(7L), eq(3L), eq(10L), eq(12L)))
                .thenReturn(List.of());

        // 未显式传 definitionId 时，后端会从目录回填 definitionId（普通/流程表单统一优先）。
        PageResult<Map<String, Object>> page = service.listFields(authedRequest(), "10", "3");
        assertEquals(0, page.total());
        verify(cubeSystemAppClient)
                .listDisplayFields("Bearer tok-1", 1L, 7L, 3L, 10L, 12L);
    }

    @Test
    void mapsRecordsUsingMongoInstanceIdAndRootValues() {
        QrStudioProperties properties = new QrStudioProperties();
        properties.getCube().setEnabled(true);
        CubeSystemService service = new CubeSystemService(cubeSystemAppClient, properties);

        stubAccessibleSystem(3L);
        when(cubeSystemAppClient.listVisibleColumnTree(any(), any(), any(), eq(3L)))
                .thenReturn(List.of(formNode(10L)));
        stubCanRead(3L, 10L, true);
        CubeFormDataSourceDto form = new CubeFormDataSourceDto();
        form.setColumnId(10L);
        form.setDefinitionId(12L);
        when(cubeSystemAppClient.listFormsBySystem(eq("Bearer tok-1"), eq(1L), eq(7L), eq(3L)))
                .thenReturn(List.of(form));

        CubeFormInstanceDto instance = new CubeFormInstanceDto();
        instance.setMongoInstanceId("6620b1c21d4b8b7a3f6d0c77");
        instance.setRootValues(Map.of("plan_no", "SCJH-001", "plan issuer", "Edward"));
        CubeFormInstancesResponse response = new CubeFormInstancesResponse();
        response.setItems(List.of(instance));
        response.getPagination().setTotal(42);
        when(cubeSystemAppClient.listFormInstances(
                        eq("Bearer tok-1"), eq(1L), eq(7L), eq(12L), eq(3L), eq(10L), eq(1), eq(20)))
                .thenReturn(response);

        PageResult<Map<String, Object>> page = service.listRecords(
                authedRequest(),
                "10",
                Map.of("systemId", "3", "definitionId", "12", "page", 1, "pageSize", 20));

        assertEquals(42, page.total());
        assertEquals("6620b1c21d4b8b7a3f6d0c77", page.items().get(0).get("id"));
        assertEquals("SCJH-001", page.items().get(0).get("plan_no"));
        assertEquals("Edward", page.items().get(0).get("plan issuer"));
    }

    @Test
    void filtersRecordsByKeywordLocally() {
        QrStudioProperties properties = new QrStudioProperties();
        properties.getCube().setEnabled(true);
        CubeSystemService service = new CubeSystemService(cubeSystemAppClient, properties);

        stubAccessibleSystem(3L);
        when(cubeSystemAppClient.listVisibleColumnTree(any(), any(), any(), eq(3L)))
                .thenReturn(List.of(formNode(10L)));
        stubCanRead(3L, 10L, true);
        CubeFormDataSourceDto form = new CubeFormDataSourceDto();
        form.setColumnId(10L);
        form.setDefinitionId(12L);
        when(cubeSystemAppClient.listFormsBySystem(any(), any(), any(), eq(3L))).thenReturn(List.of(form));

        CubeFormInstanceDto a = new CubeFormInstanceDto();
        a.setMongoInstanceId("id-a");
        a.setRootValues(Map.of("name", "喷淋泵"));
        CubeFormInstanceDto b = new CubeFormInstanceDto();
        b.setMongoInstanceId("id-b");
        b.setRootValues(Map.of("name", "空压机"));
        when(cubeSystemAppClient.listFormInstancesAll(any(), any(), any(), eq(12L), eq(3L), eq(10L), eq(50)))
                .thenReturn(new FormInstanceBatch(List.of(a, b), 2, true));

        PageResult<Map<String, Object>> page = service.listRecords(
                authedRequest(),
                "10",
                Map.of("systemId", "3", "keyword", "空压"));

        assertEquals(1, page.total());
        assertEquals("id-b", page.items().get(0).get("id"));
    }

    @Test
    void filtersRecordsBySelectedDisplayFieldOnly() {
        Map<String, Object> record = Map.of("name", "设备A", "department", "生产一部");

        assertTrue(CubeSystemService.matchesKeyword(record, "生产", "department"));
        assertFalse(CubeSystemService.matchesKeyword(record, "设备", "department"));
    }

    @Test
    void stringifyValuePrefersReadableAssociationLabels() {
        Object simple = CubeSystemService.stringifyValue(Map.of(
                "mongoInstanceId", "abc",
                "indexId", 12,
                "definitionId", 94,
                "displaySnapshot", "产品属性-样例3"));
        assertTrue(simple instanceof Map<?, ?>);
        Map<?, ?> simpleView = (Map<?, ?>) simple;
        assertEquals("assoc", simpleView.get("__type"));
        assertEquals("产品属性-样例3", simpleView.get("title"));

        Object snapshot = CubeSystemService.stringifyValue(Map.of(
                "mongoInstanceId", "abc",
                "indexId", 12,
                "displaySnapshot", Map.of(
                        "产品属性", "产品属性-样例3",
                        "产品类型", "产品类型-样例3")));
        Map<?, ?> snapshotView = (Map<?, ?>) snapshot;
        assertEquals("assoc", snapshotView.get("__type"));
        String title = String.valueOf(snapshotView.get("title"));
        assertTrue(title.contains("产品属性-样例3"));
        assertTrue(title.contains("产品类型-样例3"));
        assertEquals(2, ((List<?>) snapshotView.get("entries")).size());

        Object named = CubeSystemService.stringifyValue(Map.of(
                "mongoInstanceId", "abc",
                "indexId", 12,
                "name", "成品仓"));
        assertEquals("成品仓", ((Map<?, ?>) named).get("title"));

        Object fallback = CubeSystemService.stringifyValue(Map.of(
                "mongoInstanceId", "abc",
                "indexId", 12,
                "definitionId", 94));
        assertEquals("关联数据 #12", ((Map<?, ?>) fallback).get("title"));

        assertEquals("甲、乙", CubeSystemService.stringifyValue(List.of(
                Map.of("label", "甲"),
                Map.of("name", "乙"))));
    }

    @Test
    void returnsHistoricalRecordsAcrossDefinitionVersions() {
        QrStudioProperties properties = new QrStudioProperties();
        properties.getCube().setEnabled(true);
        CubeSystemService service = new CubeSystemService(cubeSystemAppClient, properties);

        stubAccessibleSystem(15L);
        when(cubeSystemAppClient.listVisibleColumnTree(any(), any(), any(), eq(15L)))
                .thenReturn(List.of(formNode(12L)));
        stubCanRead(15L, 12L, true);
        CubeFormDataSourceDto form = new CubeFormDataSourceDto();
        form.setColumnId(12L);
        form.setDefinitionId(336L);
        when(cubeSystemAppClient.listFormsBySystem(any(), any(), any(), eq(15L))).thenReturn(List.of(form));

        CubeFormInstanceDto from204 = new CubeFormInstanceDto();
        from204.setMongoInstanceId("id-204");
        from204.setDefinitionId(204L);
        from204.setRootValues(Map.of("name", "历史定义204"));
        CubeFormInstanceDto from188 = new CubeFormInstanceDto();
        from188.setMongoInstanceId("id-188");
        from188.setDefinitionId(188L);
        from188.setRootValues(Map.of("name", "历史定义188"));
        CubeFormInstanceDto current = new CubeFormInstanceDto();
        current.setMongoInstanceId("id-336");
        current.setDefinitionId(336L);
        current.setRootValues(Map.of("name", "当前定义336"));
        CubeFormInstancesResponse response = new CubeFormInstancesResponse();
        response.setItems(List.of(from204, from188, current));
        response.getPagination().setTotal(11);
        when(cubeSystemAppClient.listFormInstances(any(), any(), any(), eq(336L), eq(15L), eq(12L), eq(1), eq(20)))
                .thenReturn(response);
        when(cubeSystemAppClient.listFormInstancesAll(any(), any(), any(), eq(336L), eq(15L), eq(12L), eq(50)))
                .thenReturn(new FormInstanceBatch(List.of(from204, from188, current), 11, true));

        PageResult<Map<String, Object>> page = service.listRecords(
                authedRequest(),
                "12",
                Map.of("systemId", "15", "page", 1, "pageSize", 20));

        assertEquals(11, page.total());
        assertEquals(3, page.items().size());
        assertEquals("id-204", page.items().get(0).get("id"));
        assertEquals("id-188", page.items().get(1).get("id"));
        assertEquals("id-336", page.items().get(2).get("id"));

        PageResult<Map<String, Object>> keywordPage = service.listRecords(
                authedRequest(),
                "12",
                Map.of("systemId", "15", "keyword", "历史定义188"));

        assertEquals(1, keywordPage.total());
        assertEquals("id-188", keywordPage.items().get(0).get("id"));
    }

    @Test
    void rejectsMismatchedDefinitionId() {
        QrStudioProperties properties = new QrStudioProperties();
        properties.getCube().setEnabled(true);
        CubeSystemService service = new CubeSystemService(cubeSystemAppClient, properties);

        stubAccessibleSystem(3L);
        when(cubeSystemAppClient.listVisibleColumnTree(any(), any(), any(), eq(3L)))
                .thenReturn(List.of(formNode(10L)));
        stubCanRead(3L, 10L, true);
        CubeFormDataSourceDto form = new CubeFormDataSourceDto();
        form.setColumnId(10L);
        form.setDefinitionId(12L);
        when(cubeSystemAppClient.listFormsBySystem(any(), any(), any(), eq(3L))).thenReturn(List.of(form));

        ApiException ex = assertThrows(
                ApiException.class,
                () -> service.listRecords(authedRequest(), "10", Map.of("systemId", "3", "definitionId", "99")));
        assertEquals("DEFINITION_MISMATCH", ex.getCode());
    }

    @Test
    void rejectsWhenCannotRead() {
        QrStudioProperties properties = new QrStudioProperties();
        properties.getCube().setEnabled(true);
        CubeSystemService service = new CubeSystemService(cubeSystemAppClient, properties);

        stubAccessibleSystem(3L);
        when(cubeSystemAppClient.listVisibleColumnTree(any(), any(), any(), eq(3L)))
                .thenReturn(List.of(formNode(10L)));
        stubCanRead(3L, 10L, false);

        ApiException ex = assertThrows(
                ApiException.class,
                () -> service.listRecords(authedRequest(), "10", Map.of("systemId", "3", "definitionId", "12")));
        assertEquals("NO_DATA_READ_PERMISSION", ex.getCode());
    }

    @Test
    void deletedFormReportsNotFoundNotPermissionDenied() {
        QrStudioProperties properties = new QrStudioProperties();
        properties.getCube().setEnabled(true);
        CubeSystemService service = new CubeSystemService(cubeSystemAppClient, properties);

        stubAccessibleSystem(3L);
        when(cubeSystemAppClient.listVisibleColumnTree(any(), any(), any(), eq(3L)))
                .thenReturn(List.of()); // 删除后可见树为空
        when(cubeSystemAppClient.listFormsBySystem(any(), any(), any(), eq(3L)))
                .thenReturn(List.of()); // 系统表单目录也没有

        ApiException ex = assertThrows(
                ApiException.class,
                () -> service.assertConfigDataReadAccess(authedRequest(), "3", "10"));
        assertEquals("FORM_NOT_FOUND", ex.getCode());
        assertEquals("关联表单已删除", ex.getMessage());
    }

    @Test
    void deletedSystemReportsNotFoundNotPermissionDenied() {
        QrStudioProperties properties = new QrStudioProperties();
        properties.getCube().setEnabled(true);
        CubeSystemService service = new CubeSystemService(cubeSystemAppClient, properties);

        when(cubeSystemAppClient.listAccessibleSystemApps(any(), any(), any(), isNull()))
                .thenReturn(List.of());
        when(cubeSystemAppClient.listSystemApps(any(), any(), isNull()))
                .thenReturn(List.of());

        ApiException ex = assertThrows(
                ApiException.class,
                () -> service.assertSystemAccessible("Bearer tok-1", 1L, 7L, 3L));
        assertEquals("SYSTEM_NOT_FOUND", ex.getCode());
        assertEquals("系统不存在", ex.getMessage());
    }

    @Test
    void existingButInaccessibleSystemStillReportsPermissionDenied() {
        QrStudioProperties properties = new QrStudioProperties();
        properties.getCube().setEnabled(true);
        CubeSystemService service = new CubeSystemService(cubeSystemAppClient, properties);

        CubeSystemAppDto existing = new CubeSystemAppDto();
        existing.setId(3L);
        when(cubeSystemAppClient.listAccessibleSystemApps(any(), any(), any(), isNull()))
                .thenReturn(List.of());
        when(cubeSystemAppClient.listSystemApps(any(), any(), isNull()))
                .thenReturn(List.of(existing));

        ApiException ex = assertThrows(
                ApiException.class,
                () -> service.assertSystemAccessible("Bearer tok-1", 1L, 7L, 3L));
        assertEquals("SYSTEM_NOT_ACCESSIBLE", ex.getCode());
        assertEquals("当前账号无权访问该系统", ex.getMessage());
    }

    @Test
    void existingButInvisibleFormReportsPermissionDenied() {
        QrStudioProperties properties = new QrStudioProperties();
        properties.getCube().setEnabled(true);
        CubeSystemService service = new CubeSystemService(cubeSystemAppClient, properties);

        stubAccessibleSystem(3L);
        when(cubeSystemAppClient.listVisibleColumnTree(any(), any(), any(), eq(3L)))
                .thenReturn(List.of()); // 当前用户可见树没有
        CubeFormDataSourceDto form = new CubeFormDataSourceDto();
        form.setColumnId(10L);
        form.setDefinitionId(12L);
        when(cubeSystemAppClient.listFormsBySystem(any(), any(), any(), eq(3L)))
                .thenReturn(List.of(form)); // 系统目录仍有该表单

        ApiException ex = assertThrows(
                ApiException.class,
                () -> service.assertConfigDataReadAccess(authedRequest(), "3", "10"));
        assertEquals("FORM_NOT_VISIBLE", ex.getCode());
        assertEquals("当前账号无权访问该表单", ex.getMessage());
    }

    @Test
    void resolvesDefinitionIdFromSystemAndColumn() {
        QrStudioProperties properties = new QrStudioProperties();
        properties.getCube().setEnabled(true);
        CubeSystemService service = new CubeSystemService(cubeSystemAppClient, properties);

        stubAccessibleSystem(3L);
        when(cubeSystemAppClient.listVisibleColumnTree(any(), any(), any(), eq(3L)))
                .thenReturn(List.of(formNode(10L)));
        stubCanRead(3L, 10L, true);
        CubeFormDataSourceDto form = new CubeFormDataSourceDto();
        form.setColumnId(10L);
        form.setDefinitionId(12L);
        when(cubeSystemAppClient.listFormsBySystem(eq("Bearer tok-1"), eq(1L), eq(7L), eq(3L)))
                .thenReturn(List.of(form));
        CubeFormInstancesResponse response = new CubeFormInstancesResponse();
        response.getPagination().setTotal(0);
        when(cubeSystemAppClient.listFormInstances(
                        eq("Bearer tok-1"), eq(1L), eq(7L), eq(12L), eq(3L), eq(10L), eq(1), eq(20)))
                .thenReturn(response);

        PageResult<Map<String, Object>> page = service.listRecords(
                authedRequest(),
                "10",
                Map.of("systemId", "3"));

        assertEquals(0, page.total());
        verify(cubeSystemAppClient)
                .listFormInstances("Bearer tok-1", 1L, 7L, 12L, 3L, 10L, 1, 20);
    }

    @Test
    void toRecordFrontItemPrefersChineseDisplaySnapshotFields() {
        CubeFormInstanceDto instance = new CubeFormInstanceDto();
        instance.setMongoInstanceId("rec-cn");
        Map<String, Object> snapshot = new LinkedHashMap<>();
        snapshot.put("供应商编号", "00001");
        snapshot.put("供应商名称", "精工五金供应有限公司");
        Map<String, Object> selection = new LinkedHashMap<>();
        selection.put("mongoInstanceId", "sel-99");
        selection.put("indexId", 3);
        selection.put("definitionId", 88);
        selection.put("displaySnapshot", snapshot);
        instance.setRootValues(Map.of("supplier", selection));

        Map<String, Object> item = CubeSystemService.toRecordFrontItem(instance);
        assertTrue(item.get("supplier") instanceof Map<?, ?>);
        @SuppressWarnings("unchecked")
        Map<String, Object> supplier = (Map<String, Object>) item.get("supplier");
        assertEquals("assoc", supplier.get("__type"));
        assertEquals("00001", supplier.get("title"));
        assertEquals(2, ((List<?>) supplier.get("entries")).size());
    }

    @Test
    void toRecordFrontItemPrefersDisplaySnapshotOverInternalIds() {
        CubeFormInstanceDto instance = new CubeFormInstanceDto();
        instance.setMongoInstanceId("rec-1");
        Map<String, Object> snapshot = new LinkedHashMap<>();
        snapshot.put("path", "00001");
        snapshot.put("name", "供应商甲");
        Map<String, Object> selection = new LinkedHashMap<>();
        selection.put("mongoInstanceId", "sel-99");
        selection.put("indexId", 12);
        selection.put("definitionId", 88);
        selection.put("displaySnapshot", snapshot);
        instance.setRootValues(Map.of(
                "supplier", selection,
                "amount", 128,
                "remark", "普通文本"));

        Map<String, Object> item = CubeSystemService.toRecordFrontItem(instance);

        assertEquals("rec-1", item.get("id"));
        assertTrue(item.get("supplier") instanceof Map<?, ?>);
        @SuppressWarnings("unchecked")
        Map<String, Object> supplier = (Map<String, Object>) item.get("supplier");
        assertEquals("assoc", supplier.get("__type"));
        assertEquals("供应商甲", supplier.get("title"));
        assertEquals(128, item.get("amount"));
        assertEquals("普通文本", item.get("remark"));
    }

    @Test
    void toRecordFrontItemUsesLabelFromSnakeCaseDisplaySnapshot() {
        CubeFormInstanceDto instance = new CubeFormInstanceDto();
        instance.setMongoInstanceId("rec-2");
        instance.setRootValues(Map.of(
                "ref",
                Map.of(
                        "mongo_instance_id", "x",
                        "display_snapshot", Map.of("label", "展示标签"))));

        Map<String, Object> item = CubeSystemService.toRecordFrontItem(instance);

        assertTrue(item.get("ref") instanceof Map<?, ?>);
        @SuppressWarnings("unchecked")
        Map<String, Object> ref = (Map<String, Object>) item.get("ref");
        assertEquals("assoc", ref.get("__type"));
        assertEquals("展示标签", ref.get("title"));
    }

    @Test
    void toRecordFrontItemHidesSelectionMetadataWithoutDisplayValue() {
        CubeFormInstanceDto instance = new CubeFormInstanceDto();
        instance.setMongoInstanceId("rec-3");
        instance.setRootValues(Map.of(
                "ref",
                Map.of(
                        "mongoInstanceId", "sel-1",
                        "definitionId", 9,
                        "indexId", 1)));

        Map<String, Object> item = CubeSystemService.toRecordFrontItem(instance);

        assertTrue(item.get("ref") instanceof Map<?, ?>);
        @SuppressWarnings("unchecked")
        Map<String, Object> ref = (Map<String, Object>) item.get("ref");
        assertEquals("assoc", ref.get("__type"));
        assertEquals("关联数据 #1", ref.get("title"));
        assertTrue(((List<?>) ref.get("entries")).isEmpty());
    }

    private void stubAccessibleSystem(long systemId) {
        CubeSystemAppDto app = new CubeSystemAppDto();
        app.setId(systemId);
        when(cubeSystemAppClient.listAccessibleSystemApps(any(), any(), any(), isNull()))
                .thenReturn(List.of(app));
    }

    private void stubCanRead(long systemId, long columnId, boolean canRead) {
        CubePublishAccessDto access = new CubePublishAccessDto();
        access.setCanRead(canRead);
        access.setDataScope("all");
        when(cubeSystemAppClient.fetchPublishEffectiveAccess(any(), any(), any(), eq(systemId), eq(columnId)))
                .thenReturn(access);
    }

    private static CubeColumnTreeNodeDto formNode(long id) {
        CubeColumnTreeNodeDto node = new CubeColumnTreeNodeDto();
        node.setId(id);
        node.setNodeType("form");
        node.setStatus("enabled");
        return node;
    }

    private static MockHttpServletRequest authedRequest() {
        MockHttpServletRequest request = new MockHttpServletRequest();
        request.addHeader("Authorization", "Bearer tok-1");
        request.addHeader("X-Company-Id", "1");
        request.addHeader("X-User-Id", "7");
        return request;
    }
}
