package com.qrstudio.qrconfig.service;

import static org.junit.jupiter.api.Assertions.assertEquals;
import static org.junit.jupiter.api.Assertions.assertNotEquals;
import static org.junit.jupiter.api.Assertions.assertThrows;
import static org.junit.jupiter.api.Assertions.assertTrue;
import static org.mockito.ArgumentMatchers.any;
import static org.mockito.ArgumentMatchers.anyInt;
import static org.mockito.ArgumentMatchers.anyLong;
import static org.mockito.ArgumentMatchers.anyString;
import static org.mockito.Mockito.mock;
import static org.mockito.Mockito.times;
import static org.mockito.Mockito.verify;
import static org.mockito.Mockito.verifyNoInteractions;
import static org.mockito.Mockito.when;

import com.baomidou.mybatisplus.core.MybatisConfiguration;
import com.baomidou.mybatisplus.core.conditions.AbstractWrapper;
import com.baomidou.mybatisplus.core.metadata.TableInfoHelper;
import com.fasterxml.jackson.databind.ObjectMapper;
import com.qrstudio.auth.service.AuthService;
import com.qrstudio.common.ApiException;
import com.qrstudio.integration.cube.service.CubeSystemService;
import com.qrstudio.qrcode.QrCodeBackfillService;
import com.qrstudio.qrcode.QrCodeIssueService;
import com.qrstudio.qrconfig.dependency.ResourceDependencyValidationService;
import com.qrstudio.qrconfig.dto.QrConfigResponse;
import com.qrstudio.qrconfig.dto.QrConfigUpsertRequest;
import com.qrstudio.qrconfig.entity.QrConfig;
import com.qrstudio.qrconfig.entity.QrConfigDisplayField;
import com.qrstudio.qrconfig.entity.QrConfigTargetRecord;
import com.qrstudio.qrconfig.entity.QrDataSource;
import com.qrstudio.qrconfig.mapper.QrCodeMapper;
import com.qrstudio.qrconfig.mapper.QrConfigDisplayFieldMapper;
import com.qrstudio.qrconfig.mapper.QrConfigMapper;
import com.qrstudio.qrconfig.mapper.QrConfigTargetRecordMapper;
import com.qrstudio.qrconfig.mapper.QrDataSourceMapper;
import com.qrstudio.scan.service.ScanLogService;
import com.qrstudio.tenant.context.TenantContext;
import jakarta.servlet.http.HttpServletRequest;
import java.lang.reflect.Field;
import java.util.ArrayList;
import java.util.List;
import java.util.Locale;
import java.util.Map;
import java.util.concurrent.ConcurrentHashMap;
import java.util.concurrent.CountDownLatch;
import java.util.concurrent.CyclicBarrier;
import java.util.concurrent.ExecutionException;
import java.util.concurrent.ExecutorService;
import java.util.concurrent.Executors;
import java.util.concurrent.Future;
import java.util.concurrent.TimeUnit;
import java.util.concurrent.atomic.AtomicInteger;
import org.apache.ibatis.builder.MapperBuilderAssistant;
import org.junit.jupiter.api.AfterEach;
import org.junit.jupiter.api.BeforeEach;
import org.junit.jupiter.api.Test;
import org.springframework.dao.DuplicateKeyException;
import org.springframework.http.HttpStatus;
import org.springframework.mock.web.MockHttpServletRequest;
import org.springframework.web.context.request.RequestContextHolder;
import org.springframework.web.context.request.ServletRequestAttributes;

/**
 * 创建接口幂等重试。QR-148：第一次已经落库但客户端超时重试时，应返回原配置，不能先被重复配置校验拦截。
 */
class QrConfigCreateIdempotencyTest {

    private static final String KEY = "qr-148-idempotency-key";

    private final QrConfigMapper configMapper = mock(QrConfigMapper.class);
    private final QrCodeIssueService qrCodeIssueService = mock(QrCodeIssueService.class);
    private final QrCodeBackfillService qrCodeBackfillService = mock(QrCodeBackfillService.class);
    private final ConfigOperationLogService configOperationLogService = mock(ConfigOperationLogService.class);
    private final CubeSystemService cubeSystemService = mock(CubeSystemService.class);

