package com.qrstudio.market;

import com.qrstudio.market.MarketQrDtos.ImportRequest;
import com.qrstudio.market.MarketQrDtos.PortableDisplayField;
import com.qrstudio.market.MarketQrDtos.PortableQrConfig;
import com.qrstudio.market.MarketQrDtos.ResumeItem;
import com.qrstudio.qrconfig.entity.QrConfig;
import com.qrstudio.qrconfig.entity.QrConfigDisplayField;
import com.qrstudio.qrconfig.entity.QrConfigOperationLog;
import com.qrstudio.qrconfig.entity.QrConfigTargetRecord;
import com.qrstudio.qrconfig.service.ConfigOperationLogService;
import com.qrstudio.qrconfig.support.DisplayFieldNameMode;
import com.qrstudio.qrconfig.support.QrConfigPrintMetadata;
import java.net.URI;
import java.nio.charset.StandardCharsets;
import java.security.MessageDigest;
import java.security.NoSuchAlgorithmException;
import java.time.LocalDate;
import java.time.LocalDateTime;
import java.time.LocalTime;
import java.time.format.DateTimeFormatter;
import java.util.ArrayList;
import java.util.HexFormat;
import java.util.LinkedHashMap;
import java.util.LinkedHashSet;
import java.util.List;
import java.util.Locale;
import java.util.Map;
import java.util.Set;
import java.util.UUID;
import java.util.regex.Pattern;
import org.springframework.http.HttpStatus;
import org.springframework.stereotype.Service;
import org.springframework.transaction.annotation.Transactional;

/**
 * jdy2-market: MG —— 二维码配置的市场导出 / 导入 / 停用 / 还原 / 启用 / 删除。
 *
 * <p>所有方法都在调用方已切好的租户库（TenantContext = 可信头 X-Company-Id）里执行，
 * 所以 A 企业的口令请求天然读不到、改不到 B 企业库里的配置：别的企业的 id 在当前库里查不到，按「不存在」处理。</p>
 *
 * <p>为什么不复用上游 QrConfigService.create / changeStatus：它们要用当前用户的 Bearer 去 CUBE 校验系统 / 表单访问权限，
 * 而市场口没有用户 token（方案 B 明确不中转用户 token）。系统 / 表单是否存在由 installer 的安装编排保证
 * （二维码排在打印之前、系统栏目之后，M3 §4），这里只做本地规则校验。</p>
 */
@Service
public class MarketQrService {

    /** 写进 created_by / 操作日志 operator_id 的固定身份；精确还原就靠它识别「是不是市场停的」。 */
    public static final String OPERATOR_ID = "jdy2-market";
    public static final String OPERATOR_NAME = "应用市场";
    static final String SUSPEND_SUMMARY = "应用市场停用（授权到期或被停用），续费后自动恢复";
    static final String DISABLE_SUMMARY = "应用市场按包设置停用";
    static final String RESUME_SUMMARY ="应用市场恢复启用（续费 / 授权恢复）";
    static final int MAX_BATCH = 500;
    static final int MAX_IMPORT_ITEMS = 200;
    static final int MAX_DISPLAY_FIELDS = 50;

    private static final Set<String> MODES = Set.of("entry", "field");
    private static final Set<String> PURPOSES = Set.of("system_entry", "create", "view_list", "view", "jump");
    private static final Set<String> FORM_REQUIRED_PURPOSES = Set.of("create", "view_list", "view");
    private static final Set<String> EXPIRY_POLICIES = Set.of("form_disabled", "days", "permanent", "date");
    private static final Pattern KEY_PATTERN = Pattern.compile("[A-Za-z0-9:._@-]{1,100}");
    private static final DateTimeFormatter DATE = DateTimeFormatter.ofPattern("yyyy-MM-dd");

    private final MarketQrStore store;

    public MarketQrService(MarketQrStore store) {
        this.store = store;
    }

    // ---------------------------------------------------------------- 导出

    @Transactional(readOnly = true)
    public Map<String, Object> export(List<Long> ids, List<String> systemIds) {
        List<Long> wantedIds = distinctIds(ids);
        List<String> wantedSystems = distinctTexts(systemIds);
        if (wantedIds.isEmpty() && wantedSystems.isEmpty()) {
            throw validation("ids", "ids 或 system_id 至少给一个");
        }
        Map<Long, QrConfig> found = new LinkedHashMap<>();
        for (QrConfig c : store.findConfigsByIds(wantedIds)) {
            found.put(c.getId(), c);
        }
        for (QrConfig c : store.findConfigsBySystemIds(wantedSystems)) {
            found.putIfAbsent(c.getId(), c);
        }
        List<PortableQrConfig> items = new ArrayList<>();
        List<Map<String, Object>> skipped = new ArrayList<>();
        for (QrConfig config : found.values()) {
            if ("view_single".equals(config.getPurpose())) {
                // 「查看单条」绑的是源企业的具体业务记录，换到别的企业没有意义，也会把客户数据 id 带进包里
                skipped.add(Map.of("id", config.getId(), "key", keyOf(config), "reason", "VIEW_SINGLE_NOT_PORTABLE"));
                continue;
            }
            items.add(toPortable(config));
        }
        List<Long> missing = new ArrayList<>();
        for (Long id : wantedIds) {
            if (!found.containsKey(id)) {
                missing.add(id);
            }
        }
        Map<String, Object> data = new LinkedHashMap<>();
        data.put("format", MarketQrDtos.FORMAT);
        data.put("items", items);
        data.put("skipped", skipped);
        data.put("missing", missing);
        return data;
    }

