package com.qrstudio.qrconfig.dependency;

import com.baomidou.mybatisplus.core.conditions.query.LambdaQueryWrapper;
import com.qrstudio.common.ApiException;
import com.qrstudio.common.PageResult;
import com.qrstudio.integration.cube.service.CubeSystemService;
import com.qrstudio.qrcode.QrCodeIssueService;
import com.qrstudio.qrconfig.dependency.DependencyCheckInput.DisplayFieldRef;
import com.qrstudio.qrconfig.dto.QrConfigUpsertRequest;
import com.qrstudio.qrconfig.dto.QrConfigUpsertRequest.DisplayFieldRequest;
import com.qrstudio.qrconfig.dto.QrConfigUpsertRequest.TargetRecordRequest;
import com.qrstudio.qrconfig.entity.QrConfig;
import com.qrstudio.qrconfig.entity.QrConfigDisplayField;
import com.qrstudio.qrconfig.entity.QrConfigTargetRecord;
import com.qrstudio.qrconfig.entity.QrDataSource;
import com.qrstudio.qrconfig.mapper.QrConfigDisplayFieldMapper;
import com.qrstudio.qrconfig.mapper.QrConfigMapper;
import com.qrstudio.qrconfig.mapper.QrConfigTargetRecordMapper;
import com.qrstudio.qrconfig.mapper.QrDataSourceMapper;
import com.qrstudio.qrconfig.service.ConfigOperationLogService;
import com.qrstudio.tenant.context.TenantGuard;
import jakarta.servlet.http.HttpServletRequest;
import java.time.LocalDateTime;
import java.util.ArrayList;
import java.util.LinkedHashMap;
import java.util.List;
import java.util.Map;
import java.util.Objects;
import java.util.Set;
import java.util.function.Function;
import java.util.stream.Collectors;
import org.springframework.http.HttpStatus;
import org.springframework.stereotype.Service;
import org.springframework.transaction.PlatformTransactionManager;
import org.springframework.transaction.annotation.Transactional;
import org.springframework.transaction.support.TransactionTemplate;
import org.springframework.util.StringUtils;

/**
 * 按数据源适配器分发依赖校验，并负责列表批量复检时写回异常状态。
 */
@Service
public class ResourceDependencyValidationService {

    private static final String DEFAULT_ADAPTER = CubeDependencyValidator.ADAPTER_CODE;
    private static final Set<String> FORM_REQUIRED_PURPOSES =
            Set.of("create", "view", "view_list", "view_single");

    /** view_single 全部业务数据缺失时的异常原因；此类 abnormal 配置仍需继续复检并作废二维码。 */
    static final String ALL_RECORDS_DELETED_REASON = "关联业务数据已全部删除";

    private final Map<String, DependencyValidator> validators;
    private final QrConfigMapper configMapper;
    private final QrConfigDisplayFieldMapper displayFieldMapper;
    private final QrConfigTargetRecordMapper targetRecordMapper;
    private final QrDataSourceMapper dataSourceMapper;
    private final CubeSystemService cubeSystemService;
    private final ConfigOperationLogService configOperationLogService;
    private final QrCodeIssueService qrCodeIssueService;
    private final TransactionTemplate transactionTemplate;

    public ResourceDependencyValidationService(
            List<DependencyValidator> validatorList,
            QrConfigMapper configMapper,
            QrConfigDisplayFieldMapper displayFieldMapper,
            QrConfigTargetRecordMapper targetRecordMapper,
            QrDataSourceMapper dataSourceMapper,
            CubeSystemService cubeSystemService,
            ConfigOperationLogService configOperationLogService,
            QrCodeIssueService qrCodeIssueService,
            PlatformTransactionManager transactionManager) {
        this.validators = validatorList.stream()
                .collect(Collectors.toMap(
                        DependencyValidator::adapterCode,
                        Function.identity(),
                        (first, ignored) -> first,
                        LinkedHashMap::new));
        this.configMapper = configMapper;
        this.displayFieldMapper = displayFieldMapper;
        this.targetRecordMapper = targetRecordMapper;
        this.dataSourceMapper = dataSourceMapper;
        this.cubeSystemService = cubeSystemService;
        this.configOperationLogService = configOperationLogService;
        this.qrCodeIssueService = qrCodeIssueService;
        this.transactionTemplate = new TransactionTemplate(transactionManager);
    }

