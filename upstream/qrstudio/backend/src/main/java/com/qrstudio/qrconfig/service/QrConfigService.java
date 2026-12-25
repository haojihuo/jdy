package com.qrstudio.qrconfig.service;

import com.baomidou.mybatisplus.core.conditions.query.LambdaQueryWrapper;
import com.baomidou.mybatisplus.core.conditions.update.LambdaUpdateWrapper;
import com.baomidou.mybatisplus.extension.plugins.pagination.Page;
import com.qrstudio.auth.AuthContext;
import com.qrstudio.auth.service.AuthService;
import com.qrstudio.common.ApiException;
import com.qrstudio.common.PageResult;
import com.qrstudio.integration.cube.service.CubeSystemService;
import com.qrstudio.qrcode.QrCodeBackfillService;
import com.qrstudio.qrcode.QrCodeIssueService;
import com.qrstudio.qrcode.QrRecordIssueGuard;
import com.qrstudio.qrcode.QrRecordIssueGuard.Rejection;
import com.qrstudio.qrconfig.dto.QrCodeInstanceResponse;
import com.qrstudio.qrconfig.dto.QrConfigResponse;
import com.qrstudio.qrconfig.dto.QrConfigOption;
import com.qrstudio.scan.dto.QrConfigScanStats;
import com.qrstudio.scan.dto.QrCodeScanStats;
import com.qrstudio.scan.service.ScanLogService;
import com.qrstudio.qrconfig.dependency.ResourceDependencyValidationService;
import com.qrstudio.qrconfig.dto.QrConfigUpsertRequest;
import com.qrstudio.qrconfig.dto.QrConfigUpsertRequest.DisplayFieldRequest;
import com.qrstudio.qrconfig.dto.QrConfigUpsertRequest.TargetRecordRequest;
import com.qrstudio.qrconfig.dto.QrConfigValidateResponse;
import com.qrstudio.qrconfig.support.QrConfigPrintMetadata;
import com.qrstudio.qrconfig.entity.QrCode;
import com.qrstudio.qrconfig.entity.QrConfig;
import com.qrstudio.qrconfig.entity.QrConfigDisplayField;
import com.qrstudio.qrconfig.entity.QrConfigTargetRecord;
import com.qrstudio.qrconfig.entity.QrDataSource;
import com.qrstudio.qrconfig.mapper.QrConfigDisplayFieldMapper;
import com.qrstudio.qrconfig.support.DisplayFieldNameMode;
import com.qrstudio.qrconfig.mapper.QrConfigMapper;
import com.qrstudio.qrconfig.mapper.QrConfigTargetRecordMapper;
import com.qrstudio.qrconfig.mapper.QrCodeMapper;
import com.qrstudio.qrconfig.mapper.QrDataSourceMapper;
import com.qrstudio.tenant.context.TenantGuard;
import com.fasterxml.jackson.core.JsonProcessingException;
import com.fasterxml.jackson.databind.ObjectMapper;
import jakarta.servlet.http.HttpServletRequest;
import java.net.URI;
import java.nio.charset.StandardCharsets;
import java.security.MessageDigest;
import java.security.NoSuchAlgorithmException;
import java.time.LocalDate;
import java.time.LocalDateTime;
import java.time.LocalTime;
import java.time.format.DateTimeFormatter;
import java.util.ArrayList;
import java.util.LinkedHashMap;
import java.util.LinkedHashSet;
import java.util.List;
import java.util.Locale;
import java.util.Map;
import java.util.Objects;
import java.util.Optional;
import java.util.Set;
import java.util.stream.Collectors;
import org.springframework.context.annotation.Lazy;
import org.springframework.dao.DuplicateKeyException;
import org.springframework.http.HttpHeaders;
import org.springframework.beans.factory.annotation.Autowired;
import org.springframework.http.HttpStatus;
import org.springframework.stereotype.Service;
import org.springframework.transaction.annotation.Propagation;
import org.springframework.transaction.annotation.Transactional;
import org.springframework.transaction.support.TransactionSynchronization;
import org.springframework.transaction.support.TransactionSynchronizationManager;
import org.springframework.util.StringUtils;
import org.springframework.web.context.request.RequestContextHolder;
import org.springframework.web.context.request.ServletRequestAttributes;

/**
 * 二维码配置业务层，负责配置的查询、保存、状态管理以及关联子数据维护。
 *
 * <p>所有业务操作都必须在当前企业上下文中执行；配置主表与展示字段、目标记录
 * 等子表数据在同一事务中保持一致。</p>
 */
@Service
public class QrConfigService {

    /** CUBE 主数据源的固定编码，新建二维码配置时必须绑定该数据源。 */
    private static final String CUBE_SOURCE_CODE = "cube_main";
    /** 业务判重锁等待秒数。创建写库很短，超时后按已有配置或稍后重试处理。 */
    private static final int BUSINESS_LOCK_TIMEOUT_SECONDS = 10;
    private static final DateTimeFormatter DATE_TIME = DateTimeFormatter.ofPattern("yyyy-MM-dd HH:mm:ss");
    private static final DateTimeFormatter DATE = DateTimeFormatter.ofPattern("yyyy-MM-dd");
    /** 前端“查看类”筛选项，对应多个后端 purpose 值。 */
    private static final Set<String> VIEW_PURPOSES = Set.of("view", "view_list", "view_single");

    private final QrConfigMapper configMapper;
    private final QrConfigDisplayFieldMapper displayFieldMapper;
    private final QrConfigTargetRecordMapper targetRecordMapper;
    private final QrCodeMapper qrCodeMapper;
    private final QrDataSourceMapper dataSourceMapper;
    private final ObjectMapper objectMapper;
    private final QrCodeIssueService qrCodeIssueService;
    private final QrCodeBackfillService qrCodeBackfillService;
    private final ScanLogService scanLogService;
    private final ConfigOperationLogService configOperationLogService;
    private final CubeSystemService cubeSystemService;
    private final AuthService authService;
    private final ResourceDependencyValidationService resourceDependencyValidationService;
    private final QrRecordIssueGuard recordIssueGuard;
    /** 自注入代理，便于先做远程校验再进入短事务写库。 */
    private final QrConfigService self;

    private com.qrstudio.market.QrModuleLock moduleLock;

    /** jdy2-market: 功能拆开卖；单测不设 = 不判断 */
    @Autowired(required = false)
    public void setModuleLock(com.qrstudio.market.QrModuleLock moduleLock) {
        this.moduleLock = moduleLock;
    }

    public QrConfigService(
            QrConfigMapper configMapper,
            QrConfigDisplayFieldMapper displayFieldMapper,
            QrConfigTargetRecordMapper targetRecordMapper,
            QrCodeMapper qrCodeMapper,
            QrDataSourceMapper dataSourceMapper,
            ObjectMapper objectMapper,
            QrCodeIssueService qrCodeIssueService,
            QrCodeBackfillService qrCodeBackfillService,
            ScanLogService scanLogService,
            ConfigOperationLogService configOperationLogService,
            CubeSystemService cubeSystemService,
            AuthService authService,
            ResourceDependencyValidationService resourceDependencyValidationService,
            QrRecordIssueGuard recordIssueGuard,
            @Lazy QrConfigService self) {
        this.configMapper = configMapper;
        this.displayFieldMapper = displayFieldMapper;
        this.targetRecordMapper = targetRecordMapper;
        this.qrCodeMapper = qrCodeMapper;
        this.dataSourceMapper = dataSourceMapper;
        this.objectMapper = objectMapper;
        this.qrCodeIssueService = qrCodeIssueService;
        this.qrCodeBackfillService = qrCodeBackfillService;
        this.scanLogService = scanLogService;
        this.configOperationLogService = configOperationLogService;
        this.cubeSystemService = cubeSystemService;
        this.authService = authService;
        this.resourceDependencyValidationService = resourceDependencyValidationService;
        this.recordIssueGuard = recordIssueGuard;
        this.self = self;
    }

    /** 分页查询当前企业的二维码配置列表；单条数据配置同时返回本地预览所需数据。 */
    public PageResult<QrConfigResponse> list(
            String keyword,
            String systemId,
            String formId,
            String generationMode,
            String purpose,
            String status,
            int page,
            int pageSize) {
        TenantGuard.requireCompanyId();
        int safePage = Math.max(page, 1);
        int safeSize = Math.min(Math.max(pageSize, 1), 100);

        LambdaQueryWrapper<QrConfig> query = new LambdaQueryWrapper<>();
        if (!applyConfigVisibilityFilter(query)) {
            return PageResult.empty();
        }
        if (StringUtils.hasText(keyword)) {
            query.and(w -> w.like(QrConfig::getName, keyword)
                    .or()
                    .like(QrConfig::getCreatedByName, keyword)
                    .or()
                    .like(QrConfig::getSourceFormName, keyword));
        }
        if (StringUtils.hasText(systemId)) {
            query.eq(QrConfig::getSourceSystemId, systemId);
        }
        if (StringUtils.hasText(formId)) {
            query.eq(QrConfig::getSourceFormId, formId);
        }
        if (StringUtils.hasText(generationMode)) {
            query.eq(QrConfig::getGenerationMode, generationMode);
        }
        if (StringUtils.hasText(status)) {
            query.eq(QrConfig::getStatus, status);
        }
        if (StringUtils.hasText(purpose)) {
            if ("view".equals(purpose)) {
                query.in(QrConfig::getPurpose, VIEW_PURPOSES);
            } else {
                query.eq(QrConfig::getPurpose, purpose);
            }
        }
        query.orderByDesc(QrConfig::getCreatedAt).orderByDesc(QrConfig::getId);

        Page<QrConfig> result = configMapper.selectPage(new Page<>(safePage, safeSize), query);
        List<Long> configIds = result.getRecords().stream()
                .map(QrConfig::getId)
                .filter(Objects::nonNull)
                .toList();
        Map<Long, QrCode> primaryCodes = qrCodeIssueService.findPrimaryPreviewableByConfigIds(configIds);
        Map<Long, QrConfigScanStats> scanStatsByConfig = scanLogService.aggregateByConfigIds(configIds);
        List<QrConfigResponse> items = result.getRecords().stream()
                .map(item -> {
                    // 列表只返回配置定义，不展开二维码实例或绑定记录，避免打印侧误把实例当成配置。
                    QrConfigResponse response = toResponse(item, false);
                    attachPrimaryCode(response, primaryCodes.get(item.getId()));
                    attachScanStats(response, scanStatsByConfig.get(item.getId()));
                    return response;
                })
                .toList();
        return new PageResult<>(items, result.getTotal());
    }

    /** 返回当前企业已经配置二维码的系统，用于列表筛选。 */
    public PageResult<QrConfigOption> configuredSystems() {
        TenantGuard.requireCompanyId();
        LambdaQueryWrapper<QrConfig> query = new LambdaQueryWrapper<QrConfig>()
                .select(QrConfig::getSourceSystemId, QrConfig::getSourceSystemName)
                .isNotNull(QrConfig::getSourceSystemId)
                .ne(QrConfig::getSourceSystemId, "")
                .orderByAsc(QrConfig::getSourceSystemName)
                .orderByAsc(QrConfig::getSourceSystemId);
        if (!applyConfigVisibilityFilter(query)) {
            return PageResult.empty();
        }
        List<QrConfigOption> items = configMapper.selectList(query)
                .stream()
                .collect(Collectors.toMap(
                        QrConfig::getSourceSystemId,
                        item -> new QrConfigOption(item.getSourceSystemId(), item.getSourceSystemName()),
                        (first, ignored) -> first,
                        LinkedHashMap::new))
                .values()
                .stream()
                .toList();
        return new PageResult<>(items, items.size());
    }