    private PortableQrConfig toPortable(QrConfig c) {
        PortableQrConfig p = new PortableQrConfig();
        p.key = keyOf(c);
        p.name = c.getName();
        p.generationMode = c.getGenerationMode();
        p.purpose = c.getPurpose();
        p.sourceSystemId = c.getSourceSystemId();
        p.sourceSystemName = c.getSourceSystemName();
        p.sourceColumnId = c.getSourceFormId();
        p.sourceFormName = c.getSourceFormName();
        p.sourceFieldId = c.getSourceFieldId();
        p.sourceFieldName = c.getSourceFieldName();
        p.sourceFieldCode = c.getSourceFieldCode();
        p.jumpUrl = c.getJumpUrl();
        p.expiryPolicy = c.getExpiryPolicy();
        p.validDays = "days".equals(c.getExpiryPolicy()) ? c.getValidDays() : null;
        p.expiresAt = "date".equals(c.getExpiryPolicy()) && c.getExpiresAt() != null
                ? DATE.format(c.getExpiresAt()) : null;
        p.status = c.getStatus();
        if ("field".equals(c.getGenerationMode())) {
            for (QrConfigDisplayField f : store.findDisplayFields(c.getId())) {
                PortableDisplayField d = new PortableDisplayField();
                d.itemType = DisplayFieldNameMode.responseMode(f.getItemType(), f.getDisplayLabel(), f.getSourceFieldName());
                d.displayLabel = f.getDisplayLabel();
                d.sourceFieldId = f.getSourceFieldId();
                d.sourceFieldName = f.getSourceFieldName();
                d.sortOrder = f.getSortOrder();
                p.displayFields.add(d);
            }
        }
        return p;
    }

    static String keyOf(QrConfig c) {
        return "qr:" + c.getId();
    }

    // ---------------------------------------------------------------- 导入

    /**
     * 整批在一个租户事务里：要么全建，要么全不建（失败时已登记的全局短码路由由上游 RegistryRouteSync 补偿删除）。
     * 带 idempotency_key：每项的 client_request_id = mkt-sha256(key ∥ 项 key)，重复导入回放同一个映射。
     */
    @Transactional
    public Map<String, Object> importConfigs(ImportRequest request, long userId) {
        List<PortableQrConfig> items = validateImport(request);
        String idem = trimToNull(request.idempotencyKey);
        Map<String, Object> replay = lookupReplay(idem, items);
        if (replay != null) {
            return replay;
        }
        boolean enable = Boolean.TRUE.equals(request.enable);
        long dataSourceId = store.requireCubeDataSourceId();
        String creator = userId > 0 ? String.valueOf(userId) : OPERATOR_ID;
        Map<String, Long> map = new LinkedHashMap<>();
        List<Map<String, Object>> created = new ArrayList<>();
        LocalDateTime now = LocalDateTime.now();
        for (PortableQrConfig item : items) {
            QrConfig c = new QrConfig();
            applyPortable(c, item, now);
            c.setClientRequestId(idem == null ? "mkt-" + UUID.randomUUID().toString().replace("-", "")
                    : clientRequestId(idem, item.key));
            c.setDataSourceId(dataSourceId);
            c.setStatus(enable ? "enabled" : "disabled");
            c.setAbnormalReason(null);
            c.setVersion(1);
            c.setScanCount(0L);
            c.setCreatedBy(creator);
            c.setCreatedByName(OPERATOR_NAME);
            c.setUpdatedBy(creator);
            c.setUpdatedByName(OPERATOR_NAME);
            c.setCreatedAt(now);
            c.setUpdatedAt(now);
            store.insertConfig(c);
            if ("field".equals(c.getGenerationMode())) {
                int order = 0;
                for (PortableDisplayField d : sortedDisplayFields(item)) {
                    QrConfigDisplayField row = new QrConfigDisplayField();
                    String mode = DisplayFieldNameMode.storedMode(d.itemType);
                    String sourceName = DisplayFieldNameMode.trim(firstNonBlank(d.sourceFieldName, d.displayLabel));
                    row.setConfigId(c.getId());
                    row.setItemType(mode);
                    row.setSourceFieldId(d.sourceFieldId.trim());
                    row.setSourceFieldName(sourceName);
                    row.setDisplayLabel(DisplayFieldNameMode.CUSTOM.equals(mode)
                            ? DisplayFieldNameMode.trim(d.displayLabel) : sourceName);
                    row.setSortOrder(order++);
                    row.setCreatedAt(now);
                    row.setUpdatedAt(now);
                    store.insertDisplayField(row);
                }
            } else {
                // 入口码只有一张，立即签好（停用状态下扫码显示「已停用」，启用后即可用）；
                // 字段码按业务记录在打印取码时补签（那条路径有用户 token 可查 CUBE）。
                store.issueEntryCode(c);
            }
            store.recordOperation(c.getId(), ConfigOperationLogService.ACTION_CREATE, OPERATOR_ID, OPERATOR_NAME,
                    enable ? "应用市场安装创建" : "应用市场安装创建（默认停用）");
            map.put(item.key, c.getId());
            Map<String, Object> one = new LinkedHashMap<>();
            one.put("key", item.key);
            one.put("id", c.getId());
            one.put("status", c.getStatus());
            created.add(one);
        }
        Map<String, Object> data = new LinkedHashMap<>();
        data.put("map", map);
        data.put("items", created);
        data.put("replayed", false);
        return data;
    }

