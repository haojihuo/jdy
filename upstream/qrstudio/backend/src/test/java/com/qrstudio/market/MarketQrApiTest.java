package com.qrstudio.market;

import static org.junit.jupiter.api.Assertions.assertEquals;
import static org.junit.jupiter.api.Assertions.assertFalse;
import static org.junit.jupiter.api.Assertions.assertNotEquals;
import static org.junit.jupiter.api.Assertions.assertTrue;
import static org.mockito.ArgumentMatchers.any;
import static org.mockito.Mockito.mock;
import static org.mockito.Mockito.when;
import static org.springframework.test.web.servlet.request.MockMvcRequestBuilders.get;
import static org.springframework.test.web.servlet.request.MockMvcRequestBuilders.post;

import com.fasterxml.jackson.databind.JsonNode;
import com.fasterxml.jackson.databind.ObjectMapper;
import com.qrstudio.auth.AuthTokenFilter;
import com.qrstudio.auth.service.AuthService;
import com.qrstudio.common.ApiException;
import com.qrstudio.config.QrStudioProperties;
import com.qrstudio.qrconfig.entity.QrConfig;
import com.qrstudio.tenant.context.TenantContext;
import com.qrstudio.tenant.context.TenantContextFilter;
import com.qrstudio.tenant.provision.TenantDatabaseProvisionService;
import java.util.ArrayList;
import java.util.List;
import java.util.Map;
import org.junit.jupiter.api.AfterEach;
import org.junit.jupiter.api.BeforeEach;
import org.junit.jupiter.api.Test;
import org.springframework.http.HttpStatus;
import org.springframework.http.MediaType;
import org.springframework.mock.web.MockHttpServletResponse;
import org.springframework.test.web.servlet.MockMvc;
import org.springframework.test.web.servlet.request.MockHttpServletRequestBuilder;
import org.springframework.test.web.servlet.setup.MockMvcBuilders;

/**
 * jdy2-market: MG —— 市场内部口端到端（过滤器链 = 市场口令 → 上游 AuthTokenFilter → 上游 TenantContextFilter → 控制器）。
 * 覆盖：口令 403、企业头 422、市场口令不能进管理端接口、跨企业、幂等、默认停用、停用→还原精确、删除幂等、导出不带企业 / 用户信息。
 */
class MarketQrApiTest {

    private static final String TOKEN = "api-test-market-token";
    private static final long A = 11L;
    private static final long B = 22L;

    private final ObjectMapper json = new ObjectMapper();
    private InMemoryMarketQrStore store;
    private MockMvc mvc;

    @BeforeEach
    void setUp() {
        store = new InMemoryMarketQrStore();
        AuthService authService = mock(AuthService.class);
        // 管理端鉴权：没有津点云 Bearer 一律 401（模拟上游真实行为）
        when(authService.authenticate(any())).thenThrow(
                new ApiException(HttpStatus.UNAUTHORIZED, "MISSING_HOST_TOKEN", "缺 Token"));
        QrStudioProperties props = new QrStudioProperties();
        props.getAuth().setEnabled(true);
        TenantDatabaseProvisionService provision = mock(TenantDatabaseProvisionService.class);
        MarketQrController controller = new MarketQrController(new MarketQrService(store), provision);
        mvc = MockMvcBuilders.standaloneSetup(controller)
                .setControllerAdvice(new MarketExceptionAdvice())
                .addFilters(
                        new MarketInternalTokenFilter(TOKEN, json),
                        new AuthTokenFilter(authService, props, json),
                        new TenantContextFilter(json))
                .build();
    }

    @AfterEach
    void tearDown() {
        TenantContext.clear();
    }

    // ------------------------------------------------------------ helpers

    private MockHttpServletResponse call(MockHttpServletRequestBuilder builder, long company, String token) throws Exception {
        if (token != null) {
            builder.header(MarketInternalTokenFilter.TOKEN_HEADER, token);
        }
        if (company > 0) {
            builder.header(MarketInternalTokenFilter.COMPANY_HEADER, String.valueOf(company));
        }
        builder.header(MarketInternalTokenFilter.SERVICE_HEADER, "installer-service");
        return mvc.perform(builder).andReturn().getResponse();
    }

