package com.qrstudio.integration.cube.dto;

import com.fasterxml.jackson.annotation.JsonIgnoreProperties;
import com.fasterxml.jackson.annotation.JsonProperty;

/**
 * 津点云 {@code GET /api/v1/auth/me} 响应。
 * <p>认证主链路已改用 {@link CubeExternalAuthContextDto}；本 DTO 仅兼容保留。</p>
 */
@JsonIgnoreProperties(ignoreUnknown = true)
public class CubeAuthMeDto {

    @JsonProperty("user_id")
    private Long userId;
    @JsonProperty("company_id")
    private Long companyId;
    private String username;
    @JsonProperty("company_name")
    private String companyName;
    private String identity;
    @JsonProperty("is_owner")
    private Boolean owner;

    public Long getUserId() {
        return userId;
    }

    public void setUserId(Long userId) {
        this.userId = userId;
    }

    public Long getCompanyId() {
        return companyId;
    }

    public void setCompanyId(Long companyId) {
        this.companyId = companyId;
    }

    public String getUsername() {
        return username;
    }

    public void setUsername(String username) {
        this.username = username;
    }

    public String getCompanyName() {
        return companyName;
    }

    public void setCompanyName(String companyName) {
        this.companyName = companyName;
    }

    public String getIdentity() {
        return identity;
    }

    public void setIdentity(String identity) {
        this.identity = identity;
    }

    public Boolean getOwner() {
        return owner;
    }

    public void setOwner(Boolean owner) {
        this.owner = owner;
    }
}