    /**
     * 并发的同键导入撞了唯一索引、事务已回滚之后，另开只读事务再查一次：对方已提交就回放它的结果。
     */
    @Transactional(readOnly = true)
    public Map<String, Object> replayAfterConflict(ImportRequest request) {
        List<PortableQrConfig> items = validateImport(request);
        String idem = trimToNull(request.idempotencyKey);
        return idem == null ? null : lookupReplay(idem, items);
    }

    private Map<String, Object> lookupReplay(String idem, List<PortableQrConfig> items) {
        if (idem == null) {
            return null;
        }
        Map<String, Long> map = new LinkedHashMap<>();
        int hits = 0;
        boolean deleted = false;
        for (PortableQrConfig item : items) {
            Long signed = store.findIdByClientRequestId(clientRequestId(idem, item.key));
            if (signed == null) {
                continue;
            }
            hits++;
            if (signed < 0) {
                deleted = true;
            } else {
                map.put(item.key, signed);
            }
        }
        if (hits == 0) {
            return null;
        }
        if (hits != items.size() || deleted) {
            // 同一个幂等键：要么项目清单变了，要么之前导入的已被卸载 / 回滚删掉。都不能「当作同一次」，让调用方换键。
            throw new MarketApiException(HttpStatus.CONFLICT, "DUPLICATE",
                    "幂等键已被另一批导入使用（或其导入结果已删除），请换新的 idempotency_key",
                    Map.of("reason", deleted ? "IDEMPOTENT_RESULT_DELETED" : "IDEMPOTENCY_KEY_REUSED"));
        }
        List<Map<String, Object>> replayed = new ArrayList<>();
        List<QrConfig> configs = store.findConfigsByIds(map.values());
        Map<Long, String> statusById = new LinkedHashMap<>();
        for (QrConfig c : configs) {
            statusById.put(c.getId(), c.getStatus());
        }
        for (Map.Entry<String, Long> e : map.entrySet()) {
            Map<String, Object> one = new LinkedHashMap<>();
            one.put("key", e.getKey());
            one.put("id", e.getValue());
            one.put("status", statusById.get(e.getValue()));
            replayed.add(one);
        }
        Map<String, Object> data = new LinkedHashMap<>();
        data.put("map", map);
        data.put("items", replayed);
        data.put("replayed", true);
        return data;
    }

    static String clientRequestId(String idem, String key) {
        try {
            byte[] digest = MessageDigest.getInstance("SHA-256")
                    .digest((idem + "\u0000" + key).getBytes(StandardCharsets.UTF_8));
            // 列宽 VARCHAR(64) ascii：前缀 4 + 59 位十六进制
            return "mkt-" + HexFormat.of().formatHex(digest).substring(0, 59);
        } catch (NoSuchAlgorithmException ex) {
            throw new IllegalStateException(ex);
        }
    }

    private List<PortableQrConfig> validateImport(ImportRequest request) {
        Map<String, List<String>> errors = new LinkedHashMap<>();
        if (request == null || request.items == null || request.items.isEmpty()) {
            throw validation("items", "items 不能为空");
        }
        if (request.items.size() > MAX_IMPORT_ITEMS) {
            throw validation("items", "一次最多导入 " + MAX_IMPORT_ITEMS + " 个二维码配置");
        }
        String idem = trimToNull(request.idempotencyKey);
        if (idem != null && idem.length() > 128) {
            addError(errors, "idempotency_key", "最长 128 个字符");
        }
        Set<String> keys = new LinkedHashSet<>();
        for (int i = 0; i < request.items.size(); i++) {
            PortableQrConfig item = request.items.get(i);
            String p = "items." + i + ".";
            if (item == null) {
                addError(errors, "items." + i, "不能为空");
                continue;
            }
            item.key = trimToNull(item.key);
            if (item.key == null || !KEY_PATTERN.matcher(item.key).matches()) {
                addError(errors, p + "key", "必填，1-100 位字母数字及 :._@-");
            } else if (!keys.add(item.key)) {
                addError(errors, p + "key", "同一批里重复");
            }
            validateItem(item, p, errors);
        }
        if (!errors.isEmpty()) {
            throw new MarketApiException(HttpStatus.UNPROCESSABLE_ENTITY, "VALIDATION_FAILED", "导入内容校验失败",
                    Map.of("errors", errors));
        }
        return request.items;
    }

