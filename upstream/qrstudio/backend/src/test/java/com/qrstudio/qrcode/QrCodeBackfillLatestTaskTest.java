package com.qrstudio.qrcode;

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
import java.util.ArrayList;
import java.util.List;
import java.util.concurrent.CountDownLatch;
import java.util.concurrent.ExecutorService;
import java.util.concurrent.Executors;
import java.util.concurrent.TimeUnit;
import java.util.concurrent.atomic.AtomicInteger;
import java.util.concurrent.atomic.AtomicReference;
import org.apache.ibatis.builder.MapperBuilderAssistant;
import org.junit.jupiter.api.AfterEach;
import org.junit.jupiter.api.BeforeEach;
import org.junit.jupiter.api.Test;
import org.springframework.core.task.TaskExecutor;

class QrCodeBackfillLatestTaskTest {

    private final QrConfigMapper configMapper = mock(QrConfigMapper.class);
    private final QrConfigTargetRecordMapper targetRecordMapper = mock(QrConfigTargetRecordMapper.class);
    private final QrCodeIssueService qrCodeIssueService = mock(QrCodeIssueService.class);
    private final AtomicInteger version = new AtomicInteger(2);
    private final AtomicReference<List<QrConfigTargetRecord>> bindings = new AtomicReference<>(List.of());
    private final AtomicInteger lookups = new AtomicInteger();
    private final CountDownLatch firstLookupEntered = new CountDownLatch(1);
    private final CountDownLatch releaseFirstLookup = new CountDownLatch(1);
    private ExecutorService pool;
    private QrCodeBackfillService service;

    @BeforeEach
    void setUp() {
        TableInfoHelper.initTableInfo(
                new MapperBuilderAssistant(new MybatisConfiguration(), ""), QrConfigTargetRecord.class);
        pool = Executors.newSingleThreadExecutor();
        TaskExecutor executor = pool::execute;
        service = new QrCodeBackfillService(
                configMapper,
                targetRecordMapper,
                mock(CubeSystemAppClient.class),
                qrCodeIssueService,
                mock(QrRecordIssueGuard.class),
                executor);
        when(configMapper.selectById(8L)).thenAnswer(invocation -> {
            if (lookups.getAndIncrement() == 0) {
                firstLookupEntered.countDown();
                assertTrue(releaseFirstLookup.await(5, TimeUnit.SECONDS));
            }
            return viewSingle(version.get());
        });
        when(targetRecordMapper.selectPage(any(), any())).thenAnswer(invocation -> {
            List<QrConfigTargetRecord> records = new ArrayList<>(bindings.get());
            Page<QrConfigTargetRecord> page = new Page<>(1, 100);
            page.setTotal(records.size());
            page.setRecords(records);
            return page;
        });
        when(qrCodeIssueService.findPreviewableBySourceRecordIds(anyLong(), any())).thenAnswer(invocation -> {
            @SuppressWarnings("unchecked")
            List<String> ids = invocation.getArgument(1);
            if (ids == null || !ids.contains("张三")) {
                return List.of();
            }
            QrCode code = new QrCode();
            code.setSourceRecordId("张三");
            code.setStatus("active");
            code.setShortCode("zhang-old");
            return List.of(code);
        });
    }

    @AfterEach
    void tearDown() {
        releaseFirstLookup.countDown();
        pool.shutdownNow();
    }

    @Test
    void delayedFirstTaskExitsAndLatestTaskIssuesOnlyWang() throws Exception {
        bindings.set(List.of(binding("张三"), binding("李四"), binding("王五")));
        service.backfill(8L, 2, 1L, null, null);
        assertTrue(firstLookupEntered.await(5, TimeUnit.SECONDS));

        version.set(3);
        bindings.set(List.of(binding("张三"), binding("王五")));
        service.backfill(8L, 3, 1L, null, null);
        releaseFirstLookup.countDown();
        pool.shutdown();
        assertTrue(pool.awaitTermination(5, TimeUnit.SECONDS));

        verify(qrCodeIssueService, times(1)).getOrIssueCode(any(), any(), eq("王五"));
        verify(qrCodeIssueService, never()).getOrIssueCode(any(), any(), eq("张三"));
        verify(qrCodeIssueService, never()).getOrIssueCode(any(), any(), eq("李四"));
    }

    @Test
    void repeatedSavesWhileFirstTaskIsBlockedCollapseToTheLatestVersion() throws Exception {
        bindings.set(List.of(binding("张三"), binding("王五")));
        service.backfill(8L, 2, 1L, null, null);
        assertTrue(firstLookupEntered.await(5, TimeUnit.SECONDS));

        version.set(5);
        service.backfill(8L, 3, 1L, null, null);
        service.backfill(8L, 4, 1L, null, null);
        service.backfill(8L, 5, 1L, null, null);
        releaseFirstLookup.countDown();

        pool.shutdown();
        assertTrue(pool.awaitTermination(5, TimeUnit.SECONDS));

        verify(qrCodeIssueService, times(1)).getOrIssueCode(any(), any(), eq("王五"));
        verify(qrCodeIssueService, never()).getOrIssueCode(any(), any(), eq("张三"));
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
        row.setId((long) recordId.hashCode());
        row.setConfigId(8L);
        row.setSourceRecordId(recordId);
        row.setRecordLabel(recordId);
        return row;
    }
}
