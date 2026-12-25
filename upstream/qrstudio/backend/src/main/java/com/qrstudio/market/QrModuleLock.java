package com.qrstudio.market;

import com.baomidou.mybatisplus.core.conditions.query.LambdaQueryWrapper;
import com.qrstudio.common.ApiException;
import com.qrstudio.qrconfig.entity.QrConfigOperationLog;
import com.qrstudio.qrconfig.mapper.QrConfigOperationLogMapper;
import java.util.List;
import org.springframework.http.HttpStatus;
import org.springframework.stereotype.Component;

/**
 * jdy2-market: 应用功能拆开卖（契约 product/80 §7）—— 这张码所属的功能买没买。
 *
 * <p>安装服务锁功能时带 reason=module，停用的同时在操作日志里留一条记号；买了以后来恢复，再留一条解开的记号。
 * 看最近一条记号就知道锁没锁。记号和配置在同一个企业库，不用去问别的服务，也就没有「查不到」的情况。
 * 企业管理员后来的编辑、停用不影响记号，所以锁着时怎么点都启用不了。</p>
 */
@Component
public class QrModuleLock {

    public static final String LOCK_SUMMARY = "功能还没有开通或已到期，应用市场停用";
    public static final String UNLOCK_SUMMARY = "功能已开通，应用市场解除停用";

    private final QrConfigOperationLogMapper logs;

    public QrModuleLock(QrConfigOperationLogMapper logs) {
        this.logs = logs;
    }

    public boolean isLocked(long configId) {
        QrConfigOperationLog last = logs.selectOne(new LambdaQueryWrapper<QrConfigOperationLog>()
                .eq(QrConfigOperationLog::getConfigId, configId)
                .eq(QrConfigOperationLog::getOperatorId, MarketQrService.OPERATOR_ID)
                .in(QrConfigOperationLog::getChangeSummary, List.of(LOCK_SUMMARY, UNLOCK_SUMMARY))
                .orderByDesc(QrConfigOperationLog::getId)
                .last("LIMIT 1"));
        return last != null && LOCK_SUMMARY.equals(last.getChangeSummary());
    }

    public void assertOpen(long configId) {
        if (isLocked(configId)) {
            throw new ApiException(HttpStatus.FORBIDDEN, "MODULE_LOCKED", "这个二维码所属的功能还没有开通或已到期，开通后会自动恢复");
        }
    }
}