    private static void validateItem(PortableQrConfig item, String p, Map<String, List<String>> errors) {
        String name = trimToNull(item.name);
        if (name == null || name.length() > 80) {
            addError(errors, p + "name", "必填，最长 80 个字符");
        }
        String mode = trimToNull(item.generationMode);
        if (mode == null || !MODES.contains(mode)) {
            addError(errors, p + "generationMode", "只能是 entry / field");
        }
        String purpose = trimToNull(item.purpose);
        if ("view_single".equals(purpose)) {
            addError(errors, p + "purpose", "「查看单条」绑定具体业务记录，不能随包安装");
        } else if (purpose == null || !PURPOSES.contains(purpose)) {
            addError(errors, p + "purpose", "无效的扫码用途");
        }
        String system = trimToNull(item.sourceSystemId);
        if (system == null || system.length() > 128) {
            addError(errors, p + "sourceSystemId", "必填，最长 128 个字符（installer 应已换成目标企业的系统 id）");
        }
        String column = trimToNull(item.sourceColumnId);
        if (column != null && column.length() > 128) {
            addError(errors, p + "sourceColumnId", "最长 128 个字符");
        }
        if (column == null && ("field".equals(mode) || FORM_REQUIRED_PURPOSES.contains(purpose))) {
            addError(errors, p + "sourceColumnId", "该用途必须绑定表单（栏目）");
        }
        if ("field".equals(mode)) {
            String field = trimToNull(item.sourceFieldId);
            if (field == null || field.length() > 128) {
                addError(errors, p + "sourceFieldId", "字段码必须有编码来源字段");
            }
            List<PortableDisplayField> fields = item.displayFields == null ? List.of() : item.displayFields;
            if (fields.size() > MAX_DISPLAY_FIELDS) {
                addError(errors, p + "displayFields", "最多 " + MAX_DISPLAY_FIELDS + " 项");
            }
            for (int j = 0; j < fields.size(); j++) {
                PortableDisplayField d = fields.get(j);
                String dp = p + "displayFields." + j + ".";
                if (d == null) {
                    addError(errors, p + "displayFields." + j, "不能为空");
                    continue;
                }
                if (!DisplayFieldNameMode.isAcceptedRequest(d.itemType)) {
                    addError(errors, dp + "itemType", "只能是 field_name / custom");
                }
                if (trimToNull(d.sourceFieldId) == null) {
                    addError(errors, dp + "sourceFieldId", "必填");
                }
                if (DisplayFieldNameMode.trim(firstNonBlank(d.sourceFieldName, d.displayLabel)).isEmpty()) {
                    addError(errors, dp + "sourceFieldName", "必填");
                }
                if (DisplayFieldNameMode.isCustomRequest(d.itemType)
                        && (trimToNull(d.displayLabel) == null || d.displayLabel.trim().length() > 120)) {
                    addError(errors, dp + "displayLabel", "自定义名称必填，最长 120 个字符");
                }
            }
        }
        if ("jump".equals(purpose) && !isAllowedJumpUrl(item.jumpUrl)) {
            addError(errors, p + "jumpUrl", "必须是完整的 http:// 或 https:// 地址，最长 1000 个字符");
        }
        String expiry = trimToNull(item.expiryPolicy);
        if (expiry == null || !EXPIRY_POLICIES.contains(expiry)) {
            addError(errors, p + "expiryPolicy", "只能是 form_disabled / days / permanent / date");
        } else if ("days".equals(expiry) && item.validDays != null && (item.validDays < 0 || item.validDays > 65535)) {
            addError(errors, p + "validDays", "0-65535（0 或空按 30 天）");
        } else if ("date".equals(expiry) && parseDate(item.expiresAt) == null) {
            addError(errors, p + "expiresAt", "expiryPolicy=date 时必须是 yyyy-MM-dd");
        }
    }

    /** 与上游 QrConfigService.applyRequest 的映射规则保持一致。 */
    private static void applyPortable(QrConfig c, PortableQrConfig item, LocalDateTime now) {
        c.setName(item.name.trim());
        c.setGenerationMode(item.generationMode.trim());
        String purpose = item.purpose.trim();
        if ("entry".equals(c.getGenerationMode())) {
            purpose = QrConfigPrintMetadata.normalizeEntryPurpose(purpose);
        }
        c.setPurpose(purpose);
        c.setSourceSystemId(item.sourceSystemId.trim());
        c.setSourceSystemName(truncate(firstNonBlank(item.sourceSystemName, item.sourceSystemId), 200));
        c.setSourceFormId(trimToNull(item.sourceColumnId));
        c.setSourceFormName(truncate(trimToNull(item.sourceFormName), 200));
        if ("field".equals(c.getGenerationMode())) {
            c.setSourceFieldId(item.sourceFieldId.trim());
            c.setSourceFieldName(truncate(firstNonBlank(item.sourceFieldName, item.sourceFieldId), 200));
            c.setSourceFieldCode(truncate(trimToNull(item.sourceFieldCode), 128));
        } else {
            c.setSourceFieldId(null);
            c.setSourceFieldName(null);
            c.setSourceFieldCode(null);
        }
        c.setJumpUrl("jump".equals(purpose) ? item.jumpUrl.trim() : null);
        String expiry = item.expiryPolicy.trim();
        c.setExpiryPolicy(expiry);
        if ("days".equals(expiry)) {
            int days = item.validDays == null || item.validDays <= 0 ? 30 : item.validDays;
            c.setValidDays(days);
            // 相对有效期从安装时刻起算（包里不带源企业的绝对时间）
            c.setExpiresAt(now.plusDays(days));
        } else if ("date".equals(expiry)) {
            c.setValidDays(null);
            // 过去的日期原样写入：码会显示「已过期」，由市场 lint 提醒包作者别用绝对日期，这里不让安装失败
            c.setExpiresAt(LocalDateTime.of(parseDate(item.expiresAt), LocalTime.of(23, 59, 59)));
        } else {
            c.setValidDays(null);
            c.setExpiresAt(null);
        }
    }

    private static List<PortableDisplayField> sortedDisplayFields(PortableQrConfig item) {
        List<PortableDisplayField> fields = new ArrayList<>(item.displayFields == null ? List.of() : item.displayFields);
        fields.sort((a, b) -> Integer.compare(
                a.sortOrder == null ? Integer.MAX_VALUE : a.sortOrder,
                b.sortOrder == null ? Integer.MAX_VALUE : b.sortOrder));
        return fields;
    }

    // ---------------------------------------------------------------- 停用 / 还原 / 启用 / 删除

