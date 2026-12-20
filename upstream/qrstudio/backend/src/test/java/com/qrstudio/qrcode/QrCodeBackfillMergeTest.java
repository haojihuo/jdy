package com.qrstudio.qrcode;

import static org.junit.jupiter.api.Assertions.assertEquals;
import static org.junit.jupiter.api.Assertions.assertSame;
import static org.junit.jupiter.api.Assertions.assertTrue;
import static org.mockito.ArgumentMatchers.any;
import static org.mockito.ArgumentMatchers.anyLong;
import static org.mockito.ArgumentMatchers.eq;
import static org.mockito.Mockito.mock;
import static org.mockito.Mockito.never;
import static org.mockito.Mockito.times;
import static org.mockito.Mockito.verify;
import static org.mockito.Mockito.when;

import com.baomidou.mybatisplus.core.MybatisConfiguration;
import com.baomidou.mybatisplus.core.metadata.TableInfoHelper;
import com.baomidou.mybatisplus.extension.plugins.pagination.Page;
import com.qrstudio.integration.cube.client.CubeSystemAppClient;
import com.qrstudio.qrconfig.entity.QrCode;
import com.qrstudio.qrconfig.entity.QrConfig;
import com.qrstudio.qrconfig.entity.QrConfigTargetRecord;
import com.qrstudio.qrconfig.mapper.QrConfigMapper;
import com.qrstudio.qrconfig.mapper.QrConfigTargetRecordMapper;
import com.qrstudio.tenant.context.TenantContext;
import java.util.ArrayDeque;
import java.util.ArrayList;
import java.util.List;
import java.util.Set;
import java.util.concurrent.ConcurrentHashMap;
import org.apache.ibatis.builder.MapperBuilderAssistant;
import org.junit.jupiter.api.AfterEach;
import org.junit.jupiter.api.BeforeEach;
import org.junit.jupiter.api.Test;
import org.springframework.core.task.TaskExecutor;

class QrCodeBackfillMergeTest {

    private final QrConfigMapper configMapper = mock(QrConfigMapper.class);
    private final QrConfigTargetRecordMapper targetRecordMapper = mock(QrConfigTargetRecordMapper.class);
    private final QrCodeIssueService qrCodeIssueService = mock(QrCodeIssueService.class);
    private final Set<String> activeCodes = ConcurrentHashMap.newKeySet();
    private final ManualExecutor executor = new ManualExecutor();
    private QrCodeBackfillService service;

    @BeforeEach
    void setUp() {
        TableInfoHelper.initTableInfo(
                new MapperBuilderAssistant(new MybatisConfiguration(), ""), QrConfigTargetRecord.class);
        service = new QrCodeBackfillService(
                configMapper,
                targetRecordMapper,
                mock(CubeSystemAppClient.class),
                qrCodeIssueService,
                mock(QrRecordIssueGuard.class),
                executor);
        when(configMapper.selectById(8L)).thenAnswer(invocation -> viewSingle(3));
        when(targetRecordMapper.selectPage(any(), any())).thenAnswer(invocation -> pageOf(List.of(binding("王五"))));
        when(qrCodeIssueService.findPreviewableBySourceRecordIds(anyLong(), any())).thenAnswer(invocation -> {
            @SuppressWarnings("unchecked")
            List<String> ids = invocation.getArgument(1);
            List<QrCode> codes = new ArrayList<>();
            if (ids == null) {
                return codes;
            }
            long companyId = TenantContext.getCompanyId() == null ? 0L : TenantContext.getCompanyId();
            for (String id : ids) {
                if (activeCodes.contains(companyId + ":" + id)) {
                    QrCode code = new QrCode();
                    code.setSourceRecordId(id);
                    code.setStatus("active");
                    code.setShortCode("kept-" + id);
                    codes.add(code);
                }
            }
            return codes;
        });
        when(qrCodeIssueService.getOrIssueCode(any(), any(), any())).thenAnswer(invocation -> {
            String recordId = invocation.getArgument(2);
            long companyId = TenantContext.getCompanyId() == null ? 0L : TenantContext.getCompanyId();
            activeCodes.add(companyId + ":" + recordId);
            QrCode code = new QrCode();
            code.setSourceRecordId(recordId);
            code.setStatus("active");
            return code;
        });
    }

    @AfterEach
    void tearDown() {
        TenantContext.clear();
    }

