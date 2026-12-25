package com.qrstudio.scan.service;

import com.qrstudio.common.ApiException;
import com.qrstudio.config.QrStudioProperties;
import com.qrstudio.qrcode.QrCodeIssueService;
import com.qrstudio.qrcode.QrImageGenerator;
import com.qrstudio.qrcode.ShortCodeRouteRepository;
import com.qrstudio.qrcode.ShortCodeRouteRepository.ShortCodeRoute;
import com.qrstudio.qrconfig.entity.QrCode;
import com.qrstudio.qrconfig.entity.QrConfig;
import com.qrstudio.qrconfig.mapper.QrCodeMapper;
import com.qrstudio.qrconfig.mapper.QrConfigMapper;
import com.qrstudio.tenant.context.TenantContext;
import jakarta.servlet.http.HttpServletRequest;
import java.net.URI;
import java.time.LocalDateTime;
import java.util.Locale;
import org.slf4j.Logger;
import org.slf4j.LoggerFactory;
import org.springframework.beans.factory.annotation.Autowired;
import org.springframework.http.HttpHeaders;
import org.springframework.http.HttpStatus;
import org.springframework.http.MediaType;
import org.springframework.http.ResponseEntity;
import org.springframework.stereotype.Service;
import org.springframework.util.StringUtils;

/**
 * 公开扫码解析与二维码图片：注册库路由 → 企业库校验 → 记日志 / 跳转或手机结果页 / PNG。
 */
@Service
public class ScanResolveService {

    private static final Logger log = LoggerFactory.getLogger(ScanResolveService.class);

    private final ShortCodeRouteRepository shortCodeRouteRepository;
    private final QrCodeMapper qrCodeMapper;
    private final QrConfigMapper qrConfigMapper;
    private final QrCodeIssueService qrCodeIssueService;
    private final QrImageGenerator qrImageGenerator;
    private final ScanLogService scanLogService;
    private final QrStudioProperties properties;
    private CompanyHoldClient companyHold;
    private com.qrstudio.market.QrModuleLock moduleLock;

    /** jdy2-market: 功能拆开卖；单测不设 = 不判断 */
    @Autowired(required = false)
    public void setModuleLock(com.qrstudio.market.QrModuleLock moduleLock) {
        this.moduleLock = moduleLock;
    }


    /** 单测不设 = 不判断 */
    @Autowired(required = false)
    public void setCompanyHold(CompanyHoldClient companyHold) {
        this.companyHold = companyHold;
    }

    public ScanResolveService(
            ShortCodeRouteRepository shortCodeRouteRepository,
            QrCodeMapper qrCodeMapper,
            QrConfigMapper qrConfigMapper,
            QrCodeIssueService qrCodeIssueService,
            QrImageGenerator qrImageGenerator,
            ScanLogService scanLogService,
            QrStudioProperties properties) {
        this.shortCodeRouteRepository = shortCodeRouteRepository;
        this.qrCodeMapper = qrCodeMapper;
        this.qrConfigMapper = qrConfigMapper;
        this.qrCodeIssueService = qrCodeIssueService;
        this.qrImageGenerator = qrImageGenerator;
        this.scanLogService = scanLogService;
        this.properties = properties;
    }

    /**
     * 预览手机结果页样式（不查库）。scene 如 disabled / expired / abnormal / invalid / permission / form_disabled / pending。
     * <p>未登录不走结果页预览，对接后应为 302 跳转登录页。</p>
     */
    public ResponseEntity<String> previewMobileScene(String scene) {
        String key = scene == null ? "" : scene.trim().toLowerCase(Locale.ROOT);
        return switch (key) {
            case "disabled", "config_disabled" -> ScanMobilePage.fromException(
                    HttpStatus.FORBIDDEN, "CONFIG_DISABLED", "该二维码对应的配置已停用。");
            case "form_disabled" -> ScanMobilePage.fromException(
                    HttpStatus.FORBIDDEN, "FORM_DISABLED", "关联表单已停用，该二维码已失效。");
            case "abnormal", "config_abnormal" -> ScanMobilePage.fromException(
                    HttpStatus.FORBIDDEN,
                    "CONFIG_ABNORMAL",
                    "该二维码对应的配置异常，暂不可用。原因：关联字段已删除");
            case "expired", "qr_expired", "config_expired" -> ScanMobilePage.fromException(
                    HttpStatus.GONE, "QR_EXPIRED", "该二维码已过期，请联系管理员重新生成。");
            case "invalid", "qr_invalid", "updated" -> ScanMobilePage.fromException(
                    HttpStatus.GONE, "QR_INVALID", "该二维码已失效，请使用最新二维码。");
            case "permission", "no_permission" -> ScanMobilePage.fromException(
                    HttpStatus.FORBIDDEN, "NO_PERMISSION", "无权查看该业务数据。");
            case "not_found" -> ScanMobilePage.fromException(
                    HttpStatus.NOT_FOUND, "QR_NOT_FOUND", "该二维码不存在或已失效");
            case "pending", "ok", "success" -> ScanMobilePage.pendingBusiness("demo123");
            default -> ScanMobilePage.fromException(
                    HttpStatus.BAD_REQUEST,
                    "INVALID_SHORT_CODE",
                    "未知预览场景。可用：disabled / expired / abnormal / invalid / permission / form_disabled / pending"
                            + "（未登录应对接后 302 跳转登录页，不做结果页）");
        };
    }

