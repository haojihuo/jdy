package com.qrstudio.integration.cube.dto;

import com.fasterxml.jackson.annotation.JsonIgnoreProperties;
import com.fasterxml.jackson.annotation.JsonProperty;
import java.util.ArrayList;
import java.util.List;

/**
 * 津点云 columns/visible-tree 节点。
 */
@JsonIgnoreProperties(ignoreUnknown = true)
public class CubeColumnTreeNodeDto {

    private Long id;
    @JsonProperty("system_app_id")
    private Long systemAppId;
    @JsonProperty("parent_id")
    private Long parentId;
    @JsonProperty("node_type")
    private String nodeType;
    private String name;
    private String code;
    private String status;
    private List<CubeColumnTreeNodeDto> children = new ArrayList<>();

    public Long getId() {
        return id;
    }

    public void setId(Long id) {
        this.id = id;
    }

    public Long getSystemAppId() {
        return systemAppId;
    }

    public void setSystemAppId(Long systemAppId) {
        this.systemAppId = systemAppId;
    }

    public Long getParentId() {
        return parentId;
    }

    public void setParentId(Long parentId) {
        this.parentId = parentId;
    }

    public String getNodeType() {
        return nodeType;
    }

    public void setNodeType(String nodeType) {
        this.nodeType = nodeType;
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

    public String getStatus() {
        return status;
    }

    public void setStatus(String status) {
        this.status = status;
    }

    public List<CubeColumnTreeNodeDto> getChildren() {
        return children;
    }

    public void setChildren(List<CubeColumnTreeNodeDto> children) {
        this.children = children == null ? new ArrayList<>() : children;
    }
}
