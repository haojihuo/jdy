package com.qrstudio.market;

import com.qrstudio.qrconfig.entity.QrConfig;
import com.qrstudio.qrconfig.entity.QrConfigDisplayField;
import com.qrstudio.qrconfig.entity.QrConfigOperationLog;
import com.qrstudio.qrconfig.entity.QrConfigTargetRecord;
import com.qrstudio.qrconfig.service.ConfigOperationLogService;
import com.qrstudio.tenant.context.TenantContext;
import java.time.LocalDateTime;
import java.util.ArrayList;
import java.util.Collection;
import java.util.Comparator;
import java.util.HashMap;
import java.util.List;
import java.util.Map;
import java.util.concurrent.atomic.AtomicLong;
import org.springframework.dao.DuplicateKeyException;

/**
 * jdy2-market: MG —— 测试用：按「当前租户」（TenantContext）分区的内存二维码库，模拟每个企业一个 jdy2_company_&lt;cid&gt; 库。
 * <p>行为照线上：逻辑删除、client_request_id 唯一（含已删行）、乐观锁版本、操作日志按 id 递增。
 * 读出去的都是副本，防止测试误把「改了内存对象」当成「写进了库」。</p>
 */
class InMemoryMarketQrStore implements MarketQrStore {

    static final class Tenant {
        final Map<Long, QrConfig> configs = new HashMap<>();
        final Map<String, Long> clientRequestIds = new HashMap<>();
        final Map<Long, List<QrConfigDisplayField>> displayFields = new HashMap<>();
        final List<QrConfigOperationLog> logs = new ArrayList<>();
        final Map<Long, Integer> entryCodes = new HashMap<>();
        final Map<Long, List<QrConfigTargetRecord>> targetRecords = new HashMap<>();
    }

    private final Map<Long, Tenant> tenants = new HashMap<>();
    private final AtomicLong ids = new AtomicLong(100);

    Tenant tenant() {
        Long companyId = TenantContext.getCompanyId();
        if (companyId == null || companyId <= 0) {
            throw new IllegalStateException("测试里访问租户库前必须有 TenantContext");
        }
        return tenants.computeIfAbsent(companyId, k -> new Tenant());
    }

    Tenant tenant(long companyId) {
        return tenants.computeIfAbsent(companyId, k -> new Tenant());
    }

    @Override
    public List<QrConfig> findConfigsByIds(Collection<Long> wanted) {
        Tenant t = tenant();
        return t.configs.values().stream()
                .filter(c -> c.getDeletedAt() == null && wanted.contains(c.getId()))
                .sorted(Comparator.comparing(QrConfig::getId))
                .map(InMemoryMarketQrStore::copy)
                .toList();
    }

    @Override
    public List<QrConfig> findConfigsBySystemIds(Collection<String> systemIds) {
        Tenant t = tenant();
        return t.configs.values().stream()
                .filter(c -> c.getDeletedAt() == null && systemIds.contains(c.getSourceSystemId()))
                .sorted(Comparator.comparing(QrConfig::getId))
                .map(InMemoryMarketQrStore::copy)
                .toList();
    }

    @Override
    public List<QrConfigDisplayField> findDisplayFields(long configId) {
        return new ArrayList<>(tenant().displayFields.getOrDefault(configId, List.of()));
    }

    @Override
    public List<QrConfigTargetRecord> findTargetRecords(long configId) {
        return new ArrayList<>(tenant().targetRecords.getOrDefault(configId, List.of()));
    }

    @Override
    public Long findIdByClientRequestId(String clientRequestId) {
        Tenant t = tenant();
        Long id = t.clientRequestIds.get(clientRequestId);
        if (id == null) {
            return null;
        }
        return t.configs.get(id).getDeletedAt() == null ? id : -id;
    }

    @Override
    public long requireCubeDataSourceId() {
        return 1L;
    }

    @Override
    public void insertConfig(QrConfig config) {
        Tenant t = tenant();
        if (t.clientRequestIds.containsKey(config.getClientRequestId())) {
            throw new DuplicateKeyException("uk_qr_config_client_request_id");
        }
        config.setId(ids.incrementAndGet());
        t.configs.put(config.getId(), copy(config));
        t.clientRequestIds.put(config.getClientRequestId(), config.getId());
    }

    @Override
    public void insertDisplayField(QrConfigDisplayField field) {
        field.setId(ids.incrementAndGet());
        tenant().displayFields.computeIfAbsent(field.getConfigId(), k -> new ArrayList<>()).add(field);
    }

