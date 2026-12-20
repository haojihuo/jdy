package com.qrstudio.qrconfig.controller;

import com.qrstudio.common.PageResult;
import com.qrstudio.qrconfig.dto.QrCodeInstanceResponse;
import com.qrstudio.qrconfig.dto.QrConfigResponse;
import com.qrstudio.qrconfig.dto.QrConfigBatchPreviewRequest;
import com.qrstudio.qrconfig.dto.QrConfigOption;
import com.qrstudio.qrconfig.dto.QrConfigRevalidateRequest;
import com.qrstudio.qrconfig.dto.QrConfigUpsertRequest;
import com.qrstudio.qrconfig.dto.QrConfigValidateResponse;
import com.qrstudio.qrconfig.dto.VersionBody;
import com.qrstudio.qrconfig.service.QrConfigService;
import jakarta.servlet.http.HttpServletRequest;
import jakarta.validation.Valid;
import java.util.Map;
import org.springframework.http.HttpStatus;
import org.springframework.http.ResponseEntity;
import org.springframework.util.StringUtils;
import org.springframework.web.bind.annotation.DeleteMapping;
import org.springframework.web.bind.annotation.GetMapping;
import org.springframework.web.bind.annotation.PathVariable;
import org.springframework.web.bind.annotation.PostMapping;
import org.springframework.web.bind.annotation.PutMapping;
import org.springframework.web.bind.annotation.RequestBody;
import org.springframework.web.bind.annotation.RequestHeader;
import org.springframework.web.bind.annotation.RequestMapping;
import org.springframework.web.bind.annotation.RequestParam;
import org.springframework.web.bind.annotation.RestController;

/**
 * 管理端二维码配置接口，路径对齐 frontend/js/api.js。
 * 需请求头 X-Company-Id。
 */
@RestController
@RequestMapping("/api/v1/qr-configs")
public class QrConfigController {

    private final QrConfigService qrConfigService;

    public QrConfigController(QrConfigService qrConfigService) {
        this.qrConfigService = qrConfigService;
    }

    @GetMapping
    public PageResult<QrConfigResponse> list(
            @RequestParam(required = false) String keyword,
            @RequestParam(required = false) String systemId,
            @RequestParam(name = "system_id", required = false) String systemIdAlias,
            @RequestParam(required = false) String formId,
            @RequestParam(name = "column_id", required = false) String columnIdAlias,
            @RequestParam(required = false) String generationMode,
            @RequestParam(required = false) String purpose,
            @RequestParam(required = false) String status,
            @RequestParam(required = false, defaultValue = "1") int page,
            @RequestParam(required = false, defaultValue = "10") int pageSize) {
        return qrConfigService.list(
                keyword,
                firstNonBlank(systemId, systemIdAlias),
                firstNonBlank(formId, columnIdAlias),
                generationMode,
                purpose,
                status,
                page,
                pageSize);
    }

    private static String firstNonBlank(String primary, String alias) {
        if (StringUtils.hasText(primary)) {
            return primary.trim();
        }
        if (StringUtils.hasText(alias)) {
            return alias.trim();
        }
        return null;
    }

    @GetMapping("/options/systems")
    public PageResult<QrConfigOption> configuredSystems() {
        return qrConfigService.configuredSystems();
    }

    @GetMapping("/options/systems/{systemId}/forms")
    public PageResult<QrConfigOption> configuredForms(@PathVariable String systemId) {
        return qrConfigService.configuredForms(systemId);
    }

    @GetMapping("/stats")
    public Map<String, Object> stats() {
        return qrConfigService.stats();
    }

    /** 保存前校验；详细业务校验仍由新增、修改接口最终兜底。 */
    @PostMapping("/validate")
    public QrConfigValidateResponse validate(@RequestBody QrConfigUpsertRequest request) {
        return qrConfigService.validate(request);
    }

    /**
     * 列表页异步批量复检依赖：按系统/表单/字段去重查询上游，返回最新状态供前端合并。
     */
    @PostMapping("/revalidate")
    public PageResult<Map<String, Object>> revalidate(
            @RequestBody(required = false) QrConfigRevalidateRequest body,
            HttpServletRequest request) {
        return qrConfigService.revalidate(body == null ? null : body.getIds(), request);
    }

    @GetMapping("/{id}")
    public QrConfigResponse detail(@PathVariable long id) {
        return qrConfigService.detail(id);
    }