    private final Map<Long, List<QrConfig>> configsByCompany = new ConcurrentHashMap<>();
    private final AtomicInteger insertAttempts = new AtomicInteger();
    private final AtomicInteger insertedRows = new AtomicInteger();
    private final Object storeLock = new Object();
    private IdempotencyRace race;
    private DuplicateCheckAfterCommit lateCommit;

    private QrConfigService service;

    @BeforeEach
    void setUp() {
        initTable(QrConfig.class);
        initTable(QrConfigDisplayField.class);
        initTable(QrConfigTargetRecord.class);
        initTable(QrDataSource.class);

        QrDataSource dataSource = new QrDataSource();
        dataSource.setId(5L);
        dataSource.setSourceCode("cube_main");
        QrDataSourceMapper dataSourceMapper = mock(QrDataSourceMapper.class);
        when(dataSourceMapper.selectOne(any())).thenReturn(dataSource);

        QrConfigDisplayFieldMapper displayFieldMapper = mock(QrConfigDisplayFieldMapper.class);
        when(displayFieldMapper.selectList(any())).thenReturn(List.of());
        QrConfigTargetRecordMapper targetRecordMapper = mock(QrConfigTargetRecordMapper.class);
        when(targetRecordMapper.selectList(any())).thenReturn(List.of());
        when(qrCodeIssueService.listPreviewableByConfigId(anyLong())).thenReturn(List.of());
        when(qrCodeIssueService.issueForConfig(any())).thenReturn(List.of());
        org.mockito.Mockito.doNothing()
                .when(cubeSystemService)
                .assertConfigResourceAccess(any(), any(), any(), any());

        when(configMapper.acquireBusinessLock(anyString(), anyInt())).thenReturn(1);
        when(configMapper.releaseBusinessLock(anyString())).thenReturn(1);
        stubConfigStore();
        service = new QrConfigService(
                configMapper,
                displayFieldMapper,
                targetRecordMapper,
                mock(QrCodeMapper.class),
                dataSourceMapper,
                new ObjectMapper(),
                qrCodeIssueService,
                qrCodeBackfillService,
                mock(ScanLogService.class),
                configOperationLogService,
                cubeSystemService,
                mock(AuthService.class),
                mock(ResourceDependencyValidationService.class),
                null,
                null);
        useDirectTransaction(service);
        TenantContext.setCompanyId(1L);
        RequestContextHolder.setRequestAttributes(new ServletRequestAttributes(new MockHttpServletRequest()));
    }

    @AfterEach
    void tearDown() {
        TenantContext.clear();
        RequestContextHolder.resetRequestAttributes();
    }

    @Test
    void qr148SameKeyRetryReturnsOriginalConfig() {
        QrConfigResponse created = service.create(entryRequest("门禁入口"), KEY);

        QrConfigResponse retried = service.create(entryRequest("门禁入口"), " " + KEY + " ");

        assertEquals(created.getId(), retried.getId());
        assertEquals("门禁入口", retried.getName());
        assertEquals(1, insertedRows.get());
        assertEquals(List.of(created.getId()), storedIds(1L));
        verify(cubeSystemService, times(2)).assertConfigResourceAccess(
                any(HttpServletRequest.class), any(), any(), any());
        verify(qrCodeIssueService, times(1)).issueForConfig(any());
        verify(configOperationLogService, times(1)).record(
                anyLong(),
                org.mockito.ArgumentMatchers.eq(ConfigOperationLogService.ACTION_CREATE),
                any(),
                any(),
                org.mockito.ArgumentMatchers.eq("创建配置"));
        verifyNoInteractions(qrCodeBackfillService);
    }

    @Test
    void sameKeyConcurrentRetryHitsUniqueConstraintAndDoesNotReissue() throws Exception {
        race = new IdempotencyRace();
        ExecutorService pool = Executors.newFixedThreadPool(2);
        try {
            Future<QrConfigResponse> first = pool.submit(() -> createInWorker(entryRequest("门禁入口"), KEY));
            Future<QrConfigResponse> second = pool.submit(() -> createInWorker(entryRequest("门禁入口"), KEY));
            QrConfigResponse left = await(first);
            QrConfigResponse right = await(second);

            assertEquals(left.getId(), right.getId());
            assertEquals(1, insertedRows.get());
            assertTrue(insertAttempts.get() >= 1 && insertAttempts.get() <= 2);
            verify(qrCodeIssueService, times(1)).issueForConfig(any());
            verify(configOperationLogService, times(1)).record(
                    anyLong(),
                    org.mockito.ArgumentMatchers.eq(ConfigOperationLogService.ACTION_CREATE),
                    any(),
                    any(),
                    any());
            verifyNoInteractions(qrCodeBackfillService);
        } finally {
            pool.shutdownNow();
        }
    }