    /** 返回指定系统下已经配置二维码的表单，用于列表筛选。 */
    public PageResult<QrConfigOption> configuredForms(String systemId) {
        TenantGuard.requireCompanyId();
        LambdaQueryWrapper<QrConfig> query = new LambdaQueryWrapper<QrConfig>()
                .select(QrConfig::getSourceFormId, QrConfig::getSourceFormName)
                .eq(QrConfig::getSourceSystemId, systemId)
                .isNotNull(QrConfig::getSourceFormId)
                .ne(QrConfig::getSourceFormId, "")
                .orderByAsc(QrConfig::getSourceFormName)
                .orderByAsc(QrConfig::getSourceFormId);
        Optional<Set<String>> accessibleSystemIds = currentAccessibleSystemIds();
        Set<String> missingSystemIds = resolveConfiguredMissingSystemIds();
        if (accessibleSystemIds.isPresent()
                && !accessibleSystemIds.get().contains(systemId)
                && !missingSystemIds.contains(systemId)) {
            // 系统仍存在但当前用户无权限：继续隐藏；已从目录消失的系统保留本地配置筛选。
            return PageResult.empty();
        }
        if (!missingSystemIds.contains(systemId)) {
            Optional<Set<String>> visibleFormIds = currentVisibleFormIds(systemId);
            if (visibleFormIds.isPresent()) {
                if (visibleFormIds.get().isEmpty()) {
                    return PageResult.empty();
                }
                query.in(QrConfig::getSourceFormId, visibleFormIds.get());
            }
        }
        List<QrConfigOption> items = configMapper.selectList(query)
                .stream()
                .collect(Collectors.toMap(
                        QrConfig::getSourceFormId,
                        item -> new QrConfigOption(item.getSourceFormId(), item.getSourceFormName()),
                        (first, ignored) -> first,
                        LinkedHashMap::new))
                .values()
                .stream()
                .toList();
        return new PageResult<>(items, items.size());
    }

    /**
     * 获取当前请求可访问的系统范围；没有启用 CUBE 或非 HTTP 单元测试时不附加上游过滤。
     */
    private Optional<Set<String>> currentAccessibleSystemIds() {
        HttpServletRequest request = currentRequest();
        return request == null
                ? Optional.empty()
                : cubeSystemService.listAccessibleSystemIds(request);
    }

    /**
     * 企业全量系统目录（存在性）；CUBE 关闭或上游暂时不可用时返回空 Optional，
     * 避免把临时失败误判成「系统已全部删除」。
     */
    private Optional<Set<String>> currentExistingSystemIds() {
        HttpServletRequest request = currentRequest();
        return request == null
                ? Optional.empty()
                : cubeSystemService.listExistingSystemIds(request);
    }

    /** 获取当前用户在指定系统下可见的表单范围，避免把权限过滤只留在前端。 */
    private Optional<Set<String>> currentVisibleFormIds(String systemId) {
        HttpServletRequest request = currentRequest();
        return request == null
                ? Optional.empty()
                : cubeSystemService.listVisibleFormIds(request, systemId);
    }

    /**
     * 列表可见范围：有权系统（再按表单可见性过滤）∪ 目录中已不存在的已配置系统。
     *
     * <p>存在但无权的系统继续隐藏，避免把「系统不存在」与「无权限」混为一谈。
     * 已删除系统上的本地配置仍返回，进入页面后由复检标为 abnormal。</p>
     *
     * @return false 表示当前可见范围为完全空集，调用方应直接返回空结果
     */
    private boolean applyConfigVisibilityFilter(LambdaQueryWrapper<QrConfig> query) {
        Optional<Set<String>> accessibleOpt = currentAccessibleSystemIds();
        if (accessibleOpt.isEmpty()) {
            return true;
        }
        Set<String> accessible = accessibleOpt.get();
        Set<String> missingSystems = resolveConfiguredMissingSystemIds();
        if (accessible.isEmpty() && missingSystems.isEmpty()) {
            return false;
        }
        Set<String> systemScope = new LinkedHashSet<>(accessible);
        systemScope.addAll(missingSystems);
        query.in(QrConfig::getSourceSystemId, systemScope);
        applyVisibleConfigScope(query, accessible, missingSystems);
        return true;
    }

    /**
     * 本地已配置、但企业全量目录中已不存在的系统 ID。
     * 目录暂时不可用时返回空集，保持仅按 accessible 过滤，不误扩可见范围。
     */
    private Set<String> resolveConfiguredMissingSystemIds() {
        if (com.qrstudio.managescope.QrManageScope.hideDeletedSystems()) { // jdy2-qr-scope
            return Set.of();
        }
        Optional<Set<String>> existingOpt = currentExistingSystemIds();
        if (existingOpt.isEmpty()) {
            return Set.of();
        }
        Set<String> existing = existingOpt.get();
        List<QrConfig> configured = configMapper.selectList(new LambdaQueryWrapper<QrConfig>()
                .select(QrConfig::getSourceSystemId)
                .isNotNull(QrConfig::getSourceSystemId)
                .ne(QrConfig::getSourceSystemId, ""));
        Set<String> missing = new LinkedHashSet<>();
        for (QrConfig config : configured) {
            String systemId = config.getSourceSystemId();
            if (StringUtils.hasText(systemId) && !existing.contains(systemId)) {
                missing.add(systemId);
            }
        }
        return missing;
    }

    /**
     * 在系统权限之外继续过滤表单可见性；系统级入口和外部跳转没有绑定表单，仍按系统权限展示。
     *
     * <p>只对当前用户可访问的系统查询表单可见性；目录中已消失的系统不调 visible-tree，
     * 整系统配置直接保留，待复检标记「系统不存在」。</p>
     */
    private void applyVisibleConfigScope(
            LambdaQueryWrapper<QrConfig> query,
            Set<String> accessibleSystemIds,
            Set<String> missingSystemIds) {
        if (accessibleSystemIds == null || accessibleSystemIds.isEmpty()) {
            return;
        }

        List<QrConfig> configuredForms = configMapper.selectList(new LambdaQueryWrapper<QrConfig>()
                .select(QrConfig::getSourceSystemId, QrConfig::getSourceFormId)
                .in(QrConfig::getSourceSystemId, accessibleSystemIds)
                .isNotNull(QrConfig::getSourceFormId)
                .ne(QrConfig::getSourceFormId, ""));
        if (configuredForms.isEmpty()) {
            return;
        }

        Map<String, Set<String>> visibleFormsBySystem = new LinkedHashMap<>();
        for (QrConfig config : configuredForms) {
            String systemId = config.getSourceSystemId();
            if (systemId == null || visibleFormsBySystem.containsKey(systemId)) {
                continue;
            }
            visibleFormsBySystem.put(systemId, currentVisibleFormIds(systemId).orElse(Set.of()));
        }

        boolean hasMissing = missingSystemIds != null && !missingSystemIds.isEmpty();
        query.and(scope -> {
            scope.isNull(QrConfig::getSourceFormId).or().eq(QrConfig::getSourceFormId, "");
            visibleFormsBySystem.forEach((systemId, formIds) -> {
                if (!formIds.isEmpty()) {
                    scope.or(condition -> condition
                            .eq(QrConfig::getSourceSystemId, systemId)
                            .in(QrConfig::getSourceFormId, formIds));
                }
            });
            if (hasMissing) {
                scope.or(condition -> condition.in(QrConfig::getSourceSystemId, missingSystemIds));
            }
        });
    }

    /** 查询当前请求可见范围内的配置 ID，供扫码统计复用相同的系统、表单权限条件。 */
    private List<Long> selectScopedConfigIds() {
        LambdaQueryWrapper<QrConfig> query = new LambdaQueryWrapper<QrConfig>()
                .select(QrConfig::getId);
        if (!applyConfigVisibilityFilter(query)) {
            return List.of();
        }
        return configMapper.selectList(query).stream()
                .map(QrConfig::getId)
                .filter(Objects::nonNull)
                .toList();
    }

    /** 汇总配置范围内的三类扫码次数，同时保留旧字段给已发布前端兼容使用。 */
    private static void putScanStats(Map<String, Object> body, Iterable<QrConfigScanStats> stats) {
        long success = 0L;
        long abnormal = 0L;
        long total = 0L;
        for (QrConfigScanStats stat : stats) {
            if (stat == null) {
                continue;
            }
            success += longValue(stat.getSuccessScanCount());
            abnormal += longValue(stat.getAbnormalScanCount());
            total += longValue(stat.getTotalScanCount());
        }
        body.put("successScanCount", success);
        body.put("abnormalScanCount", abnormal);
        body.put("totalScanCount", total);
        body.put("scanCount", success);
        body.put("failedScanCount", abnormal);
    }

    private static long longValue(Long value) {
        return value == null ? 0L : value;
    }

    /** 返回当前企业的配置总数、启用数和扫码次数统计。 */
    public Map<String, Object> stats() {
        TenantGuard.requireCompanyId();
        Map<String, Object> body = new LinkedHashMap<>();
        LambdaQueryWrapper<QrConfig> scopedQuery = new LambdaQueryWrapper<>();
        if (!applyConfigVisibilityFilter(scopedQuery)) {
            body.put("total", 0L);
            body.put("enabled", 0L);
            putScanStats(body, List.of());
            return body;
        }
        body.put("total", configMapper.selectCount(scopedQuery));

        LambdaQueryWrapper<QrConfig> enabledQuery = new LambdaQueryWrapper<>();
        applyConfigVisibilityFilter(enabledQuery);
        enabledQuery.eq(QrConfig::getStatus, "enabled");
        body.put("enabled", configMapper.selectCount(enabledQuery));

        List<Long> configIds = selectScopedConfigIds();
        putScanStats(body, scanLogService.aggregateByConfigIds(configIds).values());
        return body;
    }

    /** 配置维度扫码记录，对齐前端扫码记录弹窗字段。 */
    public PageResult<Map<String, Object>> scanLogs(
            long id,
            String keyword,
            String result,
            String date,
            int page,
            int pageSize) {
        TenantGuard.requireCompanyId();
        // 扫码记录属于二维码项目本地审计数据；进入二维码模块时已完成身份和模块权限校验，
        // 这里不再重复调用津点云的系统/表单权限接口，避免打开记录弹窗被上游接口拖慢。
        requireConfig(id);
        return scanLogService.listByConfig(id, keyword, result, date, page, pageSize);
    }

    /**
     * 返回配置下的实际二维码实例；一条配置可签发多个二维码，实例统计不能复用配置汇总值。
     */
    public PageResult<QrCodeInstanceResponse> qrCodeInstances(long configId, int page, int pageSize) {
        TenantGuard.requireCompanyId();
        requireConfig(configId);
        int safePage = Math.max(page, 1);
        int safeSize = Math.min(Math.max(pageSize, 1), 100);
        Page<QrCode> result = qrCodeMapper.selectPage(
                new Page<>(safePage, safeSize),
                new LambdaQueryWrapper<QrCode>()
                        .eq(QrCode::getConfigId, configId)
                        .orderByDesc(QrCode::getGeneratedAt)
                        .orderByDesc(QrCode::getId));

        List<QrConfigTargetRecord> targetRecords = targetRecordMapper.selectList(
                new LambdaQueryWrapper<QrConfigTargetRecord>()
                        .eq(QrConfigTargetRecord::getConfigId, configId));
        Map<Long, QrConfigTargetRecord> targetById = new LinkedHashMap<>();
        Map<String, QrConfigTargetRecord> targetBySourceRecordId = new LinkedHashMap<>();
        for (QrConfigTargetRecord target : targetRecords) {
            if (target.getId() != null) {
                targetById.put(target.getId(), target);
            }
            if (StringUtils.hasText(target.getSourceRecordId())) {
                targetBySourceRecordId.putIfAbsent(target.getSourceRecordId(), target);
            }
        }

        List<Long> qrCodeIds = result.getRecords().stream()
                .map(QrCode::getId)
                .filter(Objects::nonNull)
                .toList();
        Map<Long, QrCodeScanStats> statsByQrCode = scanLogService.aggregateByQrCodeIds(qrCodeIds);
        List<QrCodeInstanceResponse> items = new ArrayList<>();
        for (QrCode code : result.getRecords()) {
            QrConfigTargetRecord target = code.getTargetRecordId() == null
                    ? targetBySourceRecordId.get(code.getSourceRecordId())
                    : targetById.get(code.getTargetRecordId());
            items.add(toQrCodeInstance(code, target, statsByQrCode.get(code.getId())));
        }
        return new PageResult<>(items, result.getTotal());
    }

    /** 配置操作审计记录，对齐前端配置记录弹窗字段。 */
    public PageResult<Map<String, Object>> configLogs(long id) {
        TenantGuard.requireCompanyId();
        // 配置记录只查询二维码项目自己的租户库，不需要再次校验津点云系统/表单权限。
        requireConfig(id);
        return configOperationLogService.listByConfig(id);
    }

    /** 查询配置详情，并加载展示字段、目标记录等关联数据。 */
    public QrConfigResponse detail(long id) {
        TenantGuard.requireCompanyId();
        QrConfig entity = requireConfig(id);
        QrConfigResponse response = toResponse(entity, true);
        attachScanStats(response, scanLogService.aggregateByConfigIds(List.of(entity.getId())).get(entity.getId()));
        return response;
    }