    /**
     * 停用（license_enforce）：只把 enabled 的改成 disabled，并写一条 operator_id=jdy2-market 的停用日志。
     * 返回每个 id 的原状态，installer 原样存进 ins_suspend_log。
     * <p>重复停用：已经是「被市场停掉」的（最后一条日志就是市场停用）仍报 prev_state=enabled、changed=false，
     * 这样 installer 重试时存下的清单依然能正确还原。</p>
     */
    @Transactional
    public Map<String, Object> suspend(List<Long> ids) {
        return suspend(ids, null);
    }

    /** reason=module：功能没买。除了停用还要留记号，本来就停着的也留，不然管理员一点启用就又能扫了。 */
    @Transactional
    public Map<String, Object> suspend(List<Long> ids, String reason) {
        boolean module = isModule(reason);
        List<Long> wanted = requireIds(ids);
        Map<Long, QrConfig> byId = index(store.findConfigsByIds(wanted));
        List<Map<String, Object>> suspended = new ArrayList<>();
        List<Long> missing = new ArrayList<>();
        for (Long id : wanted) {
            QrConfig c = byId.get(id);
            if (c == null) {
                missing.add(id);
                continue;
            }
            String prev = c.getStatus();
            boolean changed = false;
            boolean marked = module && store.moduleLocked(id);
            boolean byMarket = "disabled".equals(prev) && suspendedByMarket(id);
            if ("enabled".equals(prev)) {
                changeStatus(c, "disabled");
                changed = true;
            }
            if (module ? !marked || changed : changed) {
                // 本来就停着的记成 update：以后恢复时分得清是不是市场停的
                store.recordOperation(id, changed || byMarket ? ConfigOperationLogService.ACTION_DISABLE
                        : ConfigOperationLogService.ACTION_UPDATE, OPERATOR_ID, OPERATOR_NAME,
                        module ? QrModuleLock.LOCK_SUMMARY : SUSPEND_SUMMARY);
            }
            if (byMarket) {
                prev = "enabled";
            }
            Map<String, Object> one = new LinkedHashMap<>();
            one.put("id", id);
            one.put("prev_state", prev);
            one.put("changed", changed);
            suspended.add(one);
        }
        Map<String, Object> data = new LinkedHashMap<>();
        data.put("suspended", suspended);
        data.put("missing", missing);
        return data;
    }

    /**
     * 还原：只恢复「原来是 enabled、现在仍是 disabled、且最后一条操作日志就是市场停用」的配置。
     * 原来就停用的、停用后被企业自己改过（启用 / 再停用 / 编辑 / 标异常）的、已删除的，一律不动，报在 skipped 里。
     */
    @Transactional
    public Map<String, Object> resume(List<ResumeItem> items, List<Long> ids) {
        return resume(items, ids, null);
    }

    @Transactional
    public Map<String, Object> resume(List<ResumeItem> items, List<Long> ids, String why) {
        boolean module = isModule(why);
        Map<Long, String> wanted = new LinkedHashMap<>();
        if (items != null) {
            for (ResumeItem item : items) {
                if (item != null && item.id != null && item.id > 0) {
                    wanted.putIfAbsent(item.id, item.prevState == null ? "enabled" : item.prevState.trim());
                }
            }
        }
        if (ids != null) {
            for (Long id : ids) {
                if (id != null && id > 0) {
                    wanted.putIfAbsent(id, "enabled");
                }
            }
        }
        if (wanted.isEmpty()) {
            throw validation("items", "items 或 ids 不能为空");
        }
        if (wanted.size() > MAX_BATCH) {
            throw validation("items", "一次最多 " + MAX_BATCH + " 个");
        }
        Map<Long, QrConfig> byId = index(store.findConfigsByIds(wanted.keySet()));
        List<Long> resumed = new ArrayList<>();
        List<Map<String, Object>> skipped = new ArrayList<>();
        for (Map.Entry<Long, String> e : wanted.entrySet()) {
            Long id = e.getKey();
            QrConfig c = byId.get(id);
            String reason = null;
            boolean locked = c != null && store.moduleLocked(id);
            boolean unlock = module && locked;
            if (c == null) {
                reason = "NOT_FOUND";
            } else if (!"enabled".equals(e.getValue())) {
                reason = "PREV_STATE_NOT_ENABLED";
            } else if ("enabled".equals(c.getStatus())) {
                reason = "ALREADY_ENABLED";
            } else if (!"disabled".equals(c.getStatus())) {
                reason = "STATE_" + String.valueOf(c.getStatus()).toUpperCase(Locale.ROOT);
            } else if (!module && locked) {
                reason = "MODULE_LOCKED"; // 整套续费了，可这个功能没买
            } else if (!unlock && !suspendedByMarket(id)) {
                reason = "CHANGED_BY_USER";
            }
            if (reason != null) {
                if (unlock) {
                    // 只解开、不启用（本来就停着，或整套授权还停着）
                    store.recordOperation(id, suspendedByMarket(id) ? ConfigOperationLogService.ACTION_DISABLE
                            : ConfigOperationLogService.ACTION_UPDATE, OPERATOR_ID, OPERATOR_NAME,
                            QrModuleLock.UNLOCK_SUMMARY);
                }
                skipped.add(Map.of("id", id, "reason", reason));
                continue;
            }
            changeStatus(c, "enabled");
            store.recordOperation(id, ConfigOperationLogService.ACTION_ENABLE, OPERATOR_ID, OPERATOR_NAME,
                    unlock ? QrModuleLock.UNLOCK_SUMMARY : RESUME_SUMMARY);
            resumed.add(id);
        }
        Map<String, Object> data = new LinkedHashMap<>();
        data.put("resumed", resumed);
        data.put("skipped", skipped);
        return data;
    }

