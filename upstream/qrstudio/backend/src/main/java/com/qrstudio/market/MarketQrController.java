package com.qrstudio.market;

import com.qrstudio.market.MarketQrDtos.IdsRequest;
import com.qrstudio.market.MarketQrDtos.ImportRequest;
import com.qrstudio.market.MarketQrDtos.RawCreateRequest;
import com.qrstudio.market.MarketQrDtos.ResumeRequest;
import com.qrstudio.tenant.context.TenantContext;
import com.qrstudio.tenant.provision.TenantDatabaseProvisionService;
import jakarta.servlet.http.HttpServletRequest;
import java.util.List;
import java.util.Map;
import org.springframework.dao.DuplicateKeyException;
import org.springframework.http.HttpStatus;
import org.springframework.web.bind.annotation.GetMapping;
import org.springframework.web.bind.annotation.PostMapping;
import org.springframework.web.bind.annotation.RequestBody;
import org.springframework.web.bind.annotation.RequestMapping;
import org.springframework.web.bind.annotation.RequestParam;
import org.springframework.web.bind.annotation.RestController;

/**
 * jdy2-market: MG —— 二维码的应用市场内部口（installer → qrstudio，127.0.0.1:9218，网关 / nginx 不对外开放）。
 *
 * <pre>
 * GET  /internal/market/ping                              自检（MD 部署脚本验口令用）
 * GET  /internal/market/qr-configs/export?ids=1,2&amp;system_id=s1   导出（可移植形状，见 MarketQrDtos）
 *      ...&amp;raw=1                                    原始行（kit QrCodePort::listConfigs）
 * POST /internal/market/qr-configs/raw-create {config:{原始行}, enable, idempotency_key?} → {id, status}（QrCodePort::createConfig）
 * POST /internal/market/qr-configs/disable  {ids}                → {disabled, skipped}（QrCodePort::setEnabled false）
 * POST /internal/market/qr-configs/import   {idempotency_key, enable=false, items:[...]} → {map:{key:id}}
 * POST /internal/market/qr-configs/suspend  {ids}                → {suspended:[{id, prev_state, changed}], missing}
 * POST /internal/market/qr-configs/resume   {items:[{id, prev_state}]} 或 {ids} → {resumed, skipped}
 * POST /internal/market/qr-configs/enable   {ids}                → {enabled, skipped}
 * POST /internal/market/qr-configs/delete   {ids}                → {deleted, missing}
 * </pre>
 *
 * <p>口令、企业头、反代头都由 {@link MarketInternalTokenFilter} 先验完；这里只从它写入的请求属性取企业，
 * 不读请求体 / 查询串里的任何企业字段。</p>
 */
@RestController
@RequestMapping(MarketInternalPaths.PREFIX)
public class MarketQrController {

    private final MarketQrService service;
    private final TenantDatabaseProvisionService provisionService;

    public MarketQrController(MarketQrService service, TenantDatabaseProvisionService provisionService) {
        this.service = service;
        this.provisionService = provisionService;
    }

    @GetMapping("/ping")
    public MarketResponse ping(HttpServletRequest request) {
        long companyId = trustedCompany(request);
        return MarketResponse.ok(Map.of("service", "qrstudio", "company_id", companyId));
    }

    @GetMapping("/qr-configs/export")
    public MarketResponse export(
            HttpServletRequest request,
            @RequestParam(name = "ids", required = false) List<Long> ids,
            @RequestParam(name = "system_id", required = false) List<String> systemIds,
            @RequestParam(name = "raw", required = false, defaultValue = "false") boolean raw) {
        enterTenant(request);
        return MarketResponse.ok(raw ? service.exportRaw(ids, systemIds) : service.export(ids, systemIds));
    }