    /**
     * 预览：只读本地已签发短码，供前端渲染二维码图片。
     * <p>不校验配置 status、不调津点云、不新签发；停用/异常/过期拦截留在扫码流程。</p>
     */
    public Map<String, Object> preview(long id, String recordId) {
        TenantGuard.requireCompanyId();
        QrConfig config = requireConfig(id);
        QrCode code = findPreviewCode(config, id, recordId);
        if (code == null) {
            if ("view_single".equals(config.getPurpose()) && StringUtils.hasText(recordId)) {
                throw new ApiException(
                        HttpStatus.NOT_FOUND,
                        "QR_NOT_FOUND",
                        "未找到该业务数据对应的二维码，请重新保存配置");
            }
            throw new ApiException(
                    HttpStatus.NOT_FOUND,
                    "QR_NOT_FOUND",
                    "尚未生成可预览的二维码");
        }
        return previewBody(code);
    }

    /**
     * 字段码按业务记录获取或签发。
     * <p>先向津点云确认记录存在且编码来源字段有值，再进入短事务写码。</p>
     */
    public Map<String, Object> issueFieldCode(long id, String recordId) {
        TenantGuard.requireCompanyId();
        QrConfig config = requireConfig(id);
        Rejection rejection = recordIssueGuard.check(
                config, recordId, currentAuthorization(), TenantGuard.requireCompanyId(), currentUserId());
        if (rejection != null) {
            throw rejection.toException();
        }
        return self.issueFieldCodeInTransaction(id, recordId);
    }

    /** 同一配置的字段码签发串行执行，避免并发请求为同一业务记录生成多张有效二维码。 */
    @Transactional
    public Map<String, Object> issueFieldCodeInTransaction(long id, String recordId) {
        QrConfig config = requireConfigForUpdate(id);
        QrCode code = qrCodeIssueService.getOrIssueFieldCode(config, recordId);
        return previewBody(code);
    }

    /**
     * 打印侧查询字段码。每条记录都先校验数据和编码字段；校验通过且已有有效码才返回可打印结果。
     * 缺码的入队后台签发。只有全部记录都返回了二维码时 ready 才为 true。
     */
    public Map<String, Object> issueFieldCodes(long id, List<String> recordIds) {
        TenantGuard.requireCompanyId();
        List<String> normalizedIds = normalizeRecordIds(recordIds);
        if (normalizedIds.isEmpty()) {
            throw new ApiException(HttpStatus.BAD_REQUEST, "TARGET_RECORD_REQUIRED", "请选择需要打印的业务数据");
        }
        QrConfig config = requireConfig(id);
        if (!"field".equals(config.getGenerationMode())) {
            throw new ApiException(HttpStatus.UNPROCESSABLE_ENTITY, "FIELD_CODE_REQUIRED", "当前配置不是字段码");
        }

        Map<String, QrCode> codesByRecordId = new LinkedHashMap<>();
        for (QrCode code : qrCodeIssueService.findPreviewableBySourceRecordIds(id, normalizedIds)) {
            if (code != null
                    && "active".equals(code.getStatus())
                    && StringUtils.hasText(code.getSourceRecordId())) {
                codesByRecordId.putIfAbsent(code.getSourceRecordId().trim(), code);
            }
        }

        String authorization = currentAuthorization();
        Long companyId = TenantGuard.requireCompanyId();
        Long userId = currentUserId();
        Map<String, Rejection> rejected = recordIssueGuard.checkAll(
                config, normalizedIds, authorization, companyId, userId);
        if (rejected == null) {
            rejected = Map.of();
        }

        List<String> missingIds = new ArrayList<>();
        List<Map<String, Object>> items = new ArrayList<>();
        int printable = 0;
        for (String recordId : normalizedIds) {
            Map<String, Object> item = new LinkedHashMap<>();
            item.put("recordId", recordId);
            Rejection rejection = rejected.get(recordId);
            if (rejection != null) {
                item.put("errorCode", rejection.code());
                item.put("errorMessage", rejection.message());
            } else {
                QrCode code = codesByRecordId.get(recordId);
                if (code != null) {
                    item.putAll(previewBody(code));
                    printable++;
                } else {
                    missingIds.add(recordId);
                    item.put("errorCode", "QR_LOADING");
                    item.put("errorMessage", "二维码正在生成中");
                }
            }
            items.add(item);
        }
        if (!missingIds.isEmpty()) {
            qrCodeBackfillService.enqueueRecordIds(
                    config.getId(),
                    config.getVersion(),
                    companyId,
                    userId,
                    authorization,
                    missingIds);
        }

        Map<String, Object> response = new LinkedHashMap<>();
        response.put("qrConfigId", String.valueOf(id));
        response.put("items", items);
        response.put("ready", printable == normalizedIds.size());
        response.put("missingCount", missingIds.size());
        return response;
    }

    /**
     * 单条数据二维码批量预览：只查本地短码，按请求顺序返回。
     */
    public Map<String, Object> previewBatch(long id, List<String> recordIds) {
        TenantGuard.requireCompanyId();
        QrConfig config = requireConfig(id);
        if (!"view_single".equals(config.getPurpose())) {
            throw new ApiException(HttpStatus.UNPROCESSABLE_ENTITY, "BATCH_PREVIEW_UNSUPPORTED", "当前配置不支持批量预览");
        }

        List<String> normalizedIds = normalizeRecordIds(recordIds);
        if (normalizedIds.isEmpty()) {
            throw new ApiException(HttpStatus.BAD_REQUEST, "TARGET_RECORD_REQUIRED", "请选择需要预览的业务数据");
        }
        Map<String, QrCode> codesByRecordId = new LinkedHashMap<>();
        for (QrCode code : qrCodeIssueService.findPreviewableBySourceRecordIds(id, normalizedIds)) {
            if (StringUtils.hasText(code.getSourceRecordId())) {
                codesByRecordId.putIfAbsent(code.getSourceRecordId(), code);
            }
        }

        List<Map<String, Object>> items = new ArrayList<>();
        for (String recordId : normalizedIds) {
            Map<String, Object> item = new LinkedHashMap<>();
            item.put("recordId", recordId);
            QrCode code = codesByRecordId.get(recordId);
            if (code == null) {
                // 异步回填尚未完成时保留原记录顺序，前端以“加载中”占位而非判定为失败。
                item.put("errorCode", "QR_LOADING");
                item.put("errorMessage", "二维码加载中");
            } else {
                item.putAll(previewBody(code));
            }
            items.add(item);
        }

        Map<String, Object> response = new LinkedHashMap<>();
        response.put("items", items);
        return response;
    }

    /**
     * 配置写库成功后再出码，避免创建或编辑请求长时间占用 HTTP 连接。
     *
     * <p>入口码默认立即签发一张；入口码「查看单条」与字段码在提交后按 100 条一批后台预热。
     * 字段码供打印模板使用，打印只读现成码，缺码入队后台补齐。</p>
     */
    private void issueOrScheduleAfterCommit(QrConfig config) {
        if (!requiresAsyncBackfill(config)) {
            qrCodeIssueService.issueForConfig(config);
            return;
        }
        long configId = config.getId();
        Integer expectedVersion = config.getVersion();
        long companyId = TenantGuard.requireCompanyId();
        Long userId = AuthContext.getUserId();
        HttpServletRequest request = currentRequest();
        String authorizationHeader = request == null ? null : request.getHeader(HttpHeaders.AUTHORIZATION);
        Runnable task = () -> qrCodeBackfillService.backfill(
                configId, expectedVersion, companyId, userId, authorizationHeader);

        if (TransactionSynchronizationManager.isSynchronizationActive()) {
            TransactionSynchronizationManager.registerSynchronization(new TransactionSynchronization() {
                @Override
                public void afterCommit() {
                    task.run();
                }
            });
        } else {
            task.run();
        }
    }

    /** 字段码、以及入口码中的「查看单条数据」，都按业务记录后台分批补齐。 */
    private static boolean requiresAsyncBackfill(QrConfig config) {
        return "field".equals(config.getGenerationMode())
                || ("entry".equals(config.getGenerationMode())
                        && "view_single".equals(config.getPurpose()));
    }

    /** 预览只读本地已有码，不在预览路径新签发。 */
    private QrCode findPreviewCode(QrConfig config, long id, String recordId) {
        if ("field".equals(config.getGenerationMode())) {
            if (!StringUtils.hasText(recordId) || "entry".equals(recordId)) {
                throw new ApiException(
                        HttpStatus.UNPROCESSABLE_ENTITY,
                        "TARGET_RECORD_REQUIRED",
                        "字段码预览必须选择业务数据");
            }
            return qrCodeIssueService.findPreviewable(id, recordId.trim());
        }
        if ("view_single".equals(config.getPurpose()) && StringUtils.hasText(recordId)) {
            return qrCodeIssueService.findPreviewable(id, recordId.trim());
        }
        return qrCodeIssueService.findFirstPreviewable(id);
    }

    /** 预览响应只返回可渲染短链；停用/异常/过期一律不在此拦截，留给扫码。 */
    private Map<String, Object> previewBody(QrCode code) {
        Map<String, Object> body = new LinkedHashMap<>();
        String url = qrCodeIssueService.buildScanUrl(code.getShortCode());
        body.put("payload", url);
        body.put("url", url);
        body.put("qrUrl", url);
        body.put("shortCode", code.getShortCode());
        body.put("status", code.getStatus());
        body.put("invalidReason", code.getInvalidReason());
        return body;
    }

    /**
     * 保存前校验：本地规则错误 + 津点云读写权限；上游资源是否存在由删除事件同步，不再主动复检。
     */
    public QrConfigValidateResponse validate(QrConfigUpsertRequest request) {
        TenantGuard.requireCompanyId();
        QrConfigValidateResponse response = new QrConfigValidateResponse();
        List<Map<String, String>> errors = collectLocalErrors(request);
        if (errors.isEmpty()) {
            HttpServletRequest httpRequest = currentRequest();
            try {
                cubeSystemService.assertConfigResourceAccess(
                        httpRequest, request.getSystemId(), request.getFormId(), null);
            } catch (ApiException ex) {
                errors.add(errorItem(ex.getCode(), ex.getMessage()));
            }
        }
        response.setErrors(errors);

        Long excludeId = parseExcludeConfigId(request.getExcludeConfigId());
        QrConfig duplicate = findDuplicateConfig(request, excludeId);
        if (duplicate != null) {
            response.setDuplicate(summaryOf(duplicate));
        }

        QrConfig sameName = findSameNameConfig(request.getName(), excludeId);
        if (sameName != null) {
            response.setSameName(summaryOf(sameName));
            List<Map<String, String>> warnings = new ArrayList<>();
            warnings.add(errorItem(
                    "DUPLICATE_NAME",
                    "配置名称“" + sameName.getName() + "”已存在"));
            response.setWarnings(warnings);
        }
        return response;
    }

    /**
     * 列表页进入后异步复检当前页配置依赖：只校验传入 ids 中 status=enabled 的配置，
     * 资源确实缺失时写 abnormal；CUBE 临时失败不改状态。
     */
    public PageResult<Map<String, Object>> revalidate(List<String> ids, HttpServletRequest request) {
        TenantGuard.requireCompanyId();
        return resourceDependencyValidationService.revalidate(ids, request);
    }

    /**
     * 创建配置：企业与津点云权限校验在事务外完成。
     * 先识别相同幂等键的重试，再检查业务配置是否重复，最后短事务写库。
     * 判重准备拒绝时再查一次同一幂等键：对端可能在两次查询之间已经提交。
     */
    public QrConfigResponse create(QrConfigUpsertRequest request, String idempotencyKey) {
        TenantGuard.requireCompanyId();
        validateRequest(request, true);
        long dataSourceId = requireCubeDataSourceId();
        HttpServletRequest httpRequest = currentRequest();
        cubeSystemService.assertConfigResourceAccess(
                httpRequest, request.getSystemId(), request.getFormId(), null);
        String suppliedClientRequestId = suppliedClientRequestId(idempotencyKey);
        if (suppliedClientRequestId != null) {
            QrConfigResponse replay = replayMatchingRequest(request, suppliedClientRequestId);
            if (replay != null) {
                return replay;
            }
        }
        QrConfig duplicate = findDuplicateConfig(request, null);
        if (duplicate != null) {
            if (suppliedClientRequestId != null) {
                QrConfigResponse replay = replayMatchingRequest(request, suppliedClientRequestId);
                if (replay != null) {
                    return replay;
                }
            }
            throw duplicateConfig(duplicate);
        }
        try {
            return self.createInTransaction(request, idempotencyKey, dataSourceId);
        } catch (DuplicateKeyException ex) {
            // 插入冲突发生在当前可重复读事务里，同事务回查看不到已提交的那一行。
            // 事务回滚后另开事务再读，同内容返回原配置，不同内容仍是幂等冲突。
            if (suppliedClientRequestId == null) {
                throw idempotencyKeyOccupied();
            }
            QrConfigResponse replay = self.replayCommittedRequest(request, suppliedClientRequestId);
            if (replay != null) {
                return replay;
            }
            throw idempotencyKeyOccupied();
        }
    }