    /** 返回前端二维码预览所需的短地址载荷；二维码图片由前端生成。 */
    @PostMapping("/{id}/preview")
    public Map<String, Object> preview(
            @PathVariable long id,
            @RequestBody(required = false) Map<String, Object> body) {
        String recordId = body == null || body.get("recordId") == null
                ? null
                : String.valueOf(body.get("recordId"));
        return qrConfigService.preview(id, recordId);
    }

    /**
     * 字段码按已选择的业务记录获取或首次签发短码。
     * 预览接口保持只读；打印端按本次要输出的记录调用，不必先在配置页预览。
     */
    @PostMapping("/{id}/field-codes/issue")
    public Map<String, Object> issueFieldCode(
            @PathVariable long id,
            @RequestBody(required = false) Map<String, Object> body) {
        String recordId = body == null || body.get("recordId") == null
                ? null
                : String.valueOf(body.get("recordId"));
        return qrConfigService.issueFieldCode(id, recordId);
    }

    /**
     * 打印侧查询字段码：已有有效码直接返回；缺的入队后台签发，不在本次请求里同步生成。
     * {@code print-payloads} 是津点云打印模板使用的路径，与 {@code field-codes/issue-batch} 同一实现。
     */
    @PostMapping({"/{id}/field-codes/issue-batch", "/{id}/print-payloads"})
    public Map<String, Object> issueFieldCodes(
            @PathVariable long id,
            @Valid @RequestBody QrConfigBatchPreviewRequest body) {
        return qrConfigService.issueFieldCodes(id, body.getRecordIds());
    }

    /** 一次查询并返回当前配置下已就绪的单条数据二维码；未就绪记录返回加载状态。 */
    @PostMapping("/{id}/preview-batch")
    public Map<String, Object> previewBatch(
            @PathVariable long id,
            @Valid @RequestBody QrConfigBatchPreviewRequest body) {
        return qrConfigService.previewBatch(id, body.getRecordIds());
    }

    @GetMapping("/{id}/scan-logs")
    public PageResult<Map<String, Object>> scanLogs(
            @PathVariable long id,
            @RequestParam(required = false) String keyword,
            @RequestParam(required = false) String result,
            @RequestParam(required = false) String date,
            @RequestParam(required = false, defaultValue = "1") int page,
            @RequestParam(required = false, defaultValue = "10") int pageSize) {
        return qrConfigService.scanLogs(id, keyword, result, date, page, pageSize);
    }

    /** 返回配置下逐个签发的二维码，避免把配置汇总次数误当成单码次数。 */
    @GetMapping("/{id}/qr-codes")
    public PageResult<QrCodeInstanceResponse> qrCodeInstances(
            @PathVariable long id,
            @RequestParam(required = false, defaultValue = "1") int page,
            @RequestParam(required = false, defaultValue = "10") int pageSize) {
        return qrConfigService.qrCodeInstances(id, page, pageSize);
    }

    /** 对齐前端配置记录弹窗。 */
    @GetMapping("/{id}/config-logs")
    public PageResult<Map<String, Object>> configLogs(@PathVariable long id) {
        return qrConfigService.configLogs(id);
    }

    @PostMapping
    public QrConfigResponse create(
            @Valid @RequestBody QrConfigUpsertRequest request,
            @RequestHeader(value = "Idempotency-Key", required = false) String idempotencyKey) {
        return qrConfigService.create(request, idempotencyKey);
    }

    @PutMapping("/{id}")
    public QrConfigResponse update(
            @PathVariable long id,
            @Valid @RequestBody QrConfigUpsertRequest request) {
        return qrConfigService.update(id, request);
    }

    @PostMapping("/{id}/enable")
    public QrConfigResponse enable(@PathVariable long id, @RequestBody(required = false) VersionBody body) {
        return qrConfigService.changeStatus(id, true, body == null ? null : body.getVersion());
    }

    @PostMapping("/{id}/disable")
    public QrConfigResponse disable(@PathVariable long id, @RequestBody(required = false) VersionBody body) {
        return qrConfigService.changeStatus(id, false, body == null ? null : body.getVersion());
    }

    @DeleteMapping("/{id}")
    public ResponseEntity<Void> remove(
            @PathVariable long id,
            @RequestBody(required = false) VersionBody body,
            @RequestHeader(value = "If-Match", required = false) String ifMatch) {
        Integer version = body == null ? null : body.getVersion();
        if (version == null && ifMatch != null && !ifMatch.isBlank()) {
            version = Integer.valueOf(ifMatch.trim());
        }
        qrConfigService.remove(id, version);
        return ResponseEntity.status(HttpStatus.NO_CONTENT).build();
    }
}
