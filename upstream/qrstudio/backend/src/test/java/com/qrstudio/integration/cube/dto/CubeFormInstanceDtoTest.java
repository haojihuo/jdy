package com.qrstudio.integration.cube.dto;

import static org.junit.jupiter.api.Assertions.assertEquals;
import static org.junit.jupiter.api.Assertions.assertThrows;
import static org.junit.jupiter.api.Assertions.assertTrue;

import com.fasterxml.jackson.databind.JsonMappingException;
import com.fasterxml.jackson.databind.ObjectMapper;
import org.junit.jupiter.api.Test;

class CubeFormInstanceDtoTest {

    private final ObjectMapper mapper = new ObjectMapper();

    @Test
    void acceptsRootValuesObject() throws Exception {
        CubeFormInstanceDto dto = mapper.readValue(
                """
                {
                  "mongo_instance_id": "abc",
                  "root_values": { "field_1": "z" }
                }
                """,
                CubeFormInstanceDto.class);

        assertEquals("abc", dto.getMongoInstanceId());
        assertEquals("z", dto.getRootValues().get("field_1"));
    }

    @Test
    void acceptsEmptyRootValuesArrayAsEmptyMap() throws Exception {
        CubeFormInstanceDto dto = mapper.readValue(
                """
                {
                  "mongo_instance_id": "abc",
                  "root_values": []
                }
                """,
                CubeFormInstanceDto.class);

        assertTrue(dto.getRootValues().isEmpty());
    }

    @Test
    void acceptsNullRootValuesAsEmptyMap() throws Exception {
        CubeFormInstanceDto dto = mapper.readValue(
                """
                {
                  "mongo_instance_id": "abc",
                  "root_values": null
                }
                """,
                CubeFormInstanceDto.class);

        assertTrue(dto.getRootValues().isEmpty());
    }

    @Test
    void readsSubformCellFromNestedRows() throws Exception {
        CubeFormInstanceDto dto = mapper.readValue(
                """
                {
                  "mongo_instance_id": "abc",
                  "root_values": {},
                  "subform_values": {
                    "field_1789018079929_faf81": [
                      { "field_4": "95" }
                    ]
                  }
                }
                """,
                CubeFormInstanceDto.class);

        assertEquals("95", dto.getSubformValues().get("field_1789018079929_faf81").get(0).get("field_4"));
    }

    @Test
    void acceptsEmptySubformValuesArray() throws Exception {
        CubeFormInstanceDto dto = mapper.readValue(
                """
                {
                  "mongo_instance_id": "abc",
                  "subform_values": []
                }
                """,
                CubeFormInstanceDto.class);

        assertTrue(dto.getSubformValues().isEmpty());
    }

    @Test
    void rejectsNonEmptyRootValuesArray() {
        assertThrows(JsonMappingException.class, () -> mapper.readValue(
                """
                {
                  "mongo_instance_id": "abc",
                  "root_values": ["x"]
                }
                """,
                CubeFormInstanceDto.class));
    }
}
