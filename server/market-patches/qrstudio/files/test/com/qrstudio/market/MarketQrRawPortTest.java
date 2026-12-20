package com.qrstudio.market;

import static org.junit.jupiter.api.Assertions.assertEquals;
import static org.junit.jupiter.api.Assertions.assertFalse;
import static org.junit.jupiter.api.Assertions.assertTrue;
import static org.springframework.test.web.servlet.request.MockMvcRequestBuilders.get;
import static org.springframework.test.web.servlet.request.MockMvcRequestBuilders.post;

import com.fasterxml.jackson.databind.JsonNode;
import com.fasterxml.jackson.databind.ObjectMapper;
import com.qrstudio.qrconfig.entity.QrConfig;
import com.qrstudio.qrconfig.entity.QrConfigTargetRecord;
import com.qrstudio.tenant.context.TenantContext;
import com.qrstudio.tenant.provision.TenantDatabaseProvisionService;
import java.time.LocalDate;
import java.util.LinkedHashMap;
import java.util.List;
import java.util.Map;
import java.util.Set;
import org.junit.jupiter.api.AfterEach;
import org.junit.jupiter.api.BeforeEach;
import org.junit.jupiter.api.Test;
import org.mockito.Mockito;
import org.springframework.http.MediaType;
import org.springframework.mock.web.MockHttpServletResponse;
import org.springframework.test.web.servlet.MockMvc;
import org.springframework.test.web.servlet.request.MockHttpServletRequestBuilder;
import org.springframework.test.web.servlet.setup.MockMvcBuilders;

/**
 * jdy2-market: MG —— 原始模式对齐 kit 的 QrCodePort（packages/jdy-tenant-kit/src/Adapters/QrCode.php）：
 * listConfigs = export?raw=1 的 items；createConfig = raw-create；setEnabled = enable / disable；deleteConfig = delete。
 * 这里按 QrCode.php 的做法模拟一遍：剔除 DROP 列、去掉 enabled、换成目标企业的 system / column id 再创建。
 */
class MarketQrRawPortTest {

    private static final String TOKEN = "raw-port-token";
    private static final long A = 31L;
    private static final long B = 32L;
    /** 与 kit QrCode::DROP 保持一致。 */
    private static final Set<String> KIT_DROP = Set.of("id", "company_id", "version", "client_request_id", "status",
            "abnormal_reason", "created_by", "updated_by", "created_at", "updated_at", "deleted_at", "expires_at",
            "target_record", "target_records", "scan_count", "code_count");

    private final ObjectMapper json = new ObjectMapper();
    private InMemoryMarketQrStore store;
    private MockMvc mvc;

    @BeforeEach
    void setUp() {
        store = new InMemoryMarketQrStore();
        mvc = MockMvcBuilders.standaloneSetup(new MarketQrController(new MarketQrService(store),
                        Mockito.mock(TenantDatabaseProvisionService.class)))
                .setControllerAdvice(new MarketExceptionAdvice())
                .addFilters(new MarketInternalTokenFilter(TOKEN, json))
                .build();
    }

    @AfterEach
    void tearDown() {
        TenantContext.clear();
    }

    private MockHttpServletResponse call(MockHttpServletRequestBuilder b, long company) throws Exception {
        return mvc.perform(b.header(MarketInternalTokenFilter.TOKEN_HEADER, TOKEN)
                .header(MarketInternalTokenFilter.COMPANY_HEADER, String.valueOf(company))).andReturn().getResponse();
    }

    private JsonNode ok(MockHttpServletResponse resp) throws Exception {
        assertEquals(200, resp.getStatus(), resp.getContentAsString());
        return json.readTree(resp.getContentAsString(java.nio.charset.StandardCharsets.UTF_8)).get("data");
    }

    private MockHttpServletResponse postRaw(String path, long company, Object body) throws Exception {
        return call(post(path).contentType(MediaType.APPLICATION_JSON).content(json.writeValueAsString(body)), company);
    }

