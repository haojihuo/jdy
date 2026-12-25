package com.qrstudio.market;

import static org.junit.jupiter.api.Assertions.assertDoesNotThrow;
import static org.junit.jupiter.api.Assertions.assertEquals;
import static org.junit.jupiter.api.Assertions.assertFalse;
import static org.junit.jupiter.api.Assertions.assertThrows;
import static org.junit.jupiter.api.Assertions.assertTrue;
import static org.mockito.ArgumentMatchers.any;
import static org.mockito.Mockito.mock;
import static org.mockito.Mockito.when;

import com.qrstudio.common.ApiException;
import com.qrstudio.market.MarketQrDtos.ResumeItem;
import com.qrstudio.qrconfig.entity.QrConfig;
import com.qrstudio.qrconfig.entity.QrConfigOperationLog;
import com.qrstudio.qrconfig.mapper.QrConfigOperationLogMapper;
import com.qrstudio.tenant.context.TenantContext;
import java.util.List;
import java.util.Map;
import org.junit.jupiter.api.AfterEach;
import org.junit.jupiter.api.BeforeEach;
import org.junit.jupiter.api.Test;

/** 应用功能拆开卖：没买的功能，二维码停得住、点不开；买了以后回到原来的样子 */
class QrModuleLockTest {

    private final InMemoryMarketQrStore store = new InMemoryMarketQrStore();
    private final MarketQrService service = new MarketQrService(store);

    @BeforeEach
    void setUp() {
        TenantContext.setCompanyId(7L);
    }

    @AfterEach
    void tearDown() {
        TenantContext.clear();
    }

    private long make(String status) {
        QrConfig c = new QrConfig();
        c.setStatus(status);
        c.setVersion(1);
        c.setClientRequestId("t-" + System.nanoTime());
        store.insertConfig(c);
        return c.getId();
    }

    private String status(long id) {
        return store.findConfigsByIds(List.of(id)).get(0).getStatus();
    }

    private static ResumeItem item(long id, String prev) {
        ResumeItem i = new ResumeItem();
        i.id = id;
        i.prevState = prev;
        return i;
    }

    private String prevOf(Map<String, Object> r) {
        return String.valueOf(((Map<?, ?>) ((List<?>) r.get("suspended")).get(0)).get("prev_state"));
    }

    /** 企业管理员在页面上点的：只改状态、写一条自己的日志 */
    private void adminSets(long id, String to) {
        QrConfig c = store.findConfigsByIds(List.of(id)).get(0);
        c.setStatus(to);
        store.updateConfig(c);
        store.recordOperation(id, to.equals("enabled") ? "enable" : "disable", "42", "管理员", "手动");
    }

    @Test
    void lockSurvivesAdminEditsAndComesBackAfterPurchase() {
        long on = make("enabled");
        long off = make("disabled");
        assertEquals("enabled", prevOf(service.suspend(List.of(on), "module")));
        assertEquals("disabled", prevOf(service.suspend(List.of(off), "module")));
        assertTrue(store.moduleLocked(on) && store.moduleLocked(off), "本来就停着的也要锁");
        // 重试：原来的样子不变
        assertEquals("enabled", prevOf(service.suspend(List.of(on), "module")));
        assertEquals("disabled", prevOf(service.suspend(List.of(off), "module")));
        // 编辑过、又被打开过：记号还在；对账再停一遍
        adminSets(on, "enabled");
        assertTrue(store.moduleLocked(on));
        service.suspend(List.of(on), "module");
        assertEquals("disabled", status(on));
        // 整套续费、安装收尾都打不开它
        service.resume(List.of(item(on, "enabled")), null);
        service.enable(List.of(on));
        assertEquals("disabled", status(on));
        // 买了
        service.resume(List.of(item(on, "enabled"), item(off, "disabled")), null, "module");
        assertEquals("enabled", status(on));
        assertEquals("disabled", status(off));
        assertFalse(store.moduleLocked(on) || store.moduleLocked(off));
    }

    @Test
    void boughtWhileWholeLicenseIsSuspended() {
        long id = make("enabled");
        service.suspend(List.of(id), "module");
        // 整套停着时买了功能：只解开，不启用
        service.resume(List.of(item(id, "disabled")), null, "module");
        assertEquals("disabled", status(id));
        assertFalse(store.moduleLocked(id));
        // 整套恢复：跟着开
        service.resume(List.of(item(id, "enabled")), null);
        assertEquals("enabled", status(id));
    }

    @Test
    void plainLicenseSuspendIsUnchanged() {
        long id = make("enabled");
        service.suspend(List.of(id));
        assertFalse(store.moduleLocked(id));
        service.resume(List.of(item(id, "enabled")), null);
        assertEquals("enabled", status(id));
    }

    @Test
    void scanAndEnableAreRefusedWhileLocked() {
        QrConfigOperationLogMapper logs = mock(QrConfigOperationLogMapper.class);
        QrConfigOperationLog last = new QrConfigOperationLog();
        last.setChangeSummary(QrModuleLock.LOCK_SUMMARY);
        when(logs.selectOne(any())).thenReturn(last);
        QrModuleLock lock = new QrModuleLock(logs);
        assertEquals("MODULE_LOCKED", assertThrows(ApiException.class, () -> lock.assertOpen(1)).getCode());
        last.setChangeSummary(QrModuleLock.UNLOCK_SUMMARY);
        assertDoesNotThrow(() -> lock.assertOpen(1));
        when(logs.selectOne(any())).thenReturn(null);
        assertDoesNotThrow(() -> lock.assertOpen(1));
    }
}