    @Test
    void sameConfigIdInTwoCompaniesBothReceiveCodes() {
        when(targetRecordMapper.selectPage(any(), any())).thenAnswer(invocation -> {
            long companyId = TenantContext.getCompanyId();
            String recordId = companyId == 1L ? "企业一记录" : "企业二记录";
            return pageOf(List.of(binding(recordId)));
        });

        service.backfill(8L, 3, 1L, null, null);
        service.backfill(8L, 3, 2L, null, null);
        assertEquals(2, executor.size());
        executor.drain();

        verify(qrCodeIssueService).getOrIssueCode(any(), any(), eq("企业一记录"));
        verify(qrCodeIssueService).getOrIssueCode(any(), any(), eq("企业二记录"));
    }

    @Test
    void olderVersionArrivingLaterDoesNotReplaceNewerTask() {
        service.backfill(8L, 3, 1L, null, null);
        service.backfill(8L, 2, 1L, null, null);
        assertEquals(1, executor.size());
        executor.drain();

        verify(qrCodeIssueService, times(1)).getOrIssueCode(any(), any(), eq("王五"));
    }

    @Test
    void nullVersionDoesNotReplaceQueuedVersion() {
        QrCodeBackfillService.PendingBackfill versioned = job(3);
        QrCodeBackfillService.PendingBackfill blank = job(null);
        assertSame(versioned, QrCodeBackfillService.preferPending(versioned, blank));
        assertSame(versioned, QrCodeBackfillService.preferPending(blank, versioned));
        assertSame(versioned, QrCodeBackfillService.preferPending(versioned, job(3)));
        assertSame(versioned, QrCodeBackfillService.preferPending(versioned, job(2)));
        assertEquals(4, QrCodeBackfillService.preferPending(versioned, job(4)).expectedVersion());
    }

    @Test
    void sameVersionRequestDoesNotIssueTwice() {
        activeCodes.add("1:张三");
        when(targetRecordMapper.selectPage(any(), any()))
                .thenAnswer(invocation -> pageOf(List.of(binding("张三"), binding("王五"))));

        service.backfill(8L, 3, 1L, null, null);
        service.backfill(8L, 3, 1L, null, null);
        executor.drain();
        service.backfill(8L, 3, 1L, null, null);
        executor.drain();

        verify(qrCodeIssueService, times(1)).getOrIssueCode(any(), any(), eq("王五"));
        verify(qrCodeIssueService, never()).getOrIssueCode(any(), any(), eq("张三"));
    }

    @Test
    void latestTaskDoesNotIssueUncheckedRecord() {
        when(targetRecordMapper.selectPage(any(), any()))
                .thenAnswer(invocation -> pageOf(List.of(binding("张三"), binding("王五"))));
        activeCodes.add("1:张三");

        service.backfill(8L, 3, 1L, null, null);
        executor.drain();

        verify(qrCodeIssueService, times(1)).getOrIssueCode(any(), any(), eq("王五"));
        verify(qrCodeIssueService, never()).getOrIssueCode(any(), any(), eq("李四"));
        assertTrue(activeCodes.contains("1:王五"));
    }

    private static QrConfig viewSingle(int currentVersion) {
        QrConfig config = new QrConfig();
        config.setId(8L);
        config.setGenerationMode("entry");
        config.setPurpose("view_single");
        config.setStatus("enabled");
        config.setVersion(currentVersion);
        return config;
    }

    private static QrConfigTargetRecord binding(String recordId) {
        QrConfigTargetRecord row = new QrConfigTargetRecord();
        row.setConfigId(8L);
        row.setSourceRecordId(recordId);
        row.setRecordLabel(recordId);
        return row;
    }

    private static Page<QrConfigTargetRecord> pageOf(List<QrConfigTargetRecord> records) {
        Page<QrConfigTargetRecord> page = new Page<>(1, 100);
        page.setTotal(records.size());
        page.setRecords(records);
        return page;
    }

    private static QrCodeBackfillService.PendingBackfill job(Integer version) {
        return new QrCodeBackfillService.PendingBackfill(version, 1L, null, null);
    }

    private static final class ManualExecutor implements TaskExecutor {
        private final ArrayDeque<Runnable> tasks = new ArrayDeque<>();

        @Override
        public void execute(Runnable task) {
            tasks.add(task);
        }

        int size() {
            return tasks.size();
        }

        void drain() {
            Runnable task;
            while ((task = tasks.poll()) != null) {
                task.run();
            }
        }
    }
}