    private JsonNode ok(MockHttpServletResponse resp) throws Exception {
        JsonNode body = json.readTree(resp.getContentAsString(java.nio.charset.StandardCharsets.UTF_8));
        assertEquals(200, resp.getStatus(), resp.getContentAsString());
        assertEquals("OK", body.get("code").asText());
        return body.get("data");
    }

    private JsonNode postJson(String path, long company, Object body) throws Exception {
        return ok(call(post(path).contentType(MediaType.APPLICATION_JSON).content(json.writeValueAsString(body)),
                company, TOKEN));
    }

    private static Map<String, Object> entry(String key, String system) {
        return Map.of("key", key, "name", "入口 " + key, "generationMode", "entry", "purpose", "system_entry",
                "sourceSystemId", system, "sourceSystemName", "隐患系统", "expiryPolicy", "permanent");
    }

    private static Map<String, Object> field(String key, String system) {
        Map<String, Object> m = new java.util.LinkedHashMap<>(Map.of("key", key, "name", "字段码 " + key,
                "generationMode", "field", "purpose", "view", "sourceSystemId", system, "sourceColumnId", "col-1",
                "sourceFieldId", "f_code", "sourceFieldName", "编号", "expiryPolicy", "days", "validDays", 90));
        m.put("displayFields", List.of(
                        Map.of("itemType", "field_name", "sourceFieldId", "f_name", "sourceFieldName", "名称", "sortOrder", 1),
                        Map.of("itemType", "custom", "sourceFieldId", "f_level", "sourceFieldName", "等级",
                                "displayLabel", "隐患等级", "sortOrder", 0)));
        return m;
    }

    private JsonNode importInto(long company, String idem, boolean enable, List<Map<String, Object>> items) throws Exception {
        Map<String, Object> body = new java.util.LinkedHashMap<>();
        if (idem != null) {
            body.put("idempotency_key", idem);
        }
        body.put("enable", enable);
        body.put("items", items);
        return postJson("/internal/market/qr-configs/import", company, body);
    }

    private QrConfig stored(long company, long id) {
        return store.tenant(company).configs.get(id);
    }

    // ------------------------------------------------------------ 鉴权

    @Test
    void tokenAndCompanyHeaderAreEnforced() throws Exception {
        assertEquals(403, call(get("/internal/market/ping"), A, null).getStatus());
        assertEquals(403, call(get("/internal/market/ping"), A, "wrong").getStatus());
        MockHttpServletResponse noCompany = call(get("/internal/market/ping"), 0, TOKEN);
        assertEquals(422, noCompany.getStatus());
        assertTrue(noCompany.getContentAsString().contains("VALIDATION_FAILED"));
        MockHttpServletResponse viaNginx = call(get("/internal/market/ping").header("X-Real-IP", "8.8.8.8"), A, TOKEN);
        assertEquals(404, viaNginx.getStatus());
        // 口令对、没有 Bearer：市场前缀能过上游 AuthTokenFilter
        JsonNode data = ok(call(get("/internal/market/ping"), A, TOKEN));
        assertEquals(A, data.get("company_id").asLong());
    }

    @Test
    void serverWithoutTokenRejects() throws Exception {
        MockMvc unconfigured = MockMvcBuilders.standaloneSetup(
                        new MarketQrController(new MarketQrService(store), mock(TenantDatabaseProvisionService.class)))
                .addFilters(new MarketInternalTokenFilter("", json)).build();
        MockHttpServletResponse resp = unconfigured.perform(get("/internal/market/ping")
                        .header(MarketInternalTokenFilter.TOKEN_HEADER, "")
                        .header(MarketInternalTokenFilter.COMPANY_HEADER, "11"))
                .andReturn().getResponse();
        assertEquals(403, resp.getStatus());
        assertTrue(resp.getContentAsString().contains("MARKET_TOKEN_NOT_CONFIGURED"));
    }

