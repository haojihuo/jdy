package com.qrstudio.qrconfig.service;

import com.baomidou.mybatisplus.core.conditions.query.LambdaQueryWrapper;
import com.qrstudio.common.PageResult;
import com.qrstudio.qrconfig.entity.QrConfigOperationLog;
import com.qrstudio.qrconfig.mapper.QrConfigOperationLogMapper;
import java.time.LocalDateTime;
import java.time.format.DateTimeFormatter;
import java.util.ArrayList;
import java.util.LinkedHashMap;
import java.util.List;
import java.util.Map;
import java.util.UUID;
import org.springframework.stereotype.Service;
import org.springframework.util.StringUtils;

/**
 * 配置操作审计日志：写入 create/update/enable/disable/delete，供前端配置记录弹窗查询。
 */
@Service
public class ConfigOperationLogService {

    public static final String ACTION_CREATE = "create";
    public static final String ACTION_UPDATE = "update";
    public static final String ACTION_ENABLE = "enable";
    public static final String ACTION_DISABLE = "disable";
    public static final String ACTION_DELETE = "delete";
    public static final String ACTION_ABNORMAL = "abnormal";
    public static final String ACTION_REPAIR = "repair";

    private static final DateTimeFormatter DATE_TIME = DateTimeFormatter.ofPattern("yyyy-MM-dd HH:mm:ss");

    private final QrConfigOperationLogMapper operationLogMapper;

    public ConfigOperationLogService(QrConfigOperationLogMapper operationLogMapper) {
        this.operationLogMapper = operationLogMapper;
    }

    public void record(
            long configId,
            String action,
            String operatorId,
            String operatorName,
            String changeSummary) {
        QrConfigOperationLog log = new QrConfigOperationLog();
        log.setConfigId(configId);
        log.setAction(action);
        log.setOperatorId(StringUtils.hasText(operatorId) ? operatorId.trim() : null);
        log.setOperatorName(StringUtils.hasText(operatorName) ? operatorName.trim() : "系统");
        log.setChangeSummary(trim(changeSummary, 1000));
        log.setTraceId(UUID.randomUUID().toString().replace("-", "").substring(0, 16));
        log.setCreatedAt(LocalDateTime.now());
        operationLogMapper.insert(log);
    }

    public PageResult<Map<String, Object>> listByConfig(long configId) {
        List<QrConfigOperationLog> logs = operationLogMapper.selectList(
                new LambdaQueryWrapper<QrConfigOperationLog>()
                        .eq(QrConfigOperationLog::getConfigId, configId)
                        .orderByDesc(QrConfigOperationLog::getCreatedAt)
                        .orderByDesc(QrConfigOperationLog::getId));
        List<Map<String, Object>> items = new ArrayList<>();
        for (QrConfigOperationLog log : logs) {
            items.add(toFrontItem(log));
        }
        return new PageResult<>(items, items.size());
    }

    static String toDisplayAction(String action) {
        if (!StringUtils.hasText(action)) {
            return "";
        }
        return switch (action.trim()) {
            case ACTION_CREATE -> "创建";
            case ACTION_UPDATE -> "编辑";
            case ACTION_ENABLE -> "启用";
            case ACTION_DISABLE -> "停用";
            case ACTION_DELETE -> "删除";
            case ACTION_ABNORMAL -> "异常";
            case ACTION_REPAIR -> "修复";
            case "invalidate" -> "失效";
            default -> action.trim();
        };
    }

    private static Map<String, Object> toFrontItem(QrConfigOperationLog log) {
        Map<String, Object> item = new LinkedHashMap<>();
        item.put("id", String.valueOf(log.getId()));
        item.put("time", log.getCreatedAt() == null ? "" : DATE_TIME.format(log.getCreatedAt()));
        item.put("action", toDisplayAction(log.getAction()));
        item.put("operator", StringUtils.hasText(log.getOperatorName()) ? log.getOperatorName() : "系统");
        item.put("desc", log.getChangeSummary() == null ? "" : log.getChangeSummary());
        return item;
    }

    private static String trim(String value, int max) {
        if (!StringUtils.hasText(value)) {
            return null;
        }
        String text = value.trim();
        return text.length() <= max ? text : text.substring(0, max);
    }
}