    @Test
    void sameKeyDuplicateCheckAfterPeerCommitReturnsOriginalConfig() throws Exception {
        lateCommit = new DuplicateCheckAfterCommit();
        ExecutorService pool = Executors.newSingleThreadExecutor();
        try {
            Future<QrConfigResponse> requestB = pool.submit(
                    () -> createInWorker(entryRequest("门禁入口"), KEY));
            lateCommit.awaitFirstMiss();
            QrConfigResponse requestA;
            try {
                requestA = service.create(entryRequest("门禁入口"), KEY);
            } finally {
                lateCommit.peerCommitted();
            }
            QrConfigResponse replayed = await(requestB);

            assertEquals(requestA.getId(), replayed.getId());
            assertEquals("门禁入口", replayed.getName());
            assertEquals(1, insertAttempts.get());
            assertEquals(1, insertedRows.get());
            verify(qrCodeIssueService, times(1)).issueForConfig(any());
            verify(configOperationLogService, times(1)).record(
                    anyLong(),
                    org.mockito.ArgumentMatchers.eq(ConfigOperationLogService.ACTION_CREATE),
                    any(),
                    any(),
                    org.mockito.ArgumentMatchers.eq("创建配置"));
            verifyNoInteractions(qrCodeBackfillService);
        } finally {
            pool.shutdownNow();
        }
    }

    @Test
    void sameKeyDifferentContentConcurrentUniqueConstraintReturnsConflict() throws Exception {
        race = new IdempotencyRace();
        ExecutorService pool = Executors.newFixedThreadPool(2);
        try {
            Future<QrConfigResponse> first = pool.submit(() -> createInWorker(entryRequest("门禁入口"), KEY));
            Future<QrConfigResponse> second = pool.submit(() -> createInWorker(entryRequest("另一份配置"), KEY));
            Outcome left = outcome(first);
            Outcome right = outcome(second);

            QrConfigResponse created = left.response != null ? left.response : right.response;
            ApiException conflict = left.error != null ? left.error : right.error;
            assertEquals(created.getId(), String.valueOf(configsByCompany.get(1L).get(0).getId()));
            assertEquals(created.getName(), configsByCompany.get(1L).get(0).getName());
            assertEquals(HttpStatus.CONFLICT, conflict.getStatus());
            assertEquals("IDEMPOTENCY_CONFLICT", conflict.getCode());
            assertEquals(2, insertAttempts.get());
            assertEquals(1, insertedRows.get());
            verify(qrCodeIssueService, times(1)).issueForConfig(any());
            verify(configOperationLogService, times(1)).record(anyLong(), any(), any(), any(), any());
            verifyNoInteractions(qrCodeBackfillService);
        } finally {
            pool.shutdownNow();
        }
    }

    @Test
    void entryCreateLockIgnoresNameAndExpiryButFollowsForm() {
        QrConfigUpsertRequest original = entryRequest("门禁入口");
        QrConfigUpsertRequest renamed = entryRequest("另一个名称");
        renamed.setExpiryPolicy("permanent");
        QrConfigUpsertRequest otherForm = entryRequest("门禁入口");
        otherForm.setFormId("9");

        assertEquals(service.businessDuplicateLockNames(original), service.businessDuplicateLockNames(renamed));
        assertNotEquals(service.businessDuplicateLockNames(original), service.businessDuplicateLockNames(otherForm));
    }

