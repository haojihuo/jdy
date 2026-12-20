package com.qrstudio.qrconfig.dependency;

import static org.junit.jupiter.api.Assertions.assertEquals;
import static org.junit.jupiter.api.Assertions.assertNull;
import static org.junit.jupiter.api.Assertions.assertThrows;
import static org.mockito.ArgumentMatchers.any;
import static org.mockito.ArgumentMatchers.eq;
import static org.mockito.Mockito.never;
import static org.mockito.Mockito.times;
import static org.mockito.Mockito.verify;
import static org.mockito.Mockito.when;

import com.baomidou.mybatisplus.core.conditions.query.LambdaQueryWrapper;
import com.qrstudio.common.ApiException;
import com.qrstudio.common.PageResult;
import com.qrstudio.integration.cube.service.CubeSystemService;
import com.qrstudio.qrconfig.entity.QrConfig;
import com.qrstudio.qrconfig.mapper.QrConfigDisplayFieldMapper;
import com.qrstudio.qrconfig.mapper.QrConfigMapper;
import com.qrstudio.qrconfig.mapper.QrDataSourceMapper;
import com.qrstudio.qrcode.QrCodeIssueService;
import com.qrstudio.qrconfig.service.ConfigOperationLogService;
import com.qrstudio.tenant.context.TenantContext;
import java.util.List;
import java.util.Map;
import org.junit.jupiter.api.AfterEach;
import org.junit.jupiter.api.BeforeEach;
import org.junit.jupiter.api.Test;
import org.junit.jupiter.api.extension.ExtendWith;
import org.mockito.ArgumentCaptor;
import org.mockito.Mock;
import org.mockito.junit.jupiter.MockitoExtension;
import org.springframework.http.HttpStatus;
import org.springframework.mock.web.MockHttpServletRequest;
import org.springframework.transaction.PlatformTransactionManager;
import org.springframework.transaction.TransactionDefinition;
import org.springframework.transaction.TransactionStatus;
import org.springframework.transaction.support.SimpleTransactionStatus;

@ExtendWith(MockitoExtension.class)
class ResourceDependencyValidationServiceTest {

    @Mock
    private DependencyValidator validator;
    @Mock
    private QrConfigMapper configMapper;
    @Mock
    private QrConfigDisplayFieldMapper displayFieldMapper;
    @Mock
    private com.qrstudio.qrconfig.mapper.QrConfigTargetRecordMapper targetRecordMapper;
    @Mock
    private QrDataSourceMapper dataSourceMapper;
    @Mock
    private CubeSystemService cubeSystemService;
    @Mock
    private ConfigOperationLogService configOperationLogService;
    @Mock
    private com.qrstudio.qrcode.QrCodeIssueService qrCodeIssueService;

    private ResourceDependencyValidationService service;

    @BeforeEach
    void setUp() {
        when(validator.adapterCode()).thenReturn("cube");
        service = new ResourceDependencyValidationService(
                List.of(validator),
                configMapper,
                displayFieldMapper,
                targetRecordMapper,
                dataSourceMapper,
                cubeSystemService,
                configOperationLogService,
                qrCodeIssueService,
                passthroughTransactionManager());
        TenantContext.setCompanyId(1L);
    }

    @AfterEach
    void tearDown() {
        TenantContext.clear();
    }

