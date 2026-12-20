package com.qrstudio.integration.cube.dto;

import com.fasterxml.jackson.annotation.JsonIgnoreProperties;
import com.fasterxml.jackson.annotation.JsonProperty;

/**
 * 津点云 display-fields 单条字段。
 */
@JsonIgnoreProperties(ignoreUnknown = true)
public class CubeDisplayFieldDto {

    @JsonProperty("field_id")
    private String fieldId;
    private String code;
    private String label;
    private String type;
    @JsonProperty("parent_field_id")
    private String parentFieldId;
    private Integer depth;
    @JsonProperty("display_path")
    private String displayPath;
    private Boolean selectable;
    @JsonProperty("is_subform_container")
    private Boolean subformContainer;
    private Integer order;

    public String getFieldId() {
        return fieldId;
    }

    public void setFieldId(String fieldId) {
        this.fieldId = fieldId;
    }

    public String getCode() {
        return code;
    }

    public void setCode(String code) {
        this.code = code;
    }

    public String getLabel() {
        return label;
    }

    public void setLabel(String label) {
        this.label = label;
    }

    public String getType() {
        return type;
    }

    public void setType(String type) {
        this.type = type;
    }

    public String getParentFieldId() {
        return parentFieldId;
    }

    public void setParentFieldId(String parentFieldId) {
        this.parentFieldId = parentFieldId;
    }

    public Integer getDepth() {
        return depth;
    }

    public void setDepth(Integer depth) {
        this.depth = depth;
    }

    public String getDisplayPath() {
        return displayPath;
    }

    public void setDisplayPath(String displayPath) {
        this.displayPath = displayPath;
    }

    public Boolean getSelectable() {
        return selectable;
    }

    public void setSelectable(Boolean selectable) {
        this.selectable = selectable;
    }

    public Boolean getSubformContainer() {
        return subformContainer;
    }

    public void setSubformContainer(Boolean subformContainer) {
        this.subformContainer = subformContainer;
    }

    public Integer getOrder() {
        return order;
    }

    public void setOrder(Integer order) {
        this.order = order;
    }
}