    @Test
    void fieldLocksIgnorePurposeAndOverlapOnEitherFieldIdentity() {
        QrConfigUpsertRequest view = fieldRequest("view", "field-a", "device_no");
        QrConfigUpsertRequest viewList = fieldRequest("view_list", "field-b", "device_no");
        QrConfigUpsertRequest sameId = fieldRequest("create", "field-a", "other_code");
        QrConfigUpsertRequest permanent = fieldRequest("view", "field-a", "device_no");
        permanent.setExpiryPolicy("permanent");

        assertEquals(service.businessDuplicateLockNames(view), service.businessDuplicateLockNames(
                fieldRequest("view_list", "field-a", "device_no")));
        assertTrue(intersects(service.businessDuplicateLockNames(view), service.businessDuplicateLockNames(viewList)));
        assertTrue(intersects(service.businessDuplicateLockNames(view), service.businessDuplicateLockNames(sameId)));
        assertTrue(java.util.Collections.disjoint(
                service.businessDuplicateLockNames(view), service.businessDuplicateLockNames(permanent)));
    }

    @Test
    void differentKeySameContentReturnsDuplicateConfig() {
        QrConfigResponse created = service.create(entryRequest("门禁入口"), KEY);

        ApiException ex = assertThrows(
                ApiException.class,
                () -> service.create(entryRequest("门禁入口"), "another-key"));

        assertEquals(HttpStatus.CONFLICT, ex.getStatus());
        assertEquals("DUPLICATE_CONFIG", ex.getCode());
        assertEquals(1, insertedRows.get());
        assertEquals(List.of(created.getId()), storedIds(1L));
        verify(qrCodeIssueService, times(1)).issueForConfig(any());
        verify(configOperationLogService, times(1)).record(anyLong(), any(), any(), any(), any());
        verifyNoInteractions(qrCodeBackfillService);
    }

    @Test
    void sameKeyDifferentContentReturnsIdempotencyConflict() {
        QrConfigResponse created = service.create(entryRequest("门禁入口"), KEY);

        ApiException ex = assertThrows(
                ApiException.class,
                () -> service.create(entryRequest("另一份配置"), KEY));

        assertEquals(HttpStatus.CONFLICT, ex.getStatus());
        assertEquals("IDEMPOTENCY_CONFLICT", ex.getCode());
        assertEquals(1, insertedRows.get());
        assertEquals("门禁入口", configsByCompany.get(1L).get(0).getName());
        assertEquals(created.getId(), String.valueOf(configsByCompany.get(1L).get(0).getId()));
        verify(qrCodeIssueService, times(1)).issueForConfig(any());
        verify(configOperationLogService, times(1)).record(anyLong(), any(), any(), any(), any());
        verifyNoInteractions(qrCodeBackfillService);
    }

    @Test
    void idempotencyKeyIsIsolatedAcrossCompanies() {
        QrConfigResponse companyOne = service.create(entryRequest("门禁入口"), KEY);

        TenantContext.setCompanyId(2L);
        QrConfigResponse companyTwo = service.create(entryRequest("门禁入口"), KEY);

        assertNotEquals(companyOne.getId(), companyTwo.getId());
        assertEquals(List.of(companyOne.getId()), storedIds(1L));
        assertEquals(List.of(companyTwo.getId()), storedIds(2L));

        TenantContext.setCompanyId(1L);
        assertEquals(companyOne.getId(), service.create(entryRequest("门禁入口"), KEY).getId());
        TenantContext.setCompanyId(2L);
        assertEquals(companyTwo.getId(), service.create(entryRequest("门禁入口"), KEY).getId());

        assertEquals(2, insertedRows.get());
        verify(qrCodeIssueService, times(2)).issueForConfig(any());
        verify(configOperationLogService, times(2)).record(anyLong(), any(), any(), any(), any());
        verifyNoInteractions(qrCodeBackfillService);
    }

    private QrConfigResponse createInWorker(QrConfigUpsertRequest request, String idempotencyKey) {
        TenantContext.setCompanyId(1L);
        RequestContextHolder.setRequestAttributes(new ServletRequestAttributes(new MockHttpServletRequest()));
        try {
            return service.create(request, idempotencyKey);
        } finally {
            TenantContext.clear();
            RequestContextHolder.resetRequestAttributes();
        }
    }