    public DependencyCheckResult check(DependencyCheckInput input, HttpServletRequest request) {
        return check(input, request, new DependencyLookupCache());
    }

    public DependencyCheckResult check(
            DependencyCheckInput input,
            HttpServletRequest request,
            DependencyLookupCache cache) {
        String adapter = StringUtils.hasText(input.getAdapterCode())
                ? input.getAdapterCode().trim()
                : DEFAULT_ADAPTER;
        DependencyValidator validator = validators.get(adapter);
        if (validator == null) {
            return DependencyCheckResult.of(
                    DependencyCheckCode.TEMPORARILY_UNAVAILABLE,
                    "暂时无法校验依赖，请稍后重试");
        }
        String auth = cubeSystemService.resolveAuthorization(request);
        Long companyId = cubeSystemService.resolveCompanyId(request);
        Long userId = cubeSystemService.resolveUserId(request);
        return validator.validate(input, auth, companyId, userId, cache);
    }

    public DependencyCheckResult checkConfig(QrConfig config, HttpServletRequest request) {
        return checkConfig(config, request, new DependencyLookupCache());
    }

    public DependencyCheckResult checkConfig(
            QrConfig config,
            HttpServletRequest request,
            DependencyLookupCache cache) {
        return check(toInput(config), request, cache);
    }

    public DependencyCheckResult checkUpsertRequest(
            QrConfigUpsertRequest requestBody,
            Long dataSourceId,
            HttpServletRequest request) {
        return check(toInput(requestBody, resolveAdapterCode(dataSourceId)), request);
    }

    /**
     * 写接口硬校验：资源缺失禁止保存/启用；暂时不可用也禁止，避免误建失效配置。
     */
    public void requireUsable(DependencyCheckResult result) {
        if (result == null || result.isNormal()) {
            return;
        }
        if (result.isTemporarilyUnavailable()) {
            throw new ApiException(
                    HttpStatus.SERVICE_UNAVAILABLE,
                    result.code().name(),
                    result.reason());
        }
        throw new ApiException(
                HttpStatus.UNPROCESSABLE_ENTITY,
                result.code().name(),
                result.reason());
    }

    /**
     * 批量复检当前页配置。
     * <p>远程查询在事务外执行；仅确认资源缺失后的状态写回走短事务。
     * 临时不可用不会改状态，但会在条目上返回 {@code checkCode=TEMPORARILY_UNAVAILABLE}。</p>
     */
    public PageResult<Map<String, Object>> revalidate(List<String> ids, HttpServletRequest request) {
        TenantGuard.requireCompanyId();
        List<Long> configIds = parseIds(ids);
        if (configIds.isEmpty()) {
            return PageResult.empty();
        }

        List<QrConfig> configs = configMapper.selectList(new LambdaQueryWrapper<QrConfig>()
                .in(QrConfig::getId, configIds)
                .orderByAsc(QrConfig::getId));
        Map<Long, QrConfig> byId = configs.stream()
                .collect(Collectors.toMap(QrConfig::getId, Function.identity(), (a, b) -> a, LinkedHashMap::new));

        DependencyLookupCache cache = new DependencyLookupCache();
        List<Map<String, Object>> items = new ArrayList<>();
        boolean abortForTemporary = false;
        DependencyCheckResult temporaryResult = null;
        for (Long id : configIds) {
            QrConfig config = byId.get(id);
            if (config == null) {
                continue;
            }
            DependencyCheckResult result = null;
            int pruned = 0;
            if (abortForTemporary) {
                // 本页已判定上游暂时不可用：剩余条目不再打远程，状态不变
                items.add(statusSnapshot(config, temporaryResult, 0));
                continue;
            }
            if (shouldRevalidate(config)) {
                result = checkConfig(config, request, cache);
                if (result.isResourceMissing()) {
                    // 全部/继续缺失业务数据时先作废对应二维码，再标配置 abnormal。
                    if (result.missingRecordIds() != null && !result.missingRecordIds().isEmpty()) {
                        pruned = pruneMissingTargetRecords(config.getId(), result.missingRecordIds());
                    }
                    final QrConfig toMark = config;
                    final String reason = result.reason();
                    transactionTemplate.executeWithoutResult(status -> markAbnormal(toMark, reason));
                    config = configMapper.selectById(id);
                    result = null;
                } else if (result.isPartialRecordMissing()) {
                    pruned = pruneMissingTargetRecords(config.getId(), result.missingRecordIds());
                    result = null;
                } else if (result.isTemporarilyUnavailable()) {
                    abortForTemporary = true;
                    temporaryResult = result;
                }
            }
            items.add(statusSnapshot(config, result, pruned));
        }
        return new PageResult<>(items, items.size());
    }