    @Transactional
    public QrConfigResponse createInTransaction(
            QrConfigUpsertRequest request,
            String idempotencyKey,
            long dataSourceId) {
        String clientRequestId = suppliedClientRequestId(idempotencyKey);
        if (clientRequestId == null) {
            clientRequestId = "auto-" + System.currentTimeMillis();
        }

        List<String> acquiredLocks = new ArrayList<>();
        try {
            for (String lockName : businessDuplicateLockNames(request)) {
                if (!acquireBusinessLock(lockName)) {
                    assertNoDuplicateConfig(request, null);
                    throw new ApiException(HttpStatus.CONFLICT, "DUPLICATE_CONFIG", "相同配置正在保存，请稍后重试");
                }
                acquiredLocks.add(lockName);
            }
            if (TransactionSynchronizationManager.isSynchronizationActive()) {
                List<String> toRelease = List.copyOf(acquiredLocks);
                TransactionSynchronizationManager.registerSynchronization(new TransactionSynchronization() {
                    @Override
                    public void afterCompletion(int status) {
                        releaseBusinessLocks(toRelease);
                    }
                });
                acquiredLocks.clear();
            }
            return insertCreatedConfig(request, clientRequestId, dataSourceId);
        } finally {
            releaseBusinessLocks(acquiredLocks);
        }
    }

    private QrConfigResponse insertCreatedConfig(
            QrConfigUpsertRequest request,
            String clientRequestId,
            long dataSourceId) {
        QrConfigResponse replay = replayMatchingRequest(request, clientRequestId);
        if (replay != null) {
            return replay;
        }
        QrConfig duplicate = findDuplicateConfig(request, null);
        if (duplicate != null) {
            if (clientRequestId.equals(duplicate.getClientRequestId())) {
                assertSameIdempotentContent(duplicate, request);
                return toResponse(duplicate, true);
            }
            throw duplicateConfig(duplicate);
        }

        QrConfig entity = new QrConfig();
        applyRequest(entity, request);
        entity.setClientRequestId(clientRequestId);
        entity.setDataSourceId(dataSourceId);
        entity.setStatus("enabled");
        entity.setAbnormalReason(null);
        entity.setVersion(1);
        entity.setScanCount(0L);
        applyOperatorAsCreator(entity);
        entity.setCreatedAt(LocalDateTime.now());
        entity.setUpdatedAt(LocalDateTime.now());

        configMapper.insert(entity);

        replaceChildren(entity.getId(), request);
        QrConfig created = requireConfig(entity.getId());
        issueOrScheduleAfterCommit(created);
        configOperationLogService.record(
                created.getId(),
                ConfigOperationLogService.ACTION_CREATE,
                created.getCreatedBy(),
                created.getCreatedByName(),
                "创建配置");
        return toResponse(created, true);
    }

    /**
     * 在新事务中回读已提交的幂等记录。
     * 不能沿用插入失败的那个事务，否则可重复读快照仍看不到对方刚提交的配置。
     */
    @Transactional(propagation = Propagation.REQUIRES_NEW, readOnly = true)
    public QrConfigResponse replayCommittedRequest(QrConfigUpsertRequest request, String clientRequestId) {
        return replayMatchingRequest(request, clientRequestId);
    }

    private static ApiException idempotencyKeyOccupied() {
        return new ApiException(
                HttpStatus.CONFLICT,
                "IDEMPOTENCY_CONFLICT",
                "幂等键冲突，请更换请求标识后重试");
    }

    /** 客户端传入的幂等键；空白视为未提供，由调用方生成一次性标识。 */
    private static String suppliedClientRequestId(String idempotencyKey) {
        if (!StringUtils.hasText(idempotencyKey)) {
            return null;
        }
        return idempotencyKey.trim();
    }

    /**
     * 同一幂等键已落库时：内容与本次请求一致则返回原配置，不一致则明确冲突。
     * 未命中返回 null。命中后不再签码、补码或写创建日志。
     */
    private QrConfigResponse replayMatchingRequest(QrConfigUpsertRequest request, String clientRequestId) {
        QrConfig existing = configMapper.selectOne(new LambdaQueryWrapper<QrConfig>()
                .eq(QrConfig::getClientRequestId, clientRequestId)
                .last("LIMIT 1"));
        if (existing == null) {
            return null;
        }
        assertSameIdempotentContent(existing, request);
        return toResponse(existing, true);
    }

    /** 比较本次请求与已落库配置的业务内容，避免把另一次创建的结果当成这次请求的结果。 */
    private void assertSameIdempotentContent(QrConfig existing, QrConfigUpsertRequest request) {
        QrConfig expected = new QrConfig();
        applyRequest(expected, request);
        boolean same = Objects.equals(existing.getName(), expected.getName())
                && Objects.equals(existing.getGenerationMode(), expected.getGenerationMode())
                && Objects.equals(existing.getPurpose(), expected.getPurpose())
                && Objects.equals(existing.getSourceSystemId(), expected.getSourceSystemId())
                && Objects.equals(existing.getSourceSystemName(), expected.getSourceSystemName())
                && Objects.equals(existing.getSourceFormId(), expected.getSourceFormId())
                && Objects.equals(existing.getSourceFormName(), expected.getSourceFormName())
                && Objects.equals(existing.getSourceFieldId(), expected.getSourceFieldId())
                && Objects.equals(existing.getSourceFieldName(), expected.getSourceFieldName())
                && Objects.equals(existing.getSourceFieldCode(), expected.getSourceFieldCode())
                && Objects.equals(existing.getJumpUrl(), expected.getJumpUrl())
                && Objects.equals(existing.getExpiryPolicy(), expected.getExpiryPolicy())
                && Objects.equals(existing.getValidDays(), expected.getValidDays())
                && sameExpiryDate(existing, expected)
                && Objects.equals(storedDisplayContent(existing.getId()), requestedDisplayContent(request, expected))
                && Objects.equals(storedRecordContent(existing.getId()), requestedRecordContent(request, expected));
        if (!same) {
            throw new ApiException(
                    HttpStatus.CONFLICT,
                    "IDEMPOTENCY_CONFLICT",
                    "幂等键已对应不同的创建内容，请更换请求标识后重试");
        }
    }

    /** days 的过期时间按保存当时重算，只比较截止日期策略下的日期。 */
    private static boolean sameExpiryDate(QrConfig existing, QrConfig expected) {
        if (!"date".equals(expected.getExpiryPolicy())) {
            return true;
        }
        LocalDate existingDate = existing.getExpiresAt() == null ? null : existing.getExpiresAt().toLocalDate();
        LocalDate expectedDate = expected.getExpiresAt() == null ? null : expected.getExpiresAt().toLocalDate();
        return Objects.equals(existingDate, expectedDate);
    }

    private List<IdempotentDisplay> requestedDisplayContent(QrConfigUpsertRequest request, QrConfig normalized) {
        if (!"field".equals(normalized.getGenerationMode()) || request.getDisplayFields() == null) {
            return List.of();
        }
        List<IdempotentDisplay> items = new ArrayList<>();
        int order = 0;
        for (DisplayFieldRequest field : request.getDisplayFields()) {
            if (field == null) {
                continue;
            }
            String mode = DisplayFieldNameMode.storedMode(field.getType());
            String sourceFieldId = blankToNull(field.getSourceFieldId());
            String sourceFieldName = DisplayFieldNameMode.trim(firstNonBlank(
                    field.getSourceFieldName(), field.getLabel()));
            if (mode == null || sourceFieldId == null || sourceFieldName.isEmpty()) {
                continue;
            }
            items.add(new IdempotentDisplay(
                    order++,
                    mode,
                    sourceFieldId,
                    sourceFieldName,
                    displayLabelOf(mode, field, sourceFieldName)));
        }
        return items;
    }

    private List<IdempotentDisplay> storedDisplayContent(long configId) {
        List<QrConfigDisplayField> fields = displayFieldMapper.selectList(
                new LambdaQueryWrapper<QrConfigDisplayField>()
                        .eq(QrConfigDisplayField::getConfigId, configId)
                        .orderByAsc(QrConfigDisplayField::getSortOrder)
                        .orderByAsc(QrConfigDisplayField::getId));
        if (fields == null || fields.isEmpty()) {
            return List.of();
        }
        List<IdempotentDisplay> items = new ArrayList<>();
        for (QrConfigDisplayField field : fields) {
            if (field == null || !StringUtils.hasText(field.getSourceFieldId())) {
                continue;
            }
            items.add(new IdempotentDisplay(
                    field.getSortOrder() == null ? 0 : field.getSortOrder(),
                    field.getItemType(),
                    field.getSourceFieldId().trim(),
                    DisplayFieldNameMode.trim(field.getSourceFieldName()),
                    DisplayFieldNameMode.trim(field.getDisplayLabel())));
        }
        return items;
    }

    private List<IdempotentRecord> requestedRecordContent(QrConfigUpsertRequest request, QrConfig normalized) {
        if (!"view_single".equals(normalized.getPurpose())) {
            return List.of();
        }
        List<IdempotentRecord> items = new ArrayList<>();
        int order = 0;
        for (TargetRecordRequest record : normalizedTargetRecords(request.getTargetRecords())) {
            String recordId = record.getId().trim();
            String label = StringUtils.hasText(record.getName()) ? record.getName().trim() : recordId;
            items.add(new IdempotentRecord(order++, recordId, label));
        }
        return items;
    }

    private List<IdempotentRecord> storedRecordContent(long configId) {
        List<QrConfigTargetRecord> records = targetRecordMapper.selectList(
                new LambdaQueryWrapper<QrConfigTargetRecord>()
                        .eq(QrConfigTargetRecord::getConfigId, configId)
                        .orderByAsc(QrConfigTargetRecord::getSortOrder)
                        .orderByAsc(QrConfigTargetRecord::getId));
        if (records == null || records.isEmpty()) {
            return List.of();
        }
        List<IdempotentRecord> items = new ArrayList<>();
        for (QrConfigTargetRecord record : records) {
            if (record == null || !StringUtils.hasText(record.getSourceRecordId())) {
                continue;
            }
            items.add(new IdempotentRecord(
                    record.getSortOrder() == null ? 0 : record.getSortOrder(),
                    record.getSourceRecordId().trim(),
                    record.getRecordLabel() == null ? "" : record.getRecordLabel()));
        }
        return items;
    }

    private record IdempotentDisplay(
            int order, String mode, String fieldId, String sourceName, String label) {
    }

    private record IdempotentRecord(int order, String recordId, String label) {
    }

    /**
     * 更新配置：资源访问权限在事务外；写库与重签短码在短事务内。
     */
    public QrConfigResponse update(long id, QrConfigUpsertRequest request) {
        TenantGuard.requireCompanyId();
        validateRequest(request, false);
        assertNoDuplicateConfig(request, id);
        QrConfig entity = requireConfig(id);
        assertVersion(entity, request.getVersion());
        HttpServletRequest httpRequest = currentRequest();
        cubeSystemService.assertConfigResourceAccess(
                httpRequest, request.getSystemId(), request.getFormId(), null);
        return self.updateInTransaction(id, request);
    }

