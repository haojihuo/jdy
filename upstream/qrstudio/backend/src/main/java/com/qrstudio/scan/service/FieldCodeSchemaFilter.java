package com.qrstudio.scan.service;

import com.fasterxml.jackson.databind.JsonNode;
import com.fasterxml.jackson.databind.node.ArrayNode;
import com.fasterxml.jackson.databind.node.ObjectNode;
import com.qrstudio.common.ApiException;
import com.qrstudio.qrconfig.support.DisplayFieldNameMode;
import java.util.ArrayList;
import java.util.LinkedHashMap;
import java.util.LinkedHashSet;
import java.util.List;
import java.util.Map;
import java.util.Set;
import org.springframework.http.HttpStatus;

/**
 * 按字段码展示配置裁剪津点云表单结构和记录数据。
 * 只改返回内容：自定义名称替换标签，不改字段编码和数据值。
 */
final class FieldCodeSchemaFilter {

    /** 子表行上允许保留的标识，不放行其他未知键。 */
    private static final Set<String> ROW_IDENTITY_KEYS = Set.of("_id", "row_id", "rowId", "index_id");

    private FieldCodeSchemaFilter() {
    }

    record DisplayChoice(
            String sourceFieldId,
            String itemType,
            String displayLabel,
            String sourceFieldName,
            int sortOrder) {
    }

    record Projected(ObjectNode definition, ObjectNode record) {
    }

    static Projected project(ObjectNode definitionPayload, JsonNode instancePayload, List<DisplayChoice> choices) {
        if (choices == null || choices.isEmpty()) {
            throw error(HttpStatus.CONFLICT, "DISPLAY_CONFIG_EMPTY", "字段码未配置展示字段，无法展示");
        }
        SchemaLocation location = locateFieldSchema(definitionPayload);
        List<ObjectNode> fields = new ArrayList<>();
        for (JsonNode node : location.fields()) {
            if (node instanceof ObjectNode objectNode) {
                fields.add(objectNode);
            }
        }
        if (fields.isEmpty()) {
            throw error(HttpStatus.BAD_GATEWAY, "FORM_SCHEMA_INVALID", "津点云表单结构缺少字段");
        }
        Map<String, ObjectNode> byId = new LinkedHashMap<>();
        Map<String, ObjectNode> byCode = new LinkedHashMap<>();
        for (ObjectNode field : fields) {
            String id = text(field, "id");
            String code = text(field, "code");
            if (!id.isEmpty()) {
                byId.put(id, field);
            }
            if (!code.isEmpty()) {
                byCode.put(code, field);
            }
        }

        List<Selected> selected = new ArrayList<>();
        for (DisplayChoice choice : choices) {
            String key = choice.sourceFieldId() == null ? "" : choice.sourceFieldId().trim();
            ObjectNode field = byId.get(key);
            if (field == null) {
                field = byCode.get(key);
            }
            if (field == null) {
                throw error(HttpStatus.CONFLICT, "DISPLAY_FIELD_MISSING", "展示字段已不在表单中，无法展示");
            }
            String mode = DisplayFieldNameMode.responseMode(
                    choice.itemType(), choice.displayLabel(), choice.sourceFieldName());
            if (!DisplayFieldNameMode.FIELD_NAME.equals(mode) && !DisplayFieldNameMode.CUSTOM.equals(mode)) {
                throw error(HttpStatus.CONFLICT, "LEGACY_FIXED_DISPLAY_FIELD", "历史固定值展示项无法展示，请改为绑定表单字段");
            }
            if (DisplayFieldNameMode.CUSTOM.equals(mode) && DisplayFieldNameMode.trim(choice.displayLabel()).isEmpty()) {
                throw error(HttpStatus.CONFLICT, "MISSING_DISPLAY_LABEL", "自定义名称不能为空");
            }
            selected.add(new Selected(field, mode, choice.displayLabel(), choice.sortOrder()));
        }

        Set<ObjectNode> keep = new LinkedHashSet<>();
        for (Selected item : selected) {
            ObjectNode current = item.field();
            while (current != null && keep.add(current)) {
                current = parentOf(current, byId);
            }
        }

        ArrayNode filteredFields = definitionPayload.arrayNode();
        for (ObjectNode field : fields) {
            if (!keep.contains(field)) {
                continue;
            }
            Selected matched = selected.stream().filter(item -> item.field() == field).findFirst().orElse(null);
            if (matched != null && DisplayFieldNameMode.CUSTOM.equals(matched.mode())) {
                field.put("label", matched.displayLabel().trim());
            }
            int order = matched != null ? matched.sortOrder() : minDescendantOrder(field, selected, byId);
            field.put("order", order);
            filteredFields.add(field);
        }
        trimEmptyTabs(filteredFields);
        location.parent().set(location.property(), filteredFields);

        ObjectNode record = filterRecord(definitionPayload, instancePayload, selected, byId);
        return new Projected(definitionPayload, record);
    }