    @Test
    void marketTokenDoesNotOpenManagementApi() throws Exception {
        MockHttpServletResponse resp = call(get("/api/v1/qr-configs"), A, TOKEN);
        assertEquals(401, resp.getStatus());
        assertTrue(resp.getContentAsString().contains("MISSING_HOST_TOKEN"));
    }

    // ------------------------------------------------------------ 导入 / 幂等 / 导出

    @Test
    void importDefaultsToDisabledAndIsIdempotent() throws Exception {
        JsonNode first = importInto(A, "inst-1", false, List.of(entry("qr:1", "sys-a"), field("qr:2", "sys-a")));
        long entryId = first.get("map").get("qr:1").asLong();
        long fieldId = first.get("map").get("qr:2").asLong();
        assertFalse(first.get("replayed").asBoolean());
        assertEquals("disabled", stored(A, entryId).getStatus());
        assertEquals("disabled", stored(A, fieldId).getStatus());
        assertEquals(1, store.tenant(A).entryCodes.get(entryId), "入口码导入时签一张");
        assertFalse(store.tenant(A).entryCodes.containsKey(fieldId), "字段码按记录补签，导入不签");
        assertEquals(2, store.tenant(A).displayFields.get(fieldId).size());
        assertEquals("隐患等级", store.tenant(A).displayFields.get(fieldId).get(0).getDisplayLabel(), "按 sortOrder 排");
        assertEquals("system_entry", stored(A, entryId).getPurpose());
        assertEquals("jdy2-market", store.tenant(A).logs.get(0).getOperatorId());

        JsonNode again = importInto(A, "inst-1", false, List.of(entry("qr:1", "sys-a"), field("qr:2", "sys-a")));
        assertTrue(again.get("replayed").asBoolean());
        assertEquals(first.get("map"), again.get("map"));
        assertEquals(2, store.tenant(A).configs.size(), "重复导入不新建");

        // 同一个键换了清单 → 409
        MockHttpServletResponse reused = call(post("/internal/market/qr-configs/import")
                .contentType(MediaType.APPLICATION_JSON)
                .content(json.writeValueAsString(Map.of("idempotency_key", "inst-1",
                        "items", List.of(entry("qr:1", "sys-a"), entry("qr:9", "sys-a"))))), A, TOKEN);
        assertEquals(409, reused.getStatus());
        assertTrue(reused.getContentAsString().contains("DUPLICATE"));
    }

    @Test
    void importValidation() throws Exception {
        Map<String, Object> viewSingle = new java.util.HashMap<>(entry("qr:5", "sys-a"));
        viewSingle.put("purpose", "view_single");
        viewSingle.put("sourceColumnId", "c");
        MockHttpServletResponse bad = call(post("/internal/market/qr-configs/import")
                .contentType(MediaType.APPLICATION_JSON)
                .content(json.writeValueAsString(Map.of("items", List.of(viewSingle,
                        Map.of("key", "qr:6", "name", "x", "generationMode", "entry", "purpose", "jump",
                                "sourceSystemId", "s", "expiryPolicy", "permanent", "jumpUrl", "javascript:alert(1)"))))),
                A, TOKEN);
        assertEquals(422, bad.getStatus());
        JsonNode errors = json.readTree(bad.getContentAsString()).get("data").get("errors");
        assertTrue(errors.has("items.0.purpose"));
        assertTrue(errors.has("items.1.jumpUrl"));
        assertTrue(store.tenant(A).configs.isEmpty());

        MockHttpServletResponse noBody = call(post("/internal/market/qr-configs/import")
                .contentType(MediaType.APPLICATION_JSON).content("{oops"), A, TOKEN);
        assertEquals(422, noBody.getStatus());
    }