    /**
     * 启用（安装收尾时把「默认停用」导入的配置打开）：disabled → enabled；abnormal 不动（要先修复）。
     */
    @Transactional
    public Map<String, Object> enable(List<Long> ids) {
        List<Long> wanted = requireIds(ids);
        Map<Long, QrConfig> byId = index(store.findConfigsByIds(wanted));
        List<Long> enabled = new ArrayList<>();
        List<Map<String, Object>> skipped = new ArrayList<>();
        for (Long id : wanted) {
            QrConfig c = byId.get(id);
            if (c == null) {
                skipped.add(Map.of("id", id, "reason", "NOT_FOUND"));
            } else if ("enabled".equals(c.getStatus())) {
                skipped.add(Map.of("id", id, "reason", "ALREADY_ENABLED"));
            } else if (!"disabled".equals(c.getStatus())) {
                skipped.add(Map.of("id", id, "reason", "STATE_" + String.valueOf(c.getStatus()).toUpperCase(Locale.ROOT)));
            } else if (store.moduleLocked(id)) {
                skipped.add(Map.of("id", id, "reason", "MODULE_LOCKED"));
            } else {
                changeStatus(c, "enabled");
                store.recordOperation(id, ConfigOperationLogService.ACTION_ENABLE, OPERATOR_ID, OPERATOR_NAME,
                        "应用市场安装完成后启用");
                enabled.add(id);
            }
        }
        Map<String, Object> data = new LinkedHashMap<>();
        data.put("enabled", enabled);
        data.put("skipped", skipped);
        return data;
    }

    /** 删除（卸载 / 回滚）：幂等，已删或不存在的报在 missing 里。 */
    @Transactional
    public Map<String, Object> delete(List<Long> ids) {
        List<Long> wanted = requireIds(ids);
        Map<Long, QrConfig> byId = index(store.findConfigsByIds(wanted));
        List<Long> deleted = new ArrayList<>();
        List<Long> missing = new ArrayList<>();
        for (Long id : wanted) {
            QrConfig c = byId.get(id);
            if (c == null) {
                missing.add(id);
                continue;
            }
            if (!store.deleteConfig(c, OPERATOR_ID, OPERATOR_NAME)) {
                throw versionConflict(id);
            }
            deleted.add(id);
        }
        Map<String, Object> data = new LinkedHashMap<>();
        data.put("deleted", deleted);
        data.put("missing", missing);
        return data;
    }

    /**
     * 普通停用（kit QrCodePort::setEnabled(id,false)：包里本来就是停用的配置，装好后按包关掉）：enabled → disabled。
     * 和 suspend 的区别：日志摘要不同，不算「被市场停掉」，以后 license_enforce 停用 / 还原时不会把它当成原来是启用的。
     */
    @Transactional
    public Map<String, Object> disable(List<Long> ids) {
        List<Long> wanted = requireIds(ids);
        Map<Long, QrConfig> byId = index(store.findConfigsByIds(wanted));
        List<Long> disabled = new ArrayList<>();
        List<Map<String, Object>> skipped = new ArrayList<>();
        for (Long id : wanted) {
            QrConfig c = byId.get(id);
            if (c == null) {
                skipped.add(Map.of("id", id, "reason", "NOT_FOUND"));
            } else if (!"enabled".equals(c.getStatus())) {
                skipped.add(Map.of("id", id, "reason", "ALREADY_" + String.valueOf(c.getStatus()).toUpperCase(Locale.ROOT)));
            } else {
                changeStatus(c, "disabled");
                store.recordOperation(id, ConfigOperationLogService.ACTION_DISABLE, OPERATOR_ID, OPERATOR_NAME,
                        DISABLE_SUMMARY);
                disabled.add(id);
            }
        }
        Map<String, Object> data = new LinkedHashMap<>();
        data.put("disabled", disabled);
        data.put("skipped", skipped);
        return data;
    }

    // ---------------------------------------------------------------- 原始模式（kit QrCodePort 用）

    /**
     * 原始行（kit QrCodePort::listConfigs）：snake_case 列名、真实 system / column id、含 id、display_fields、
     * target_records（「查看单条」绑定，kit 自己去掉并提示）。不带企业专属且 kit 不会剔除的列
     * （created_by_name / updated_by_name / data_source_id / client_request_id），免得漏进包里。
     */
    @Transactional(readOnly = true)
    public Map<String, Object> exportRaw(List<Long> ids, List<String> systemIds) {
        List<Long> wantedIds = distinctIds(ids);
        List<String> wantedSystems = distinctTexts(systemIds);
        if (wantedIds.isEmpty() && wantedSystems.isEmpty()) {
            throw validation("ids", "ids 或 system_id 至少给一个");
        }
        Map<Long, QrConfig> found = new LinkedHashMap<>();
        for (QrConfig c : store.findConfigsByIds(wantedIds)) {
            found.put(c.getId(), c);
        }
        for (QrConfig c : store.findConfigsBySystemIds(wantedSystems)) {
            found.putIfAbsent(c.getId(), c);
        }
        List<Map<String, Object>> items = new ArrayList<>();
        for (QrConfig c : found.values()) {
            items.add(toRaw(c));
        }
        List<Long> missing = new ArrayList<>();
        for (Long id : wantedIds) {
            if (!found.containsKey(id)) {
                missing.add(id);
            }
        }
        Map<String, Object> data = new LinkedHashMap<>();
        data.put("format", MarketQrDtos.RAW_FORMAT);
        data.put("items", items);
        data.put("missing", missing);
        return data;
    }