    private void stubConfigStore() {
        when(configMapper.insert(any(QrConfig.class))).thenAnswer(invocation -> {
            insertAttempts.incrementAndGet();
            QrConfig entity = invocation.getArgument(0);
            synchronized (storeLock) {
                List<QrConfig> rows = configsByCompany.computeIfAbsent(requireCompanyId(), key -> new ArrayList<>());
                boolean duplicated = rows.stream()
                        .anyMatch(row -> entity.getClientRequestId().equals(row.getClientRequestId()));
                if (duplicated) {
                    throw new DuplicateKeyException(
                            "Duplicate entry '" + entity.getClientRequestId()
                                    + "' for key 'uk_qr_config_client_request_id'");
                }
                entity.setId(insertedRows.incrementAndGet() + 100L);
                rows.add(entity);
                return 1;
            }
        });
        when(configMapper.selectOne(any())).thenAnswer(invocation -> {
            AbstractWrapper<?, ?, ?> wrapper = invocation.getArgument(0);
            String clientRequestId = clientRequestIdOf(wrapper);
            QrConfig found;
            synchronized (storeLock) {
                found = configsByCompany.getOrDefault(requireCompanyId(), List.of()).stream()
                        .filter(row -> clientRequestId.equals(row.getClientRequestId()))
                        .findFirst()
                        .orElse(null);
            }
            if (race != null) {
                return race.onLookup(found);
            }
            if (lateCommit != null) {
                return lateCommit.onLookup(found);
            }
            return found;
        });
        when(configMapper.selectById(any())).thenAnswer(invocation -> {
            long id = ((Number) invocation.getArgument(0)).longValue();
            synchronized (storeLock) {
                return configsByCompany.getOrDefault(requireCompanyId(), List.of()).stream()
                        .filter(row -> row.getId() != null && row.getId() == id)
                        .findFirst()
                        .orElse(null);
            }
        });
        when(configMapper.selectList(any())).thenAnswer(invocation -> {
            synchronized (storeLock) {
                return new ArrayList<>(configsByCompany.getOrDefault(requireCompanyId(), List.of()));
            }
        });
    }

    private List<String> storedIds(long companyId) {
        synchronized (storeLock) {
            return configsByCompany.getOrDefault(companyId, List.of()).stream()
                    .map(row -> String.valueOf(row.getId()))
                    .toList();
        }
    }

    private static long requireCompanyId() {
        Long companyId = TenantContext.getCompanyId();
        if (companyId == null) {
            throw new AssertionError("创建配置时缺少企业上下文");
        }
        return companyId;
    }

    private static String clientRequestIdOf(AbstractWrapper<?, ?, ?> wrapper) {
        String sql = wrapper.getSqlSegment();
        Map<String, Object> params = wrapper.getParamNameValuePairs();
        String lower = sql == null ? "" : sql.toLowerCase(Locale.ROOT);
        int column = lower.indexOf("client_request_id");
        if (column < 0) {
            column = lower.indexOf("clientrequestid");
        }
        if (column < 0 || params == null || params.isEmpty()) {
            throw new AssertionError("无法解析幂等键查询: sql=" + sql + ", params=" + params);
        }
        int marker = lower.indexOf("paramnamevaluepairs.", column);
        if (marker < 0) {
            throw new AssertionError("无法解析幂等键参数: sql=" + sql + ", params=" + params);
        }
        int start = marker + "paramnamevaluepairs.".length();
        int end = start;
        while (end < sql.length() && (Character.isLetterOrDigit(sql.charAt(end)) || sql.charAt(end) == '_')) {
            end++;
        }
        String paramName = sql.substring(start, end);
        Object value = params.get(paramName);
        if (value == null) {
            for (Map.Entry<String, Object> entry : params.entrySet()) {
                if (entry.getKey().equalsIgnoreCase(paramName)) {
                    value = entry.getValue();
                    break;
                }
            }
        }
        if (value == null) {
            throw new AssertionError("幂等键参数为空: sql=" + sql + ", params=" + params);
        }
        return String.valueOf(value);
    }

    private static boolean intersects(List<String> left, List<String> right) {
        for (String name : left) {
            if (right.contains(name)) {
                return true;
            }
        }
        return false;
    }