    @Transactional
    public QrConfigResponse updateInTransaction(long id, QrConfigUpsertRequest request) {
        QrConfig entity = requireConfig(id);
        assertVersion(entity, request.getVersion());
        boolean repairing = "abnormal".equalsIgnoreCase(entity.getStatus());
        String beforeFingerprint = fingerprintOfEntity(entity);

        applyRequest(entity, request);
        if (repairing) {
            entity.setStatus(moduleLock != null && moduleLock.isLocked(id) ? "disabled" : "enabled"); // 没买的功能修好也不开
            entity.setAbnormalReason(null);
        }
        applyOperatorAsUpdater(entity);
        entity.setUpdatedAt(LocalDateTime.now());

        int rows = configMapper.updateById(entity);
        if (rows == 0) {
            throw new ApiException(HttpStatus.CONFLICT, "VERSION_CONFLICT", "配置已被他人修改");
        }
        TargetRecordChange recordChange = replaceChildren(id, request);
        QrConfig updated = requireConfig(id);
        // 指纹不含名称和查看单条记录列表：仅名称、顺序、记录增减不整批重签。
        // 系统/表单/用途/有效期等规则变化仍作废全部有效码并按当前绑定补签。
        if (!Objects.equals(beforeFingerprint, fingerprintOfEntity(updated))) {
            qrCodeIssueService.invalidateActiveByConfigId(id, QrCodeIssueService.REASON_CONFIG_UPDATED);
            issueOrScheduleAfterCommit(updated);
        } else if ("entry".equals(updated.getGenerationMode()) && "view_single".equals(updated.getPurpose())) {
            if (!recordChange.removedIds().isEmpty()) {
                qrCodeIssueService.invalidateActiveBySourceRecordIds(
                        id, recordChange.removedIds(), QrCodeIssueService.REASON_CONFIG_UPDATED);
            }
            // 版本号已变化，先前排队的补码会退出。即使本次没有新增记录，也要再安排一次，
            // 补上仍被选中但还没有有效码的记录。已有有效码由补码任务自行跳过。
            issueOrScheduleAfterCommit(updated);
        }
        if (repairing) {
            configOperationLogService.record(
                    updated.getId(),
                    ConfigOperationLogService.ACTION_REPAIR,
                    updated.getUpdatedBy(),
                    updated.getUpdatedByName(),
                    "修复并启用配置");
        } else {
            configOperationLogService.record(
                    updated.getId(),
                    ConfigOperationLogService.ACTION_UPDATE,
                    updated.getUpdatedBy(),
                    updated.getUpdatedByName(),
                    "编辑配置");
        }
        return toResponse(updated, true);
    }

    /** 启用或停用配置；异常配置必须先修复，并通过版本号避免并发覆盖。 */
    public QrConfigResponse changeStatus(long id, boolean enable, Integer version) {
        TenantGuard.requireCompanyId();
        QrConfig entity = requireConfig(id);
        assertVersion(entity, version);
        if (enable && "abnormal".equals(entity.getStatus())) {
            throw new ApiException(HttpStatus.UNPROCESSABLE_ENTITY, "ABNORMAL_CONFIG", "异常配置必须先修复");
        }
        return self.changeStatusInTransaction(id, enable, version);
    }

    @Transactional
    public QrConfigResponse changeStatusInTransaction(long id, boolean enable, Integer version) {
        QrConfig entity = requireConfig(id);
        assertVersion(entity, version);
        if (enable && "abnormal".equals(entity.getStatus())) {
            throw new ApiException(HttpStatus.UNPROCESSABLE_ENTITY, "ABNORMAL_CONFIG", "异常配置必须先修复");
        }
        if (enable && moduleLock != null) {
            moduleLock.assertOpen(id);
        }
        entity.setStatus(enable ? "enabled" : "disabled");
        if (enable) {
            entity.setAbnormalReason(null);
        }
        applyOperatorAsUpdater(entity);
        entity.setUpdatedAt(LocalDateTime.now());
        if (configMapper.updateById(entity) == 0) {
            throw new ApiException(HttpStatus.CONFLICT, "VERSION_CONFLICT", "配置已被他人修改");
        }
        QrConfig saved = requireConfig(id);
        configOperationLogService.record(
                saved.getId(),
                enable ? ConfigOperationLogService.ACTION_ENABLE : ConfigOperationLogService.ACTION_DISABLE,
                saved.getUpdatedBy(),
                saved.getUpdatedByName(),
                enable ? "启用配置" : "停用配置");
        return toResponse(saved, true);
    }

    /** 按版本号删除二维码配置。 */
    @Transactional
    public void remove(long id, Integer version) {
        TenantGuard.requireCompanyId();
        QrConfig entity = requireConfig(id);
        authService.assertCurrentQrStudioPermission();
        assertVersion(entity, version);

        LocalDateTime deletedAt = LocalDateTime.now();
        displayFieldMapper.delete(new LambdaQueryWrapper<QrConfigDisplayField>()
                .eq(QrConfigDisplayField::getConfigId, id));
        targetRecordMapper.delete(new LambdaQueryWrapper<QrConfigTargetRecord>()
                .eq(QrConfigTargetRecord::getConfigId, id));
        qrCodeIssueService.revokeByConfigId(id);
        qrCodeMapper.update(null, new LambdaUpdateWrapper<QrCode>()
                .eq(QrCode::getConfigId, id)
                .set(QrCode::getStatus, "invalid")
                .set(QrCode::getInvalidReason, "CONFIG_DELETED")
                .set(QrCode::getInvalidatedAt, deletedAt)
                .set(QrCode::getUpdatedAt, deletedAt)
                .set(QrCode::getDeletedAt, deletedAt));

        entity.setStatus("disabled");
        applyOperatorAsUpdater(entity);
        entity.setUpdatedAt(deletedAt);
        if (configMapper.updateById(entity) == 0) {
            throw new ApiException(HttpStatus.CONFLICT, "VERSION_CONFLICT", "配置已被他人修改");
        }
        // 先写审计日志再软删，保证外键仍指向存在的配置行
        configOperationLogService.record(
                id,
                ConfigOperationLogService.ACTION_DELETE,
                entity.getUpdatedBy(),
                entity.getUpdatedByName(),
                "删除配置");
        if (configMapper.deleteById(entity) == 0) {
            throw new ApiException(HttpStatus.CONFLICT, "VERSION_CONFLICT", "配置已被他人修改");
        }
    }

    /**
     * 重建展示字段；查看单条的记录绑定按增删改同步，保留仍勾选记录的主键。
     */
    private TargetRecordChange replaceChildren(long configId, QrConfigUpsertRequest request) {
        replaceDisplayFields(configId, request);
        return syncTargetRecords(configId, request);
    }

    private void replaceDisplayFields(long configId, QrConfigUpsertRequest request) {
        displayFieldMapper.delete(new LambdaQueryWrapper<QrConfigDisplayField>()
                .eq(QrConfigDisplayField::getConfigId, configId));
        List<DisplayFieldRequest> fields = request.getDisplayFields();
        if (!"field".equals(request.getGenerationMode()) || fields == null) {
            return;
        }
        int order = 0;
        for (DisplayFieldRequest field : fields) {
            if (field == null) {
                continue;
            }
            String mode = DisplayFieldNameMode.storedMode(field.getType());
            String sourceFieldId = blankToNull(field.getSourceFieldId());
            String sourceFieldName = DisplayFieldNameMode.trim(firstNonBlank(
                    field.getSourceFieldName(), field.getLabel()));
            if (mode == null || sourceFieldId == null || sourceFieldName.isEmpty()) {
                continue;
            }
            QrConfigDisplayField row = new QrConfigDisplayField();
            row.setConfigId(configId);
            row.setItemType(mode);
            row.setSourceFieldId(sourceFieldId);
            row.setSourceFieldName(sourceFieldName);
            row.setDisplayLabel(displayLabelOf(mode, field, sourceFieldName));
            row.setSortOrder(order++);
            row.setCreatedAt(LocalDateTime.now());
            row.setUpdatedAt(LocalDateTime.now());
            displayFieldMapper.insert(row);
        }
    }

    /**
     * 按记录 ID 集合同步绑定：新增插入、移除软删、保留行只更新名称和顺序。
     * 不在此签发或恢复二维码，避免把已失效历史码重新激活。
     */
    private TargetRecordChange syncTargetRecords(long configId, QrConfigUpsertRequest request) {
        List<QrConfigTargetRecord> existing = targetRecordMapper.selectList(
                new LambdaQueryWrapper<QrConfigTargetRecord>()
                        .eq(QrConfigTargetRecord::getConfigId, configId)
                        .orderByAsc(QrConfigTargetRecord::getSortOrder)
                        .orderByAsc(QrConfigTargetRecord::getId));
        if (!"view_single".equals(request.getPurpose())) {
            if (!existing.isEmpty()) {
                targetRecordMapper.delete(new LambdaQueryWrapper<QrConfigTargetRecord>()
                        .eq(QrConfigTargetRecord::getConfigId, configId));
            }
            return TargetRecordChange.none();
        }

        List<TargetRecordRequest> requested = normalizedTargetRecords(request.getTargetRecords());
        Map<String, QrConfigTargetRecord> existingByRecordId = new LinkedHashMap<>();
        for (QrConfigTargetRecord row : existing) {
            if (row == null || !StringUtils.hasText(row.getSourceRecordId())) {
                continue;
            }
            existingByRecordId.putIfAbsent(row.getSourceRecordId().trim(), row);
        }

        Set<String> requestedIds = new LinkedHashSet<>();
        List<String> addedIds = new ArrayList<>();
        int order = 0;
        LocalDateTime now = LocalDateTime.now();
        for (TargetRecordRequest record : requested) {
            String recordId = record.getId().trim();
            requestedIds.add(recordId);
            String label = StringUtils.hasText(record.getName()) ? record.getName().trim() : recordId;
            QrConfigTargetRecord current = existingByRecordId.get(recordId);
            if (current == null) {
                QrConfigTargetRecord row = new QrConfigTargetRecord();
                row.setConfigId(configId);
                row.setSourceRecordId(recordId);
                row.setRecordLabel(label);
                row.setSortOrder(order++);
                row.setCreatedAt(now);
                row.setUpdatedAt(now);
                targetRecordMapper.insert(row);
                addedIds.add(recordId);
                continue;
            }
            if (!Objects.equals(current.getSortOrder(), order)
                    || !Objects.equals(current.getRecordLabel(), label)) {
                current.setRecordLabel(label);
                current.setSortOrder(order);
                current.setUpdatedAt(now);
                targetRecordMapper.updateById(current);
            }
            order++;
        }

        List<String> removedIds = new ArrayList<>();
        for (QrConfigTargetRecord row : existing) {
            if (row == null || row.getId() == null || !StringUtils.hasText(row.getSourceRecordId())) {
                continue;
            }
            String recordId = row.getSourceRecordId().trim();
            if (!requestedIds.contains(recordId)) {
                targetRecordMapper.deleteById(row.getId());
                removedIds.add(recordId);
            }
        }
        return new TargetRecordChange(addedIds, removedIds);
    }

    private static List<TargetRecordRequest> normalizedTargetRecords(List<TargetRecordRequest> records) {
        if (records == null || records.isEmpty()) {
            return List.of();
        }
        Map<String, TargetRecordRequest> unique = new LinkedHashMap<>();
        for (TargetRecordRequest record : records) {
            if (record == null || !StringUtils.hasText(record.getId())) {
                continue;
            }
            unique.putIfAbsent(record.getId().trim(), record);
        }
        return new ArrayList<>(unique.values());
    }

    private record TargetRecordChange(List<String> addedIds, List<String> removedIds) {
        static TargetRecordChange none() {
            return new TargetRecordChange(List.of(), List.of());
        }
    }

    /** 将请求字段映射到主表实体，并根据用途计算跳转地址和有效期。 */
    private void applyRequest(QrConfig entity, QrConfigUpsertRequest request) {
        entity.setName(request.getName().trim());
        entity.setGenerationMode(request.getGenerationMode().trim());
        String purpose = request.getPurpose().trim();
        if ("entry".equals(entity.getGenerationMode())) {
            purpose = QrConfigPrintMetadata.normalizeEntryPurpose(purpose);
        }
        entity.setPurpose(purpose);
        entity.setSourceSystemId(request.getSystemId().trim());
        entity.setSourceSystemName(firstNonBlank(request.getSystemName(), request.getSystemId()));
        entity.setSourceFormId(blankToNull(request.getFormId()));
        entity.setSourceFormName(blankToNull(request.getFormName()));
        if ("field".equals(entity.getGenerationMode())) {
            entity.setSourceFieldId(request.getSourceFieldId().trim());
            entity.setSourceFieldName(firstNonBlank(request.getSourceFieldName(), request.getSourceFieldId()));
            entity.setSourceFieldCode(blankToNull(request.getSourceFieldCode()));
        } else {
            entity.setSourceFieldId(null);
            entity.setSourceFieldName(null);
            entity.setSourceFieldCode(null);
        }
        if ("jump".equals(entity.getPurpose())) {
            entity.setJumpUrl(request.getJumpUrl().trim());
        } else {
            entity.setJumpUrl(null);
        }
        entity.setExpiryPolicy(request.getExpiryPolicy().trim());
        if ("days".equals(entity.getExpiryPolicy())) {
            int days = normalizeValidDays(request.getValidDays());
            entity.setValidDays(days);
            entity.setExpiresAt(LocalDateTime.now().plusDays(days));
        } else if ("date".equals(entity.getExpiryPolicy())) {
            entity.setValidDays(null);
            entity.setExpiresAt(parseExpiresAt(request.getExpiresAt()));
        } else {
            entity.setValidDays(null);
            entity.setExpiresAt(null);
        }
    }