    /**
     * 扫描当前租户下可复检配置：enabled，以及「关联业务数据已全部删除」的 view_single abnormal。
     * <p>调用方必须已设置 {@link TenantGuard} 所需的企业上下文。
     * 同一企业内共享查询缓存；翻页使用 id 游标，避免写回异常后 offset 漏扫。
     * 遇到 {@code TEMPORARILY_UNAVAILABLE} 时立即结束本企业本轮，状态不变，由定时任务稍后重试。</p>
     *
     * @param pageSize             每批条数，至少为 1
     * @param pauseBetweenPagesMs  翻页间隔毫秒，用于简单限流；小于等于 0 不暂停
     */
    public RevalidateBatchSummary revalidateAllEnabled(int pageSize, long pauseBetweenPagesMs) {
        TenantGuard.requireCompanyId();
        int size = Math.max(1, pageSize);
        DependencyLookupCache cache = new DependencyLookupCache();
        int checked = 0;
        int markedAbnormal = 0;
        int temporarilyUnavailable = 0;
        long lastId = 0L;
        boolean firstPage = true;

        while (true) {
            if (!firstPage && pauseBetweenPagesMs > 0) {
                sleepQuietly(pauseBetweenPagesMs);
            }
            firstPage = false;

            List<QrConfig> page = configMapper.selectList(new LambdaQueryWrapper<QrConfig>()
                    .and(scope -> scope
                            .eq(QrConfig::getStatus, "enabled")
                            .or(abnormal -> abnormal
                                    .eq(QrConfig::getStatus, "abnormal")
                                    .eq(QrConfig::getPurpose, "view_single")
                                    .eq(QrConfig::getAbnormalReason, ALL_RECORDS_DELETED_REASON)))
                    .gt(QrConfig::getId, lastId)
                    .orderByAsc(QrConfig::getId)
                    .last("LIMIT " + size));
            if (page.isEmpty()) {
                break;
            }

            boolean abortCompanyRound = false;
            for (QrConfig config : page) {
                lastId = config.getId();
                if (!shouldRevalidate(config)) {
                    continue;
                }
                checked++;
                DependencyCheckResult result = checkConfig(config, null, cache);
                if (result.isResourceMissing()) {
                    if (result.missingRecordIds() != null && !result.missingRecordIds().isEmpty()) {
                        pruneMissingTargetRecords(config.getId(), result.missingRecordIds());
                    }
                    final QrConfig toMark = config;
                    final String reason = result.reason();
                    transactionTemplate.executeWithoutResult(status -> markAbnormal(toMark, reason));
                    markedAbnormal++;
                } else if (result.isPartialRecordMissing()) {
                    pruneMissingTargetRecords(config.getId(), result.missingRecordIds());
                } else if (result.isTemporarilyUnavailable()) {
                    // 上游暂时不可用：不再打剩余配置，避免连续压垮津点云
                    temporarilyUnavailable++;
                    abortCompanyRound = true;
                    break;
                }
            }
            if (abortCompanyRound) {
                break;
            }
        }

        return new RevalidateBatchSummary(checked, markedAbnormal, temporarilyUnavailable);
    }

    /** enabled 配置一律复检；view_single 因全部业务数据删除而 abnormal 的配置仍需继续作废二维码。 */
    static boolean shouldRevalidate(QrConfig config) {
        if (config == null) {
            return false;
        }
        if ("enabled".equalsIgnoreCase(config.getStatus())) {
            return true;
        }
        return isRetryableAllRecordsDeletedAbnormal(config);
    }

    static boolean isRetryableAllRecordsDeletedAbnormal(QrConfig config) {
        if (config == null || !"abnormal".equalsIgnoreCase(config.getStatus())) {
            return false;
        }
        if (!"view_single".equals(config.getPurpose())) {
            return false;
        }
        String reason = config.getAbnormalReason() == null ? "" : config.getAbnormalReason().trim();
        return ALL_RECORDS_DELETED_REASON.equals(reason);
    }

