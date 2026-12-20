package com.qrstudio.integration.cube.dto;

import com.fasterxml.jackson.annotation.JsonIgnoreProperties;
import com.fasterxml.jackson.annotation.JsonProperty;
import java.util.ArrayList;
import java.util.List;

/**
 * 津点云 publish/effective-access 响应。
 * <p>本迭代门禁只使用 {@code can_read} 与 {@code data_scope}（及 created_by_user_ids 辅助理解范围）。</p>
 */
@JsonIgnoreProperties(ignoreUnknown = true)
public class CubePublishAccessDto {

    @JsonProperty("data_scope")
    private String dataScope;
    @JsonProperty("created_by_user_ids")
    private List<Long> createdByUserIds = new ArrayList<>();
    @JsonProperty("can_read")
    private Boolean canRead;
    @JsonProperty("can_create")
    private Boolean canCreate;
    @JsonProperty("can_mutate")
    private Boolean canMutate;

    public String getDataScope() {
        return dataScope;
    }

    public void setDataScope(String dataScope) {
        this.dataScope = dataScope;
    }

    public List<Long> getCreatedByUserIds() {
        return createdByUserIds;
    }

    public void setCreatedByUserIds(List<Long> createdByUserIds) {
        this.createdByUserIds = createdByUserIds == null ? new ArrayList<>() : createdByUserIds;
    }

    public Boolean getCanRead() {
        return canRead;
    }

    public void setCanRead(Boolean canRead) {
        this.canRead = canRead;
    }

    public Boolean getCanCreate() {
        return canCreate;
    }

    public void setCanCreate(Boolean canCreate) {
        this.canCreate = canCreate;
    }

    public Boolean getCanMutate() {
        return canMutate;
    }

    public void setCanMutate(Boolean canMutate) {
        this.canMutate = canMutate;
    }

    public boolean isReadable() {
        return Boolean.TRUE.equals(canRead);
    }
}