    /**
     * 校验生成方式、扫码用途、表单绑定、目标记录、跳转地址和有效期等跨字段规则。
     */
    private void validateRequest(QrConfigUpsertRequest request, boolean creating) {
        List<Map<String, String>> errors = collectLocalErrors(request);
        if (!errors.isEmpty()) {
            Map<String, String> first = errors.get(0);
            throw new ApiException(
                    HttpStatus.UNPROCESSABLE_ENTITY,
                    first.get("code"),
                    first.get("message"));
        }
        if (!creating && request.getVersion() == null) {
            throw new ApiException(HttpStatus.UNPROCESSABLE_ENTITY, "MISSING_VERSION", "缺少版本号");
        }
    }

    /** 收集不依赖 CUBE 的本地校验错误，供 validate 接口与写接口共用。 */
    private List<Map<String, String>> collectLocalErrors(QrConfigUpsertRequest request) {
        List<Map<String, String>> errors = new ArrayList<>();
        if (request == null) {
            errors.add(errorItem("INVALID_REQUEST", "请求体不能为空"));
            return errors;
        }
        if (!StringUtils.hasText(request.getName())) {
            errors.add(errorItem("MISSING_NAME", "配置名称必填"));
        }
        if (!StringUtils.hasText(request.getSystemId())) {
            errors.add(errorItem("MISSING_SYSTEM", "关联系统必选"));
        }
        if (!StringUtils.hasText(request.getGenerationMode())
                || !Set.of("entry", "field").contains(request.getGenerationMode())) {
            errors.add(errorItem("INVALID_MODE", "生成方式无效"));
        }
        if (!StringUtils.hasText(request.getPurpose())
                || !Set.of("system_entry", "create", "view_list", "view_single", "view", "jump")
                        .contains(request.getPurpose())) {
            errors.add(errorItem("INVALID_PURPOSE", "扫码用途无效"));
        }
        if (!StringUtils.hasText(request.getExpiryPolicy())
                || !Set.of("form_disabled", "days", "permanent", "date").contains(request.getExpiryPolicy())) {
            errors.add(errorItem("INVALID_EXPIRY", "失效规则无效"));
        }
        if ("field".equals(request.getGenerationMode()) && !StringUtils.hasText(request.getSourceFieldId())) {
            errors.add(errorItem("MISSING_SOURCE_FIELD", "字段码必须选择编码来源字段"));
        }
        if (("field".equals(request.getGenerationMode())
                || "create".equals(request.getPurpose())
                || "view_list".equals(request.getPurpose())
                || "view_single".equals(request.getPurpose())
                || "view".equals(request.getPurpose()))
                && !StringUtils.hasText(request.getFormId())) {
            errors.add(errorItem("MISSING_FORM", "该用途必须选择表单"));
        }
        if ("jump".equals(request.getPurpose())) {
            if (!isAllowedJumpUrl(request.getJumpUrl())) {
                errors.add(errorItem("INVALID_JUMP_URL", "跳转链接必须使用完整的 http:// 或 https:// 地址"));
            }
        }
        if ("view_single".equals(request.getPurpose())) {
            boolean hasRecord = request.getTargetRecords() != null
                    && request.getTargetRecords().stream()
                            .anyMatch(item -> item != null && StringUtils.hasText(item.getId()));
            if (!hasRecord) {
                errors.add(errorItem("TARGET_RECORD_REQUIRED", "请选择至少一条业务数据"));
            }
        }
        if ("field".equals(request.getGenerationMode()) && request.getDisplayFields() != null) {
            for (DisplayFieldRequest field : request.getDisplayFields()) {
                if (field == null) {
                    continue;
                }
                if ("fixed".equalsIgnoreCase(field.getType()) || "固定值".equals(field.getType())) {
                    errors.add(errorItem("LEGACY_FIXED_DISPLAY_FIELD", "历史固定值展示项不能直接保存，请改为绑定表单字段"));
                    break;
                }
                if (!DisplayFieldNameMode.isAcceptedRequest(field.getType())) {
                    errors.add(errorItem("INVALID_DISPLAY_FIELD_MODE", "展示字段名称模式无效"));
                    break;
                }
                if (!StringUtils.hasText(field.getSourceFieldId())
                        || DisplayFieldNameMode.trim(firstNonBlank(field.getSourceFieldName(), field.getLabel())).isEmpty()) {
                    errors.add(errorItem("MISSING_DISPLAY_FIELD", "展示字段必须绑定来源字段"));
                    break;
                }
                if (DisplayFieldNameMode.isCustomRequest(field.getType())
                        && DisplayFieldNameMode.trim(firstNonBlank(field.getLabel(), field.getValue())).isEmpty()) {
                    errors.add(errorItem("MISSING_DISPLAY_LABEL", "请填写自定义名称"));
                    break;
                }
            }
        }
        if ("date".equals(request.getExpiryPolicy())) {
            if (!StringUtils.hasText(request.getExpiresAt())) {
                errors.add(errorItem("INVALID_EXPIRES_AT", "截止日期不能早于今天"));
            } else {
                try {
                    LocalDate expires = LocalDate.parse(request.getExpiresAt().trim().substring(0, 10), DATE);
                    if (expires.isBefore(LocalDate.now())) {
                        errors.add(errorItem("INVALID_EXPIRES_AT", "截止日期不能早于今天"));
                    }
                } catch (Exception ex) {
                    errors.add(errorItem("INVALID_EXPIRES_AT", "截止日期格式无效"));
                }
            }
        }
        return errors;
    }

    private void assertNoDuplicateConfig(QrConfigUpsertRequest request, Long excludeId) {
        QrConfig duplicate = findDuplicateConfig(request, excludeId);
        if (duplicate != null) {
            throw duplicateConfig(duplicate);
        }
    }

    private static ApiException duplicateConfig(QrConfig duplicate) {
        return new ApiException(
                HttpStatus.CONFLICT,
                "DUPLICATE_CONFIG",
                "已存在相同二维码配置“" + duplicate.getName() + "”");
    }

    /**
     * 业务判重会认定相同的请求必须有交集锁。
     * 字段码不把用途写进锁；字段 ID 和字段编码各一把，按固定顺序加锁。
     * 展示字段、顺序、自定义名称或有效期不同则签名不同，可以另存。
     */
    List<String> businessDuplicateLockNames(QrConfigUpsertRequest request) {
        String mode = request.getGenerationMode().trim();
        long companyId = TenantGuard.requireCompanyId();
        if ("field".equals(mode)) {
            String scope = companyId + "\nfield\n"
                    + request.getSystemId().trim() + "\n"
                    + blankToNull(request.getFormId()) + "\n"
                    + fieldDuplicateSignature(request);
            List<String> names = new ArrayList<>();
            String fieldId = trimToNull(request.getSourceFieldId());
            String fieldCode = trimToNull(request.getSourceFieldCode());
            if (fieldId != null) {
                names.add(lockName(scope + "\nid:" + fieldId));
            }
            if (fieldCode != null) {
                names.add(lockName(scope + "\ncode:" + fieldCode));
            }
            if (names.isEmpty()) {
                names.add(lockName(scope));
            }
            names.sort(null);
            return names;
        }
        return List.of(lockName(companyId + "\n" + entryLockMaterial(request)));
    }

    private String entryLockMaterial(QrConfigUpsertRequest request) {
        String purpose = request.getPurpose().trim();
        purpose = QrConfigPrintMetadata.normalizeEntryPurpose(purpose);
        String formId = "system_entry".equals(purpose) || "jump".equals(purpose)
                ? ""
                : String.valueOf(blankToNull(request.getFormId()));
        StringBuilder material = new StringBuilder()
                .append("entry").append('\n')
                .append(purpose).append('\n')
                .append(request.getSystemId().trim()).append('\n')
                .append(formId);
        if ("view_single".equals(purpose)) {
            material.append('\n').append(sortedTargetRecordIds(request.getTargetRecords()));
        } else if ("jump".equals(purpose)) {
            material.append('\n').append(normalizeJumpUrl(request.getJumpUrl()));
        }
        return material.toString();
    }

    private static String lockName(String material) {
        try {
            byte[] hash = MessageDigest.getInstance("SHA-256").digest(material.getBytes(StandardCharsets.UTF_8));
            StringBuilder name = new StringBuilder("qrdup:");
            for (int i = 0; i < 16; i++) {
                name.append(String.format("%02x", hash[i]));
            }
            return name.toString();
        } catch (NoSuchAlgorithmException ex) {
            throw new IllegalStateException("业务判重锁名称计算失败", ex);
        }
    }

    private boolean acquireBusinessLock(String name) {
        Integer result = configMapper.acquireBusinessLock(name, BUSINESS_LOCK_TIMEOUT_SECONDS);
        return result != null && result == 1;
    }

    private void releaseBusinessLocks(List<String> names) {
        for (int i = names.size() - 1; i >= 0; i--) {
            try {
                configMapper.releaseBusinessLock(names.get(i));
            } catch (RuntimeException ignored) {
                // 连接归还后 MySQL 会释放未释放的命名锁，不能因此覆盖创建结果。
            }
        }
    }

    private QrConfig findDuplicateConfig(QrConfigUpsertRequest request, Long excludeId) {
        if (request == null
                || !StringUtils.hasText(request.getSystemId())
                || !StringUtils.hasText(request.getGenerationMode())
                || !StringUtils.hasText(request.getPurpose())) {
            return null;
        }
        String mode = request.getGenerationMode().trim();
        String purpose = request.getPurpose().trim();
        if ("entry".equals(mode)) {
            purpose = QrConfigPrintMetadata.normalizeEntryPurpose(purpose);
        }
        String systemId = request.getSystemId().trim();

        if ("field".equals(mode)) {
            return findDuplicateFieldConfig(request, excludeId, systemId);
        }
        if (!"entry".equals(mode)) {
            return null;
        }

        return switch (purpose) {
            case "system_entry" -> findFirstMatching(
                    baseDuplicateQuery(systemId, excludeId)
                            .eq(QrConfig::getGenerationMode, "entry")
                            .eq(QrConfig::getPurpose, "system_entry"));
            case "create" -> findFirstMatching(
                    baseDuplicateQuery(systemId, excludeId)
                            .eq(QrConfig::getGenerationMode, "entry")
                            .eq(QrConfig::getPurpose, "create")
                            .eq(QrConfig::getSourceFormId, requireFormId(request)));
            case "view_list" -> findFirstMatching(
                    baseDuplicateQuery(systemId, excludeId)
                            .eq(QrConfig::getGenerationMode, "entry")
                            .in(QrConfig::getPurpose, Set.of("view_list", "view"))
                            .eq(QrConfig::getSourceFormId, requireFormId(request)));
            case "view_single" -> findDuplicateViewSingle(request, excludeId, systemId);
            case "jump" -> findFirstMatching(
                    baseDuplicateQuery(systemId, excludeId)
                            .eq(QrConfig::getGenerationMode, "entry")
                            .eq(QrConfig::getPurpose, "jump")
                            .eq(QrConfig::getJumpUrl, normalizeJumpUrl(request.getJumpUrl())));
            default -> null;
        };
    }

    private QrConfig findDuplicateFieldConfig(
            QrConfigUpsertRequest request, Long excludeId, String systemId) {
        String formId = requireFormId(request);
        String requestFieldId = trimToNull(request.getSourceFieldId());
        String requestFieldCode = trimToNull(request.getSourceFieldCode());
        String requestSignature = fieldDuplicateSignature(request);
        LambdaQueryWrapper<QrConfig> query = baseDuplicateQuery(systemId, excludeId)
                .eq(QrConfig::getGenerationMode, "field")
                .eq(QrConfig::getSourceFormId, formId);
        for (QrConfig candidate : configMapper.selectList(query)) {
            if (candidate == null || (excludeId != null && excludeId.equals(candidate.getId()))) {
                continue;
            }
            if (!matchesFieldIdentity(candidate, requestFieldId, requestFieldCode)) {
                continue;
            }
            if (requestSignature.equals(fieldDuplicateSignature(candidate))) {
                return candidate;
            }
        }
        return null;
    }

