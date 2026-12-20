package com.qrstudio.qrcode;

import com.baomidou.mybatisplus.core.conditions.query.LambdaQueryWrapper;
import com.qrstudio.common.ApiException;
import com.qrstudio.config.QrStudioProperties;
import com.qrstudio.qrconfig.entity.QrCode;
import com.qrstudio.qrconfig.entity.QrConfig;
import com.qrstudio.qrconfig.entity.QrConfigTargetRecord;
import com.qrstudio.qrconfig.mapper.QrCodeMapper;
import com.qrstudio.qrconfig.mapper.QrConfigTargetRecordMapper;
import com.qrstudio.tenant.context.TenantContext;
import java.time.LocalDateTime;
import java.util.ArrayList;
import java.util.LinkedHashMap;
import java.util.List;
import java.util.Map;
import java.util.Objects;
import org.springframework.dao.DuplicateKeyException;
import org.springframework.http.HttpStatus;
import org.springframework.stereotype.Service;
import org.springframework.util.StringUtils;

/**
 * 为二维码配置签发短码实例，并登记公开扫码路由。
 *
 * <p>入口码在创建/语义变更重签时出码；字段码可在需要时按业务记录补签（预览路径只读已有码）。</p>
 */
@Service
public class QrCodeIssueService {

    public static final String REASON_CONFIG_UPDATED = "CONFIG_UPDATED";
    public static final String REASON_CONFIG_DELETED = "CONFIG_DELETED";
    public static final String REASON_RECORD_DELETED = "RECORD_DELETED";
    /** 上游资源删除事件同步写入的失效原因。 */
    public static final String REASON_SOURCE_DELETED = "source_deleted";

    private final QrCodeMapper qrCodeMapper;
    private final QrConfigTargetRecordMapper targetRecordMapper;
    private final ShortCodeGenerator shortCodeGenerator;
    private final ShortCodeRouteRepository shortCodeRouteRepository;
    private final QrStudioProperties properties;

    public QrCodeIssueService(
            QrCodeMapper qrCodeMapper,
            QrConfigTargetRecordMapper targetRecordMapper,
            ShortCodeGenerator shortCodeGenerator,
            ShortCodeRouteRepository shortCodeRouteRepository,
            QrStudioProperties properties) {
        this.qrCodeMapper = qrCodeMapper;
        this.targetRecordMapper = targetRecordMapper;
        this.shortCodeGenerator = shortCodeGenerator;
        this.shortCodeRouteRepository = shortCodeRouteRepository;
        this.properties = properties;
    }

    public List<QrCode> issueForConfig(QrConfig config) {
        if (config == null || config.getId() == null) {
            return List.of();
        }
        if ("field".equals(config.getGenerationMode())) {
            return List.of();
        }

        long companyId = requireCompanyId();
        List<QrCode> issued = new ArrayList<>();
        // 入口码：查看单条按绑定记录各签一张，其余用途只签一张。
        if ("entry".equals(config.getGenerationMode()) && "view_single".equals(config.getPurpose())) {
            List<QrConfigTargetRecord> records = targetRecordMapper.selectList(
                    new LambdaQueryWrapper<QrConfigTargetRecord>()
                            .eq(QrConfigTargetRecord::getConfigId, config.getId())
                            .orderByAsc(QrConfigTargetRecord::getSortOrder));
            for (QrConfigTargetRecord record : records) {
                issued.add(insertCode(config, companyId, record.getId(), record.getSourceRecordId()));
            }
        } else {
            issued.add(insertCode(config, companyId, null, null));
        }
        return issued;
    }

    /** 为字段码预览等场景签发单条记录短码。 */
    public QrCode issueOne(QrConfig config, Long targetRecordId, String sourceRecordId) {
        if (config == null || config.getId() == null) {
            throw new ApiException(HttpStatus.BAD_REQUEST, "INVALID_CONFIG", "配置无效");
        }
        return insertCode(config, requireCompanyId(), targetRecordId, sourceRecordId);
    }

    /**
     * 按“配置 + 业务记录”获取或签发短码。
     * <p>调用方需要先锁定配置行，避免首次签发并发写入同一条业务记录的多个二维码。</p>
     */
    public QrCode getOrIssueCode(QrConfig config, Long targetRecordId, String sourceRecordId) {
        if (config == null || config.getId() == null) {
            throw new ApiException(HttpStatus.BAD_REQUEST, "INVALID_CONFIG", "配置无效");
        }
        if (!StringUtils.hasText(sourceRecordId)) {
            throw new ApiException(HttpStatus.BAD_REQUEST, "TARGET_RECORD_REQUIRED", "请选择业务数据");
        }
        String normalizedRecordId = sourceRecordId.trim();
        QrCode existing = findActive(config.getId(), normalizedRecordId);
        if (existing != null) {
            return existing;
        }
        return insertCode(config, requireCompanyId(), targetRecordId, normalizedRecordId, true);
    }

