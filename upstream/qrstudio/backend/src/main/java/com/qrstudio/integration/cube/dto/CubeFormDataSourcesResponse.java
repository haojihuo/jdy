package com.qrstudio.integration.cube.dto;

import com.fasterxml.jackson.annotation.JsonIgnoreProperties;
import com.fasterxml.jackson.annotation.JsonProperty;
import java.util.ArrayList;
import java.util.List;

/**
 * 津点云 GET /api/v1/forms/designer/data-sources 响应。
 */
@JsonIgnoreProperties(ignoreUnknown = true)
public class CubeFormDataSourcesResponse {

    @JsonProperty("system_id")
    private Long systemId;
    private String category;
    private List<CubeFormDataSourceDto> items = new ArrayList<>();

    public Long getSystemId() {
        return systemId;
    }

    public void setSystemId(Long systemId) {
        this.systemId = systemId;
    }

    public String getCategory() {
        return category;
    }

    public void setCategory(String category) {
        this.category = category;
    }

    public List<CubeFormDataSourceDto> getItems() {
        return items;
    }

    public void setItems(List<CubeFormDataSourceDto> items) {
        this.items = items == null ? new ArrayList<>() : items;
    }
}