    @Test
    void revalidateMarksEnabledConfigAbnormal() {
        QrConfig enabled = config(1L, "enabled", null);
        when(configMapper.selectList(any(LambdaQueryWrapper.class))).thenReturn(List.of(enabled));
        when(cubeSystemService.resolveAuthorization(any())).thenReturn("Bearer t");
        when(cubeSystemService.resolveCompanyId(any())).thenReturn(1L);
        when(validator.validate(any(), eq("Bearer t"), eq(1L), any(), any()))
                .thenReturn(DependencyCheckResult.of(DependencyCheckCode.FORM_NOT_FOUND, "关联表单已删除"));
        when(configMapper.updateById(any(QrConfig.class))).thenReturn(1);
        QrConfig after = config(1L, "abnormal", "关联表单已删除");
        after.setVersion(2);
        when(configMapper.selectById(1L)).thenReturn(after);

        PageResult<Map<String, Object>> page =
                service.revalidate(List.of("1"), new MockHttpServletRequest());

        assertEquals(1, page.total());
        assertEquals("abnormal", page.items().get(0).get("status"));
        assertEquals("关联表单已删除", page.items().get(0).get("abnormalReason"));
        assertEquals(0, page.items().get(0).get("prunedRecords"));
        assertNull(page.items().get(0).get("checkCode"));
        assertNull(page.items().get(0).get("checkMessage"));
        verify(configOperationLogService).record(
                eq(1L),
                eq(ConfigOperationLogService.ACTION_ABNORMAL),
                eq("system"),
                eq("系统"),
                eq("关联表单已删除"));
    }

    @Test
    void revalidatePrunesPartialRecordMissingKeepsConfigEnabled() {
        QrConfig enabled = config(1L, "enabled", null);
        when(configMapper.selectList(any(LambdaQueryWrapper.class))).thenReturn(List.of(enabled));
        when(cubeSystemService.resolveAuthorization(any())).thenReturn("Bearer t");
        when(cubeSystemService.resolveCompanyId(any())).thenReturn(1L);
        when(validator.validate(any(), eq("Bearer t"), eq(1L), any(), any()))
                .thenReturn(DependencyCheckResult.partialRecords(
                        List.of("gone-1"),
                        "关联业务数据已部分删除"));
        when(qrCodeIssueService.invalidateActiveBySourceRecordIds(
                        eq(1L),
                        eq(List.of("gone-1")),
                        eq(QrCodeIssueService.REASON_RECORD_DELETED)))
                .thenReturn(2);

        PageResult<Map<String, Object>> page =
                service.revalidate(List.of("1"), new MockHttpServletRequest());

        assertEquals("enabled", page.items().get(0).get("status"));
        assertNull(page.items().get(0).get("abnormalReason"));
        assertEquals(2, page.items().get(0).get("prunedRecords"));
        assertNull(page.items().get(0).get("checkCode"));
        assertNull(page.items().get(0).get("checkMessage"));
        verify(configOperationLogService, times(1)).record(any(Long.class), any(), any(), any(), any());
    }

    @Test
    void revalidateMarksEnabledConfigAbnormalOnAllRecordsMissing() {
        QrConfig enabled = config(2L, "enabled", null);
        when(configMapper.selectList(any(LambdaQueryWrapper.class))).thenReturn(List.of(enabled));
        when(cubeSystemService.resolveAuthorization(any())).thenReturn("Bearer t");
        when(cubeSystemService.resolveCompanyId(any())).thenReturn(1L);
        when(validator.validate(any(), eq("Bearer t"), eq(1L), any(), any()))
                .thenReturn(DependencyCheckResult.of(
                        DependencyCheckCode.RECORD_NOT_FOUND,
                        "关联业务数据已全部删除",
                        List.of("gone-1", "gone-2")));
        when(qrCodeIssueService.invalidateActiveBySourceRecordIds(
                        eq(2L),
                        eq(List.of("gone-1", "gone-2")),
                        eq(QrCodeIssueService.REASON_RECORD_DELETED)))
                .thenReturn(2);
        when(configMapper.updateById(any(QrConfig.class))).thenReturn(1);
        QrConfig after = config(2L, "abnormal", "关联业务数据已全部删除");
        after.setVersion(2);
        when(configMapper.selectById(2L)).thenReturn(after);

        PageResult<Map<String, Object>> page =
                service.revalidate(List.of("2"), new MockHttpServletRequest());

        assertEquals("abnormal", page.items().get(0).get("status"));
        assertEquals("关联业务数据已全部删除", page.items().get(0).get("abnormalReason"));
        assertEquals(2, page.items().get(0).get("prunedRecords"));
        assertNull(page.items().get(0).get("checkCode"));
        assertNull(page.items().get(0).get("checkMessage"));
        verify(qrCodeIssueService).invalidateActiveBySourceRecordIds(
                eq(2L),
                eq(List.of("gone-1", "gone-2")),
                eq(QrCodeIssueService.REASON_RECORD_DELETED));
        verify(configOperationLogService).record(
                eq(2L),
                eq(ConfigOperationLogService.ACTION_UPDATE),
                eq("system"),
                eq("系统"),
                eq("已标记 2 个业务数据二维码异常"));
        verify(configOperationLogService).record(
                eq(2L),
                eq(ConfigOperationLogService.ACTION_ABNORMAL),
                eq("system"),
                eq("系统"),
                eq("关联业务数据已全部删除"));
    }