    /** 字段码场景复用通用的按业务记录签发逻辑。 */
    public QrCode getOrIssueFieldCode(QrConfig config, String sourceRecordId) {
        if (config == null || config.getId() == null) {
            throw new ApiException(HttpStatus.BAD_REQUEST, "INVALID_CONFIG", "配置无效");
        }
        if (!"field".equals(config.getGenerationMode())) {
            throw new ApiException(HttpStatus.UNPROCESSABLE_ENTITY, "FIELD_CODE_REQUIRED", "当前配置不是字段码");
        }
        if (!StringUtils.hasText(sourceRecordId)) {
            throw new ApiException(HttpStatus.BAD_REQUEST, "TARGET_RECORD_REQUIRED", "请选择业务数据");
        }

        return getOrIssueCode(config, null, sourceRecordId);
    }

    /**
     * 使配置下有效短码失效，但保留路由，便于扫旧码时提示「配置已更新」。
     */
    public void invalidateActiveByConfigId(long configId, String reason) {
        List<QrCode> codes = qrCodeMapper.selectList(new LambdaQueryWrapper<QrCode>()
                .eq(QrCode::getConfigId, configId)
                .eq(QrCode::getStatus, "active"));
        LocalDateTime now = LocalDateTime.now();
        for (QrCode code : codes) {
            code.setStatus("invalid");
            code.setInvalidReason(reason);
            code.setInvalidatedAt(now);
            code.setUpdatedAt(now);
            qrCodeMapper.updateById(code);
        }
    }

    /** 使配置下指定业务数据对应的有效短码失效（单条查看绑定数据被删时）。 */
    public int invalidateActiveBySourceRecordIds(long configId, List<String> sourceRecordIds, String reason) {
        if (sourceRecordIds == null || sourceRecordIds.isEmpty()) {
            return 0;
        }
        List<String> ids = sourceRecordIds.stream()
                .filter(StringUtils::hasText)
                .map(String::trim)
                .distinct()
                .toList();
        if (ids.isEmpty()) {
            return 0;
        }
        List<QrCode> codes = qrCodeMapper.selectList(new LambdaQueryWrapper<QrCode>()
                .eq(QrCode::getConfigId, configId)
                .eq(QrCode::getStatus, "active")
                .in(QrCode::getSourceRecordId, ids));
        LocalDateTime now = LocalDateTime.now();
        String invalidReason = StringUtils.hasText(reason) ? reason : REASON_RECORD_DELETED;
        for (QrCode code : codes) {
            code.setStatus("invalid");
            code.setInvalidReason(invalidReason);
            code.setInvalidatedAt(now);
            code.setUpdatedAt(now);
            qrCodeMapper.updateById(code);
        }
        return codes.size();
    }

    /** 删除配置：失效实例；注册库路由延后到企业事务提交后再删。 */
    public void revokeByConfigId(long configId) {
        List<QrCode> codes = qrCodeMapper.selectList(new LambdaQueryWrapper<QrCode>()
                .eq(QrCode::getConfigId, configId));
        LocalDateTime now = LocalDateTime.now();
        for (QrCode code : codes) {
            if (StringUtils.hasText(code.getShortCode())) {
                RegistryRouteSync.deleteRouteAfterCommit(shortCodeRouteRepository, code.getShortCode());
            }
            if (!"invalid".equals(code.getStatus())) {
                code.setStatus("invalid");
                code.setInvalidReason(REASON_CONFIG_DELETED);
                code.setInvalidatedAt(now);
                code.setUpdatedAt(now);
                qrCodeMapper.updateById(code);
            }
        }
    }

    public QrCode findActive(long configId, String sourceRecordId) {
        LambdaQueryWrapper<QrCode> query = new LambdaQueryWrapper<QrCode>()
                .eq(QrCode::getConfigId, configId)
                .eq(QrCode::getStatus, "active")
                .orderByAsc(QrCode::getId)
                .last("LIMIT 1");
        if (StringUtils.hasText(sourceRecordId)) {
            query.eq(QrCode::getSourceRecordId, sourceRecordId);
        } else {
            query.isNull(QrCode::getSourceRecordId);
        }
        return qrCodeMapper.selectOne(query);
    }

