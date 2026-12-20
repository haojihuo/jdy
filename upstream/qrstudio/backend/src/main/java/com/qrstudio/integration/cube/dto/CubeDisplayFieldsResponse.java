package com.qrstudio.integration.cube.dto;

import com.fasterxml.jackson.annotation.JsonIgnoreProperties;
import com.fasterxml.jackson.annotation.JsonProperty;
import java.util.ArrayList;
import java.util.List;

/**
 * 津点云 GET /api/v1/forms/designer/data-sources/display-fields 响应。
 */
@JsonIgnoreProperties(ignoreUnknown = true)
public class CubeDisplayFieldsResponse {

    @JsonProperty("definition_id")
    private Long definitionId;
    @JsonProperty("column_id")
    private Long columnId;
    @JsonProperty("system_id")
    private Long systemId;
    @JsonProperty("form_title")
    private String formTitle;
    private List<CubeDisplayFieldDto> items = new ArrayList<>();

    public Long getDefinitionId() {
        return definitionId;
    }

    public void setDefinitionId(Long definitionId) {
        this.definitionId = definitionId;
    }

    public Long getColumnId() {
        return columnId;
    }

    public void setColumnId(Long columnId) {
        this.columnId = columnId;
    }

    public Long getSystemId() {
        return systemId;
    }

    public void setSystemId(Long systemId) {
        this.systemId = systemId;
    }

    public String getFormTitle() {
        return formTitle;
    }

    public void setFormTitle(String formTitle) {
        this.formTitle = formTitle;
    }

    public List<CubeDisplayFieldDto> getItems() {
        return items;
    }

    public void setItems(List<CubeDisplayFieldDto> items) {
        this.items = items == null ? new ArrayList<>() : items;
    }
}