    /**
     * 字段码判重签名：展示字段标识、名称模式、顺序和有效期。
     * field_name 不比较保存时的名称快照；custom 才比较自定义显示名称。
     * 不包含配置名称，也不参与已打印二维码是否失效的指纹。
     */
    private String fieldDuplicateSignature(QrConfigUpsertRequest request) {
        Map<String, Object> signature = new LinkedHashMap<>();
        signature.put("displayFields", displayDuplicateItems(request.getDisplayFields()));
        putExpiryFingerprint(
                signature,
                trimToNull(request.getExpiryPolicy()),
                request.getValidDays(),
                request.getExpiresAt());
        return writeFingerprint(signature);
    }

    private String fieldDuplicateSignature(QrConfig entity) {
        Map<String, Object> signature = new LinkedHashMap<>();
        signature.put("displayFields", displayDuplicateItems(entity.getId()));
        putExpiryFingerprint(
                signature,
                entity.getExpiryPolicy(),
                entity.getValidDays(),
                entity.getExpiresAt() == null ? null : DATE.format(entity.getExpiresAt().toLocalDate()));
        return writeFingerprint(signature);
    }

    private List<Map<String, Object>> displayDuplicateItems(List<DisplayFieldRequest> fields) {
        if (fields == null || fields.isEmpty()) {
            return List.of();
        }
        List<Map<String, Object>> items = new ArrayList<>();
        int order = 0;
        for (DisplayFieldRequest field : fields) {
            if (field == null) {
                continue;
            }
            String mode = DisplayFieldNameMode.storedMode(field.getType());
            String sourceFieldId = trimToNull(field.getSourceFieldId());
            String sourceFieldName = DisplayFieldNameMode.trim(firstNonBlank(
                    field.getSourceFieldName(), field.getLabel()));
            if (mode == null || sourceFieldId == null || sourceFieldName.isEmpty()) {
                continue;
            }
            items.add(displayDuplicateItem(
                    sourceFieldId, mode, displayLabelOf(mode, field, sourceFieldName), order++));
        }
        return items;
    }

    private List<Map<String, Object>> displayDuplicateItems(long configId) {
        List<QrConfigDisplayField> fields = displayFieldMapper.selectList(
                new LambdaQueryWrapper<QrConfigDisplayField>()
                        .eq(QrConfigDisplayField::getConfigId, configId)
                        .orderByAsc(QrConfigDisplayField::getSortOrder)
                        .orderByAsc(QrConfigDisplayField::getId));
        if (fields == null || fields.isEmpty()) {
            return List.of();
        }
        List<Map<String, Object>> items = new ArrayList<>();
        int order = 0;
        for (QrConfigDisplayField field : fields) {
            if (field == null || !StringUtils.hasText(field.getSourceFieldId())) {
                continue;
            }
            String mode = DisplayFieldNameMode.responseMode(
                    field.getItemType(), field.getDisplayLabel(), field.getSourceFieldName());
            String label = DisplayFieldNameMode.trim(field.getDisplayLabel());
            items.add(displayDuplicateItem(field.getSourceFieldId().trim(), mode, label, order++));
        }
        return items;
    }

    private static Map<String, Object> displayDuplicateItem(
            String fieldId, String mode, String label, int order) {
        Map<String, Object> item = new LinkedHashMap<>();
        item.put("fieldId", fieldId);
        item.put("mode", mode);
        item.put("order", order);
        if (!DisplayFieldNameMode.FIELD_NAME.equals(mode)) {
            item.put("label", label);
        }
        return item;
    }

    private QrConfig findDuplicateViewSingle(QrConfigUpsertRequest request, Long excludeId, String systemId) {
        List<String> requestIds = sortedTargetRecordIds(request.getTargetRecords());
        LambdaQueryWrapper<QrConfig> query = baseDuplicateQuery(systemId, excludeId)
                .eq(QrConfig::getGenerationMode, "entry")
                .eq(QrConfig::getPurpose, "view_single")
                .eq(QrConfig::getSourceFormId, requireFormId(request));
        for (QrConfig candidate : configMapper.selectList(query)) {
            if (Objects.equals(requestIds, loadTargetRecordIds(candidate.getId()))) {
                return candidate;
            }
        }
        return null;
    }

    private List<String> loadTargetRecordIds(long configId) {
        return targetRecordMapper.selectList(new LambdaQueryWrapper<QrConfigTargetRecord>()
                        .eq(QrConfigTargetRecord::getConfigId, configId)
                        .orderByAsc(QrConfigTargetRecord::getSortOrder))
                .stream()
                .map(QrConfigTargetRecord::getSourceRecordId)
                .filter(StringUtils::hasText)
                .map(String::trim)
                .sorted()
                .collect(Collectors.toList());
    }

    private LambdaQueryWrapper<QrConfig> baseDuplicateQuery(String systemId, Long excludeId) {
        LambdaQueryWrapper<QrConfig> query = new LambdaQueryWrapper<QrConfig>()
                .eq(QrConfig::getSourceSystemId, systemId)
                .orderByAsc(QrConfig::getId);
        if (excludeId != null) {
            query.ne(QrConfig::getId, excludeId);
        }
        return query;
    }

    private QrConfig findFirstMatching(LambdaQueryWrapper<QrConfig> query) {
        return configMapper.selectList(query).stream().findFirst().orElse(null);
    }

    private static String requireFormId(QrConfigUpsertRequest request) {
        if (!StringUtils.hasText(request.getFormId())) {
            throw new ApiException(HttpStatus.UNPROCESSABLE_ENTITY, "MISSING_FORM", "该用途必须选择表单");
        }
        return request.getFormId().trim();
    }

    private static boolean matchesFieldIdentity(
            QrConfig candidate, String requestFieldId, String requestFieldCode) {
        if (requestFieldId != null
                && requestFieldId.equals(trimToNull(candidate.getSourceFieldId()))) {
            return true;
        }
        if (requestFieldCode != null
                && requestFieldCode.equals(trimToNull(candidate.getSourceFieldCode()))) {
            return true;
        }
        return false;
    }

    private QrConfig findSameNameConfig(String name, Long excludeId) {
        if (!StringUtils.hasText(name)) {
            return null;
        }
        LambdaQueryWrapper<QrConfig> query = new LambdaQueryWrapper<QrConfig>()
                .eq(QrConfig::getName, name.trim())
                .orderByAsc(QrConfig::getId)
                .last("LIMIT 1");
        if (excludeId != null) {
            query.ne(QrConfig::getId, excludeId);
        }
        return configMapper.selectOne(query);
    }

    /** field_name 保存来源字段原名；custom 只保存扫码标签。 */
    private static String displayLabelOf(String mode, DisplayFieldRequest field, String sourceFieldName) {
        if (DisplayFieldNameMode.CUSTOM.equals(mode)) {
            return DisplayFieldNameMode.trim(firstNonBlank(field.getLabel(), field.getValue()));
        }
        return sourceFieldName;
    }

    private String fingerprintOfRequest(QrConfigUpsertRequest request) {
        String purpose = trimToNull(request.getPurpose());
        String mode = trimToNull(request.getGenerationMode());
        Map<String, Object> fingerprint = new LinkedHashMap<>();
        fingerprint.put("systemId", trimToNull(request.getSystemId()));
        fingerprint.put(
                "formId",
                "system_entry".equals(purpose) || "jump".equals(purpose)
                        ? null
                        : trimToNull(request.getFormId()));
        fingerprint.put("generationMode", mode);
        fingerprint.put("purpose", purpose);
        fingerprint.put(
                "sourceFieldId",
                "field".equals(mode) ? trimToNull(request.getSourceFieldId()) : null);
        fingerprint.put(
                "jumpUrl",
                "jump".equals(purpose) ? normalizeJumpUrl(request.getJumpUrl()) : null);
        putExpiryFingerprint(
                fingerprint,
                trimToNull(request.getExpiryPolicy()),
                request.getValidDays(),
                request.getExpiresAt());
        // 展示字段选择、名称模式、显示名称和顺序不进入指纹，已打印短码继续读取最新展示配置。
        return writeFingerprint(fingerprint);
    }

    private String fingerprintOfEntity(QrConfig entity) {
        String purpose = entity.getPurpose();
        String mode = entity.getGenerationMode();
        Map<String, Object> fingerprint = new LinkedHashMap<>();
        fingerprint.put("systemId", entity.getSourceSystemId());
        fingerprint.put(
                "formId",
                "system_entry".equals(purpose) || "jump".equals(purpose) ? null : entity.getSourceFormId());
        fingerprint.put("generationMode", mode);
        fingerprint.put("purpose", purpose);
        fingerprint.put("sourceFieldId", "field".equals(mode) ? entity.getSourceFieldId() : null);
        fingerprint.put("jumpUrl", "jump".equals(purpose) ? normalizeJumpUrl(entity.getJumpUrl()) : null);
        // 展示字段与查看单条记录列表不进入指纹：前者扫码读最新展示，后者由记录同步单独补签或作废。
        putExpiryFingerprint(
                fingerprint,
                entity.getExpiryPolicy(),
                entity.getValidDays(),
                entity.getExpiresAt() == null ? null : DATE.format(entity.getExpiresAt().toLocalDate()));

        return writeFingerprint(fingerprint);
    }

    private List<String> sortedTargetRecordIds(List<TargetRecordRequest> records) {
        if (records == null || records.isEmpty()) {
            return List.of();
        }
        return records.stream()
                .filter(item -> item != null && StringUtils.hasText(item.getId()))
                .map(item -> item.getId().trim())
                .sorted()
                .collect(Collectors.toList());
    }

    private String writeFingerprint(Map<String, Object> fingerprint) {
        try {
            return objectMapper.writeValueAsString(fingerprint);
        } catch (JsonProcessingException ex) {
            throw new IllegalStateException("配置指纹序列化失败", ex);
        }
    }

    private Map<String, Object> summaryOf(QrConfig config) {
        Map<String, Object> summary = new LinkedHashMap<>();
        summary.put("id", String.valueOf(config.getId()));
        summary.put("name", config.getName());
        summary.put("status", config.getStatus());
        return summary;
    }

    private static Map<String, String> errorItem(String code, String message) {
        Map<String, String> item = new LinkedHashMap<>();
        item.put("code", code);
        item.put("message", message);
        return item;
    }

    private static Long parseExcludeConfigId(String raw) {
        if (!StringUtils.hasText(raw)) {
            return null;
        }
        try {
            return Long.valueOf(raw.trim());
        } catch (NumberFormatException ex) {
            return null;
        }
    }

    private static boolean isAllowedJumpUrl(String raw) {
        if (!StringUtils.hasText(raw)) {
            return false;
        }
        try {
            URI uri = URI.create(raw.trim());
            String scheme = uri.getScheme() == null ? "" : uri.getScheme().toLowerCase(Locale.ROOT);
            return ("http".equals(scheme) || "https".equals(scheme)) && StringUtils.hasText(uri.getHost());
        } catch (Exception ex) {
            return false;
        }
    }

    private static String normalizeJumpUrl(String raw) {
        if (!StringUtils.hasText(raw)) {
            return null;
        }
        try {
            URI uri = URI.create(raw.trim());
            String scheme = uri.getScheme() == null ? "" : uri.getScheme().toLowerCase(Locale.ROOT);
            String host = uri.getHost() == null ? "" : uri.getHost().toLowerCase(Locale.ROOT);
            String path = uri.getPath() == null ? "" : uri.getPath();
            if (path.length() > 1) {
                path = path.replaceAll("/+$", "");
            }
            StringBuilder normalized = new StringBuilder();
            normalized.append(scheme).append("://").append(host);
            if (uri.getPort() >= 0) {
                normalized.append(':').append(uri.getPort());
            }
            normalized.append(path);
            if (StringUtils.hasText(uri.getQuery())) {
                normalized.append('?').append(uri.getQuery());
            }
            return normalized.toString();
        } catch (Exception ex) {
            return raw.trim();
        }
    }

    private static String normalizeExpiresAt(String raw) {
        if (!StringUtils.hasText(raw) || raw.trim().length() < 10) {
            return null;
        }
        return raw.trim().substring(0, 10);
    }

