package com.qrstudio.market;

import com.baomidou.mybatisplus.core.conditions.query.LambdaQueryWrapper;
import com.baomidou.mybatisplus.core.conditions.update.LambdaUpdateWrapper;
import com.qrstudio.common.ApiException;
import com.qrstudio.market.mapper.MarketQrConfigMapper;
import com.qrstudio.qrcode.QrCodeIssueService;
import com.qrstudio.qrconfig.entity.QrCode;
import com.qrstudio.qrconfig.entity.QrConfig;
import com.qrstudio.qrconfig.entity.QrConfigDisplayField;
import com.qrstudio.qrconfig.entity.QrConfigOperationLog;
import com.qrstudio.qrconfig.entity.QrConfigTargetRecord;
import com.qrstudio.qrconfig.entity.QrDataSource;
import com.qrstudio.qrconfig.mapper.QrCodeMapper;
import com.qrstudio.qrconfig.mapper.QrConfigDisplayFieldMapper;
import com.qrstudio.qrconfig.mapper.QrConfigMapper;
import com.qrstudio.qrconfig.mapper.QrConfigOperationLogMapper;
import com.qrstudio.qrconfig.mapper.QrConfigTargetRecordMapper;
import com.qrstudio.qrconfig.mapper.QrDataSourceMapper;
import com.qrstudio.qrconfig.service.ConfigOperationLogService;
import java.time.LocalDateTime;
import java.util.Collection;
import java.util.List;
import org.springframework.http.HttpStatus;
import org.springframework.stereotype.Component;

/**
 * jdy2-market: MG —— {@link MarketQrStore} 的线上实现：复用上游 Mapper、签码服务和操作日志服务，
 * 不另起 SQL 写业务表（除了幂等回查那一条只读语句），这样上游以后改表结构时编译期就能发现。
 */
@Component
public class MybatisMarketQrStore implements MarketQrStore {

    private static final String CUBE_SOURCE_CODE = "cube_main";

    private final QrConfigMapper configMapper;
    private final QrConfigDisplayFieldMapper displayFieldMapper;
    private final QrConfigTargetRecordMapper targetRecordMapper;
    private final QrCodeMapper qrCodeMapper;
    private final QrDataSourceMapper dataSourceMapper;
    private final QrConfigOperationLogMapper operationLogMapper;
    private final MarketQrConfigMapper marketQrConfigMapper;
    private final QrCodeIssueService qrCodeIssueService;
    private final ConfigOperationLogService configOperationLogService;

    public MybatisMarketQrStore(
            QrConfigMapper configMapper,
            QrConfigDisplayFieldMapper displayFieldMapper,
            QrConfigTargetRecordMapper targetRecordMapper,
            QrCodeMapper qrCodeMapper,
            QrDataSourceMapper dataSourceMapper,
            QrConfigOperationLogMapper operationLogMapper,
            MarketQrConfigMapper marketQrConfigMapper,
            QrCodeIssueService qrCodeIssueService,
            ConfigOperationLogService configOperationLogService) {
        this.configMapper = configMapper;
        this.displayFieldMapper = displayFieldMapper;
        this.targetRecordMapper = targetRecordMapper;
        this.qrCodeMapper = qrCodeMapper;
        this.dataSourceMapper = dataSourceMapper;
        this.operationLogMapper = operationLogMapper;
        this.marketQrConfigMapper = marketQrConfigMapper;
        this.qrCodeIssueService = qrCodeIssueService;
        this.configOperationLogService = configOperationLogService;
    }

    @Override
    public List<QrConfig> findConfigsByIds(Collection<Long> ids) {
        if (ids == null || ids.isEmpty()) {
            return List.of();
        }
        return configMapper.selectList(new LambdaQueryWrapper<QrConfig>()
                .in(QrConfig::getId, ids)
                .orderByAsc(QrConfig::getId));
    }

    @Override
    public List<QrConfig> findConfigsBySystemIds(Collection<String> systemIds) {
        if (systemIds == null || systemIds.isEmpty()) {
            return List.of();
        }
        return configMapper.selectList(new LambdaQueryWrapper<QrConfig>()
                .in(QrConfig::getSourceSystemId, systemIds)
                .orderByAsc(QrConfig::getId));
    }

