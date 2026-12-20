package com.qrstudio.integration.cube.dto;

import com.fasterxml.jackson.annotation.JsonIgnoreProperties;
import com.fasterxml.jackson.annotation.JsonProperty;
import java.util.ArrayList;
import java.util.List;

/**
 * 津点云 admin-perm/effective 响应。
 */
@JsonIgnoreProperties(ignoreUnknown = true)
public class CubeAdminPermEffectiveDto {

    @JsonProperty("company_id")
    private Long companyId;
    @JsonProperty("user_id")
    private Long userId;
    @JsonProperty("permission_level")
    private String permissionLevel;
    @JsonProperty("perm_keys")
    private List<String> permKeys = new ArrayList<>();

    public Long getCompanyId() {
        return companyId;
    }

    public void setCompanyId(Long companyId) {
        this.companyId = companyId;
    }

    public Long getUserId() {
        return userId;
    }

    public void setUserId(Long userId) {
        this.userId = userId;
    }

    public String getPermissionLevel() {
        return permissionLevel;
    }

    public void setPermissionLevel(String permissionLevel) {
        this.permissionLevel = permissionLevel;
    }

    public List<String> getPermKeys() {
        return permKeys;
    }

    public void setPermKeys(List<String> permKeys) {
        this.permKeys = permKeys == null ? new ArrayList<>() : permKeys;
    }
}
