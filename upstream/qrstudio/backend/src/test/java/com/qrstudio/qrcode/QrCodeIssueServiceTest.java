package com.qrstudio.qrcode;

import static org.junit.jupiter.api.Assertions.assertEquals;
import static org.mockito.ArgumentMatchers.any;
import static org.mockito.ArgumentMatchers.anyString;
import static org.mockito.ArgumentMatchers.eq;
import static org.mockito.Mockito.doThrow;
import static org.mockito.Mockito.never;
import static org.mockito.Mockito.verify;
import static org.mockito.Mockito.when;

import com.qrstudio.config.QrStudioProperties;
import com.qrstudio.qrconfig.entity.QrCode;
import com.qrstudio.qrconfig.entity.QrConfig;
import com.qrstudio.qrconfig.mapper.QrCodeMapper;
import com.qrstudio.qrconfig.mapper.QrConfigTargetRecordMapper;
import com.qrstudio.tenant.context.TenantContext;
import org.junit.jupiter.api.AfterEach;
import org.junit.jupiter.api.BeforeEach;
import org.junit.jupiter.api.Test;
import org.junit.jupiter.api.extension.ExtendWith;
import org.mockito.ArgumentCaptor;
import org.mockito.Mock;
import org.mockito.junit.jupiter.MockitoExtension;
import org.springframework.dao.DuplicateKeyException;

@ExtendWith(MockitoExtension.class)
class QrCodeIssueServiceTest {

    @Mock
    private QrCodeMapper qrCodeMapper;
    @Mock
    private QrConfigTargetRecordMapper targetRecordMapper;
    @Mock
    private ShortCodeRouteRepository shortCodeRouteRepository;

    private QrCodeIssueService service;

    @BeforeEach
    void setUp() {
        QrStudioProperties properties = new QrStudioProperties();
        properties.getScan().setPublicBaseUrl("http://127.0.0.1:18080");
        service = new QrCodeIssueService(
                qrCodeMapper,
                targetRecordMapper,
                new ShortCodeGenerator(),
                shortCodeRouteRepository,
                properties);
        TenantContext.setCompanyId(1L);
    }

    @AfterEach
    void tearDown() {
        TenantContext.clear();
    }

    @Test
    void insertRetriesWithoutDeletingExistingRouteWhenRegistryConflicts() {
        QrConfig config = new QrConfig();
        config.setId(10L);
        config.setVersion(1);
        config.setGenerationMode("entry");
        config.setPurpose("system_entry");
        config.setCreatedBy("u1");
        config.setCreatedByName("测试");

        when(qrCodeMapper.insert(any(QrCode.class))).thenAnswer(invocation -> {
            QrCode code = invocation.getArgument(0);
            code.setId(100L);
            return 1;
        });
        doThrow(new DuplicateKeyException("route taken"))
                .doNothing()
                .when(shortCodeRouteRepository)
                .insert(anyString(), eq(1L), eq(100L));

        QrCode issued = service.issueOne(config, null, null);

        assertEquals(100L, issued.getId());
        verify(qrCodeMapper).physicalDeleteById(100L);
        verify(shortCodeRouteRepository, never()).deleteByShortCode(anyString());
    }

    @Test
    void revokeDefersRouteDeleteUntilAfterCommit() {
        QrCode active = new QrCode();
        active.setId(7L);
        active.setConfigId(3L);
        active.setShortCode("Ab12Cd34");
        active.setStatus("active");
        when(qrCodeMapper.selectList(any())).thenReturn(java.util.List.of(active));

        org.springframework.transaction.support.TransactionSynchronizationManager.initSynchronization();
        try {
            service.revokeByConfigId(3L);

            verify(shortCodeRouteRepository, never()).deleteByShortCode(anyString());
            verify(qrCodeMapper).updateById(any(QrCode.class));

            for (org.springframework.transaction.support.TransactionSynchronization sync
                    : org.springframework.transaction.support.TransactionSynchronizationManager.getSynchronizations()) {
                sync.afterCommit();
            }
            verify(shortCodeRouteRepository).deleteByShortCode("Ab12Cd34");
        } finally {
            org.springframework.transaction.support.TransactionSynchronizationManager.clearSynchronization();
        }
    }

    @Test
    void invalidateKeepsRouteAndMarksInvalid() {
        QrCode active = new QrCode();
        active.setId(7L);
        active.setConfigId(3L);
        active.setShortCode("Ab12Cd34");
        active.setStatus("active");
        when(qrCodeMapper.selectList(any())).thenReturn(java.util.List.of(active));

        service.invalidateActiveByConfigId(3L, QrCodeIssueService.REASON_CONFIG_UPDATED);

        ArgumentCaptor<QrCode> captor = ArgumentCaptor.forClass(QrCode.class);
        verify(qrCodeMapper).updateById(captor.capture());
        assertEquals("invalid", captor.getValue().getStatus());
        assertEquals(QrCodeIssueService.REASON_CONFIG_UPDATED, captor.getValue().getInvalidReason());
        verify(shortCodeRouteRepository, never()).deleteByShortCode(anyString());
    }

    @Test
    void buildScanUrlUsesPublicBase() {
        assertEquals("http://127.0.0.1:18080/q/Abc12345", service.buildScanUrl("Abc12345"));
    }
}