    @Override
    public boolean updateConfig(QrConfig config) {
        Tenant t = tenant();
        QrConfig stored = t.configs.get(config.getId());
        if (stored == null || stored.getDeletedAt() != null
                || !stored.getVersion().equals(config.getVersion())) {
            return false;
        }
        config.setVersion(config.getVersion() + 1);
        t.configs.put(config.getId(), copy(config));
        return true;
    }

    @Override
    public void issueEntryCode(QrConfig config) {
        tenant().entryCodes.merge(config.getId(), 1, Integer::sum);
    }

    @Override
    public boolean deleteConfig(QrConfig config, String operatorId, String operatorName) {
        Tenant t = tenant();
        QrConfig stored = t.configs.get(config.getId());
        if (stored == null || stored.getDeletedAt() != null) {
            return false;
        }
        recordOperation(config.getId(), ConfigOperationLogService.ACTION_DELETE, operatorId, operatorName, "删除");
        stored.setStatus("disabled");
        stored.setDeletedAt(LocalDateTime.now());
        t.displayFields.remove(config.getId());
        t.entryCodes.remove(config.getId());
        return true;
    }

    @Override
    public QrConfigOperationLog latestOperationLog(long configId) {
        List<QrConfigOperationLog> logs = tenant().logs;
        for (int i = logs.size() - 1; i >= 0; i--) {
            if (logs.get(i).getConfigId() == configId) {
                return logs.get(i);
            }
        }
        return null;
    }

    @Override
    public boolean moduleLocked(long configId) {
        List<QrConfigOperationLog> logs = tenant().logs;
        for (int i = logs.size() - 1; i >= 0; i--) {
            QrConfigOperationLog x = logs.get(i);
            if (x.getConfigId() == configId && (QrModuleLock.LOCK_SUMMARY.equals(x.getChangeSummary())
                    || QrModuleLock.UNLOCK_SUMMARY.equals(x.getChangeSummary()))) {
                return QrModuleLock.LOCK_SUMMARY.equals(x.getChangeSummary());
            }
        }
        return false;
    }

    @Override
    public void recordOperation(long configId, String action, String operatorId, String operatorName, String summary) {
        QrConfigOperationLog log = new QrConfigOperationLog();
        log.setId(ids.incrementAndGet());
        log.setConfigId(configId);
        log.setAction(action);
        log.setOperatorId(operatorId);
        log.setOperatorName(operatorName);
        log.setChangeSummary(summary);
        log.setCreatedAt(LocalDateTime.now());
        tenant().logs.add(log);
    }

    /** 模拟企业管理员在二维码页面里手动启停（上游 changeStatus：改状态 + 写用户身份的日志）。 */
    void userChangesStatus(long companyId, long configId, String status, String userId) {
        Long saved = TenantContext.getCompanyId();
        TenantContext.setCompanyId(companyId);
        try {
            QrConfig c = tenant().configs.get(configId);
            c.setStatus(status);
            c.setVersion(c.getVersion() + 1);
            recordOperation(configId, "enabled".equals(status) ? ConfigOperationLogService.ACTION_ENABLE
                    : ConfigOperationLogService.ACTION_DISABLE, userId, "企业管理员", "手动");
        } finally {
            TenantContext.setCompanyId(saved);
        }
    }

    static QrConfig copy(QrConfig s) {
        QrConfig c = new QrConfig();
        c.setId(s.getId());
        c.setDataSourceId(s.getDataSourceId());
        c.setClientRequestId(s.getClientRequestId());
        c.setName(s.getName());
        c.setGenerationMode(s.getGenerationMode());
        c.setPurpose(s.getPurpose());
        c.setSourceSystemId(s.getSourceSystemId());
        c.setSourceSystemName(s.getSourceSystemName());
        c.setSourceFormId(s.getSourceFormId());
        c.setSourceFormName(s.getSourceFormName());
        c.setSourceFieldId(s.getSourceFieldId());
        c.setSourceFieldName(s.getSourceFieldName());
        c.setSourceFieldCode(s.getSourceFieldCode());
        c.setJumpUrl(s.getJumpUrl());
        c.setExpiryPolicy(s.getExpiryPolicy());
        c.setValidDays(s.getValidDays());
        c.setExpiresAt(s.getExpiresAt());
        c.setStatus(s.getStatus());
        c.setAbnormalReason(s.getAbnormalReason());
        c.setVersion(s.getVersion());
        c.setScanCount(s.getScanCount());
        c.setCreatedBy(s.getCreatedBy());
        c.setCreatedByName(s.getCreatedByName());
        c.setUpdatedBy(s.getUpdatedBy());
        c.setUpdatedByName(s.getUpdatedByName());
        c.setCreatedAt(s.getCreatedAt());
        c.setUpdatedAt(s.getUpdatedAt());
        c.setDeletedAt(s.getDeletedAt());
        return c;
    }
}