    @Test
    void revalidateDoesNotOverrideDisabled() {
        QrConfig disabled = config(2L, "disabled", null);
        when(configMapper.selectList(any(LambdaQueryWrapper.class))).thenReturn(List.of(disabled));

        PageResult<Map<String, Object>> page =
                service.revalidate(List.of("2"), new MockHttpServletRequest());

        assertEquals("disabled", page.items().get(0).get("status"));
        assertNull(page.items().get(0).get("abnormalReason"));
        verify(validator, never()).validate(any(), any(), any(), any(), any());
        verify(configMapper, never()).updateById(any(QrConfig.class));
    }

    @Test
    void revalidateDoesNotOverrideAlreadyAbnormal() {
        QrConfig abnormal = config(4L, "abnormal", "系统不存在");
        when(configMapper.selectList(any(LambdaQueryWrapper.class))).thenReturn(List.of(abnormal));

        PageResult<Map<String, Object>> page =
                service.revalidate(List.of("4"), new MockHttpServletRequest());

        assertEquals("abnormal", page.items().get(0).get("status"));
        assertEquals("系统不存在", page.items().get(0).get("abnormalReason"));
        verify(validator, never()).validate(any(), any(), any(), any(), any());
        verify(configMapper, never()).updateById(any(QrConfig.class));
    }