    private Map<String, Object> toRaw(QrConfig c) {
        Map<String, Object> r = new LinkedHashMap<>();
        r.put("id", c.getId());
        r.put("name", c.getName());
        r.put("generation_mode", c.getGenerationMode());
        r.put("purpose", c.getPurpose());
        r.put("source_system_id", c.getSourceSystemId());
        r.put("source_system_name", c.getSourceSystemName());
        r.put("source_form_id", c.getSourceFormId());
        r.put("source_form_name", c.getSourceFormName());
        r.put("source_field_id", c.getSourceFieldId());
        r.put("source_field_name", c.getSourceFieldName());
        r.put("source_field_code", c.getSourceFieldCode());
        r.put("jump_url", c.getJumpUrl());
        r.put("expiry_policy", c.getExpiryPolicy());
        r.put("valid_days", c.getValidDays());
        // expires_at 会被 kit 当成运行时数据剔除；截止日期策略要靠 expires_date 带过去
        r.put("expires_at", c.getExpiresAt() == null ? null : c.getExpiresAt().toString());
        r.put("expires_date", "date".equals(c.getExpiryPolicy()) && c.getExpiresAt() != null
                ? DATE.format(c.getExpiresAt()) : null);
        r.put("status", c.getStatus());
        r.put("abnormal_reason", c.getAbnormalReason());
        r.put("version", c.getVersion());
        List<Map<String, Object>> fields = new ArrayList<>();
        if ("field".equals(c.getGenerationMode())) {
            for (QrConfigDisplayField f : store.findDisplayFields(c.getId())) {
                Map<String, Object> d = new LinkedHashMap<>();
                d.put("item_type", DisplayFieldNameMode.responseMode(f.getItemType(), f.getDisplayLabel(), f.getSourceFieldName()));
                d.put("display_label", f.getDisplayLabel());
                d.put("source_field_id", f.getSourceFieldId());
                d.put("source_field_name", f.getSourceFieldName());
                d.put("sort_order", f.getSortOrder());
                fields.add(d);
            }
        }
        r.put("display_fields", fields);
        List<Map<String, Object>> records = new ArrayList<>();
        if ("view_single".equals(c.getPurpose())) {
            for (QrConfigTargetRecord t : store.findTargetRecords(c.getId())) {
                Map<String, Object> m = new LinkedHashMap<>();
                m.put("source_record_id", t.getSourceRecordId());
                m.put("record_label", t.getRecordLabel());
                records.add(m);
            }
        }
        r.put("target_records", records);
        return r;
    }

    /**
     * 原样创建一条（kit QrCodePort::createConfig）：收 kit 已换好目标企业真实 id 的原始行，返回新 id。
     * 与 import 共用校验、落库、签码、幂等逻辑（只是换个字段名形状）；id / status / version 等运行时列忽略。
     * enable 必填：kit 会先 unset enabled 再调 createConfig，停用的再补一次 setEnabled(false)，
     * 所以 MI 应传 enable=true；必填是为了不让「忘了传」悄悄变成另一种状态。
     */
    @Transactional
    public Map<String, Object> createRaw(Map<String, Object> raw, Boolean enable, String idempotencyKey, long userId) {
        if (raw == null || raw.isEmpty()) {
            throw validation("config", "config 不能为空");
        }
        if (enable == null) {
            throw validation("enable", "enable 必填（true / false）");
        }
        ImportRequest req = new ImportRequest();
        req.enable = enable;
        req.idempotencyKey = idempotencyKey;
        req.items = List.of(fromRaw(raw));
        Map<String, Object> result = importConfigs(req, userId);
        @SuppressWarnings("unchecked")
        Map<String, Object> one = ((List<Map<String, Object>>) result.get("items")).get(0);
        Map<String, Object> data = new LinkedHashMap<>();
        data.put("id", one.get("id"));
        data.put("status", one.get("status"));
        data.put("replayed", result.get("replayed"));
        return data;
    }

    static PortableQrConfig fromRaw(Map<String, Object> r) {
        PortableQrConfig p = new PortableQrConfig();
        p.key = "raw";
        p.name = str(r.get("name"));
        p.generationMode = str(r.get("generation_mode"));
        p.purpose = str(r.get("purpose"));
        p.sourceSystemId = str(r.get("source_system_id"));
        p.sourceSystemName = str(r.get("source_system_name"));
        p.sourceColumnId = str(r.get("source_form_id"));
        p.sourceFormName = str(r.get("source_form_name"));
        p.sourceFieldId = str(r.get("source_field_id"));
        p.sourceFieldName = str(r.get("source_field_name"));
        p.sourceFieldCode = str(r.get("source_field_code"));
        p.jumpUrl = str(r.get("jump_url"));
        p.expiryPolicy = str(r.get("expiry_policy"));
        Object days = r.get("valid_days");
        if (days instanceof Number n) {
            p.validDays = n.intValue();
        } else if (days instanceof String s && s.trim().matches("\\d{1,5}")) {
            p.validDays = Integer.valueOf(s.trim());
        }
        String date = str(r.get("expires_date"));
        p.expiresAt = date != null ? date : str(r.get("expires_at"));
        Object fields = r.get("display_fields");
        if (fields instanceof List<?> list) {
            for (Object o : list) {
                if (!(o instanceof Map<?, ?> m)) {
                    p.displayFields.add(null);
                    continue;
                }
                PortableDisplayField d = new PortableDisplayField();
                d.itemType = str(m.get("item_type"));
                d.displayLabel = str(m.get("display_label"));
                d.sourceFieldId = str(m.get("source_field_id"));
                d.sourceFieldName = str(m.get("source_field_name"));
                Object order = m.get("sort_order");
                d.sortOrder = order instanceof Number n ? n.intValue() : null;
                p.displayFields.add(d);
            }
        }
        return p;
    }