    @Test
    void exportIsPortableAndRoundTrips() throws Exception {
        JsonNode imported = importInto(A, null, true, List.of(entry("e", "sys-a"), field("f", "sys-a"), entry("other", "sys-z")));
        long fieldId = imported.get("map").get("f").asLong();
        JsonNode exported = ok(call(get("/internal/market/qr-configs/export").param("system_id", "sys-a")
                .param("ids", "999999"), A, TOKEN));
        assertEquals(MarketQrDtos.FORMAT, exported.get("format").asText());
        assertEquals(2, exported.get("items").size());
        assertEquals(999999L, exported.get("missing").get(0).asLong());
        String text = exported.toString();
        for (String forbidden : new String[] {"createdBy", "updatedBy", "clientRequestId", "companyId", "company_id",
                "dataSourceId", "scanCount", "version", "\"id\""}) {
            assertFalse(text.contains(forbidden), "导出不应包含 " + forbidden);
        }
        JsonNode fieldItem = exported.get("items").get(1);
        assertEquals("qr:" + fieldId, fieldItem.get("key").asText());
        assertEquals("col-1", fieldItem.get("sourceColumnId").asText());
        assertEquals(2, fieldItem.get("displayFields").size());

        // 原样导入 B 企业：内容一致、默认停用
        List<Object> items = new ArrayList<>();
        exported.get("items").forEach(n -> items.add(json.convertValue(n, Map.class)));
        JsonNode inB = postJson("/internal/market/qr-configs/import", B, Map.of("idempotency_key", "b-1", "items", items));
        long newField = inB.get("map").get("qr:" + fieldId).asLong();
        assertNotEquals(fieldId, newField);
        assertEquals("disabled", stored(B, newField).getStatus());
        assertEquals("f_code", stored(B, newField).getSourceFieldId());
        assertEquals(2, store.tenant(B).displayFields.get(newField).size());
    }

    // ------------------------------------------------------------ 跨企业

    @Test
    void companyCannotSeeOrTouchAnotherCompany() throws Exception {
        long idA = importInto(A, "a", true, List.of(entry("e", "sys-a"))).get("map").get("e").asLong();

        JsonNode exportFromB = ok(call(get("/internal/market/qr-configs/export").param("ids", String.valueOf(idA))
                .param("company_id", String.valueOf(A)), B, TOKEN));
        assertEquals(0, exportFromB.get("items").size());
        assertEquals(idA, exportFromB.get("missing").get(0).asLong());

        JsonNode suspendFromB = postJson("/internal/market/qr-configs/suspend", B,
                Map.of("ids", List.of(idA), "company_id", A));
        assertEquals(0, suspendFromB.get("suspended").size());
        JsonNode deleteFromB = postJson("/internal/market/qr-configs/delete", B, Map.of("ids", List.of(idA)));
        assertEquals(idA, deleteFromB.get("missing").get(0).asLong());
        JsonNode enableFromB = postJson("/internal/market/qr-configs/enable", B, Map.of("ids", List.of(idA)));
        assertEquals("NOT_FOUND", enableFromB.get("skipped").get(0).get("reason").asText());

        assertEquals("enabled", stored(A, idA).getStatus());
        assertTrue(stored(A, idA).getDeletedAt() == null);
        // 同一个幂等键在另一个企业是独立的
        JsonNode sameKeyInB = importInto(B, "a", true, List.of(entry("e", "sys-b")));
        assertFalse(sameKeyInB.get("replayed").asBoolean());
    }

    // ------------------------------------------------------------ 停用 → 还原