    private long rawCreate(long company, Map<String, Object> config, boolean enable) throws Exception {
        return ok(postRaw("/internal/market/qr-configs/raw-create", company,
                Map.of("config", config, "enable", enable))).get("id").asLong();
    }

    private static Map<String, Object> rawField(String system, String column) {
        Map<String, Object> m = new LinkedHashMap<>();
        m.put("name", "隐患字段码");
        m.put("generation_mode", "field");
        m.put("purpose", "view");
        m.put("source_system_id", system);
        m.put("source_system_name", "隐患系统");
        m.put("source_form_id", column);
        m.put("source_form_name", "隐患登记");
        m.put("source_field_id", "f_code");
        m.put("source_field_name", "编号");
        m.put("source_field_code", "code");
        m.put("expiry_policy", "date");
        m.put("expires_date", LocalDate.now().plusYears(1).toString());
        m.put("display_fields", List.of(
                Map.of("item_type", "custom", "display_label", "等级", "source_field_id", "f_level",
                        "source_field_name", "隐患等级", "sort_order", 0),
                Map.of("item_type", "field_name", "display_label", "名称", "source_field_id", "f_name",
                        "source_field_name", "名称", "sort_order", 1)));
        return m;
    }

    private static Map<String, Object> rawEntry(String system) {
        Map<String, Object> m = new LinkedHashMap<>();
        m.put("name", "系统入口");
        m.put("generation_mode", "entry");
        m.put("purpose", "system_entry");
        m.put("source_system_id", system);
        m.put("expiry_policy", "days");
        m.put("valid_days", 15);
        return m;
    }

    @Test
    void kitStyleRoundTripThroughRawMode() throws Exception {
        long field = rawCreate(A, rawField("101", "2001"), true);
        long entry = rawCreate(A, rawEntry("101"), false);
        rawCreate(A, rawEntry("999"), true);
        assertEquals("enabled", store.tenant(A).configs.get(field).getStatus());
        assertEquals("disabled", store.tenant(A).configs.get(entry).getStatus());

        // listConfigs(101)：原始行、真实 id、snake_case、display_fields
        JsonNode list = ok(call(get("/internal/market/qr-configs/export").param("system_id", "101").param("raw", "1"), A));
        assertEquals(MarketQrDtos.RAW_FORMAT, list.get("format").asText());
        assertEquals(2, list.get("items").size());
        JsonNode f = list.get("items").get(0);
        assertEquals(field, f.get("id").asLong());
        assertEquals("2001", f.get("source_form_id").asText());
        assertEquals("enabled", f.get("status").asText());
        assertEquals(2, f.get("display_fields").size());
        assertEquals("等级", f.get("display_fields").get(0).get("display_label").asText());
        assertTrue(f.get("expires_date").isTextual());
        for (String leak : new String[] {"created_by_name", "updated_by_name", "data_source_id", "client_request_id", "company_id"}) {
            assertFalse(f.has(leak), leak);
        }

        // kit install：去 DROP 列、去 enabled、换目标企业 id → createConfig；包里停用的再 setEnabled(false)
        for (JsonNode row : list.get("items")) {
            @SuppressWarnings("unchecked")
            Map<String, Object> d = json.convertValue(row, Map.class);
            boolean enabled = "enabled".equals(d.get("status"));
            KIT_DROP.forEach(d::remove);
            d.put("source_system_id", "501");
            if (d.get("source_form_id") != null) {
                d.put("source_form_id", "6001");
            }
            long id = rawCreate(B, d, true);
            if (!enabled) {
                JsonNode dis = ok(postRaw("/internal/market/qr-configs/disable", B, Map.of("ids", List.of(id))));
                assertEquals(id, dis.get("disabled").get(0).asLong());
            }
        }
        JsonNode inB = ok(call(get("/internal/market/qr-configs/export").param("system_id", "501").param("raw", "true"), B));
        assertEquals(2, inB.get("items").size());
        JsonNode bf = inB.get("items").get(0);
        assertEquals("6001", bf.get("source_form_id").asText());
        assertEquals(f.get("expires_date"), bf.get("expires_date"), "截止日期靠 expires_date 带过去");
        assertEquals(f.get("display_fields"), bf.get("display_fields"));
        assertEquals("enabled", bf.get("status").asText());
        assertEquals("disabled", inB.get("items").get(1).get("status").asText());
        assertEquals(15, inB.get("items").get(1).get("valid_days").asInt());

        // 按包停用的不是「被市场停掉」：license 停用 / 还原不能把它打开
        long disabledInB = inB.get("items").get(1).get("id").asLong();
        JsonNode s = ok(postRaw("/internal/market/qr-configs/suspend", B, Map.of("ids", List.of(disabledInB))));
        assertEquals("disabled", s.get("suspended").get(0).get("prev_state").asText());
        JsonNode r = ok(postRaw("/internal/market/qr-configs/resume", B, Map.of("ids", List.of(disabledInB))));
        assertEquals(0, r.get("resumed").size());
        assertEquals("disabled", store.tenant(B).configs.get(disabledInB).getStatus());

        // deleteConfig
        JsonNode del = ok(postRaw("/internal/market/qr-configs/delete", B, Map.of("ids", List.of(disabledInB))));
        assertEquals(disabledInB, del.get("deleted").get(0).asLong());
    }

