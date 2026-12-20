package com.qrstudio.scan.service;

import com.baomidou.mybatisplus.core.conditions.query.LambdaQueryWrapper;
import com.baomidou.mybatisplus.extension.plugins.pagination.Page;
import com.qrstudio.common.PageResult;
import com.qrstudio.qrconfig.entity.QrCode;
import com.qrstudio.qrconfig.entity.QrConfig;
import com.qrstudio.qrconfig.mapper.QrCodeMapper;
import com.qrstudio.qrconfig.mapper.QrConfigMapper;
import com.qrstudio.scan.dto.QrCodeScanStats;
import com.qrstudio.scan.dto.QrConfigScanStats;
import com.qrstudio.scan.entity.QrScanLog;
import com.qrstudio.scan.mapper.QrScanLogMapper;
import jakarta.servlet.http.HttpServletRequest;
import java.time.LocalDate;
import java.time.LocalDateTime;
import java.time.LocalTime;
import java.time.format.DateTimeFormatter;
import java.util.ArrayList;
import java.util.Collection;
import java.util.LinkedHashMap;
import java.util.List;
import java.util.Locale;
import java.util.Map;
import java.util.Set;
import java.util.UUID;
import java.util.function.Function;
import java.util.stream.Collectors;
import org.springframework.stereotype.Service;
import org.springframework.transaction.annotation.Transactional;
import org.springframework.util.StringUtils;

/**
 * 扫码日志写入与管理端查询；成功扫码时同步累加实例与配置计数。
 */
@Service
public class ScanLogService {

    public static final String RESULT_SUCCESS = "SUCCESS";
    /** 手机端接入前写入的占位说明。查询时按当前配置换成实际跳转说明。 */
    static final String LEGACY_SUCCESS_NOTE = "扫码成功，等待手机端接入";
    /** 仅二维码本身不可用导致的扫码结果计为异常，不把过期、停用计入异常。 */
    private static final Set<String> ABNORMAL_RESULT_CODES = Set.of(
            "CONFIG_ABNORMAL",
            "SOURCE_DELETED",
            "RECORD_DELETED",
            "QR_INVALID",
            "CONFIG_UPDATED");

    private static final DateTimeFormatter DATE_TIME = DateTimeFormatter.ofPattern("yyyy-MM-dd HH:mm:ss");

    private final QrScanLogMapper scanLogMapper;
    private final QrCodeMapper qrCodeMapper;
    private final QrConfigMapper qrConfigMapper;

    public ScanLogService(
            QrScanLogMapper scanLogMapper,
            QrCodeMapper qrCodeMapper,
            QrConfigMapper qrConfigMapper) {
        this.scanLogMapper = scanLogMapper;
        this.qrCodeMapper = qrCodeMapper;
        this.qrConfigMapper = qrConfigMapper;
    }

    @Transactional
    public void recordSuccess(
            QrCode code,
            QrConfig config,
            HttpServletRequest request,
            int durationMs) {
        LocalDateTime now = LocalDateTime.now();
        insertLog(
                code == null ? null : code.getId(),
                config == null ? null : config.getId(),
                RESULT_SUCCESS,
                successMessage(config),
                request,
                durationMs,
                now);
        if (code != null && code.getId() != null) {
            qrCodeMapper.incrementScanCount(code.getId(), now);
        }
        if (config != null && config.getId() != null) {
            qrConfigMapper.incrementScanCount(config.getId(), now);
        }
    }

    @Transactional
    public void recordFailure(
            Long qrCodeId,
            Long configId,
            String resultCode,
            String resultMessage,
            HttpServletRequest request,
            int durationMs) {
        insertLog(
                qrCodeId,
                configId,
                resultCode == null ? "FAILED" : resultCode,
                resultMessage,
                request,
                durationMs,
                LocalDateTime.now());
    }

    /**
     * 按配置聚合成功、异常和全部扫码次数。
     *
     * <p>异常只包括二维码本身无法继续使用的结果；过期、停用等正常状态拦截只计入总次数。</p>
     */
    public Map<Long, QrConfigScanStats> aggregateByConfigIds(Collection<Long> configIds) {
        if (configIds == null || configIds.isEmpty()) {
            return Map.of();
        }
        return scanLogMapper.aggregateByConfigIds(configIds, ABNORMAL_RESULT_CODES).stream()
                .filter(item -> item.getConfigId() != null)
                .collect(Collectors.toMap(
                        QrConfigScanStats::getConfigId,
                        Function.identity(),
                        (left, right) -> right,
                LinkedHashMap::new));
    }

