package com.qrstudio.integration.cube.dto;

import com.fasterxml.jackson.annotation.JsonIgnoreProperties;
import com.fasterxml.jackson.annotation.JsonProperty;

/**
 * 津点云统一外部系统认证接口返回的身份与应用访问结果。
 *
 * <p>该对象只保存当前请求所需的身份信息，二维码项目继续使用原 Bearer
 * Token 调用津点云的系统、表单和数据接口，不在本地创建第二套登录会话。</p>
 */
@JsonIgnoreProperties(ignoreUnknown = true)
public class CubeExternalAuthContextDto {

    @JsonProperty("app_code")
    private String appCode;
    private Boolean allowed;
    @JsonProperty("user_id")
    private Long userId;
    @JsonProperty("company_id")
    private Long companyId;
    private String username;
    @JsonProperty("company_name")
    private String companyName;
    @JsonProperty("company_status")
    private String companyStatus;
    @JsonProperty("route_key")
    private String routeKey;

    public String getAppCode() {
        return appCode;
    }

    public void setAppCode(String appCode) {
        this.appCode = appCode;
    }

    public Boolean getAllowed() {
        return allowed;
    }

    public void setAllowed(Boolean allowed) {
        this.allowed = allowed;
    }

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

    public String getCompanyStatus() {
        return companyStatus;
    }

    public void setCompanyStatus(String companyStatus) {
        this.companyStatus = companyStatus;
    }

    public String getRouteKey() {
        return routeKey;
    }

    public void setRouteKey(String routeKey) {
        this.routeKey = routeKey;
    }
}