    public QrCode findFirstActive(long configId) {
        return qrCodeMapper.selectOne(new LambdaQueryWrapper<QrCode>()
                .eq(QrCode::getConfigId, configId)
                .eq(QrCode::getStatus, "active")
                .orderByAsc(QrCode::getId)
                .last("LIMIT 1"));
    }

    /** 预览优先返回有效码；没有有效码时仍返回最近的失效码，以保持二维码图片可见。 */
    public QrCode findPreviewable(long configId, String sourceRecordId) {
        LambdaQueryWrapper<QrCode> query = new LambdaQueryWrapper<QrCode>()
                .eq(QrCode::getConfigId, configId)
                .orderByDesc(QrCode::getId);
        if (StringUtils.hasText(sourceRecordId)) {
            query.eq(QrCode::getSourceRecordId, sourceRecordId.trim());
        } else {
            query.isNull(QrCode::getSourceRecordId);
        }
        List<QrCode> codes = qrCodeMapper.selectList(query);
        return preferActive(codes);
    }

    public QrCode findFirstPreviewable(long configId) {
        return preferActive(qrCodeMapper.selectList(new LambdaQueryWrapper<QrCode>()
                .eq(QrCode::getConfigId, configId)
                .orderByDesc(QrCode::getId)));
    }

    /** 批量预览每条业务数据当前有效码；没有有效码时保留最近的失效码。 */
    public List<QrCode> findPreviewableBySourceRecordIds(long configId, List<String> sourceRecordIds) {
        if (sourceRecordIds == null || sourceRecordIds.isEmpty()) {
            return List.of();
        }
        List<String> normalized = sourceRecordIds.stream()
                .filter(StringUtils::hasText)
                .map(String::trim)
                .distinct()
                .toList();
        if (normalized.isEmpty()) {
            return List.of();
        }
        List<QrCode> codes = qrCodeMapper.selectList(new LambdaQueryWrapper<QrCode>()
                .eq(QrCode::getConfigId, configId)
                .in(QrCode::getSourceRecordId, normalized)
                .orderByDesc(QrCode::getId));
        Map<String, QrCode> selected = new LinkedHashMap<>();
        for (QrCode code : codes) {
            if (!StringUtils.hasText(code.getSourceRecordId())) {
                continue;
            }
            selected.compute(code.getSourceRecordId(), (key, existing) -> {
                if (existing == null || (!isActive(existing) && isActive(code))) {
                    return code;
                }
                return existing;
            });
        }
        return new ArrayList<>(selected.values());
    }

    private static QrCode preferActive(List<QrCode> codes) {
        if (codes == null || codes.isEmpty()) {
            return null;
        }
        for (QrCode code : codes) {
            if (isActive(code)) {
                return code;
            }
        }
        return codes.get(0);
    }

    private static boolean isActive(QrCode code) {
        return code != null && "active".equalsIgnoreCase(code.getStatus());
    }

    public List<Map<String, Object>> toResponseItems(List<QrCode> codes) {
        List<Map<String, Object>> items = new ArrayList<>();
        for (QrCode code : codes) {
            Map<String, Object> item = new LinkedHashMap<>();
            item.put("id", String.valueOf(code.getId()));
            item.put("shortCode", code.getShortCode());
            item.put("url", buildScanUrl(code.getShortCode()));
            item.put("status", code.getStatus());
            item.put("invalidReason", code.getInvalidReason());
            item.put("sourceRecordId", code.getSourceRecordId());
            items.add(item);
        }
        return items;
    }

    public List<Map<String, Object>> listActiveByConfigId(long configId) {
        List<QrCode> codes = qrCodeMapper.selectList(new LambdaQueryWrapper<QrCode>()
                .eq(QrCode::getConfigId, configId)
                .eq(QrCode::getStatus, "active")
                .orderByAsc(QrCode::getId));
        return toResponseItems(codes);
    }

    /**
     * 详情/预览用：每个业务数据（或入口码）各取一条可展示短码，优先 active。
     */
    public List<Map<String, Object>> listPreviewableByConfigId(long configId) {
        List<QrCode> codes = qrCodeMapper.selectList(new LambdaQueryWrapper<QrCode>()
                .eq(QrCode::getConfigId, configId)
                .orderByDesc(QrCode::getId));
        Map<String, QrCode> selected = new LinkedHashMap<>();
        for (QrCode code : codes) {
            String key = StringUtils.hasText(code.getSourceRecordId())
                    ? code.getSourceRecordId().trim()
                    : "";
            selected.compute(key, (k, existing) -> {
                if (existing == null || (!isActive(existing) && isActive(code))) {
                    return code;
                }
                return existing;
            });
        }
        return toResponseItems(new ArrayList<>(selected.values()));
    }