    /** 按实际二维码实例聚合成功、异常和全部扫码次数。 */
    public Map<Long, QrCodeScanStats> aggregateByQrCodeIds(Collection<Long> qrCodeIds) {
        if (qrCodeIds == null || qrCodeIds.isEmpty()) {
            return Map.of();
        }
        return scanLogMapper.aggregateByQrCodeIds(qrCodeIds, ABNORMAL_RESULT_CODES).stream()
                .filter(item -> item.getQrCodeId() != null)
                .collect(Collectors.toMap(
                        QrCodeScanStats::getQrCodeId,
                        Function.identity(),
                        (left, right) -> right,
                        LinkedHashMap::new));
    }

    public PageResult<Map<String, Object>> listByConfig(
            long configId,
            String keyword,
            String resultLabel,
            String date,
            int page,
            int pageSize) {
        int safePage = Math.max(page, 1);
        int safeSize = Math.min(Math.max(pageSize, 1), 100);

        LambdaQueryWrapper<QrScanLog> query = new LambdaQueryWrapper<QrScanLog>()
                .eq(QrScanLog::getConfigId, configId)
                .orderByDesc(QrScanLog::getScannedAt)
                .orderByDesc(QrScanLog::getId);

        String resultCode = fromDisplayResult(resultLabel);
        if ("FAILED_GROUP".equals(resultCode)) {
            query.notIn(
                    QrScanLog::getResultCode,
                    RESULT_SUCCESS,
                    "NO_PERMISSION",
                    "NEED_LOGIN",
                    "QR_EXPIRED",
                    "CONFIG_EXPIRED",
                    "CONFIG_DISABLED",
                    "FORM_DISABLED",
                    "CONFIG_ABNORMAL");
        } else if (StringUtils.hasText(resultCode)) {
            if ("QR_EXPIRED".equals(resultCode)) {
                query.in(QrScanLog::getResultCode, "QR_EXPIRED", "CONFIG_EXPIRED");
            } else {
                query.eq(QrScanLog::getResultCode, resultCode);
            }
        }
        if (StringUtils.hasText(date) && date.trim().length() >= 10) {
            LocalDate day = LocalDate.parse(date.trim().substring(0, 10));
            query.ge(QrScanLog::getScannedAt, LocalDateTime.of(day, LocalTime.MIN))
                    .le(QrScanLog::getScannedAt, LocalDateTime.of(day, LocalTime.MAX));
        }
        if (StringUtils.hasText(keyword)) {
            String key = keyword.trim();
            query.and(w -> w.like(QrScanLog::getUserName, key)
                    .or()
                    .like(QrScanLog::getDeviceInfo, key)
                    .or()
                    .like(QrScanLog::getClientType, key)
                    .or()
                    .like(QrScanLog::getIpAddress, key));
        }

        Page<QrScanLog> result = scanLogMapper.selectPage(new Page<>(safePage, safeSize), query);
        String currentSuccessNote = successMessage(qrConfigMapper.selectById(configId));
        List<Map<String, Object>> items = new ArrayList<>();
        for (QrScanLog log : result.getRecords()) {
            items.add(toFrontItem(log, currentSuccessNote));
        }
        return new PageResult<>(items, result.getTotal());
    }

    /**
     * 成功说明跟实际跳转走。入口码的系统入口、新建、查看单条和字段码会打开手机端；
     * 外部跳转打开配置链接。数据列表仍停在准备页，不写成已经打开。
     */
    static String successMessage(QrConfig config) {
        if (config == null) {
            return "扫码成功";
        }
        String purpose = config.getPurpose() == null ? "" : config.getPurpose().trim();
        String mode = config.getGenerationMode() == null ? "" : config.getGenerationMode().trim();
        if ("jump".equalsIgnoreCase(purpose)) {
            return "扫码成功，已跳转外部链接";
        }
        if ("field".equalsIgnoreCase(mode)) {
            return "扫码成功，已打开手机端数据详情";
        }
        return switch (purpose) {
            case "system_entry" -> "扫码成功，已打开手机端系统入口";
            case "create" -> "扫码成功，已打开手机端表单新增页";
            case "view_single" -> "扫码成功，已打开手机端数据详情";
            case "view", "view_list" -> "扫码成功，数据列表页尚未接入";
            default -> "扫码成功";
        };
    }

