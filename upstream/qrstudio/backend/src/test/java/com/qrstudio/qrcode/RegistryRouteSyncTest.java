package com.qrstudio.qrcode;

import static org.mockito.Mockito.never;
import static org.mockito.Mockito.verify;

import org.junit.jupiter.api.AfterEach;
import org.junit.jupiter.api.Test;
import org.junit.jupiter.api.extension.ExtendWith;
import org.mockito.Mock;
import org.mockito.junit.jupiter.MockitoExtension;
import org.springframework.transaction.support.TransactionSynchronization;
import org.springframework.transaction.support.TransactionSynchronizationManager;

@ExtendWith(MockitoExtension.class)
class RegistryRouteSyncTest {

    @Mock
    private ShortCodeRouteRepository shortCodeRouteRepository;

    @AfterEach
    void tearDown() {
        if (TransactionSynchronizationManager.isSynchronizationActive()) {
            TransactionSynchronizationManager.clearSynchronization();
        }
    }

    @Test
    void rollsBackDeletesRouteOnTransactionRollback() {
        TransactionSynchronizationManager.initSynchronization();
        RegistryRouteSync.deleteRouteIfTransactionRollsBack(shortCodeRouteRepository, "Ab12Cd34");

        for (TransactionSynchronization sync : TransactionSynchronizationManager.getSynchronizations()) {
            sync.afterCompletion(TransactionSynchronization.STATUS_ROLLED_BACK);
        }

        verify(shortCodeRouteRepository).deleteByShortCode("Ab12Cd34");
    }

    @Test
    void rollsBackCompensationSkippedOnCommit() {
        TransactionSynchronizationManager.initSynchronization();
        RegistryRouteSync.deleteRouteIfTransactionRollsBack(shortCodeRouteRepository, "Ab12Cd34");

        for (TransactionSynchronization sync : TransactionSynchronizationManager.getSynchronizations()) {
            sync.afterCompletion(TransactionSynchronization.STATUS_COMMITTED);
        }

        verify(shortCodeRouteRepository, never()).deleteByShortCode("Ab12Cd34");
    }

    @Test
    void deleteRouteAfterCommitWaitsForCommit() {
        TransactionSynchronizationManager.initSynchronization();
        RegistryRouteSync.deleteRouteAfterCommit(shortCodeRouteRepository, "Ab12Cd34");

        verify(shortCodeRouteRepository, never()).deleteByShortCode("Ab12Cd34");

        for (TransactionSynchronization sync : TransactionSynchronizationManager.getSynchronizations()) {
            sync.afterCommit();
        }

        verify(shortCodeRouteRepository).deleteByShortCode("Ab12Cd34");
    }

    @Test
    void deleteRouteAfterCommitRunsImmediatelyWithoutTransaction() {
        RegistryRouteSync.deleteRouteAfterCommit(shortCodeRouteRepository, "Ab12Cd34");
        verify(shortCodeRouteRepository).deleteByShortCode("Ab12Cd34");
    }
}