    public ResponseEntity<String> resolve(String shortCode, HttpServletRequest request) {
        long started = System.currentTimeMillis();
        LookupState state = new LookupState();
        try {
            ResolvedCode resolved = requireUsableCode(shortCode, state);
            ResponseEntity<String> response = buildResolveResponse(resolved);
            int duration = (int) (System.currentTimeMillis() - started);
            safeRecordSuccess(resolved, request, duration);
            return response;
        } catch (ApiException ex) {
            int duration = (int) (System.currentTimeMillis() - started);
            safeRecordFailure(shortCode, state, ex, request, duration);
            return ScanMobilePage.fromException(ex.getStatus(), ex.getCode(), ex.getMessage());
        }
    }

    private ResponseEntity<String> buildResolveResponse(ResolvedCode resolved) {
        QrConfig config = resolved.config();
        if ("jump".equalsIgnoreCase(config.getPurpose())) {
            URI target = parseAllowedJumpUri(config.getJumpUrl());
            if (target == null) {
                throw new ApiException(
                        HttpStatus.GONE,
                        "JUMP_URL_INVALID",
                        "跳转链接无效或未配置，请联系管理员重新配置。");
            }
            return ResponseEntity.status(HttpStatus.FOUND).location(target).build();
        }
        if (isSupportedEntry(config)) {
            String target = UniappEntryUrl.build(
                    properties.getMobileH5(), resolved.companyId(), config, resolved.code());
            return ResponseEntity.status(HttpStatus.FOUND)
                    .header(HttpHeaders.LOCATION, target)
                    .build();
        }
        if (config != null && "field".equalsIgnoreCase(config.getGenerationMode())) {
            String target = UniappEntryUrl.buildField(
                    properties.getMobileH5(), resolved.companyId(), config, resolved.code());
            return ResponseEntity.status(HttpStatus.FOUND)
                    .header(HttpHeaders.LOCATION, target)
                    .build();
        }
        return ScanMobilePage.pendingBusiness(resolved.code().getShortCode());
    }

    /** 字段码详情在跳转之外再次校验短码、配置和实例。 */
    public UsableScan requireUsableScan(String shortCode) {
        ResolvedCode resolved = requireUsableCode(shortCode, new LookupState());
        return new UsableScan(resolved.companyId(), resolved.code(), resolved.config());
    }

    public record UsableScan(long companyId, QrCode code, QrConfig config) {
    }

    /** 本版只跳转入口码的系统入口、新建、查看单条。 */
    private static boolean isSupportedEntry(QrConfig config) {
        if (config == null || !"entry".equalsIgnoreCase(config.getGenerationMode())) {
            return false;
        }
        String purpose = config.getPurpose() == null ? "" : config.getPurpose().trim();
        return "system_entry".equals(purpose) || "create".equals(purpose) || "view_single".equals(purpose);
    }

    /** 仅允许 http/https 且带 host，避免开放重定向到危险协议。 */
    static URI parseAllowedJumpUri(String raw) {
        if (!StringUtils.hasText(raw)) {
            return null;
        }
        try {
            URI uri = URI.create(raw.trim());
            String scheme = uri.getScheme() == null ? "" : uri.getScheme().toLowerCase(Locale.ROOT);
            if (!("http".equals(scheme) || "https".equals(scheme))) {
                return null;
            }
            if (!StringUtils.hasText(uri.getHost())) {
                return null;
            }
            return uri;
        } catch (IllegalArgumentException ex) {
            return null;
        }
    }

    /**
     * 生成 PNG：内容为真实扫码地址。取图不计扫码次数。
     */
    public ResponseEntity<byte[]> image(String shortCode, Integer size) {
        ResolvedCode resolved = requireUsableCode(shortCode, new LookupState());
        String payload = qrCodeIssueService.buildScanUrl(resolved.code().getShortCode());
        int imageSize = size == null ? QrImageGenerator.DEFAULT_SIZE : size;
        byte[] png = qrImageGenerator.toPng(payload, imageSize);
        return ResponseEntity.ok()
                .contentType(MediaType.IMAGE_PNG)
                .header("Cache-Control", "public, max-age=300")
                .body(png);
    }