    private void insertLog(
            Long qrCodeId,
            Long configId,
            String resultCode,
            String resultMessage,
            HttpServletRequest request,
            int durationMs,
            LocalDateTime scannedAt) {
        String userAgent = request == null ? null : trim(request.getHeader("User-Agent"), 500);
        String clientType = detectClientType(userAgent);
        QrScanLog log = new QrScanLog();
        log.setQrCodeId(qrCodeId);
        log.setConfigId(configId);
        log.setScannedAt(scannedAt);
        log.setResultCode(resultCode);
        log.setResultMessage(trim(resultMessage, 500));
        log.setUserName("匿名用户");
        log.setClientType(clientType);
        log.setIpAddress(resolveIp(request));
        log.setUserAgent(userAgent);
        log.setDeviceInfo(clientType);
        log.setTraceId(UUID.randomUUID().toString().replace("-", "").substring(0, 16));
        log.setDurationMs(Math.max(durationMs, 0));
        scanLogMapper.insert(log);
    }

    private static Map<String, Object> toFrontItem(QrScanLog log, String currentSuccessNote) {
        Map<String, Object> item = new LinkedHashMap<>();
        item.put("id", String.valueOf(log.getId()));
        item.put("user", StringUtils.hasText(log.getUserName()) ? log.getUserName() : "匿名用户");
        item.put("time", log.getScannedAt() == null ? "" : DATE_TIME.format(log.getScannedAt()));
        item.put("result", toDisplayResult(log.getResultCode()));
        item.put("device", StringUtils.hasText(log.getDeviceInfo())
                ? log.getDeviceInfo()
                : (StringUtils.hasText(log.getClientType()) ? log.getClientType() : "未知设备"));
        item.put("ip", StringUtils.hasText(log.getIpAddress()) ? log.getIpAddress() : "-");
        item.put("note", displayNote(log.getResultCode(), log.getResultMessage(), currentSuccessNote));
        return item;
    }

    static String displayNote(String resultCode, String stored, String currentSuccessNote) {
        if (RESULT_SUCCESS.equals(resultCode) && LEGACY_SUCCESS_NOTE.equals(stored)) {
            return currentSuccessNote;
        }
        return stored == null ? "" : stored;
    }

    static String toDisplayResult(String resultCode) {
        if (!StringUtils.hasText(resultCode)) {
            return "失败";
        }
        return switch (resultCode) {
            case RESULT_SUCCESS -> "成功";
            case "NO_PERMISSION" -> "无权限";
            case "NEED_LOGIN" -> "需登录";
            case "QR_EXPIRED", "CONFIG_EXPIRED" -> "二维码已过期";
            case "FORM_DISABLED" -> "表单已停用";
            case "CONFIG_DISABLED" -> "配置已停用";
            case "CONFIG_ABNORMAL" -> "配置异常";
            case "SOURCE_DELETED", "RECORD_DELETED" -> "上游资源已删除";
            default -> "失败";
        };
    }

    static String fromDisplayResult(String label) {
        if (!StringUtils.hasText(label)) {
            return null;
        }
        return switch (label.trim()) {
            case "成功" -> RESULT_SUCCESS;
            case "无权限" -> "NO_PERMISSION";
            case "需登录" -> "NEED_LOGIN";
            case "二维码已过期" -> "QR_EXPIRED";
            case "表单已停用" -> "FORM_DISABLED";
            case "配置已停用" -> "CONFIG_DISABLED";
            case "配置异常" -> "CONFIG_ABNORMAL";
            case "上游资源已删除", "业务数据已删除" -> "SOURCE_DELETED";
            case "失败" -> "FAILED_GROUP";
            default -> label.trim();
        };
    }

    private static String detectClientType(String userAgent) {
        if (!StringUtils.hasText(userAgent)) {
            return "未知设备";
        }
        String ua = userAgent.toLowerCase(Locale.ROOT);
        if (ua.contains("micromessenger")) {
            return "微信浏览器";
        }
        if (ua.contains("wxwork") || ua.contains("wechatwork")) {
            return "企业微信";
        }
        if (ua.contains("dingtalk")) {
            return "钉钉";
        }
        if (ua.contains("mobile") || ua.contains("android") || ua.contains("iphone") || ua.contains("ipad")) {
            return "手机端";
        }
        return "PC浏览器";
    }

    private static String resolveIp(HttpServletRequest request) {
        if (request == null) {
            return null;
        }
        String forwarded = request.getHeader("X-Forwarded-For");
        if (StringUtils.hasText(forwarded)) {
            return trim(forwarded.split(",")[0].trim(), 45);
        }
        return trim(request.getRemoteAddr(), 45);
    }

    private static String trim(String value, int max) {
        if (!StringUtils.hasText(value)) {
            return null;
        }
        String text = value.trim();
        return text.length() <= max ? text : text.substring(0, max);
    }
}