    @Test
    void rawListIncludesTargetRecordsForViewSingleAndCreateRejectsIt() throws Exception {
        TenantContext.setCompanyId(A);
        QrConfig c = new QrConfig();
        c.setClientRequestId("user-1");
        c.setName("查看单条");
        c.setGenerationMode("entry");
        c.setPurpose("view_single");
        c.setSourceSystemId("101");
        c.setSourceFormId("2001");
        c.setExpiryPolicy("permanent");
        c.setStatus("enabled");
        c.setVersion(1);
        store.insertConfig(c);
        QrConfigTargetRecord t = new QrConfigTargetRecord();
        t.setConfigId(c.getId());
        t.setSourceRecordId("rec-9");
        t.setRecordLabel("某条记录");
        store.tenant(A).targetRecords.put(c.getId(), List.of(t));
        TenantContext.clear();

        JsonNode list = ok(call(get("/internal/market/qr-configs/export").param("system_id", "101").param("raw", "1"), A));
        assertEquals("rec-9", list.get("items").get(0).get("target_records").get(0).get("source_record_id").asText());

        Map<String, Object> vs = new LinkedHashMap<>(rawEntry("101"));
        vs.put("purpose", "view_single");
        vs.put("source_form_id", "2001");
        assertEquals(422, postRaw("/internal/market/qr-configs/raw-create", A, Map.of("config", vs, "enable", true)).getStatus());
    }

    @Test
    void rawCreateValidationAndIdempotency() throws Exception {
        MockHttpServletResponse noEnable = postRaw("/internal/market/qr-configs/raw-create", A, Map.of("config", rawEntry("1")));
        assertEquals(422, noEnable.getStatus());
        assertTrue(noEnable.getContentAsString().contains("enable"));
        assertEquals(422, postRaw("/internal/market/qr-configs/raw-create", A, Map.of("enable", true)).getStatus());

        Map<String, Object> body = Map.of("config", rawEntry("1"), "enable", true, "idempotency_key", "task-7:qr:5");
        JsonNode first = ok(postRaw("/internal/market/qr-configs/raw-create", A, body));
        JsonNode again = ok(postRaw("/internal/market/qr-configs/raw-create", A, body));
        assertEquals(first.get("id"), again.get("id"));
        assertTrue(again.get("replayed").asBoolean());
        assertEquals(1, store.tenant(A).configs.size());

        // 跨企业：B 企业拿 A 的 id 停用 / 删除都动不了
        long idA = first.get("id").asLong();
        JsonNode dis = ok(postRaw("/internal/market/qr-configs/disable", B, Map.of("ids", List.of(idA))));
        assertEquals("NOT_FOUND", dis.get("skipped").get(0).get("reason").asText());
        assertEquals("enabled", store.tenant(A).configs.get(idA).getStatus());
    }
}