    @Override
    public List<QrConfigDisplayField> findDisplayFields(long configId) {
        return displayFieldMapper.selectList(new LambdaQueryWrapper<QrConfigDisplayField>()
                .eq(QrConfigDisplayField::getConfigId, configId)
                .orderByAsc(QrConfigDisplayField::getSortOrder)
                .orderByAsc(QrConfigDisplayField::getId));
    }

    @Override
    public List<QrConfigTargetRecord> findTargetRecords(long configId) {
        return targetRecordMapper.selectList(new LambdaQueryWrapper<QrConfigTargetRecord>()
                .eq(QrConfigTargetRecord::getConfigId, configId)
                .orderByAsc(QrConfigTargetRecord::getSortOrder)
                .orderByAsc(QrConfigTargetRecord::getId));
    }

    @Override
    public Long findIdByClientRequestId(String clientRequestId) {
        return marketQrConfigMapper.findSignedIdByClientRequestId(clientRequestId);
    }

    @Override
    public long requireCubeDataSourceId() {
        QrDataSource source = dataSourceMapper.selectOne(new LambdaQueryWrapper<QrDataSource>()
                .eq(QrDataSource::getSourceCode, CUBE_SOURCE_CODE)
                .last("LIMIT 1"));
        if (source == null) {
            throw new ApiException(HttpStatus.INTERNAL_SERVER_ERROR, "DATA_SOURCE_MISSING",
                    "未找到 CUBE 数据源，请先完成企业库初始化");
        }
        return source.getId();
    }

    @Override
    public void insertConfig(QrConfig config) {
        configMapper.insert(config);
    }

    @Override
    public void insertDisplayField(QrConfigDisplayField field) {
        displayFieldMapper.insert(field);
    }

    @Override
    public boolean updateConfig(QrConfig config) {
        return configMapper.updateById(config) > 0;
    }

    @Override
    public void issueEntryCode(QrConfig config) {
        qrCodeIssueService.issueForConfig(config);
    }

    @Override
    public boolean deleteConfig(QrConfig entity, String operatorId, String operatorName) {
        long id = entity.getId();
        LocalDateTime deletedAt = LocalDateTime.now();
        displayFieldMapper.delete(new LambdaQueryWrapper<QrConfigDisplayField>()
                .eq(QrConfigDisplayField::getConfigId, id));
        targetRecordMapper.delete(new LambdaQueryWrapper<QrConfigTargetRecord>()
                .eq(QrConfigTargetRecord::getConfigId, id));
        // 全局短码路由在企业事务提交后再删（上游 RegistryRouteSync 的约定）
        qrCodeIssueService.revokeByConfigId(id);
        qrCodeMapper.update(null, new LambdaUpdateWrapper<QrCode>()
                .eq(QrCode::getConfigId, id)
                .set(QrCode::getStatus, "invalid")
                .set(QrCode::getInvalidReason, QrCodeIssueService.REASON_CONFIG_DELETED)
                .set(QrCode::getInvalidatedAt, deletedAt)
                .set(QrCode::getUpdatedAt, deletedAt)
                .set(QrCode::getDeletedAt, deletedAt));
        entity.setStatus("disabled");
        entity.setUpdatedBy(operatorId);
        entity.setUpdatedByName(operatorName);
        entity.setUpdatedAt(deletedAt);
        if (configMapper.updateById(entity) == 0) {
            return false;
        }
        // 先写审计日志再软删，外键仍指向存在的配置行（与上游一致）
        configOperationLogService.record(id, ConfigOperationLogService.ACTION_DELETE, operatorId, operatorName,
                "应用市场卸载 / 回滚删除配置");
        return configMapper.deleteById(entity) > 0;
    }

    @Override
    public QrConfigOperationLog latestOperationLog(long configId) {
        return operationLogMapper.selectOne(new LambdaQueryWrapper<QrConfigOperationLog>()
                .eq(QrConfigOperationLog::getConfigId, configId)
                .orderByDesc(QrConfigOperationLog::getId)
                .last("LIMIT 1"));
    }

    @Override
    public boolean moduleLocked(long configId) {
        return new QrModuleLock(operationLogMapper).isLocked(configId);
    }

    @Override
    public void recordOperation(long configId, String action, String operatorId, String operatorName, String summary) {
        configOperationLogService.record(configId, action, operatorId, operatorName, summary);
    }
}
