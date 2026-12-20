package com.qrstudio.integration.cube.dto;

import com.fasterxml.jackson.annotation.JsonIgnoreProperties;
import com.fasterxml.jackson.annotation.JsonProperty;

/**
 * 津点云 designer/data-sources 单条栏目（表单）。
 */
@JsonIgnoreProperties(ignoreUnknown = true)
public class CubeFormDataSourceDto {

    @JsonProperty("column_id")
    private Long columnId;
    @JsonProperty("system_id")
    private Long systemId;
    private String name;
    private String code;
    @JsonProperty("definition_id")
    private Long definitionId;
    @JsonProperty("definition_title")
    private String definitionTitle;
    @JsonProperty("has_definition")
    private Boolean hasDefinition;
    private String status;
    @JsonProperty("node_type")
    private String nodeType;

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

    public String getName() {
        return name;
    }

    public void setName(String name) {
        this.name = name;
    }

    public String getCode() {
        return code;
    }

    public void setCode(String code) {
        this.code = code;
    }

    public Long getDefinitionId() {
        return definitionId;
    }

    public void setDefinitionId(Long definitionId) {
        this.definitionId = definitionId;
    }

    public String getDefinitionTitle() {
        return definitionTitle;
    }

    public void setDefinitionTitle(String definitionTitle) {
        this.definitionTitle = definitionTitle;
    }

    public Boolean getHasDefinition() {
        return hasDefinition;
    }

    public void setHasDefinition(Boolean hasDefinition) {
        this.hasDefinition = hasDefinition;
    }

    public String getStatus() {
        return status;
    }

    public void setStatus(String status) {
        this.status = status;
    }

    public String getNodeType() {
        return nodeType;
    }

    public void setNodeType(String nodeType) {
        this.nodeType = nodeType;
    }
}