    @Test
    void suspendThenResumeRestoresExactly() throws Exception {
        JsonNode m = importInto(A, "s", true, List.of(entry("on", "s"), entry("off", "s"), entry("touched", "s"))).get("map");
        long on = m.get("on").asLong();
        long off = m.get("off").asLong();
        long touched = m.get("touched").asLong();
        store.userChangesStatus(A, off, "disabled", "42");   // 企业自己原本就停用的

        JsonNode s1 = postJson("/internal/market/qr-configs/suspend", A, Map.of("ids", List.of(on, off, touched)));
        assertEquals("enabled", s1.get("suspended").get(0).get("prev_state").asText());
        assertTrue(s1.get("suspended").get(0).get("changed").asBoolean());
        assertEquals("disabled", s1.get("suspended").get(1).get("prev_state").asText());
        assertFalse(s1.get("suspended").get(1).get("changed").asBoolean());
        assertEquals("disabled", stored(A, on).getStatus());

        // installer 超时重试：第二次停用仍报原状态 enabled（不是 disabled），清单照样能还原
        JsonNode s2 = postJson("/internal/market/qr-configs/suspend", A, Map.of("ids", List.of(on)));
        assertEquals("enabled", s2.get("suspended").get(0).get("prev_state").asText());
        assertFalse(s2.get("suspended").get(0).get("changed").asBoolean());

        // 停用期间企业把 touched 手动开了又关：不是「市场停的」了，还原时不动
        store.userChangesStatus(A, touched, "enabled", "42");
        store.userChangesStatus(A, touched, "disabled", "42");

        List<Object> items = new ArrayList<>();
        s1.get("suspended").forEach(n -> items.add(Map.of("id", n.get("id").asLong(), "prev_state", n.get("prev_state").asText())));
        JsonNode r1 = postJson("/internal/market/qr-configs/resume", A, Map.of("items", items));
        assertEquals(List.of(on), json.convertValue(r1.get("resumed"), List.class).stream()
                .map(x -> ((Number) x).longValue()).toList());
        assertEquals("enabled", stored(A, on).getStatus());
        assertEquals("disabled", stored(A, off).getStatus(), "原来就停用的不能被还原打开");
        assertEquals("disabled", stored(A, touched).getStatus(), "企业停用后自己改过的不动");
        Map<Long, String> reasons = new java.util.HashMap<>();
        r1.get("skipped").forEach(n -> reasons.put(n.get("id").asLong(), n.get("reason").asText()));
        assertEquals("PREV_STATE_NOT_ENABLED", reasons.get(off));
        assertEquals("CHANGED_BY_USER", reasons.get(touched));

        // 重复还原幂等
        JsonNode r2 = postJson("/internal/market/qr-configs/resume", A, Map.of("ids", List.of(on)));
        assertEquals(0, r2.get("resumed").size());
        assertEquals("ALREADY_ENABLED", r2.get("skipped").get(0).get("reason").asText());
    }

    // ------------------------------------------------------------ 启用 / 删除

    @Test
    void enableAndDeleteAreIdempotent() throws Exception {
        long id = importInto(A, "d", false, List.of(entry("e", "s"))).get("map").get("e").asLong();
        JsonNode en = postJson("/internal/market/qr-configs/enable", A, Map.of("ids", List.of(id)));
        assertEquals(id, en.get("enabled").get(0).asLong());
        assertEquals("enabled", stored(A, id).getStatus());

        JsonNode d1 = postJson("/internal/market/qr-configs/delete", A, Map.of("ids", List.of(id)));
        assertEquals(id, d1.get("deleted").get(0).asLong());
        JsonNode d2 = postJson("/internal/market/qr-configs/delete", A, Map.of("ids", List.of(id)));
        assertEquals(id, d2.get("missing").get(0).asLong());

        // 卸载后拿同一个幂等键再装：不能回放出已删除的 id
        MockHttpServletResponse again = call(post("/internal/market/qr-configs/import")
                .contentType(MediaType.APPLICATION_JSON)
                .content(json.writeValueAsString(Map.of("idempotency_key", "d", "items", List.of(entry("e", "s"))))),
                A, TOKEN);
        assertEquals(409, again.getStatus());
        assertTrue(again.getContentAsString().contains("IDEMPOTENT_RESULT_DELETED"));

        MockHttpServletResponse empty = call(post("/internal/market/qr-configs/delete")
                .contentType(MediaType.APPLICATION_JSON).content("{\"ids\":[]}"), A, TOKEN);
        assertEquals(422, empty.getStatus());
    }
}
