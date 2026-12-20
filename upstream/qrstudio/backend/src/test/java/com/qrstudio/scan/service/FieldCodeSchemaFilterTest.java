package com.qrstudio.scan.service;

import static org.junit.jupiter.api.Assertions.assertEquals;
import static org.junit.jupiter.api.Assertions.assertFalse;
import static org.junit.jupiter.api.Assertions.assertThrows;
import static org.junit.jupiter.api.Assertions.assertTrue;

import com.fasterxml.jackson.databind.ObjectMapper;
import com.fasterxml.jackson.databind.node.ObjectNode;
import com.qrstudio.common.ApiException;
import com.qrstudio.scan.service.FieldCodeSchemaFilter.DisplayChoice;
import com.qrstudio.scan.service.FieldCodeSchemaFilter.Projected;
import java.util.List;
import org.junit.jupiter.api.Test;

class FieldCodeSchemaFilterTest {

    private final ObjectMapper mapper = new ObjectMapper();

    @Test
    void customLabelKeepsValueAndFieldNameUsesCurrentLabel() throws Exception {
        ObjectNode definition = definition();
        ObjectNode instance = instance();

        Projected custom = FieldCodeSchemaFilter.project(definition.deepCopy(), instance, List.of(
                choice("field_root_name", "custom", "编号", 1)));
        assertEquals("编号", custom.definition().path("schema").path("fieldSchema").get(0).path("label").asText());
        assertEquals("field_1", custom.definition().path("schema").path("fieldSchema").get(0).path("code").asText());
        assertEquals("CP001", custom.record().path("root_values").path("field_1").asText());

        Projected named = FieldCodeSchemaFilter.project(definition.deepCopy(), instance, List.of(
                choice("field_root_name", "field_name", "旧名称", 0)));
        assertEquals("产品编号", named.definition().path("schema").path("fieldSchema").get(0).path("label").asText());
    }

    @Test
    void filtersFieldsAndKeepsSubformContainerWithoutSibling() throws Exception {
        Projected projected = FieldCodeSchemaFilter.project(definition(), instance(), List.of(
                choice("field_sf_item", "field_name", "品名", 2),
                choice("field_member", "custom", "负责人", 0)));

        String schema = projected.definition().path("schema").path("fieldSchema").toString();
        assertTrue(schema.contains("field_member"));
        assertTrue(schema.contains("field_root_subform"));
        assertTrue(schema.contains("field_sf_item"));
        assertFalse(schema.contains("field_sf_qty"));
        assertFalse(schema.contains("field_root_name"));
        assertEquals(0, projected.definition().path("schema").path("fieldSchema").get(0).path("order").asInt());
        assertEquals("负责人", labelOf(projected, "field_member"));
        assertEquals("张三", projected.record().path("root_values").path("field_member").path("name").asText());
        assertFalse(projected.record().path("root_values").has("field_1"));
        assertEquals("螺丝", projected.record().path("subform_values").path("field_root_subform").get(0).path("field_6").asText());
        assertFalse(projected.record().path("subform_values").path("field_root_subform").get(0).has("field_7"));
        assertFalse(projected.record().path("subform_values").has("field_5"));
        assertEquals(3, projected.definition().path("schema").path("fieldSchema").size());
        assertTrue(projected.record().path("subform_values").path("field_root_subform").get(0).has("_id"));
    }

    @Test
    void subformRowsUseFieldIdAndDropDeletedValues() throws Exception {
        ObjectNode definition = (ObjectNode) mapper.readTree("""
                {
                  "definition": {"id": 9},
                  "schema": {"fieldSchema": [
                    {"id":"fld_sub","code":"field_5","label":"明细","type":"subform","order":1},
                    {"id":"fld_item","parentId":"fld_sub","code":"field_6","label":"品名","type":"input_text","order":1},
                    {"id":"fld_photo","parentId":"fld_sub","code":"field_photo","label":"图片","type":"uploadfile","order":2}
                  ]}
                }
                """);
        ObjectNode instance = (ObjectNode) mapper.readTree("""
                {
                  "subform_values": {
                    "fld_sub": [{
                      "field_6": "螺丝",
                      "field_photo": {"url":"https://cdn.example/a.png","name":"a.png"},
                      "_id": "row1",
                      "deleted_private_field": "secret"
                    }]
                  }
                }
                """);
        Projected projected = FieldCodeSchemaFilter.project(definition, instance, List.of(
                choice("fld_item", "field_name", "品名", 1),
                choice("fld_photo", "custom", "附图", 0)));
        var row = projected.record().path("subform_values").path("fld_sub").get(0);
        assertEquals("螺丝", row.path("field_6").asText());
        assertEquals("https://cdn.example/a.png", row.path("field_photo").path("url").asText());
        assertEquals("row1", row.path("_id").asText());
        assertFalse(row.has("deleted_private_field"));
        assertFalse(projected.record().path("subform_values").has("field_5"));
        assertEquals("附图", labelOf(projected, "fld_photo"));
    }

    private static String labelOf(Projected projected, String id) {
        for (var field : projected.definition().path("schema").path("fieldSchema")) {
            if (id.equals(field.path("id").asText())) {
                return field.path("label").asText();
            }
        }
        return "";
    }

    @Test
    void missingFieldDoesNotReturnRemainingSchema() {
        ApiException ex = assertThrows(ApiException.class, () -> FieldCodeSchemaFilter.project(
                definition(), instance(), List.of(choice("missing", "field_name", "丢失", 0))));
        assertEquals("DISPLAY_FIELD_MISSING", ex.getCode());
    }

    @Test
    void fixedRowIsRejected() {
        ApiException ex = assertThrows(ApiException.class, () -> FieldCodeSchemaFilter.project(
                definition(), instance(), List.of(choice("field_root_name", "fixed", "说明", 0))));
        assertEquals("LEGACY_FIXED_DISPLAY_FIELD", ex.getCode());
    }

    private DisplayChoice choice(String id, String type, String label, int order) {
        return new DisplayChoice(id, type, label, "产品编号", order);
    }

    private ObjectNode definition() {
        try {
        return (ObjectNode) mapper.readTree("""
                {
                  "definition": {"id": 9, "title": "产品"},
                  "schema": {
                    "formSchema": {"title": "产品"},
                    "fieldSchema": [
                      {"id":"field_root_name","code":"field_1","label":"产品编号","type":"input_text","order":1},
                      {"id":"field_member","code":"field_member","label":"人员","type":"member","order":2,"specialSettings":{"multiple":false}},
                      {"id":"field_root_subform","code":"field_5","label":"明细子表","type":"subform","order":3},
                      {"id":"field_sf_item","parentId":"field_root_subform","code":"field_6","label":"品名","type":"input_text","order":1},
                      {"id":"field_sf_qty","parentId":"field_root_subform","code":"field_7","label":"数量","type":"number","order":2}
                    ]
                  }
                }
                """);
        } catch (Exception ex) {
            throw new IllegalStateException(ex);
        }
    }

    private ObjectNode instance() {
        try {
        return (ObjectNode) mapper.readTree("""
                {
                  "mongo_instance_id": "rec-1",
                  "definition_id": 9,
                  "root_values": {
                    "field_1": "CP001",
                    "field_member": {"id":"u1","name":"张三"}
                  },
                  "subform_values": {
                    "field_5": [{"field_6":"螺丝","field_7":2,"_id":"row1"}]
                  }
                }
                """);
        } catch (Exception ex) {
            throw new IllegalStateException(ex);
        }
    }
}
