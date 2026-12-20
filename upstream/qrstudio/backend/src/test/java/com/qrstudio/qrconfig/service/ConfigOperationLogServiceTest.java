package com.qrstudio.qrconfig.service;

import static org.junit.jupiter.api.Assertions.assertEquals;
import static org.mockito.ArgumentMatchers.any;
import static org.mockito.Mockito.verify;
import static org.mockito.Mockito.when;

import com.baomidou.mybatisplus.core.conditions.query.LambdaQueryWrapper;
import com.qrstudio.common.PageResult;
import com.qrstudio.qrconfig.entity.QrConfigOperationLog;
import com.qrstudio.qrconfig.mapper.QrConfigOperationLogMapper;
import java.time.LocalDateTime;
import java.util.List;
import java.util.Map;
import org.junit.jupiter.api.BeforeEach;
import org.junit.jupiter.api.Test;
import org.junit.jupiter.api.extension.ExtendWith;
import org.mockito.ArgumentCaptor;
import org.mockito.Mock;
import org.mockito.junit.jupiter.MockitoExtension;

@ExtendWith(MockitoExtension.class)
class ConfigOperationLogServiceTest {

    @Mock
    private QrConfigOperationLogMapper operationLogMapper;

    private ConfigOperationLogService service;

    @BeforeEach
    void setUp() {
        service = new ConfigOperationLogService(operationLogMapper);
    }

    @Test
    void mapsActionsForFrontend() {
        assertEquals("创建", ConfigOperationLogService.toDisplayAction("create"));
        assertEquals("编辑", ConfigOperationLogService.toDisplayAction("update"));
        assertEquals("启用", ConfigOperationLogService.toDisplayAction("enable"));
        assertEquals("停用", ConfigOperationLogService.toDisplayAction("disable"));
        assertEquals("删除", ConfigOperationLogService.toDisplayAction("delete"));
        assertEquals("异常", ConfigOperationLogService.toDisplayAction("abnormal"));
        assertEquals("修复", ConfigOperationLogService.toDisplayAction("repair"));
        assertEquals("异常", ConfigOperationLogService.toDisplayAction(ConfigOperationLogService.ACTION_ABNORMAL));
        assertEquals("修复", ConfigOperationLogService.toDisplayAction(ConfigOperationLogService.ACTION_REPAIR));
    }

    @Test
    void recordInsertsAuditRow() {
        service.record(9L, ConfigOperationLogService.ACTION_CREATE, "u1", "张三", "创建配置");

        ArgumentCaptor<QrConfigOperationLog> captor = ArgumentCaptor.forClass(QrConfigOperationLog.class);
        verify(operationLogMapper).insert(captor.capture());
        QrConfigOperationLog log = captor.getValue();
        assertEquals(9L, log.getConfigId());
        assertEquals("create", log.getAction());
        assertEquals("张三", log.getOperatorName());
        assertEquals("创建配置", log.getChangeSummary());
    }

    @Test
    void listByConfigReturnsFrontendShape() {
        QrConfigOperationLog log = new QrConfigOperationLog();
        log.setId(1L);
        log.setConfigId(9L);
        log.setAction("disable");
        log.setOperatorName("赵主管");
        log.setChangeSummary("停用配置");
        log.setCreatedAt(LocalDateTime.of(2026, 7, 9, 8, 0, 0));
        when(operationLogMapper.selectList(any(LambdaQueryWrapper.class))).thenReturn(List.of(log));

        PageResult<Map<String, Object>> page = service.listByConfig(9L);

        assertEquals(1, page.total());
        Map<String, Object> item = page.items().get(0);
        assertEquals("1", item.get("id"));
        assertEquals("2026-07-09 08:00:00", item.get("time"));
        assertEquals("停用", item.get("action"));
        assertEquals("赵主管", item.get("operator"));
        assertEquals("停用配置", item.get("desc"));
    }
}
