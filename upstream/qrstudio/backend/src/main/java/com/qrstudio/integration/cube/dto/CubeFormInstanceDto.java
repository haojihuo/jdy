package com.qrstudio.integration.cube.dto;

import com.fasterxml.jackson.annotation.JsonIgnoreProperties;
import com.fasterxml.jackson.annotation.JsonProperty;
import com.fasterxml.jackson.core.JsonParser;
import com.fasterxml.jackson.core.JsonToken;
import com.fasterxml.jackson.core.type.TypeReference;
import com.fasterxml.jackson.databind.DeserializationContext;
import com.fasterxml.jackson.databind.JsonDeserializer;
import com.fasterxml.jackson.databind.annotation.JsonDeserialize;
import java.io.IOException;
import java.util.ArrayList;
import java.util.LinkedHashMap;
import java.util.List;
import java.util.Map;

/**
 * 津点云 GET /api/v1/forms/instances 单条实例。
 */
@JsonIgnoreProperties(ignoreUnknown = true)
public class CubeFormInstanceDto {

    @JsonProperty("index_id")
    private Long indexId;
    @JsonProperty("mongo_instance_id")
    private String mongoInstanceId;
    @JsonProperty("definition_id")
    private Long definitionId;
    private String status;
    /** 上游无数据时可能返回 []，需兼容为空 Map。 */
    @JsonProperty("root_values")
    @JsonDeserialize(using = RootValuesDeserializer.class)
    private Map<String, Object> rootValues = new LinkedHashMap<>();
    /** 子表行。上游无数据时可能返回 []，需兼容为空 Map。 */
    @JsonProperty("subform_values")
    @JsonDeserialize(using = SubformValuesDeserializer.class)
    private Map<String, List<Map<String, Object>>> subformValues = new LinkedHashMap<>();

    public Long getIndexId() {
        return indexId;
    }

    public void setIndexId(Long indexId) {
        this.indexId = indexId;
    }

    public String getMongoInstanceId() {
        return mongoInstanceId;
    }

    public void setMongoInstanceId(String mongoInstanceId) {
        this.mongoInstanceId = mongoInstanceId;
    }

    public Long getDefinitionId() {
        return definitionId;
    }

    public void setDefinitionId(Long definitionId) {
        this.definitionId = definitionId;
    }

    public String getStatus() {
        return status;
    }

    public void setStatus(String status) {
        this.status = status;
    }

    public Map<String, Object> getRootValues() {
        return rootValues;
    }

    public void setRootValues(Map<String, Object> rootValues) {
        this.rootValues = rootValues == null ? new LinkedHashMap<>() : rootValues;
    }

    public Map<String, List<Map<String, Object>>> getSubformValues() {
        return subformValues;
    }

    public void setSubformValues(Map<String, List<Map<String, Object>>> subformValues) {
        this.subformValues = subformValues == null ? new LinkedHashMap<>() : subformValues;
    }

    /** 兼容上游空值写成空数组 []；非空数组视为格式错误，避免静默丢数据。 */
    static final class RootValuesDeserializer extends JsonDeserializer<Map<String, Object>> {
        private static final TypeReference<LinkedHashMap<String, Object>> MAP_TYPE =
                new TypeReference<>() {};

        @Override
        public Map<String, Object> deserialize(JsonParser parser, DeserializationContext context)
                throws IOException {
            JsonToken token = parser.currentToken();
            if (token == JsonToken.VALUE_NULL) {
                return new LinkedHashMap<>();
            }
            if (token == JsonToken.START_ARRAY) {
                JsonToken next = parser.nextToken();
                if (next == JsonToken.END_ARRAY) {
                    return new LinkedHashMap<>();
                }
                return (Map<String, Object>) context.handleUnexpectedToken(Map.class, parser);
            }
            if (token == JsonToken.START_OBJECT) {
                LinkedHashMap<String, Object> value = parser.readValueAs(MAP_TYPE);
                return value == null ? new LinkedHashMap<>() : value;
            }
            return (Map<String, Object>) context.handleUnexpectedToken(Map.class, parser);
        }
    }

    /** 子表容器到行列表。空数组视为没有子表；每一行必须是对象。 */
    static final class SubformValuesDeserializer extends JsonDeserializer<Map<String, List<Map<String, Object>>>> {
        private static final TypeReference<LinkedHashMap<String, Object>> MAP_TYPE =
                new TypeReference<>() {};

        @Override
        public Map<String, List<Map<String, Object>>> deserialize(JsonParser parser, DeserializationContext context)
                throws IOException {
            JsonToken token = parser.currentToken();
            if (token == JsonToken.VALUE_NULL) {
                return new LinkedHashMap<>();
            }
            if (token == JsonToken.START_ARRAY) {
                JsonToken next = parser.nextToken();
                if (next == JsonToken.END_ARRAY) {
                    return new LinkedHashMap<>();
                }
                return unexpected(parser, context);
            }
            if (token != JsonToken.START_OBJECT) {
                return unexpected(parser, context);
            }
            LinkedHashMap<String, Object> raw = parser.readValueAs(MAP_TYPE);
            LinkedHashMap<String, List<Map<String, Object>>> result = new LinkedHashMap<>();
            if (raw == null) {
                return result;
            }
            for (Map.Entry<String, Object> entry : raw.entrySet()) {
                result.put(entry.getKey(), rowsOf(entry.getValue()));
            }
            return result;
        }

        private static List<Map<String, Object>> rowsOf(Object value) {
            if (value instanceof List<?> list) {
                List<Map<String, Object>> rows = new ArrayList<>();
                for (Object item : list) {
                    if (item instanceof Map<?, ?> map) {
                        rows.add(stringKeyMap(map));
                    }
                }
                return rows;
            }
            if (value instanceof Map<?, ?> map) {
                return List.of(stringKeyMap(map));
            }
            return List.of();
        }

        private static Map<String, Object> stringKeyMap(Map<?, ?> map) {
            LinkedHashMap<String, Object> row = new LinkedHashMap<>();
            for (Map.Entry<?, ?> entry : map.entrySet()) {
                if (entry.getKey() != null) {
                    row.put(String.valueOf(entry.getKey()), entry.getValue());
                }
            }
            return row;
        }

        @SuppressWarnings("unchecked")
        private static Map<String, List<Map<String, Object>>> unexpected(
                JsonParser parser, DeserializationContext context) throws IOException {
            return (Map<String, List<Map<String, Object>>>) context.handleUnexpectedToken(Map.class, parser);
        }
    }
}
