package com.qrstudio.tenant.context;

import com.qrstudio.common.ApiException;
import org.springframework.http.HttpStatus;

public final class TenantGuard {

    private TenantGuard() {
    }

    public static long requireCompanyId() {
        Long companyId = TenantContext.getCompanyId();
        if (companyId == null || companyId <= 0) {
            throw new ApiException(
                    HttpStatus.BAD_REQUEST,
                    "MISSING_COMPANY_ID",
                    "缺少企业上下文，请先完成二维码登录");
        }
        return companyId;
    }
}
