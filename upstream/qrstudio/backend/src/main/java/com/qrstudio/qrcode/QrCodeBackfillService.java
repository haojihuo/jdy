package com.qrstudio.qrcode;

import com.baomidou.mybatisplus.core.conditions.query.LambdaQueryWrapper;
import com.baomidou.mybatisplus.extension.plugins.pagination.Page;
import com.qrstudio.integration.cube.client.CubeSystemAppClient;
import com.qrstudio.integration.cube.dto.CubeFormDataSourceDto;
import com.qrstudio.integration.cube.dto.CubeFormInstanceDto;
import com.qrstudio.integration.cube.dto.CubeFormInstancesResponse;
import com.qrstudio.qrconfig.entity.QrCode;
import com.qrstudio.qrconfig.entity.QrConfig;
import com.qrstudio.qrconfig.entity.QrConfigTargetRecord;
import com.qrstudio.qrconfig.mapper.QrConfigMapper;
import com.qrstudio.qrconfig.mapper.QrConfigTargetRecordMapper;
import com.qrstudio.tenant.context.TenantContext;
import java.util.ArrayList;
import java.util.LinkedHashSet;
import java.util.List;
import java.util.Map;
import java.util.Set;
import java.util.concurrent.ConcurrentHashMap;
import org.slf4j.Logger;
import org.slf4j.LoggerFactory;
import org.springframework.beans.factory.annotation.Qualifier;
import org.springframework.core.task.TaskExecutor;
import org.springframework.scheduling.annotation.Async;
import org.springframework.stereotype.Service;
import org.springframework.util.StringUtils;

/**
 * 后台按批补齐短码：入口码「查看单条」按已绑定记录；字段码按表单现有数据预热。
 *
 * <p>每批最多 100 条，先查已有码再签缺失项，短事务不长时间锁配置。
 * 打印只读现成码；缺码时把本次 ID 丢进同一条单线程队列。</p>
 */
@Service
public class QrCodeBackfillService {

    private static final Logger log = LoggerFactory.getLogger(QrCodeBackfillService.class);
    private static final int BATCH_SIZE = 100;
    private static final long BATCH_PAUSE_MS = 20L;

    private final QrConfigMapper configMapper;
    private final QrConfigTargetRecordMapper targetRecordMapper;
    private final CubeSystemAppClient cubeSystemAppClient;
    private final QrCodeIssueService qrCodeIssueService;
    private final QrRecordIssueGuard recordIssueGuard;
    private final TaskExecutor backfillExecutor;
    /**
     * 按企业 + 配置合并补码请求。不同租户可能有相同配置 ID，不能只按 configId 合并。
     * 版本号更大的请求替换已排队的旧请求；相同版本保留已排队的那次；空版本不覆盖已有请求。
     */
    private final ConcurrentHashMap<BackfillKey, PendingBackfill> pending = new ConcurrentHashMap<>();
    private final Set<BackfillKey> active = ConcurrentHashMap.newKeySet();

    public QrCodeBackfillService(
            QrConfigMapper configMapper,
            QrConfigTargetRecordMapper targetRecordMapper,
            CubeSystemAppClient cubeSystemAppClient,
            QrCodeIssueService qrCodeIssueService,
            QrRecordIssueGuard recordIssueGuard,
            @Qualifier("qrCodeBackfillExecutor") TaskExecutor backfillExecutor) {
        this.configMapper = configMapper;
        this.targetRecordMapper = targetRecordMapper;
        this.cubeSystemAppClient = cubeSystemAppClient;
        this.qrCodeIssueService = qrCodeIssueService;
        this.recordIssueGuard = recordIssueGuard;
        this.backfillExecutor = backfillExecutor;
    }

    /**
     * 安排补码。同一企业、同一配置只保留较新的版本；执行前和逐条签发前仍核对版本，
     * 版本已变化则退出，再处理期间合并进来的更新任务。
     */
    public void backfill(
            long configId,
            Integer expectedVersion,
            long companyId,
            Long userId,
            String authorizationHeader) {
        BackfillKey key = new BackfillKey(companyId, configId);
        PendingBackfill incoming = new PendingBackfill(expectedVersion, companyId, userId, authorizationHeader);
        pending.compute(key, (ignored, existing) -> preferPending(existing, incoming));
        trigger(key);
    }