    private static QrConfigUpsertRequest fieldRequest(String purpose, String fieldId, String fieldCode) {
        QrConfigUpsertRequest request = entryRequest("字段码");
        request.setGenerationMode("field");
        request.setPurpose(purpose);
        request.setSourceFieldId(fieldId);
        request.setSourceFieldCode(fieldCode);
        request.setSourceFieldName("设备编号");
        QrConfigUpsertRequest.DisplayFieldRequest field = new QrConfigUpsertRequest.DisplayFieldRequest();
        field.setSourceFieldId("name");
        field.setSourceFieldName("姓名");
        field.setType("field_name");
        field.setLabel("姓名");
        request.setDisplayFields(List.of(field));
        return request;
    }

    private static QrConfigUpsertRequest entryRequest(String name) {
        QrConfigUpsertRequest request = new QrConfigUpsertRequest();
        request.setName(name);
        request.setGenerationMode("entry");
        request.setPurpose("create");
        request.setSystemId("20");
        request.setSystemName("设备管理系统");
        request.setFormId("2");
        request.setFormName("设备明细");
        request.setExpiryPolicy("form_disabled");
        return request;
    }

    private static void initTable(Class<?> entityClass) {
        TableInfoHelper.initTableInfo(new MapperBuilderAssistant(new MybatisConfiguration(), ""), entityClass);
    }

    private static void useDirectTransaction(QrConfigService service) {
        try {
            Field field = QrConfigService.class.getDeclaredField("self");
            field.setAccessible(true);
            field.set(service, service);
        } catch (ReflectiveOperationException ex) {
            throw new IllegalStateException(ex);
        }
    }

    private static Outcome outcome(Future<QrConfigResponse> future) throws Exception {
        try {
            return new Outcome(await(future), null);
        } catch (ApiException ex) {
            return new Outcome(null, ex);
        }
    }

    private record Outcome(QrConfigResponse response, ApiException error) {
    }

    private static QrConfigResponse await(Future<QrConfigResponse> future) throws Exception {
        try {
            return future.get(10, TimeUnit.SECONDS);
        } catch (ExecutionException ex) {
            if (ex.getCause() instanceof RuntimeException runtime) {
                throw runtime;
            }
            if (ex.getCause() instanceof Exception checked) {
                throw checked;
            }
            throw ex;
        }
    }

    /**
     * 让两个并发请求都错过事务内的第一次幂等查询，从而落到 client_request_id 唯一约束。
     */
    private static final class IdempotencyRace {
        private final CyclicBarrier barrier = new CyclicBarrier(2);
        private final Map<Long, AtomicInteger> lookups = new ConcurrentHashMap<>();

        private QrConfig onLookup(QrConfig found) {
            int count = lookups.computeIfAbsent(Thread.currentThread().getId(), id -> new AtomicInteger())
                    .incrementAndGet();
            if (count != 2) {
                return found;
            }
            try {
                barrier.await(5, TimeUnit.SECONDS);
            } catch (InterruptedException ex) {
                Thread.currentThread().interrupt();
                throw new IllegalStateException("并发重试被中断", ex);
            } catch (Exception ex) {
                throw new IllegalStateException("并发重试没有同时到达幂等查询", ex);
            }
            return null;
        }
    }

    /**
     * 请求 B 首次查幂等键时请求 A 尚未提交；A 提交后，B 的业务判重已经能看见这条配置。
     */
    private static final class DuplicateCheckAfterCommit {
        private final CountDownLatch firstLookupMissed = new CountDownLatch(1);
        private final CountDownLatch peerCommitted = new CountDownLatch(1);
        private final AtomicInteger lookups = new AtomicInteger();

        private QrConfig onLookup(QrConfig found) {
            if (lookups.incrementAndGet() == 1) {
                firstLookupMissed.countDown();
                await(peerCommitted, "等待对端提交超时");
                return null;
            }
            return found;
        }

        private void awaitFirstMiss() {
            await(firstLookupMissed, "请求 B 没有完成首次幂等查询");
        }

        private void peerCommitted() {
            peerCommitted.countDown();
        }

        private static void await(CountDownLatch latch, String timeoutMessage) {
            try {
                if (!latch.await(5, TimeUnit.SECONDS)) {
                    throw new IllegalStateException(timeoutMessage);
                }
            } catch (InterruptedException ex) {
                Thread.currentThread().interrupt();
                throw new IllegalStateException(timeoutMessage, ex);
            }
        }
    }
}