    @Test
    void revalidateViewSingleProgressivelyInvalidatesQrCodesAsRecordsDeleted() {
        QrConfig enabled = viewSingleConfig(7L, "enabled", null);
        when(configMapper.selectList(any(LambdaQueryWrapper.class))).thenReturn(List.of(enabled));
        when(cubeSystemService.resolveAuthorization(any())).thenReturn("Bearer t");
        when(cubeSystemService.resolveCompanyId(any())).thenReturn(1L);

        // 第 1 轮：仅删除第 1 条业务数据 → 只作废对应二维码，配置仍启用。
        when(validator.validate(any(), eq("Bearer t"), eq(1L), any(), any()))
                .thenReturn(DependencyCheckResult.partialRecords(
                        List.of("r1"),
                        "关联业务数据已部分删除"));
        when(qrCodeIssueService.invalidateActiveBySourceRecordIds(
                        eq(7L),
                        eq(List.of("r1")),
                        eq(QrCodeIssueService.REASON_RECORD_DELETED)))
                .thenReturn(1);

        PageResult<Map<String, Object>> round1 =
                service.revalidate(List.of("7"), new MockHttpServletRequest());

        assertEquals("enabled", round1.items().get(0).get("status"));
        assertNull(round1.items().get(0).get("abnormalReason"));
        assertEquals(1, round1.items().get(0).get("prunedRecords"));
        verify(qrCodeIssueService).invalidateActiveBySourceRecordIds(
                eq(7L),
                eq(List.of("r1")),
                eq(QrCodeIssueService.REASON_RECORD_DELETED));
        verify(configMapper, never()).updateById(any(QrConfig.class));

        // 第 2 轮：再删除第 2、3 条 → 配置 abnormal，并作废全部 3 个二维码。
        when(validator.validate(any(), eq("Bearer t"), eq(1L), any(), any()))
                .thenReturn(DependencyCheckResult.of(
                        DependencyCheckCode.RECORD_NOT_FOUND,
                        ResourceDependencyValidationService.ALL_RECORDS_DELETED_REASON,
                        List.of("r1", "r2", "r3")));
        when(qrCodeIssueService.invalidateActiveBySourceRecordIds(
                        eq(7L),
                        eq(List.of("r1", "r2", "r3")),
                        eq(QrCodeIssueService.REASON_RECORD_DELETED)))
                .thenReturn(2);
        when(configMapper.updateById(any(QrConfig.class))).thenReturn(1);
        QrConfig afterAllGone = viewSingleConfig(
                7L, "abnormal", ResourceDependencyValidationService.ALL_RECORDS_DELETED_REASON);
        afterAllGone.setVersion(2);
        when(configMapper.selectById(7L)).thenReturn(afterAllGone);

        PageResult<Map<String, Object>> round2 =
                service.revalidate(List.of("7"), new MockHttpServletRequest());

        assertEquals("abnormal", round2.items().get(0).get("status"));
        assertEquals(
                ResourceDependencyValidationService.ALL_RECORDS_DELETED_REASON,
                round2.items().get(0).get("abnormalReason"));
        assertEquals(2, round2.items().get(0).get("prunedRecords"));
        verify(qrCodeIssueService).invalidateActiveBySourceRecordIds(
                eq(7L),
                eq(List.of("r1", "r2", "r3")),
                eq(QrCodeIssueService.REASON_RECORD_DELETED));

        // 第 3 轮：配置已是 abnormal，仍继续复检并再次尝试作废全部缺失记录对应二维码。
        when(configMapper.selectList(any(LambdaQueryWrapper.class)))
                .thenReturn(List.of(afterAllGone));
        when(validator.validate(any(), eq("Bearer t"), eq(1L), any(), any()))
                .thenReturn(DependencyCheckResult.of(
                        DependencyCheckCode.RECORD_NOT_FOUND,
                        ResourceDependencyValidationService.ALL_RECORDS_DELETED_REASON,
                        List.of("r1", "r2", "r3")));
        when(qrCodeIssueService.invalidateActiveBySourceRecordIds(
                        eq(7L),
                        eq(List.of("r1", "r2", "r3")),
                        eq(QrCodeIssueService.REASON_RECORD_DELETED)))
                .thenReturn(0);

        PageResult<Map<String, Object>> round3 =
                service.revalidate(List.of("7"), new MockHttpServletRequest());

        assertEquals("abnormal", round3.items().get(0).get("status"));
        assertEquals(
                ResourceDependencyValidationService.ALL_RECORDS_DELETED_REASON,
                round3.items().get(0).get("abnormalReason"));
        verify(validator, times(3)).validate(any(), eq("Bearer t"), eq(1L), any(), any());
        verify(qrCodeIssueService, times(2)).invalidateActiveBySourceRecordIds(
                eq(7L),
                eq(List.of("r1", "r2", "r3")),
                eq(QrCodeIssueService.REASON_RECORD_DELETED));
    }

    @Test
    void revalidateAllEnabledAlsoRetriesAllRecordsDeletedAbnormal() {
        QrConfig abnormal = viewSingleConfig(
                21L, "abnormal", ResourceDependencyValidationService.ALL_RECORDS_DELETED_REASON);
        when(configMapper.selectList(any(LambdaQueryWrapper.class)))
                .thenReturn(List.of(abnormal))
                .thenReturn(List.of());
        when(cubeSystemService.resolveAuthorization(any())).thenReturn("Bearer t");
        when(cubeSystemService.resolveCompanyId(any())).thenReturn(1L);
        when(validator.validate(any(), eq("Bearer t"), eq(1L), any(), any()))
                .thenReturn(DependencyCheckResult.of(
                        DependencyCheckCode.RECORD_NOT_FOUND,
                        ResourceDependencyValidationService.ALL_RECORDS_DELETED_REASON,
                        List.of("r1", "r2", "r3")));
        when(qrCodeIssueService.invalidateActiveBySourceRecordIds(
                        eq(21L),
                        eq(List.of("r1", "r2", "r3")),
                        eq(QrCodeIssueService.REASON_RECORD_DELETED)))
                .thenReturn(3);

        RevalidateBatchSummary summary = service.revalidateAllEnabled(100, 0);

        assertEquals(1, summary.checked());
        assertEquals(1, summary.markedAbnormal());
        verify(qrCodeIssueService).invalidateActiveBySourceRecordIds(
                eq(21L),
                eq(List.of("r1", "r2", "r3")),
                eq(QrCodeIssueService.REASON_RECORD_DELETED));
    }