    private static ObjectNode filterRecord(
            ObjectNode definitionPayload,
            JsonNode instancePayload,
            List<Selected> selected,
            Map<String, ObjectNode> byId) {
        JsonNode source = unwrapInstance(instancePayload);
        ObjectNode record = definitionPayload.objectNode();
        copyIdentity(source, record);
        ObjectNode rootIn = objectOf(source, "root_values");
        ObjectNode subIn = objectOf(source, "subform_values");
        ObjectNode rootOut = definitionPayload.objectNode();
        ObjectNode subOut = definitionPayload.objectNode();

        Set<String> selectedKeys = new LinkedHashSet<>();
        Map<String, Set<String>> selectedChildKeysBySubform = new LinkedHashMap<>();
        Set<String> subformContainerKeys = new LinkedHashSet<>();
        for (ObjectNode field : byId.values()) {
            if (!isSubform(field)) {
                continue;
            }
            addKey(subformContainerKeys, text(field, "id"));
            addKey(subformContainerKeys, text(field, "code"));
        }
        for (Selected item : selected) {
            if (isSubform(item.field())) {
                continue;
            }
            addKey(selectedKeys, text(item.field(), "id"));
            addKey(selectedKeys, text(item.field(), "code"));
            ObjectNode parent = parentOf(item.field(), byId);
            if (!isSubform(parent)) {
                continue;
            }
            String outputKey = subformOutputKey(parent);
            if (outputKey.isEmpty()) {
                continue;
            }
            Set<String> childKeys = selectedChildKeysBySubform.computeIfAbsent(outputKey, key -> new LinkedHashSet<>());
            addKey(childKeys, text(item.field(), "id"));
            addKey(childKeys, text(item.field(), "code"));
        }
        Set<String> schemaKeys = new LinkedHashSet<>();
        for (ObjectNode field : byId.values()) {
            String key = valueKey(field);
            if (!key.isEmpty()) {
                schemaKeys.add(key);
            }
        }

        if (rootIn != null) {
            rootIn.fields().forEachRemaining(entry -> {
                if (subformContainerKeys.contains(entry.getKey())) {
                    return;
                }
                if (schemaKeys.contains(entry.getKey()) && !selectedKeys.contains(entry.getKey())) {
                    return;
                }
                if (!schemaKeys.contains(entry.getKey()) && !selectedKeys.contains(entry.getKey())) {
                    return;
                }
                rootOut.set(entry.getKey(), entry.getValue());
            });
        }
        for (Map.Entry<String, Set<String>> subform : selectedChildKeysBySubform.entrySet()) {
            ObjectNode container = byId.get(subform.getKey());
            JsonNode rows = findSubformRows(subIn, rootIn, container);
            ArrayNode filteredRows = definitionPayload.arrayNode();
            Set<String> allowed = new LinkedHashSet<>(ROW_IDENTITY_KEYS);
            allowed.addAll(subform.getValue());
            if (rows != null && rows.isArray()) {
                for (JsonNode row : rows) {
                    if (!(row instanceof ObjectNode rowObject)) {
                        continue;
                    }
                    ObjectNode copy = definitionPayload.objectNode();
                    rowObject.fields().forEachRemaining(entry -> {
                        if (!allowed.contains(entry.getKey())) {
                            return;
                        }
                        copy.set(entry.getKey(), entry.getValue());
                    });
                    filteredRows.add(copy);
                }
            }
            subOut.set(subform.getKey(), filteredRows);
        }
        record.set("root_values", rootOut);
        record.set("subform_values", subOut);
        return record;
    }

    private static void copyIdentity(JsonNode source, ObjectNode record) {
        if (source == null) {
            return;
        }
        for (String name : List.of("mongo_instance_id", "definition_id", "index_id", "status")) {
            if (source.has(name)) {
                record.set(name, source.get(name));
            }
        }
    }

    private static JsonNode unwrapInstance(JsonNode payload) {
        if (payload == null || payload.isNull()) {
            return null;
        }
        if (payload.has("instance") && payload.get("instance").isObject()) {
            return payload.get("instance");
        }
        if (payload.has("data") && payload.get("data").isObject()
                && (payload.get("data").has("root_values") || payload.get("data").has("subform_values"))) {
            return payload.get("data");
        }
        return payload;
    }

    private static ObjectNode objectOf(JsonNode source, String name) {
        if (source == null || !(source.get(name) instanceof ObjectNode objectNode)) {
            return null;
        }
        return objectNode;
    }

    private static void trimEmptyTabs(ArrayNode fields) {
        Map<String, Set<String>> usedTabs = new LinkedHashMap<>();
        for (JsonNode field : fields) {
            String parentId = parentId(field);
            String tabId = text(field, "tabId");
            if (parentId.isEmpty() || tabId.isEmpty()) {
                continue;
            }
            usedTabs.computeIfAbsent(parentId, key -> new LinkedHashSet<>()).add(tabId);
        }
        for (JsonNode field : fields) {
            if (!(field instanceof ObjectNode objectNode) || !usedTabs.containsKey(text(field, "id"))) {
                continue;
            }
            JsonNode settings = objectNode.get("specialSettings");
            if (!(settings instanceof ObjectNode settingsObject) || !(settingsObject.get("tabs") instanceof ArrayNode tabs)) {
                continue;
            }
            Set<String> used = usedTabs.get(text(field, "id"));
            ArrayNode kept = objectNode.arrayNode();
            for (JsonNode tab : tabs) {
                if (used.contains(text(tab, "id"))) {
                    kept.add(tab);
                }
            }
            settingsObject.set("tabs", kept);
        }
    }