    /** 列表页批量取每个配置的主预览码（优先 active）。 */
    public Map<Long, QrCode> findPrimaryPreviewableByConfigIds(List<Long> configIds) {
        if (configIds == null || configIds.isEmpty()) {
            return Map.of();
        }
        List<Long> ids = configIds.stream().filter(Objects::nonNull).distinct().toList();
        if (ids.isEmpty()) {
            return Map.of();
        }
        List<QrCode> codes = qrCodeMapper.selectList(new LambdaQueryWrapper<QrCode>()
                .in(QrCode::getConfigId, ids)
                .orderByDesc(QrCode::getId));
        Map<Long, QrCode> selected = new LinkedHashMap<>();
        for (QrCode code : codes) {
            if (code.getConfigId() == null) {
                continue;
            }
            selected.compute(code.getConfigId(), (key, existing) -> {
                if (existing == null || (!isActive(existing) && isActive(code))) {
                    return code;
                }
                return existing;
            });
        }
        return selected;
    }

    public String buildScanUrl(String shortCode) {
        String base = properties.getScan().getPublicBaseUrl();
        if (!StringUtils.hasText(base)) {
            base = "http://127.0.0.1:18080";
        }
        if (base.endsWith("/")) {
            base = base.substring(0, base.length() - 1);
        }
        return base + "/q/" + shortCode;
    }

    private long requireCompanyId() {
        Long companyId = TenantContext.getCompanyId();
        if (companyId == null) {
            throw new ApiException(HttpStatus.BAD_REQUEST, "MISSING_COMPANY_ID", "缺少企业上下文，无法签发短码");
        }
        return companyId;
    }

    private QrCode insertCode(
            QrConfig config,
            long companyId,
            Long targetRecordId,
            String sourceRecordId) {
        return insertCode(config, companyId, targetRecordId, sourceRecordId, false);
    }

    /**
     * 写入二维码实例并登记短码路由。
     * <p>字段码并发首次签发时，唯一约束冲突后复用另一请求已经写入的有效码。</p>
     */
    private QrCode insertCode(
            QrConfig config,
            long companyId,
            Long targetRecordId,
            String sourceRecordId,
            boolean reuseExistingFieldCode) {
        for (int attempt = 0; attempt < shortCodeGenerator.maxAttempts(); attempt++) {
            String shortCode = shortCodeGenerator.next();
            QrCode entity = new QrCode();
            entity.setConfigId(config.getId());
            entity.setTargetRecordId(targetRecordId);
            entity.setSourceRecordId(sourceRecordId);
            entity.setShortCode(shortCode);
            entity.setConfigVersion(config.getVersion() == null ? 1 : config.getVersion());
            entity.setStatus("active");
            entity.setExpiresAt(config.getExpiresAt());
            entity.setGeneratedBy(StringUtils.hasText(config.getCreatedBy()) ? config.getCreatedBy() : "dev-user");
            entity.setGeneratedByName(
                    StringUtils.hasText(config.getCreatedByName()) ? config.getCreatedByName() : "系统");
            entity.setGeneratedAt(LocalDateTime.now());
            entity.setScanCount(0L);
            entity.setUpdatedAt(LocalDateTime.now());

            try {
                qrCodeMapper.insert(entity);
            } catch (DuplicateKeyException ex) {
                if (reuseExistingFieldCode && StringUtils.hasText(sourceRecordId)) {
                    QrCode existing = findActive(config.getId(), sourceRecordId);
                    if (existing != null) {
                        return existing;
                    }
                }
                // 企业库短码冲突：只换短码重试，绝不碰注册库路由
                continue;
            }

            try {
                shortCodeRouteRepository.insert(shortCode, companyId, entity.getId());
                // 注册库已提交：企业事务若回滚则补偿删路由，避免孤儿路由
                RegistryRouteSync.deleteRouteIfTransactionRollsBack(shortCodeRouteRepository, shortCode);
                return entity;
            } catch (DuplicateKeyException ex) {
                // 注册库短码已被占用：只回滚本次新建的实例，禁止 deleteByShortCode（会误删他人路由）
                qrCodeMapper.physicalDeleteById(entity.getId());
            }
        }
        throw new ApiException(
                HttpStatus.INTERNAL_SERVER_ERROR,
                "SHORT_CODE_CONFLICT",
                "短码生成冲突，请重试");
    }
}
