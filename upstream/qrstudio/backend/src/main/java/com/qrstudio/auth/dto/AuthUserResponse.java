package com.qrstudio.auth.dto;

import com.qrstudio.auth.AuthPrincipal;

/**
 * bootstrap / me 返回的二维码用户信息。
 */
public class AuthUserResponse {

    private long userId;
    private long companyId;
    private String username;
    private String companyName;

    public static AuthUserResponse from(AuthPrincipal principal) {
        AuthUserResponse response = new AuthUserResponse();
        response.userId = principal.getUserId();
        response.companyId = principal.getCompanyId();
        response.username = principal.getUsername();
        response.companyName = principal.getCompanyName();
        return response;
    }

    public long getUserId() {
        return userId;
    }

    public void setUserId(long userId) {
        this.userId = userId;
    }

    public long getCompanyId() {
        return companyId;
    }

    public void setCompanyId(long companyId) {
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
}