    private static void sleepQuietly(long millis) {
        try {
            Thread.sleep(millis);
        } catch (InterruptedException ex) {
            Thread.currentThread().interrupt();
        }
    }

    public DependencyCheckInput toInput(QrConfig config) {
        DependencyCheckInput input = new DependencyCheckInput();
        input.setAdapterCode(resolveAdapterCode(config.getDataSourceId()));
        input.setSystemId(config.getSourceSystemId());
        input.setFormId(config.getSourceFormId());
        input.setGenerationMode(config.getGenerationMode());
        input.setPurpose(config.getPurpose());
        input.setRequiresForm(requiresForm(config.getGenerationMode(), config.getPurpose()));
        input.setSourceFieldId(config.getSourceFieldId());
        input.setSourceFieldName(config.getSourceFieldName());
        input.setStrictTargetRecords(false);
        if ("field".equals(config.getGenerationMode())) {
            List<QrConfigDisplayField> fields = displayFieldMapper.selectList(
                    new LambdaQueryWrapper<QrConfigDisplayField>()
                            .eq(QrConfigDisplayField::getConfigId, config.getId())
                            .orderByAsc(QrConfigDisplayField::getSortOrder));
            List<DisplayFieldRef> refs = new ArrayList<>();
            for (QrConfigDisplayField field : fields) {
                if (field == null || !StringUtils.hasText(field.getSourceFieldId())) {
                    continue;
                }
                refs.add(new DisplayFieldRef(field.getSourceFieldId(), resolveDisplayName(field)));
            }
            input.setDisplayFields(refs);
        }
        if ("view_single".equals(config.getPurpose())) {
            List<QrConfigTargetRecord> records = targetRecordMapper.selectList(
                    new LambdaQueryWrapper<QrConfigTargetRecord>()
                            .eq(QrConfigTargetRecord::getConfigId, config.getId())
                            .orderByAsc(QrConfigTargetRecord::getSortOrder));
            List<String> ids = new ArrayList<>();
            for (QrConfigTargetRecord record : records) {
                if (record != null && StringUtils.hasText(record.getSourceRecordId())) {
                    ids.add(record.getSourceRecordId().trim());
                }
            }
            input.setTargetRecordIds(ids);
        }
        return input;
    }

    public DependencyCheckInput toInput(QrConfigUpsertRequest request, String adapterCode) {
        DependencyCheckInput input = new DependencyCheckInput();
        input.setAdapterCode(adapterCode);
        input.setSystemId(request.getSystemId());
        input.setFormId(request.getFormId());
        input.setGenerationMode(request.getGenerationMode());
        input.setPurpose(request.getPurpose());
        input.setRequiresForm(requiresForm(request.getGenerationMode(), request.getPurpose()));
        input.setSourceFieldId(request.getSourceFieldId());
        input.setSourceFieldName(request.getSourceFieldName());
        input.setStrictTargetRecords(true);
        if ("field".equals(request.getGenerationMode()) && request.getDisplayFields() != null) {
            List<DisplayFieldRef> refs = new ArrayList<>();
            for (DisplayFieldRequest field : request.getDisplayFields()) {
                if (field == null) {
                    continue;
                }
                if (!StringUtils.hasText(field.getSourceFieldId())) {
                    continue;
                }
                refs.add(new DisplayFieldRef(field.getSourceFieldId(), firstNonBlank(field.getSourceFieldName(), field.getLabel())));
            }
            input.setDisplayFields(refs);
        }
        if ("view_single".equals(request.getPurpose()) && request.getTargetRecords() != null) {
            List<String> ids = new ArrayList<>();
            for (TargetRecordRequest record : request.getTargetRecords()) {
                if (record != null && StringUtils.hasText(record.getId())) {
                    ids.add(record.getId().trim());
                }
            }
            input.setTargetRecordIds(ids);
        }
        return input;
    }

    public static boolean requiresForm(String generationMode, String purpose) {
        if ("field".equals(generationMode)) {
            return true;
        }
        return purpose != null && FORM_REQUIRED_PURPOSES.contains(purpose);
    }

    /** 将启用中的配置标记为异常并写操作日志；非 enabled 状态不覆盖。 */
    @Transactional
    public QrConfig markAbnormalIfEnabled(QrConfig config, String reason) {
        if (config == null || !"enabled".equalsIgnoreCase(config.getStatus())) {
            return config;
        }
        markAbnormal(config, reason);
        return configMapper.selectById(config.getId());
    }