    private static int minDescendantOrder(ObjectNode container, List<Selected> selected, Map<String, ObjectNode> byId) {
        int min = Integer.MAX_VALUE;
        String containerId = text(container, "id");
        for (Selected item : selected) {
            ObjectNode current = item.field();
            while (current != null) {
                if (containerId.equals(text(current, "id"))) {
                    min = Math.min(min, item.sortOrder());
                    break;
                }
                current = parentOf(current, byId);
            }
        }
        return min == Integer.MAX_VALUE ? 0 : min;
    }

    private static ObjectNode parentOf(ObjectNode field, Map<String, ObjectNode> byId) {
        if (field == null) {
            return null;
        }
        String parentId = parentId(field);
        return parentId.isEmpty() ? null : byId.get(parentId);
    }

    private static boolean isSubform(ObjectNode field) {
        String type = text(field, "type").toLowerCase();
        return "subform".equals(type) || "sub-form".equals(type);
    }

    /** 津点云按子表字段 ID 存放行；历史数据可能写在 code 上。返回键与手机端一致，用 ID。 */
    private static String subformOutputKey(ObjectNode field) {
        String id = text(field, "id");
        return id.isEmpty() ? text(field, "code") : id;
    }

    private static JsonNode findSubformRows(ObjectNode subIn, ObjectNode rootIn, ObjectNode container) {
        if (container == null) {
            return null;
        }
        String id = text(container, "id");
        String code = text(container, "code");
        JsonNode rows = firstRows(subIn, id, code);
        if (rows == null) {
            rows = firstRows(rootIn, id, code);
        }
        return rows;
    }

    private static JsonNode firstRows(ObjectNode source, String id, String code) {
        if (source == null) {
            return null;
        }
        if (!id.isEmpty() && source.get(id) instanceof ArrayNode) {
            return source.get(id);
        }
        if (!code.isEmpty() && !code.equals(id) && source.get(code) instanceof ArrayNode) {
            return source.get(code);
        }
        return null;
    }

    private static void addKey(Set<String> keys, String key) {
        if (key != null && !key.isEmpty()) {
            keys.add(key);
        }
    }

    private static String valueKey(ObjectNode field) {
        if (field == null) {
            return "";
        }
        String code = text(field, "code");
        return code.isEmpty() ? text(field, "id") : code;
    }

    private static String parentId(JsonNode field) {
        String parentId = text(field, "parentId");
        return parentId.isEmpty() ? text(field, "parent_id") : parentId;
    }

    private static SchemaLocation locateFieldSchema(ObjectNode payload) {
        SchemaLocation found = find(payload, "schema", "fieldSchema");
        if (found != null) {
            return found;
        }
        JsonNode definition = payload.get("definition");
        if (definition instanceof ObjectNode definitionObject) {
            found = find(definitionObject, "schema", "fieldSchema");
            if (found != null) {
                return found;
            }
            if (definitionObject.get("fieldSchema") instanceof ArrayNode) {
                return new SchemaLocation(definitionObject, "fieldSchema", (ArrayNode) definitionObject.get("fieldSchema"));
            }
        }
        JsonNode data = payload.get("data");
        if (data instanceof ObjectNode dataObject) {
            if (dataObject.get("definition") instanceof ObjectNode nested) {
                found = find(nested, "schema", "fieldSchema");
                if (found != null) {
                    return found;
                }
            }
            found = find(dataObject, "schema", "fieldSchema");
            if (found != null) {
                return found;
            }
        }
        if (payload.get("fieldSchema") instanceof ArrayNode arrayNode) {
            return new SchemaLocation(payload, "fieldSchema", arrayNode);
        }
        throw error(HttpStatus.BAD_GATEWAY, "FORM_SCHEMA_INVALID", "津点云表单结构缺少字段");
    }

    private static SchemaLocation find(ObjectNode parent, String schemaName, String fieldName) {
        if (!(parent.get(schemaName) instanceof ObjectNode schema)) {
            return null;
        }
        if (schema.get(fieldName) instanceof ArrayNode arrayNode) {
            return new SchemaLocation(schema, fieldName, arrayNode);
        }
        return null;
    }

    private static String text(JsonNode node, String name) {
        if (node == null || node.get(name) == null || node.get(name).isNull()) {
            return "";
        }
        return node.get(name).asText("").trim();
    }

    private static ApiException error(HttpStatus status, String code, String message) {
        return new ApiException(status, code, message);
    }

    private record Selected(ObjectNode field, String mode, String displayLabel, int sortOrder) {
    }

    private record SchemaLocation(ObjectNode parent, String property, ArrayNode fields) {
    }
}
