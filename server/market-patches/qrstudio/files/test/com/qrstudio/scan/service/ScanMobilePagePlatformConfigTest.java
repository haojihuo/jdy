package com.qrstudio.scan.service;

import static org.junit.jupiter.api.Assertions.assertEquals;
import static org.junit.jupiter.api.Assertions.assertFalse;
import static org.junit.jupiter.api.Assertions.assertTrue;

import org.junit.jupiter.api.Test;
import org.springframework.http.HttpStatus;
import org.springframework.http.ResponseEntity;

/** jdy2-qr-h5origin：平台没配移动 H5 地址时，落地页说清是平台配置问题；其他缺信息的情况照旧。 */
class ScanMobilePagePlatformConfigTest {

    @Test
    void missingMobileOriginIsReportedAsPlatformConfig() {
        ResponseEntity<String> response = ScanMobilePage.fromException(
                HttpStatus.BAD_REQUEST, "ENTRY_TARGET_MISSING", "移动 H5 地址未配置，无法跳转");
        assertEquals(HttpStatus.BAD_REQUEST, response.getStatusCode());
        String body = response.getBody();
        assertTrue(body.contains("平台的配置问题"));
        assertTrue(body.contains("请联系平台管理员"));
        assertFalse(body.contains("入口码缺少跳转所需信息"));
    }

    @Test
    void otherMissingTargetsKeepOriginalCopy() {
        String body = ScanMobilePage.fromException(
                HttpStatus.BAD_REQUEST, "ENTRY_TARGET_MISSING", "缺少系统，无法跳转").getBody();
        assertTrue(body.contains("入口码缺少跳转所需信息"));
        assertFalse(body.contains("平台的配置问题"));
    }
}