    /**
     * 空版本不覆盖已排队请求。有版本号时只保留更大的版本；相同版本保留已经排队的请求。
     */
    static PendingBackfill preferPending(PendingBackfill existing, PendingBackfill incoming) {
        if (existing == null) {
            return incoming;
        }
        if (incoming.expectedVersion() == null) {
            return existing;
        }
        if (existing.expectedVersion() == null || incoming.expectedVersion() > existing.expectedVersion()) {
            return incoming;
        }
        return existing;
    }

    private void trigger(BackfillKey key) {
        if (!active.add(key)) {
            return;
        }
        backfillExecutor.execute(() -> drain(key));
    }

    private void drain(BackfillKey key) {
        try {
            while (true) {
                PendingBackfill job = pending.remove(key);
                if (job == null) {
                    break;
                }
                TenantContext.setCompanyId(job.companyId());
                try {
                    runJob(key.configId(), job);
                } catch (RuntimeException ex) {
                    log.warn("二维码异步回填失败 companyId={} configId={}", key.companyId(), key.configId(), ex);
                } finally {
                    TenantContext.clear();
                }
            }
        } finally {
            active.remove(key);
            if (pending.containsKey(key)) {
                trigger(key);
            }
        }
    }

    private void runJob(long configId, PendingBackfill job) {
        QrConfig config = configMapper.selectById(configId);
        if (!isCurrentEnabledConfig(config, job.expectedVersion())) {
            return;
        }
        if ("field".equals(config.getGenerationMode())) {
            backfillFieldRecords(
                    config, job.expectedVersion(), job.companyId(), job.userId(), job.authorizationHeader());
        } else if ("entry".equals(config.getGenerationMode())
                && "view_single".equals(config.getPurpose())) {
            backfillSelectedRecords(
                    config, job.expectedVersion(), job.companyId(), job.userId(), job.authorizationHeader());
        }
    }

    record BackfillKey(long companyId, long configId) {
    }

    record PendingBackfill(
            Integer expectedVersion,
            long companyId,
            Long userId,
            String authorizationHeader) {
    }

    /** 打印缺码时入队：只签本次传入的业务记录。 */
    @Async("qrCodeBackfillExecutor")
    public void enqueueRecordIds(
            long configId,
            Integer expectedVersion,
            long companyId,
            Long userId,
            String authorizationHeader,
            List<String> recordIds) {
        TenantContext.setCompanyId(companyId);
        try {
            if (recordIds == null || recordIds.isEmpty()) {
                return;
            }
            issueMissingInChunks(configId, expectedVersion, companyId, userId, authorizationHeader, recordIds);
        } catch (RuntimeException ex) {
            log.warn("二维码缺码入队签发失败 configId={}", configId, ex);
        } finally {
            TenantContext.clear();
        }
    }

    private void backfillSelectedRecords(
            QrConfig config,
            Integer expectedVersion,
            long companyId,
            Long userId,
            String authorizationHeader) {
        long pageNumber = 1;
        while (true) {
            Page<QrConfigTargetRecord> page = targetRecordMapper.selectPage(
                    new Page<>(pageNumber, BATCH_SIZE),
                    new LambdaQueryWrapper<QrConfigTargetRecord>()
                            .eq(QrConfigTargetRecord::getConfigId, config.getId())
                            .orderByAsc(QrConfigTargetRecord::getSortOrder));
            List<QrConfigTargetRecord> records = page.getRecords();
            if (records == null || records.isEmpty()) {
                return;
            }
            if (!issueBoundRecords(config.getId(), expectedVersion, companyId, userId, authorizationHeader, records)) {
                return;
            }
            pauseBetweenBatches();
            if (pageNumber >= page.getPages()) {
                return;
            }
            pageNumber++;
        }
    }