    /**
     * 标记单条查看中已删除的业务数据：作废对应短码，但保留绑定ID和名称快照供预览展示。
     * 配置保持启用，剩余绑定码仍可用。
     */
    public int pruneMissingTargetRecords(long configId, List<String> missingRecordIds) {
        if (missingRecordIds == null || missingRecordIds.isEmpty()) {
            return 0;
        }
        List<String> ids = missingRecordIds.stream()
                .filter(StringUtils::hasText)
                .map(String::trim)
                .distinct()
                .toList();
        if (ids.isEmpty()) {
            return 0;
        }
        Integer pruned = transactionTemplate.execute(status -> {
            int marked = qrCodeIssueService.invalidateActiveBySourceRecordIds(
                    configId, ids, QrCodeIssueService.REASON_RECORD_DELETED);
            if (marked > 0) {
                configOperationLogService.record(
                        configId,
                        ConfigOperationLogService.ACTION_UPDATE,
                        "system",
                        "系统",
                        "已标记 " + marked + " 个业务数据二维码异常");
            }
            return marked;
        });
        return pruned == null ? 0 : pruned;
    }

    private void markAbnormal(QrConfig config, String reason) {
        String abnormalReason = StringUtils.hasText(reason) ? reason.trim() : "配置依赖项不可用";
        if ("abnormal".equalsIgnoreCase(config.getStatus())
                && Objects.equals(abnormalReason, config.getAbnormalReason())) {
            return;
        }
        config.setStatus("abnormal");
        config.setAbnormalReason(abnormalReason);
        config.setUpdatedBy("system");
        config.setUpdatedByName("系统");
        config.setUpdatedAt(LocalDateTime.now());
        if (configMapper.updateById(config) == 0) {
            return;
        }
        configOperationLogService.record(
                config.getId(),
                ConfigOperationLogService.ACTION_ABNORMAL,
                "system",
                "系统",
                abnormalReason);
    }

    private String resolveAdapterCode(Long dataSourceId) {
        if (dataSourceId == null) {
            return DEFAULT_ADAPTER;
        }
        QrDataSource source = dataSourceMapper.selectById(dataSourceId);
        if (source != null && StringUtils.hasText(source.getAdapterCode())) {
            return source.getAdapterCode().trim();
        }
        return DEFAULT_ADAPTER;
    }

    private static Map<String, Object> statusSnapshot(QrConfig config, DependencyCheckResult result) {
        return statusSnapshot(config, result, 0);
    }

    private static Map<String, Object> statusSnapshot(
            QrConfig config,
            DependencyCheckResult result,
            int prunedRecords) {
        Map<String, Object> item = new LinkedHashMap<>();
        item.put("id", String.valueOf(config.getId()));
        item.put("version", config.getVersion());
        item.put("status", config.getStatus());
        item.put("abnormalReason", config.getAbnormalReason());
        item.put("prunedRecords", Math.max(prunedRecords, 0));
        if (result != null && !result.isNormal()) {
            item.put("checkCode", result.code().name());
            item.put("checkMessage", result.reason());
        } else {
            item.put("checkCode", null);
            item.put("checkMessage", null);
        }
        return item;
    }

    private static List<Long> parseIds(List<String> ids) {
        if (ids == null || ids.isEmpty()) {
            return List.of();
        }
        List<Long> result = new ArrayList<>();
        for (String raw : ids) {
            if (!StringUtils.hasText(raw)) {
                continue;
            }
            try {
                long id = Long.parseLong(raw.trim());
                if (id > 0 && !result.contains(id)) {
                    result.add(id);
                }
            } catch (NumberFormatException ignored) {
                // skip invalid id
            }
        }
        return result;
    }

    private static String resolveDisplayName(QrConfigDisplayField field) {
        if (StringUtils.hasText(field.getSourceFieldName())) {
            return field.getSourceFieldName().trim();
        }
        if (StringUtils.hasText(field.getDisplayLabel())) {
            return field.getDisplayLabel().trim();
        }
        return field.getSourceFieldId();
    }

    private static String firstNonBlank(String preferred, String fallback) {
        if (StringUtils.hasText(preferred)) {
            return preferred.trim();
        }
        return StringUtils.hasText(fallback) ? fallback.trim() : null;
    }
}
