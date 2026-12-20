package com.qrstudio.scan.controller;

import com.qrstudio.scan.service.FieldCodeScanService;
import jakarta.servlet.http.HttpServletRequest;
import java.util.Map;
import org.springframework.http.HttpHeaders;
import org.springframework.web.bind.annotation.GetMapping;
import org.springframework.web.bind.annotation.PathVariable;
import org.springframework.web.bind.annotation.RequestMapping;
import org.springframework.web.bind.annotation.RestController;

/**
 * 字段码扫码详情。鉴权使用扫码人自己的 Bearer，不套用二维码管理端权限。
 */
@RestController
@RequestMapping("/api/v1/scan/field-codes")
public class FieldCodeScanController {

    private final FieldCodeScanService fieldCodeScanService;

    public FieldCodeScanController(FieldCodeScanService fieldCodeScanService) {
        this.fieldCodeScanService = fieldCodeScanService;
    }

    @GetMapping("/{shortCode}")
    public Map<String, Object> view(@PathVariable String shortCode, HttpServletRequest request) {
        return fieldCodeScanService.view(shortCode, request.getHeader(HttpHeaders.AUTHORIZATION));
    }
}