    /** days 策略默认 30 天；与保存逻辑保持一致，避免指纹与落库天数不一致。 */
    static int normalizeValidDays(Integer validDays) {
        return validDays == null || validDays <= 0 ? 30 : validDays;
    }

    /**
     * 有效期语义进入指纹：date 看截止日期，days 看天数。
     * <p>days 不把 expiresAt 写入指纹——保存时会按 now+days 重算，否则仅改名称也会触发重签。</p>
     */
    static void putExpiryFingerprint(
            Map<String, Object> fingerprint,
            String expiryPolicy,
            Integer validDays,
            String expiresAtRaw) {
        fingerprint.put("expiryPolicy", expiryPolicy);
        fingerprint.put(
                "expiresAt",
                "date".equals(expiryPolicy) ? normalizeExpiresAt(expiresAtRaw) : null);
        fingerprint.put(
                "validDays",
                "days".equals(expiryPolicy) ? normalizeValidDays(validDays) : null);
    }

    private static String trimToNull(String value) {
        return StringUtils.hasText(value) ? value.trim() : null;
    }

    private static void applyOperatorAsCreator(QrConfig entity) {
        entity.setCreatedBy(AuthContext.operatorIdOr("dev-user"));
        entity.setCreatedByName(AuthContext.operatorNameOr("当前用户"));
    }

    private static void applyOperatorAsUpdater(QrConfig entity) {
        entity.setUpdatedBy(AuthContext.operatorIdOr("dev-user"));
        entity.setUpdatedByName(AuthContext.operatorNameOr("当前用户"));
    }

    /** 获取 CUBE 数据源，不存在时阻止创建配置。 */
    private long requireCubeDataSourceId() {
        QrDataSource source = dataSourceMapper.selectOne(new LambdaQueryWrapper<QrDataSource>()
                .eq(QrDataSource::getSourceCode, CUBE_SOURCE_CODE)
                .last("LIMIT 1"));
        if (source == null) {
            throw new ApiException(HttpStatus.INTERNAL_SERVER_ERROR, "DATA_SOURCE_MISSING", "未找到 CUBE 数据源，请先完成企业库初始化");
        }
        return source.getId();
    }

    private static List<String> normalizeRecordIds(List<String> recordIds) {
        if (recordIds == null) {
            return List.of();
        }
        return recordIds.stream()
                .filter(StringUtils::hasText)
                .map(String::trim)
                .distinct()
                .toList();
    }

    /** 查询配置，不存在时统一转换为 404 业务异常。 */
    private QrConfig requireConfig(long id) {
        QrConfig config = configMapper.selectById(id);
        if (config == null) {
            throw new ApiException(HttpStatus.NOT_FOUND, "CONFIG_NOT_FOUND", "配置不存在");
        }
        return config;
    }

    /**
     * 在事务中锁定配置行，保证字段码按“配置 + 业务记录”幂等签发。
     */
    private QrConfig requireConfigForUpdate(long id) {
        QrConfig config = configMapper.selectOne(new LambdaQueryWrapper<QrConfig>()
                .eq(QrConfig::getId, id)
                .last("FOR UPDATE"));
        if (config == null) {
            throw new ApiException(HttpStatus.NOT_FOUND, "CONFIG_NOT_FOUND", "配置不存在");
        }
        return config;
    }

    /** 校验乐观锁版本号，避免并发编辑覆盖最新数据。 */
    private void assertVersion(QrConfig entity, Integer version) {
        if (version == null || !version.equals(entity.getVersion())) {
            throw new ApiException(HttpStatus.CONFLICT, "VERSION_CONFLICT", "配置已被他人修改");
        }
    }

    /** 将数据库实体转换为前端响应，详情场景通过 withChildren 加载关联数据。 */
    private QrConfigResponse toResponse(QrConfig entity, boolean withChildren) {
        QrConfigResponse response = new QrConfigResponse();
        response.setId(String.valueOf(entity.getId()));
        response.setVersion(entity.getVersion());
        response.setName(entity.getName());
        response.setSystemId(entity.getSourceSystemId());
        response.setSystemName(entity.getSourceSystemName());
        response.setFormId(entity.getSourceFormId());
        response.setFormName(entity.getSourceFormName());
        response.setGenerationMode(entity.getGenerationMode());
        response.setSourceFieldId(entity.getSourceFieldId());
        response.setSourceFieldName(entity.getSourceFieldName());
        response.setSourceFieldCode(entity.getSourceFieldCode());
        response.setPurpose(entity.getPurpose());
        response.setStatus(entity.getStatus());
        response.setAbnormalReason(entity.getAbnormalReason());
        response.setCreatorName(entity.getCreatedByName());
        response.setCreatedAt(entity.getCreatedAt() == null ? null : DATE_TIME.format(entity.getCreatedAt()));
        long successScanCount = entity.getScanCount() == null ? 0L : entity.getScanCount();
        response.setScanCount(successScanCount);
        response.setSuccessScanCount(successScanCount);
        response.setAbnormalScanCount(0L);
        response.setTotalScanCount(successScanCount);
        response.setExpiryPolicy(entity.getExpiryPolicy());
        response.setValidDays(entity.getValidDays());
        response.setExpiresAt(entity.getExpiresAt() == null ? null : DATE.format(entity.getExpiresAt().toLocalDate()));
        response.setJumpUrl(entity.getJumpUrl());
        QrConfigPrintMetadata.Values printMetadata =
                QrConfigPrintMetadata.from(entity.getGenerationMode(), entity.getPurpose());
        response.setScanAction(printMetadata.scanAction());
        response.setViewMode(printMetadata.viewMode());
        response.setPrintTemplateAvailable(printMetadata.printTemplateAvailable());

        // 字段码的数据选择弹窗需要根据已配置的展示字段裁剪列；这里只加载轻量配置字段，
        // 不连带加载二维码实例和业务数据，避免列表页为了渲染列而增加额外查询。
        if (withChildren || "field".equals(entity.getGenerationMode())) {
            List<QrConfigDisplayField> fields = displayFieldMapper.selectList(
                    new LambdaQueryWrapper<QrConfigDisplayField>()
                            .eq(QrConfigDisplayField::getConfigId, entity.getId())
                            .orderByAsc(QrConfigDisplayField::getSortOrder));
            List<Map<String, Object>> displayFields = new ArrayList<>();
            for (QrConfigDisplayField field : fields) {
                String mode = DisplayFieldNameMode.responseMode(
                        field.getItemType(), field.getDisplayLabel(), field.getSourceFieldName());
                displayFields.add(QrConfigResponse.displayField(
                        field.getDisplayLabel(),
                        mode,
                        field.getDisplayLabel(),
                        field.getSourceFieldId(),
                        field.getSourceFieldName()));
            }
            response.setDisplayFields(displayFields);
        }

        if (withChildren) {
            List<Map<String, Object>> qrCodes = qrCodeIssueService.listPreviewableByConfigId(entity.getId());
            response.setQrCodes(qrCodes);
            Map<String, Map<String, Object>> codeByRecordId = new LinkedHashMap<>();
            Map<String, Object> entryCode = null;
            for (Map<String, Object> code : qrCodes) {
                Object recordId = code.get("sourceRecordId");
                if (recordId != null && StringUtils.hasText(String.valueOf(recordId))) {
                    codeByRecordId.putIfAbsent(String.valueOf(recordId), code);
                } else if (entryCode == null) {
                    entryCode = code;
                }
            }
            if (entryCode != null) {
                attachPrimaryCodeFields(response, entryCode);
            } else if (!qrCodes.isEmpty()) {
                attachPrimaryCodeFields(response, qrCodes.get(0));
            }

            List<QrConfigTargetRecord> records = targetRecordMapper.selectList(
                    new LambdaQueryWrapper<QrConfigTargetRecord>()
                            .eq(QrConfigTargetRecord::getConfigId, entity.getId())
                            .orderByAsc(QrConfigTargetRecord::getSortOrder));
            List<Map<String, Object>> targetRecords = new ArrayList<>();
            for (QrConfigTargetRecord record : records) {
                Map<String, Object> code = codeByRecordId.get(record.getSourceRecordId());
                targetRecords.add(QrConfigResponse.targetRecord(
                        record.getSourceRecordId(),
                        record.getRecordLabel(),
                        code == null ? null : stringOrNull(code.get("shortCode")),
                        code == null ? null : stringOrNull(code.get("url"))));
            }
            response.setTargetRecords(targetRecords);
        }
        return response;
    }

    private QrCodeInstanceResponse toQrCodeInstance(
            QrCode code,
            QrConfigTargetRecord target,
            QrCodeScanStats scanStats) {
        QrCodeInstanceResponse response = new QrCodeInstanceResponse();
        response.setId(String.valueOf(code.getId()));
        response.setShortCode(code.getShortCode());
        response.setUrl(StringUtils.hasText(code.getShortCode())
                ? qrCodeIssueService.buildScanUrl(code.getShortCode())
                : null);
        response.setSourceRecordId(code.getSourceRecordId());
        response.setRecordLabel(firstNonBlank(
                target == null ? null : target.getRecordLabel(),
                firstNonBlank(code.getSourceFieldValue(),
                        firstNonBlank(code.getSourceRecordId(), "入口二维码"))));
        response.setStatus(code.getStatus());
        response.setInvalidReason(code.getInvalidReason());
        response.setGeneratedAt(code.getGeneratedAt() == null ? null : DATE_TIME.format(code.getGeneratedAt()));
        response.setLastScannedAt(code.getLastScannedAt() == null ? null : DATE_TIME.format(code.getLastScannedAt()));

        long success = scanStats == null ? longValue(code.getScanCount()) : longValue(scanStats.getSuccessScanCount());
        long abnormal = scanStats == null ? 0L : longValue(scanStats.getAbnormalScanCount());
        long total = scanStats == null ? success : longValue(scanStats.getTotalScanCount());
        response.setSuccessScanCount(success);
        response.setAbnormalScanCount(abnormal);
        response.setTotalScanCount(total);
        return response;
    }

    private void attachPrimaryCode(QrConfigResponse response, QrCode code) {
        if (response == null || code == null || !StringUtils.hasText(code.getShortCode())) {
            return;
        }
        response.setShortCode(code.getShortCode());
        response.setUrl(qrCodeIssueService.buildScanUrl(code.getShortCode()));
    }

    /** 将扫码日志聚合结果写回响应；没有日志时保留配置表中已有的成功扫码累计值。 */
    private static void attachScanStats(QrConfigResponse response, QrConfigScanStats stats) {
        if (response == null || stats == null) {
            return;
        }
        long success = longValue(stats.getSuccessScanCount());
        response.setScanCount(success);
        response.setSuccessScanCount(success);
        response.setAbnormalScanCount(longValue(stats.getAbnormalScanCount()));
        response.setTotalScanCount(longValue(stats.getTotalScanCount()));
    }

    private void attachPrimaryCodeFields(QrConfigResponse response, Map<String, Object> code) {
        if (response == null || code == null) {
            return;
        }
        response.setShortCode(stringOrNull(code.get("shortCode")));
        response.setUrl(stringOrNull(code.get("url")));
    }

    private static String stringOrNull(Object value) {
        if (value == null) {
            return null;
        }
        String text = String.valueOf(value).trim();
        return text.isEmpty() ? null : text;
    }

    /** 将截止日期转换为当天 23:59:59 的有效期时间点。 */
    private LocalDateTime parseExpiresAt(String raw) {
        String value = raw.trim();
        if (value.length() >= 10) {
            LocalDate date = LocalDate.parse(value.substring(0, 10), DATE);
            return LocalDateTime.of(date, LocalTime.of(23, 59, 59));
        }
        throw new ApiException(HttpStatus.UNPROCESSABLE_ENTITY, "INVALID_EXPIRES_AT", "截止日期格式无效");
    }

    private static String firstNonBlank(String preferred, String fallback) {
        if (StringUtils.hasText(preferred)) {
            return preferred.trim();
        }
        return fallback == null ? "" : fallback.trim();
    }

    private static String blankToNull(String value) {
        return StringUtils.hasText(value) ? value.trim() : null;
    }

    private String currentAuthorization() {
        return cubeSystemService.resolveAuthorization(currentRequest());
    }

    private Long currentUserId() {
        return cubeSystemService.resolveUserId(currentRequest());
    }

    private HttpServletRequest currentRequest() {
        ServletRequestAttributes attrs =
                (ServletRequestAttributes) RequestContextHolder.getRequestAttributes();
        return attrs == null ? null : attrs.getRequest();
    }
}