    private void backfillFieldRecords(
            QrConfig config,
            Integer expectedVersion,
            long companyId,
            Long userId,
            String authorizationHeader) {
        if (!StringUtils.hasText(authorizationHeader) || userId == null) {
            log.warn("字段码预热缺少登录上下文 configId={}，等待打印时把缺码入队", config.getId());
            return;
        }
        Long systemId = parseId(config.getSourceSystemId());
        Long formId = parseId(config.getSourceFormId());
        if (systemId == null || formId == null) {
            log.warn("字段码预热缺少有效系统或表单 ID configId={}", config.getId());
            return;
        }

        CubeFormDataSourceDto form = cubeSystemAppClient.listFormsBySystem(
                        authorizationHeader, companyId, userId, systemId)
                .stream()
                .filter(item -> formId.equals(item.getColumnId()))
                .findFirst()
                .orElse(null);
        if (form == null || form.getDefinitionId() == null) {
            log.warn("字段码预热未找到表单定义 configId={} formId={}", config.getId(), formId);
            return;
        }

        int pageNumber = 1;
        while (true) {
            CubeFormInstancesResponse response = cubeSystemAppClient.listFormInstances(
                    authorizationHeader,
                    companyId,
                    userId,
                    form.getDefinitionId(),
                    systemId,
                    formId,
                    pageNumber,
                    BATCH_SIZE);
            List<String> recordIds = response.getItems().stream()
                    .filter(item -> form.getDefinitionId().equals(item.getDefinitionId()))
                    .map(CubeFormInstanceDto::getMongoInstanceId)
                    .filter(StringUtils::hasText)
                    .map(String::trim)
                    .toList();
            if (!recordIds.isEmpty()
                    && !issueMissingInChunks(
                            config.getId(), expectedVersion, companyId, userId, authorizationHeader, recordIds)) {
                return;
            }
            int lastPage = response.getPagination() == null ? pageNumber : response.getPagination().getLastPage();
            if (response.getItems().isEmpty() || pageNumber >= Math.max(lastPage, 1)) {
                return;
            }
            pageNumber++;
        }
    }

    private boolean issueBoundRecords(
            long configId,
            Integer expectedVersion,
            long companyId,
            Long userId,
            String authorizationHeader,
            List<QrConfigTargetRecord> records) {
        List<String> recordIds = records.stream()
                .map(QrConfigTargetRecord::getSourceRecordId)
                .filter(StringUtils::hasText)
                .map(String::trim)
                .toList();
        Set<String> existing = activeRecordIds(configId, recordIds);
        QrConfig current = configMapper.selectById(configId);
        if (!isCurrentEnabledConfig(current, expectedVersion)) {
            return false;
        }
        List<String> candidates = new ArrayList<>();
        for (QrConfigTargetRecord record : records) {
            if (!StringUtils.hasText(record.getSourceRecordId())) {
                continue;
            }
            String recordId = record.getSourceRecordId().trim();
            if (!existing.contains(recordId)) {
                candidates.add(recordId);
            }
        }
        Map<String, QrRecordIssueGuard.Rejection> rejected = rejectionsFor(
                current, candidates, companyId, userId, authorizationHeader);
        for (QrConfigTargetRecord record : records) {
            if (!StringUtils.hasText(record.getSourceRecordId())) {
                continue;
            }
            String recordId = record.getSourceRecordId().trim();
            if (existing.contains(recordId)) {
                continue;
            }
            QrConfig latest = configMapper.selectById(configId);
            if (!isCurrentEnabledConfig(latest, expectedVersion)) {
                return false;
            }
            if (rejected.containsKey(recordId)) {
                logSkipped(latest, recordId, rejected.get(recordId));
                continue;
            }
            qrCodeIssueService.getOrIssueCode(latest, record.getId(), recordId);
        }
        return true;
    }

    private boolean issueMissingInChunks(
            long configId,
            Integer expectedVersion,
            long companyId,
            Long userId,
            String authorizationHeader,
            List<String> recordIds) {
        List<String> normalized = recordIds.stream()
                .filter(StringUtils::hasText)
                .map(String::trim)
                .distinct()
                .toList();
        for (int from = 0; from < normalized.size(); from += BATCH_SIZE) {
            int to = Math.min(from + BATCH_SIZE, normalized.size());
            if (!issueMissing(
                    configId, expectedVersion, companyId, userId, authorizationHeader, normalized.subList(from, to))) {
                return false;
            }
            pauseBetweenBatches();
        }
        return true;
    }