    private static String str(Object v) {
        return v == null ? null : String.valueOf(v);
    }

    private boolean suspendedByMarket(long configId) {
        QrConfigOperationLog last = store.latestOperationLog(configId);
        // 必须是 suspend 写的那条：普通 disable（按包停用）摘要不同，不能被 resume 打开
        return last != null
                && ConfigOperationLogService.ACTION_DISABLE.equals(last.getAction())
                && OPERATOR_ID.equals(last.getOperatorId())
                && Set.of(SUSPEND_SUMMARY, QrModuleLock.LOCK_SUMMARY, QrModuleLock.UNLOCK_SUMMARY).contains(last.getChangeSummary());
    }

    private static boolean isModule(String reason) {
        return reason != null && (reason.equals("module") || reason.startsWith("module:"));
    }

    private void changeStatus(QrConfig c, String status) {
        c.setStatus(status);
        if ("enabled".equals(status)) {
            c.setAbnormalReason(null);
        }
        c.setUpdatedBy(OPERATOR_ID);
        c.setUpdatedByName(OPERATOR_NAME);
        c.setUpdatedAt(LocalDateTime.now());
        if (!store.updateConfig(c)) {
            // 乐观锁冲突（企业同时在改）：整批回滚，installer 按任务重试即可（停用 / 还原都是幂等的）
            throw versionConflict(c.getId());
        }
    }

    // ---------------------------------------------------------------- 工具

    private static MarketApiException versionConflict(Long id) {
        return new MarketApiException(HttpStatus.CONFLICT, "STATE_CONFLICT", "配置正在被修改，请重试",
                Map.of("id", id, "allowed", List.of()));
    }

    static MarketApiException validation(String field, String message) {
        return new MarketApiException(HttpStatus.UNPROCESSABLE_ENTITY, "VALIDATION_FAILED", message,
                Map.of("errors", Map.of(field, List.of(message))));
    }

    private static List<Long> requireIds(List<Long> ids) {
        List<Long> wanted = distinctIds(ids);
        if (wanted.isEmpty()) {
            throw validation("ids", "ids 不能为空");
        }
        return wanted;
    }

    private static List<Long> distinctIds(List<Long> ids) {
        if (ids == null) {
            return List.of();
        }
        LinkedHashSet<Long> set = new LinkedHashSet<>();
        for (Long id : ids) {
            if (id == null || id <= 0) {
                throw validation("ids", "id 必须是正整数");
            }
            set.add(id);
        }
        if (set.size() > MAX_BATCH) {
            throw validation("ids", "一次最多 " + MAX_BATCH + " 个");
        }
        return new ArrayList<>(set);
    }

    private static List<String> distinctTexts(List<String> values) {
        if (values == null) {
            return List.of();
        }
        LinkedHashSet<String> set = new LinkedHashSet<>();
        for (String v : values) {
            String t = trimToNull(v);
            if (t != null) {
                set.add(t);
            }
        }
        if (set.size() > MAX_BATCH) {
            throw validation("system_id", "一次最多 " + MAX_BATCH + " 个");
        }
        return new ArrayList<>(set);
    }

    private static Map<Long, QrConfig> index(List<QrConfig> configs) {
        Map<Long, QrConfig> map = new LinkedHashMap<>();
        for (QrConfig c : configs) {
            map.put(c.getId(), c);
        }
        return map;
    }

    private static void addError(Map<String, List<String>> errors, String field, String message) {
        errors.computeIfAbsent(field, k -> new ArrayList<>()).add(message);
    }

    private static boolean isAllowedJumpUrl(String raw) {
        if (raw == null || raw.isBlank() || raw.trim().length() > 1000) {
            return false;
        }
        try {
            URI uri = URI.create(raw.trim());
            String scheme = uri.getScheme() == null ? "" : uri.getScheme().toLowerCase(Locale.ROOT);
            return ("http".equals(scheme) || "https".equals(scheme)) && uri.getHost() != null && !uri.getHost().isBlank();
        } catch (Exception ex) {
            return false;
        }
    }

    private static LocalDate parseDate(String raw) {
        String v = trimToNull(raw);
        if (v == null || v.length() < 10) {
            return null;
        }
        try {
            return LocalDate.parse(v.substring(0, 10), DATE);
        } catch (Exception ex) {
            return null;
        }
    }

    private static String firstNonBlank(String preferred, String fallback) {
        if (preferred != null && !preferred.isBlank()) {
            return preferred.trim();
        }
        return fallback == null ? "" : fallback.trim();
    }

    private static String trimToNull(String value) {
        return value == null || value.isBlank() ? null : value.trim();
    }

    private static String truncate(String value, int max) {
        return value == null || value.length() <= max ? value : value.substring(0, max);
    }
}
