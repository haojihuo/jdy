package com.qrstudio.scan.controller;

import com.qrstudio.scan.service.ScanResolveService;
import jakarta.servlet.http.HttpServletRequest;
import org.springframework.http.ResponseEntity;
import org.springframework.web.bind.annotation.GetMapping;
import org.springframework.web.bind.annotation.PathVariable;
import org.springframework.web.bind.annotation.RequestParam;
import org.springframework.web.bind.annotation.RestController;

/**
 * 公开扫码入口与二维码图片。失败时返回手机端结果页；跳转用途返回 302。
 */
@RestController
public class ScanController {

    private final ScanResolveService scanResolveService;

    public ScanController(ScanResolveService scanResolveService) {
        this.scanResolveService = scanResolveService;
    }

    /**
     * 手机结果页预览（不查库，便于联调样式）。
     * 例：/scan-preview/disabled 、/scan-preview/expired 、/scan-preview/abnormal
     */
    @GetMapping("/scan-preview/{scene}")
    public ResponseEntity<String> previewMobileScene(@PathVariable String scene) {
        return scanResolveService.previewMobileScene(scene);
    }

    @GetMapping("/q/{shortCode}")
    public ResponseEntity<String> resolve(
            @PathVariable String shortCode,
            HttpServletRequest request) {
        return scanResolveService.resolve(shortCode, request);
    }

    /** 返回 PNG；码内容为真实扫码地址。可选 size（像素，默认 300）。取图不计扫码。 */
    @GetMapping("/q/{shortCode}/image")
    public ResponseEntity<byte[]> image(
            @PathVariable String shortCode,
            @RequestParam(required = false) Integer size) {
        return scanResolveService.image(shortCode, size);
    }
}