    @Test
    void inaccessibleSystemDoesNotMarkAbnormal() {
        QrConfig enabled = config(5L, "enabled", null);
        when(configMapper.selectList(any(LambdaQueryWrapper.class))).thenReturn(List.of(enabled));
        when(cubeSystemService.resolveAuthorization(any())).thenReturn("Bearer t");
        when(cubeSystemService.resolveCompanyId(any())).thenReturn(1L);
        when(validator.validate(any(), eq("Bearer t"), eq(1L), any(), any()))
                .thenReturn(DependencyCheckResult.of(
                        DependencyCheckCode.SYSTEM_NOT_ACCESSIBLE, "当前账号无权访问该系统"));

        PageResult<Map<String, Object>> page =
                service.revalidate(List.of("5"), new MockHttpServletRequest());

        assertEquals("enabled", page.items().get(0).get("status"));
        assertEquals("SYSTEM_NOT_ACCESSIBLE", page.items().get(0).get("checkCode"));
        verify(configMapper, never()).updateById(any(QrConfig.class));
    }

    @Test
    void temporaryFailureDoesNotMarkAbnormal() {
        QrConfig enabled = config(3L, "enabled", null);
        when(configMapper.selectList(any(LambdaQueryWrapper.class))).thenReturn(List.of(enabled));
        when(cubeSystemService.resolveAuthorization(any())).thenReturn("Bearer t");
        when(cubeSystemService.resolveCompanyId(any())).thenReturn(1L);
        when(validator.validate(any(), eq("Bearer t"), eq(1L), any(), any()))
                .thenReturn(DependencyCheckResult.of(
                        DependencyCheckCode.TEMPORARILY_UNAVAILABLE,
                        "暂时无法校验依赖，请稍后重试"));

        PageResult<Map<String, Object>> page =
                service.revalidate(List.of("3"), new MockHttpServletRequest());

        assertEquals("enabled", page.items().get(0).get("status"));
        assertEquals("TEMPORARILY_UNAVAILABLE", page.items().get(0).get("checkCode"));
        assertEquals("暂时无法校验依赖，请稍后重试", page.items().get(0).get("checkMessage"));
        verify(configMapper, never()).updateById(any(QrConfig.class));
        verify(configOperationLogService, never()).record(any(Long.class), any(), any(), any(), any());
    }

    @Test
    void revalidateAllEnabledMarksMissingAndCountsTemporary() {
        QrConfig missing = config(10L, "enabled", null);
        QrConfig temporary = config(11L, "enabled", null);
        when(configMapper.selectList(any(LambdaQueryWrapper.class)))
                .thenReturn(List.of(missing, temporary))
                .thenReturn(List.of());
        when(cubeSystemService.resolveAuthorization(any())).thenReturn("Bearer t");
        when(cubeSystemService.resolveCompanyId(any())).thenReturn(1L);
        when(validator.validate(any(), eq("Bearer t"), eq(1L), any(), any()))
                .thenReturn(DependencyCheckResult.of(DependencyCheckCode.FORM_NOT_FOUND, "关联表单已删除"))
                .thenReturn(DependencyCheckResult.of(
                        DependencyCheckCode.TEMPORARILY_UNAVAILABLE,
                        "暂时无法校验依赖，请稍后重试"));
        when(configMapper.updateById(any(QrConfig.class))).thenReturn(1);

        RevalidateBatchSummary summary = service.revalidateAllEnabled(100, 0);

        assertEquals(2, summary.checked());
        assertEquals(1, summary.markedAbnormal());
        assertEquals(1, summary.temporarilyUnavailable());
        verify(configMapper).updateById(any(QrConfig.class));
        verify(configOperationLogService).record(
                eq(10L),
                eq(ConfigOperationLogService.ACTION_ABNORMAL),
                eq("system"),
                eq("系统"),
                eq("关联表单已删除"));
    }

