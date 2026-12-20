package com.qrstudio.scan.service;

import static org.junit.jupiter.api.Assertions.assertEquals;
import static org.junit.jupiter.api.Assertions.assertTrue;

import org.junit.jupiter.api.Test;
import org.springframework.http.HttpStatus;
import org.springframework.http.ResponseEntity;

class ScanMobilePageTest {

    @Test
    void disabledPageContainsMobileCopy() {
        ResponseEntity<String> response = ScanMobilePage.fromException(
                HttpStatus.FORBIDDEN, "CONFIG_DISABLED", "该二维码对应的配置已停用。");
        assertEquals(HttpStatus.FORBIDDEN, response.getStatusCode());
        String body = response.getBody();
        assertTrue(body.contains("配置已停用"));
        assertTrue(body.contains("viewport"));
        assertTrue(body.contains("请联系管理员重新启用"));
    }

    @Test
    void abnormalPageShowsMessage() {
        ResponseEntity<String> response = ScanMobilePage.fromException(
                HttpStatus.FORBIDDEN,
                "CONFIG_ABNORMAL",
                "该二维码对应的配置异常，暂不可用。原因：关联字段已删除");
        assertTrue(response.getBody().contains("配置异常"));
        assertTrue(response.getBody().contains("关联字段已删除"));
    }

    @Test
    void pendingBusinessPageIsOk() {
        ResponseEntity<String> response = ScanMobilePage.pendingBusiness("abc123");
        assertEquals(HttpStatus.OK, response.getStatusCode());
        assertTrue(response.getBody().contains("业务跳转准备中"));
        assertTrue(response.getBody().contains("abc123"));
    }
}