    /** 先查已有有效码，只签发缺失项；每条签发前核对配置版本，避免旧任务写过期码。 */
    private boolean issueMissing(
            long configId,
            Integer expectedVersion,
            long companyId,
            Long userId,
            String authorizationHeader,
            List<String> recordIds) {
        Set<String> existing = activeRecordIds(configId, recordIds);
        List<String> missing = new ArrayList<>();
        Set<String> seen = new LinkedHashSet<>();
        for (String recordId : recordIds) {
            if (seen.add(recordId) && !existing.contains(recordId)) {
                missing.add(recordId);
            }
        }
        QrConfig current = configMapper.selectById(configId);
        if (!isCurrentEnabledConfig(current, expectedVersion)) {
            return false;
        }
        Map<String, QrRecordIssueGuard.Rejection> rejected = rejectionsFor(
                current, missing, companyId, userId, authorizationHeader);
        for (String recordId : missing) {
            QrConfig latest = configMapper.selectById(configId);
            if (!isCurrentEnabledConfig(latest, expectedVersion)) {
                return false;
            }
            if (rejected.containsKey(recordId)) {
                logSkipped(latest, recordId, rejected.get(recordId));
                continue;
            }
            qrCodeIssueService.getOrIssueCode(latest, null, recordId);
        }
        return true;
    }

    private Set<String> activeRecordIds(long configId, List<String> recordIds) {
        Set<String> ids = new LinkedHashSet<>();
        for (QrCode code : qrCodeIssueService.findPreviewableBySourceRecordIds(configId, recordIds)) {
            if (code != null
                    && "active".equals(code.getStatus())
                    && StringUtils.hasText(code.getSourceRecordId())) {
                ids.add(code.getSourceRecordId().trim());
            }
        }
        return ids;
    }

    private static void pauseBetweenBatches() {
        try {
            Thread.sleep(BATCH_PAUSE_MS);
        } catch (InterruptedException ex) {
            Thread.currentThread().interrupt();
        }
    }

    private static Long parseId(String value) {
        if (!StringUtils.hasText(value)) {
            return null;
        }
        try {
            return Long.parseLong(value.trim());
        } catch (NumberFormatException ex) {
            return null;
        }
    }

    /**
     * 字段码必须校验记录和编码字段。入口码查看单条在有登录上下文时校验记录是否存在；
     * 没有登录上下文时保持原补码行为，避免无上游凭证时把已绑定记录全部跳过。
     * 同一批只查一次表单定义。
     */
    private Map<String, QrRecordIssueGuard.Rejection> rejectionsFor(
            QrConfig config,
            List<String> recordIds,
            long companyId,
            Long userId,
            String authorizationHeader) {
        if (recordIds == null || recordIds.isEmpty()) {
            return Map.of();
        }
        boolean fieldCode = config != null && "field".equals(config.getGenerationMode());
        if (!fieldCode && (userId == null || !StringUtils.hasText(authorizationHeader))) {
            return Map.of();
        }
        Map<String, QrRecordIssueGuard.Rejection> rejected = recordIssueGuard.checkAll(
                config, recordIds, authorizationHeader, companyId, userId);
        return rejected == null ? Map.of() : rejected;
    }

    private void logSkipped(QrConfig config, String recordId, QrRecordIssueGuard.Rejection rejection) {
        log.info(
                "跳过二维码签发 configId={} recordId={} code={} message={}",
                config == null ? null : config.getId(),
                recordId,
                rejection.code(),
                rejection.message());
    }

    private static boolean isCurrentEnabledConfig(QrConfig config, Integer expectedVersion) {
        return config != null
                && "enabled".equals(config.getStatus())
                && (expectedVersion == null || expectedVersion.equals(config.getVersion()));
    }
}