    /** kit QrCodePort::createConfig：原始行原样创建，返回 {id, status, replayed}。 */
    @PostMapping("/qr-configs/raw-create")
    public MarketResponse rawCreate(HttpServletRequest request, @RequestBody RawCreateRequest body) {
        long companyId = enterTenant(request);
        if (body == null) {
            throw MarketQrService.validation("config", "config 不能为空");
        }
        try {
            return MarketResponse.ok(service.createRaw(body.config, body.enable, body.idempotencyKey, trustedUser(request)));
        } catch (DuplicateKeyException ex) {
            TenantContext.setCompanyId(companyId);
            throw new MarketApiException(HttpStatus.CONFLICT, "DUPLICATE", "导入冲突，请稍后重试",
                    Map.of("reason", "CONCURRENT_IMPORT"));
        }
    }

    /** kit QrCodePort::setEnabled(id, false)：按包停用（不是授权停用，resume 不会打开它）。 */
    @PostMapping("/qr-configs/disable")
    public MarketResponse disable(HttpServletRequest request, @RequestBody IdsRequest body) {
        enterTenant(request);
        return MarketResponse.ok(service.disable(body == null ? null : body.ids));
    }

    @PostMapping("/qr-configs/import")
    public MarketResponse importConfigs(HttpServletRequest request, @RequestBody ImportRequest body) {
        long companyId = enterTenant(request);
        try {
            return MarketResponse.ok(service.importConfigs(body, trustedUser(request)));
        } catch (DuplicateKeyException ex) {
            // 同一幂等键的并发导入：本事务已回滚；对方若已提交就回放它的结果
            TenantContext.setCompanyId(companyId);
            Map<String, Object> replay = service.replayAfterConflict(body);
            if (replay != null) {
                return MarketResponse.ok(replay);
            }
            throw new MarketApiException(HttpStatus.CONFLICT, "DUPLICATE", "导入冲突，请稍后重试",
                    Map.of("reason", "CONCURRENT_IMPORT"));
        }
    }

    @PostMapping("/qr-configs/suspend")
    public MarketResponse suspend(HttpServletRequest request, @RequestBody IdsRequest body) {
        enterTenant(request);
        return MarketResponse.ok(service.suspend(body == null ? null : body.ids, body == null ? null : body.reason));
    }

    @PostMapping("/qr-configs/resume")
    public MarketResponse resume(HttpServletRequest request, @RequestBody ResumeRequest body) {
        enterTenant(request);
        return MarketResponse.ok(service.resume(body == null ? null : body.items, body == null ? null : body.ids, body == null ? null : body.reason));
    }

    @PostMapping("/qr-configs/enable")
    public MarketResponse enable(HttpServletRequest request, @RequestBody IdsRequest body) {
        enterTenant(request);
        return MarketResponse.ok(service.enable(body == null ? null : body.ids));
    }

    @PostMapping("/qr-configs/delete")
    public MarketResponse delete(HttpServletRequest request, @RequestBody IdsRequest body) {
        enterTenant(request);
        return MarketResponse.ok(service.delete(body == null ? null : body.ids));
    }

    /**
     * 切到可信企业的租户库。首次碰到的企业要先跑 qrstudio 的租户迁移（建 qr_ 表）——
     * 管理端是登录时 AuthService 做的，市场口没有登录这一步，所以在这里做；企业库不存在会报 TENANT_DATABASE_MISSING。
     */
    private long enterTenant(HttpServletRequest request) {
        long companyId = trustedCompany(request);
        provisionService.ensureProvisioned(companyId, null);
        TenantContext.setCompanyId(companyId);
        return companyId;
    }

    private static long trustedCompany(HttpServletRequest request) {
        Object value = request.getAttribute(MarketInternalTokenFilter.ATTR_COMPANY_ID);
        if (!(value instanceof Long companyId) || companyId <= 0) {
            // 过滤器没跑（不该发生）：宁可拒绝也不按别的来源猜企业
            throw new MarketApiException(HttpStatus.FORBIDDEN, "FORBIDDEN", "市场内部口令无效");
        }
        return companyId;
    }

    private static long trustedUser(HttpServletRequest request) {
        Object value = request.getAttribute(MarketInternalTokenFilter.ATTR_USER_ID);
        return value instanceof Long userId ? userId : 0L;
    }
}
