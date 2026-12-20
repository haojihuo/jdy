package com.qrstudio.qrcode;

import org.slf4j.Logger;
import org.slf4j.LoggerFactory;
import org.springframework.transaction.support.TransactionSynchronization;
import org.springframework.transaction.support.TransactionSynchronizationManager;

/**
 * 注册库短码路由与企业库事务的最终一致辅助：注册库不在同一本地事务内，需显式补偿。
 */
final class RegistryRouteSync {

    private static final Logger log = LoggerFactory.getLogger(RegistryRouteSync.class);

    private RegistryRouteSync() {
    }

    /**
     * 路由已写入注册库后调用：若当前企业事务回滚，则补偿删除该短码路由，避免孤儿路由。
     */
    static void deleteRouteIfTransactionRollsBack(ShortCodeRouteRepository repository, String shortCode) {
        if (!TransactionSynchronizationManager.isSynchronizationActive()) {
            return;
        }
        TransactionSynchronizationManager.registerSynchronization(new TransactionSynchronization() {
            @Override
            public void afterCompletion(int status) {
                if (status != STATUS_ROLLED_BACK) {
                    return;
                }
                try {
                    repository.deleteByShortCode(shortCode);
                } catch (RuntimeException ex) {
                    log.warn("企业事务回滚后补偿删除短码路由失败 shortCode={}", shortCode, ex);
                }
            }
        });
    }

    /**
     * 删除配置等场景：等企业事务提交后再删注册库路由，避免回滚后出现「有码无路由」。
     * 无事务时立即删除。
     */
    static void deleteRouteAfterCommit(ShortCodeRouteRepository repository, String shortCode) {
        if (!TransactionSynchronizationManager.isSynchronizationActive()) {
            repository.deleteByShortCode(shortCode);
            return;
        }
        TransactionSynchronizationManager.registerSynchronization(new TransactionSynchronization() {
            @Override
            public void afterCommit() {
                try {
                    repository.deleteByShortCode(shortCode);
                } catch (RuntimeException ex) {
                    log.warn("企业事务提交后删除短码路由失败 shortCode={}", shortCode, ex);
                }
            }
        });
    }
}