    @Test
    void revalidateAllEnabledAbortsCompanyRoundOnTemporary() {
        QrConfig first = config(10L, "enabled", null);
        QrConfig second = config(11L, "enabled", null);
        when(configMapper.selectList(any(LambdaQueryWrapper.class)))
                .thenReturn(List.of(first, second));
        when(cubeSystemService.resolveAuthorization(any())).thenReturn("Bearer t");
        when(cubeSystemService.resolveCompanyId(any())).thenReturn(1L);
        when(validator.validate(any(), eq("Bearer t"), eq(1L), any(), any()))
                .thenReturn(DependencyCheckResult.of(
                        DependencyCheckCode.TEMPORARILY_UNAVAILABLE,
                        "暂时无法校验依赖，请稍后重试"));

        RevalidateBatchSummary summary = service.revalidateAllEnabled(100, 0);

        assertEquals(1, summary.checked());
        assertEquals(0, summary.markedAbnormal());
        assertEquals(1, summary.temporarilyUnavailable());
        verify(validator, times(1)).validate(any(), any(), any(), any(), any());
        verify(configMapper, never()).updateById(any(QrConfig.class));
    }

    @Test
    void requireUsableRejectsMissingResource() {
        ApiException ex = assertThrows(
                ApiException.class,
                () -> service.requireUsable(DependencyCheckResult.of(
                        DependencyCheckCode.SYSTEM_NOT_FOUND,
                        "系统不存在")));
        assertEquals(HttpStatus.UNPROCESSABLE_ENTITY, ex.getStatus());
        assertEquals("SYSTEM_NOT_FOUND", ex.getCode());
    }

    @Test
    void markAbnormalIfEnabledWritesLog() {
        QrConfig enabled = config(4L, "enabled", null);
        when(configMapper.updateById(any(QrConfig.class))).thenReturn(1);
        when(configMapper.selectById(4L)).thenReturn(config(4L, "abnormal", "系统不存在"));

        QrConfig saved = service.markAbnormalIfEnabled(enabled, "系统不存在");

        assertEquals("abnormal", saved.getStatus());
        ArgumentCaptor<QrConfig> captor = ArgumentCaptor.forClass(QrConfig.class);
        verify(configMapper).updateById(captor.capture());
        assertEquals("abnormal", captor.getValue().getStatus());
        assertEquals("系统不存在", captor.getValue().getAbnormalReason());
    }

    private static QrConfig config(long id, String status, String reason) {
        QrConfig config = new QrConfig();
        config.setId(id);
        config.setDataSourceId(1L);
        config.setSourceSystemId("9");
        config.setGenerationMode("entry");
        config.setPurpose("system_entry");
        config.setStatus(status);
        config.setAbnormalReason(reason);
        config.setVersion(1);
        return config;
    }

    private static QrConfig viewSingleConfig(long id, String status, String reason) {
        QrConfig config = config(id, status, reason);
        config.setPurpose("view_single");
        config.setSourceFormId("100");
        return config;
    }

    /** 单元测试用：回调原样执行，不依赖真实数据源事务。 */
    private static PlatformTransactionManager passthroughTransactionManager() {
        return new PlatformTransactionManager() {
            @Override
            public TransactionStatus getTransaction(TransactionDefinition definition) {
                return new SimpleTransactionStatus();
            }

            @Override
            public void commit(TransactionStatus status) {
                // no-op
            }

            @Override
            public void rollback(TransactionStatus status) {
                // no-op
            }
        };
    }
}
