package com.qrstudio.integration.cube.dto;

import com.fasterxml.jackson.annotation.JsonIgnoreProperties;
import com.fasterxml.jackson.annotation.JsonProperty;
import java.util.ArrayList;
import java.util.List;

/**
 * 津点云 member-menu-grants/effective 响应。
 */
@JsonIgnoreProperties(ignoreUnknown = true)
public class CubeMemberMenuEffectiveDto {

    @JsonProperty("company_id")
    private Long companyId;
    @JsonProperty("user_id")
    private Long userId;
    @JsonProperty("route_keys")
    private List<String> routeKeys = new ArrayList<>();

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

    public List<String> getRouteKeys() {
        return routeKeys;
    }

    public void setRouteKeys(List<String> routeKeys) {
        this.routeKeys = routeKeys == null ? new ArrayList<>() : routeKeys;
    }
}