    private ResolvedCode requireUsableCode(String shortCode, LookupState state) {
        if (!StringUtils.hasText(shortCode)) {
            throw new ApiException(HttpStatus.BAD_REQUEST, "INVALID_SHORT_CODE", "短码无效");
        }

        String normalized = shortCode.trim();
        state.shortCode = normalized;
        ShortCodeRoute route = shortCodeRouteRepository.find(normalized);
        if (route == null) {
            throw new ApiException(HttpStatus.NOT_FOUND, "QR_NOT_FOUND", "该二维码不存在或已失效");
        }

        // 企业到期停用：对外不说原因；放在记企业号之前，停用期间不往企业库里写扫码记录
        if (companyHold != null && companyHold.isHeld(route.companyId())) {
            throw new ApiException(HttpStatus.GONE, "QR_UNAVAILABLE", "该二维码暂时不可用。");
        }

        state.companyId = route.companyId();
        state.qrCodeId = route.qrCodeId();
        TenantContext.setCompanyId(route.companyId());

        // 用路由中的 qr_code_id 强校验，避免仅凭 short_code 命中错误实例
        QrCode code = qrCodeMapper.selectById(route.qrCodeId());
        if (code == null || !normalized.equals(code.getShortCode())) {
            throw new ApiException(HttpStatus.NOT_FOUND, "QR_NOT_FOUND", "该二维码不存在或已删除");
        }
        state.configId = code.getConfigId();

        QrConfig config = qrConfigMapper.selectById(code.getConfigId());
        if (config == null) {
            throw new ApiException(HttpStatus.NOT_FOUND, "CONFIG_NOT_FOUND", "关联的二维码配置不存在或已删除。");
        }
        state.configId = config.getId();
        if (moduleLock != null) {
            moduleLock.assertOpen(config.getId()); // 应用功能拆开卖：没买的功能，状态是启用也不让扫
        }
        if ("disabled".equalsIgnoreCase(config.getStatus())) {
            throw new ApiException(HttpStatus.FORBIDDEN, "CONFIG_DISABLED", "该二维码对应的配置已停用。");
        }
        if ("abnormal".equalsIgnoreCase(config.getStatus())) {
            String reason = StringUtils.hasText(config.getAbnormalReason())
                    ? config.getAbnormalReason().trim()
                    : "配置依赖项不可用";
            throw new ApiException(
                    HttpStatus.FORBIDDEN,
                    "CONFIG_ABNORMAL",
                    "该二维码对应的配置异常，暂不可用。原因：" + reason);
        }
        if (config.getExpiresAt() != null && config.getExpiresAt().isBefore(LocalDateTime.now())) {
            throw new ApiException(HttpStatus.GONE, "CONFIG_EXPIRED", "该二维码对应的配置已过期。");
        }
        // 上游资源删除只认本地 qr_code.status / invalid_reason，不再实时查津点云
        if (!"active".equalsIgnoreCase(code.getStatus())) {
            if (QrCodeIssueService.REASON_SOURCE_DELETED.equals(code.getInvalidReason())
                    || QrCodeIssueService.REASON_RECORD_DELETED.equals(code.getInvalidReason())) {
                throw new ApiException(HttpStatus.GONE, "SOURCE_DELETED", "该二维码对应的上游资源已删除。");
            }
            if (QrCodeIssueService.REASON_CONFIG_UPDATED.equals(code.getInvalidReason())) {
                throw new ApiException(HttpStatus.GONE, "CONFIG_UPDATED", "配置已更新，请使用最新二维码。");
            }
            throw new ApiException(HttpStatus.GONE, "QR_INVALID", "该二维码已失效，请使用最新二维码。");
        }
        if (code.getExpiresAt() != null && code.getExpiresAt().isBefore(LocalDateTime.now())) {
            throw new ApiException(HttpStatus.GONE, "QR_EXPIRED", "该二维码已过期，请联系管理员重新生成。");
        }
        // form_disabled：表单实时停用依赖 CUBE 元数据，接入后在此抛 FORM_DISABLED
        return new ResolvedCode(route.companyId(), code, config);
    }

    private void safeRecordSuccess(ResolvedCode resolved, HttpServletRequest request, int durationMs) {
        try {
            scanLogService.recordSuccess(resolved.code(), resolved.config(), request, durationMs);
        } catch (RuntimeException ex) {
            log.warn("扫码成功日志写入失败，不影响扫码响应 shortCode={}",
                    resolved.code() == null ? null : resolved.code().getShortCode(), ex);
        }
    }

    private void safeRecordFailure(
            String shortCode,
            LookupState state,
            ApiException ex,
            HttpServletRequest request,
            int durationMs) {
        try {
            if (state.companyId != null) {
                TenantContext.setCompanyId(state.companyId);
                scanLogService.recordFailure(
                        state.qrCodeId,
                        state.configId,
                        ex.getCode(),
                        ex.getMessage(),
                        request,
                        durationMs);
            } else {
                // 无企业上下文（如短码未命中）：不落库，仅打应用日志
                log.info(
                        "公开扫码未写入企业日志 shortCode={} code={} message={}",
                        StringUtils.hasText(state.shortCode) ? state.shortCode : shortCode,
                        ex.getCode(),
                        ex.getMessage());
            }
        } catch (RuntimeException writeEx) {
            log.warn("扫码失败日志写入失败，不影响扫码响应 shortCode={} code={}",
                    shortCode, ex.getCode(), writeEx);
        }
    }

    private record ResolvedCode(long companyId, QrCode code, QrConfig config) {
    }

    private static final class LookupState {
        private String shortCode;
        private Long companyId;
        private Long qrCodeId;
        private Long configId;
    }
}
