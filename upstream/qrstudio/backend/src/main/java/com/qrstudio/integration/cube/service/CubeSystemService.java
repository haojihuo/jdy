package com.qrstudio.integration.cube.service;

import com.qrstudio.auth.AuthContext;
import com.qrstudio.auth.AuthTokenFingerprint;
import com.qrstudio.common.ApiException;
import com.qrstudio.common.PageResult;
import com.qrstudio.config.QrStudioProperties;
import com.qrstudio.integration.cube.client.CubeSystemAppClient;
import com.qrstudio.integration.cube.client.CubeSystemAppClient.FormInstanceBatch;
import com.qrstudio.integration.cube.dto.CubeColumnTreeNodeDto;
import com.qrstudio.integration.cube.dto.CubeDisplayFieldDto;
import com.qrstudio.integration.cube.dto.CubeFormDataSourceDto;
import com.qrstudio.integration.cube.dto.CubeFormInstanceDto;
import com.qrstudio.integration.cube.dto.CubeFormInstancesResponse;
import com.qrstudio.integration.cube.dto.CubePublishAccessDto;
import com.qrstudio.integration.cube.dto.CubeSystemAppDto;
import com.qrstudio.tenant.context.TenantContext;
import com.qrstudio.tenant.context.TenantContextFilter;
import jakarta.servlet.http.HttpServletRequest;
import java.util.ArrayList;
import java.util.HashMap;
import java.util.HashSet;
import java.util.LinkedHashMap;
import java.util.List;
import java.util.Locale;
import java.util.Map;
import java.util.Optional;
import java.util.Set;
import java.util.concurrent.CompletableFuture;
import java.util.concurrent.CompletionException;
import org.springframework.beans.factory.annotation.Autowired;
import org.springframework.http.HttpStatus;
import org.springframework.stereotype.Service;
import org.springframework.util.StringUtils;

/**
 * CUBE 系统 / 表单 / 字段 / 业务数据：按人过滤接口 + 二次校验。
 */
@Service
public class CubeSystemService {

    private static final int RECORDS_KEYWORD_MAX_PAGES = 50;
    private static final int RECORDS_PAGE_SIZE_MAX = 100;

    private final CubeSystemAppClient cubeSystemAppClient;
    private final QrStudioProperties properties;
    private final CubePermissionScopeCache permissionScopeCache;

    @Autowired
    public CubeSystemService(
            CubeSystemAppClient cubeSystemAppClient,
            QrStudioProperties properties,
            CubePermissionScopeCache permissionScopeCache) {
        this.cubeSystemAppClient = cubeSystemAppClient;
        this.properties = properties;
        this.permissionScopeCache = permissionScopeCache;
    }

    /** 保留无 Spring 容器单元测试和本地工具的两参数构造方式。 */
    public CubeSystemService(CubeSystemAppClient cubeSystemAppClient, QrStudioProperties properties) {
        this(cubeSystemAppClient, properties, new CubePermissionScopeCache(properties));
    }

    public PageResult<Map<String, Object>> listSystems(HttpServletRequest request, String keyword) {
        if (!properties.getCube().isEnabled()) {
            return PageResult.empty();
        }
        String auth = resolveAuthorization(request);
        Long companyId = resolveCompanyId(request);
        Long userId = requireUserId(request);
        List<CubeSystemAppDto> apps =
                cubeSystemAppClient.listAccessibleSystemApps(auth, companyId, userId, keyword);
        if (!StringUtils.hasText(keyword)) {
            rememberAccessibleSystemIds(auth, companyId, userId, apps);
        }
        List<Map<String, Object>> items = new ArrayList<>();
        for (CubeSystemAppDto app : apps) {
            items.add(toSystemFrontItem(app));
        }
        return new PageResult<>(items, items.size());
    }

    /**
     * 返回当前用户可访问的系统 ID，供二维码配置列表做服务端权限过滤。
     *
     * <p>可访问范围由津点云统一计算：超级管理员返回全部系统，普通管理员返回已授权系统。
     * CUBE 对接关闭时返回空 Optional，表示由本地开发模式继续使用租户数据，不强行套用上游权限。</p>
     */
    public Optional<Set<String>> listAccessibleSystemIds(HttpServletRequest request) {
        if (!properties.getCube().isEnabled()) {
            return Optional.empty();
        }
        String auth = resolveAuthorization(request);
        Long companyId = resolveCompanyId(request);
        Long userId = requireUserId(request);
        return Optional.of(loadAccessibleSystemIds(auth, companyId, userId));
    }

    /**
     * 返回企业全量系统 ID（存在性目录，不按人过滤）。
     *
     * <p>用于列表区分「系统已删除」与「系统存在但当前用户无权限」：
     * 已删除系统上的本地配置仍应展示，待复检后标 abnormal；无权系统继续隐藏。</p>
     *
     * <p>CUBE 关闭或上游暂时不可用时返回空 Optional，调用方保持仅按 accessible 过滤，
     * 避免把临时失败误判为系统已全部删除。</p>
     */
    public Optional<Set<String>> listExistingSystemIds(HttpServletRequest request) {
        if (!properties.getCube().isEnabled()) {
            return Optional.empty();
        }
        try {
            String auth = resolveAuthorization(request);
            Long companyId = resolveCompanyId(request);
            if (!StringUtils.hasText(auth) || companyId == null || companyId <= 0) {
                return Optional.empty();
            }
            String cacheKey = permissionScopeCacheKey(auth, companyId, 0L, "all-systems", "");
            Optional<Set<String>> cached = permissionScopeCache.get(cacheKey);
            if (cached.isPresent()) {
                return cached;
            }
            Set<String> ids = new HashSet<>();
            for (CubeSystemAppDto app : cubeSystemAppClient.listSystemApps(auth, companyId, null)) {
                if (app != null && app.getId() != null) {
                    ids.add(String.valueOf(app.getId()));
                }
            }
            Set<String> frozen = Set.copyOf(ids);
            permissionScopeCache.put(cacheKey, frozen);
            return Optional.of(frozen);
        } catch (ApiException ex) {
            return Optional.empty();
        } catch (RuntimeException ex) {
            return Optional.empty();
        }
    }

    /**
     * 返回指定系统下当前用户可见的表单 ID，供二维码管理端过滤已配置表单。
     *
     * <p>这里只返回可见性，不判断表单数据的新增、修改权限；业务数据读取权限由
     * {@link #listRecords(HttpServletRequest, String, Map)} 在真正查询数据时继续校验。</p>
     */
    public synchronized Optional<Set<String>> listVisibleFormIds(HttpServletRequest request, String systemId) {
        if (!properties.getCube().isEnabled()) {
            return Optional.empty();
        }
        long systemAppId = parsePositiveLong(systemId, "systemId");
        String auth = resolveAuthorization(request);
        Long companyId = resolveCompanyId(request);
        Long userId = requireUserId(request);
        if (!loadAccessibleSystemIds(auth, companyId, userId).contains(String.valueOf(systemAppId))) {
            throw new ApiException(HttpStatus.FORBIDDEN, "SYSTEM_NOT_ACCESSIBLE", "当前账号无权访问该系统");
        }

        String cacheKey = permissionScopeCacheKey(auth, companyId, userId, "forms", systemId);
        Optional<Set<String>> cached = permissionScopeCache.get(cacheKey);
        if (cached.isPresent()) {
            return cached;
        }

        Set<String> ids = new HashSet<>();
        for (CubeFormDataSourceDto form : listVisibleForms(auth, companyId, userId, systemAppId)) {
            if (form != null && form.getColumnId() != null) {
                ids.add(String.valueOf(form.getColumnId()));
            }
        }
        permissionScopeCache.put(cacheKey, ids);
        return Optional.of(ids);
    }

    public PageResult<Map<String, Object>> listForms(HttpServletRequest request, String systemId) {
        if (!properties.getCube().isEnabled()) {
            return PageResult.empty();
        }
        long systemAppId = parsePositiveLong(systemId, "systemId");
        String auth = resolveAuthorization(request);
        Long companyId = resolveCompanyId(request);
        Long userId = requireUserId(request);
        assertSystemAccessible(auth, companyId, userId, systemAppId);

        List<CubeFormDataSourceDto> forms = listVisibleForms(auth, companyId, userId, systemAppId);
        List<Map<String, Object>> items = new ArrayList<>();
        for (CubeFormDataSourceDto form : forms) {
            items.add(toFormFrontItem(form));
        }
        return new PageResult<>(items, items.size());
    }

    public PageResult<Map<String, Object>> listFields(
            HttpServletRequest request, String formId, String systemId) {
        return listFields(request, formId, systemId, null);
    }

    public PageResult<Map<String, Object>> listFields(
            HttpServletRequest request, String formId, String systemId, String definitionIdRaw) {
        if (!properties.getCube().isEnabled()) {
            return PageResult.empty();
        }
        long columnId = parsePositiveLong(formId, "formId");
        long systemAppId = parsePositiveLong(systemId, "systemId");
        String auth = resolveAuthorization(request);
        Long companyId = resolveCompanyId(request);
        Long userId = requireUserId(request);
        assertFormVisible(auth, companyId, userId, systemAppId, columnId);

        Long definitionId = resolveFieldsDefinitionId(
                auth, companyId, userId, systemAppId, columnId, definitionIdRaw);
        List<CubeDisplayFieldDto> fields = cubeSystemAppClient.listDisplayFields(
                auth, companyId, userId, systemAppId, columnId, definitionId);
        List<Map<String, Object>> items = new ArrayList<>();
        for (CubeDisplayFieldDto field : fields) {
            items.add(toFieldFrontItem(field));
        }
        return new PageResult<>(items, items.size());
    }

    /**
     * 字段查询优先使用请求中的 definitionId；未传时从可见表单目录回填，
     * 避免流程表单仅靠 system_id+column_id 被津点云判为参数无效。
     */
    private Long resolveFieldsDefinitionId(
            String auth,
            Long companyId,
            Long userId,
            long systemAppId,
            long columnId,
            String definitionIdRaw) {
        if (StringUtils.hasText(definitionIdRaw)) {
            return parsePositiveLong(definitionIdRaw, "definitionId");
        }
        try {
            CubeFormDataSourceDto form = findVisibleForm(auth, companyId, userId, systemAppId, columnId);
            if (form.getDefinitionId() != null && form.getDefinitionId() > 0) {
                return form.getDefinitionId();
            }
        } catch (ApiException ex) {
            // 可见性已在调用方校验；这里仅作 definition 回填，失败时回退 system+column。
        }
        return null;
    }

    public PageResult<Map<String, Object>> listRecords(
            HttpServletRequest request, String formId, Map<String, Object> body) {
        if (!properties.getCube().isEnabled()) {
            return PageResult.empty();
        }
        Map<String, Object> payload = body == null ? Map.of() : body;
        String auth = resolveAuthorization(request);
        Long companyId = resolveCompanyId(request);
        Long userId = requireUserId(request);

        long columnId = parsePositiveLong(formId, "formId");
        long systemAppId = resolveSystemIdFromBody(payload);
        assertFormVisible(auth, companyId, userId, systemAppId, columnId);
        requireCanRead(auth, companyId, userId, systemAppId, columnId);

        long definitionId = resolveDefinitionId(auth, companyId, userId, formId, payload);
        int page = positiveInt(payload.get("page"), 1);
        int pageSize = Math.min(positiveInt(payload.get("pageSize"), 20), RECORDS_PAGE_SIZE_MAX);
        String keyword = stringValue(payload.get("keyword"));
        String searchField = stringValue(payload.get("searchField"));

        if (!StringUtils.hasText(keyword)) {
            CubeFormInstancesResponse response = cubeSystemAppClient.listFormInstances(
                    auth, companyId, userId, definitionId, systemAppId, columnId, page, pageSize);
            List<Map<String, Object>> items = new ArrayList<>();
            for (CubeFormInstanceDto instance : response.getItems()) {
                items.add(toRecordFrontItem(instance));
            }
            long total = response.getPagination() == null ? items.size() : response.getPagination().getTotal();
            return new PageResult<>(items, Math.max(total, 0));
        }

        FormInstanceBatch batch = cubeSystemAppClient.listFormInstancesAll(
                auth, companyId, userId, definitionId, systemAppId, columnId, RECORDS_KEYWORD_MAX_PAGES);
        if (!batch.complete()) {
            throw new ApiException(
                    HttpStatus.BAD_REQUEST,
                    "RECORDS_TOO_LARGE",
                    "业务数据过多，暂不支持关键字全量筛选，请清空搜索后分页浏览");
        }
        List<Map<String, Object>> mapped = new ArrayList<>();
        for (CubeFormInstanceDto instance : batch.items()) {
            Map<String, Object> item = toRecordFrontItem(instance);
            if (matchesKeyword(item, keyword, searchField)) {
                mapped.add(item);
            }
        }
        int from = Math.min((page - 1) * pageSize, mapped.size());
        int to = Math.min(from + pageSize, mapped.size());
        return new PageResult<>(mapped.subList(from, to), mapped.size());
    }

    /**
     * 创建/更新配置前的资源权限二次校验（systemId / formId / columnId / definitionId）。
     */
    public void assertConfigResourceAccess(
            HttpServletRequest request,
            String systemIdRaw,
            String formIdRaw,
            String definitionIdRaw) {
        if (!properties.getCube().isEnabled()) {
            return;
        }
        String auth = resolveAuthorization(request);
        Long companyId = resolveCompanyId(request);
        Long userId = requireUserId(request);
        long systemId = parsePositiveLong(systemIdRaw, "systemId");
        assertSystemAccessible(auth, companyId, userId, systemId);
        if (!StringUtils.hasText(formIdRaw)) {
            return;
        }
        long columnId = parsePositiveLong(formIdRaw, "formId");
        assertFormVisible(auth, companyId, userId, systemId, columnId);
        if (StringUtils.hasText(definitionIdRaw)) {
            long provided = parsePositiveLong(definitionIdRaw, "definitionId");
            CubeFormDataSourceDto form = findVisibleForm(auth, companyId, userId, systemId, columnId);
            if (form.getDefinitionId() == null || form.getDefinitionId() != provided) {
                throw new ApiException(
                        HttpStatus.FORBIDDEN,
                        "DEFINITION_MISMATCH",
                        "definitionId 与当前表单不匹配或无权访问");
            }
        }
    }

    /**
     * 查询/预览业务数据前：可见性 + {@code can_read}（本迭代不看 can_create/can_mutate）。
     */
    public void assertConfigDataReadAccess(
            HttpServletRequest request, String systemIdRaw, String formIdRaw) {
        if (!properties.getCube().isEnabled() || !StringUtils.hasText(formIdRaw)) {
            return;
        }
        String auth = resolveAuthorization(request);
        Long companyId = resolveCompanyId(request);
        Long userId = requireUserId(request);
        long systemId = parsePositiveLong(systemIdRaw, "systemId");
        long columnId = parsePositiveLong(formIdRaw, "formId");
        assertFormVisible(auth, companyId, userId, systemId, columnId);
        requireCanRead(auth, companyId, userId, systemId, columnId);
    }

    public void assertSystemAccessible(String auth, Long companyId, Long userId, long systemId) {
        if (!loadAccessibleSystemIds(auth, companyId, userId).contains(String.valueOf(systemId))) {
            boolean exists = cubeSystemAppClient.listSystemApps(auth, companyId, null).stream()
                    .anyMatch(app -> app != null && app.getId() != null && app.getId() == systemId);
            if (!exists) {
                throw new ApiException(
                        HttpStatus.NOT_FOUND,
                        "SYSTEM_NOT_FOUND",
                        "系统不存在");
            }
            throw new ApiException(
                    HttpStatus.FORBIDDEN,
                    "SYSTEM_NOT_ACCESSIBLE",
                    "当前账号无权访问该系统");
        }
    }

    private synchronized Set<String> loadAccessibleSystemIds(String auth, Long companyId, Long userId) {
        String cacheKey = permissionScopeCacheKey(auth, companyId, userId, "systems", "");
        Optional<Set<String>> cached = permissionScopeCache.get(cacheKey);
        if (cached.isPresent()) {
            return cached.get();
        }
        Set<String> ids = new HashSet<>();
        List<CubeSystemAppDto> apps = cubeSystemAppClient.listAccessibleSystemApps(auth, companyId, userId, null);
        rememberAccessibleSystemIds(auth, companyId, userId, apps);
        for (CubeSystemAppDto app : apps) {
            if (app != null && app.getId() != null) {
                ids.add(String.valueOf(app.getId()));
            }
        }
        return Set.copyOf(ids);
    }

    private void rememberAccessibleSystemIds(
            String auth, Long companyId, Long userId, List<CubeSystemAppDto> apps) {
        Set<String> ids = new HashSet<>();
        for (CubeSystemAppDto app : apps) {
            if (app != null && app.getId() != null) {
                ids.add(String.valueOf(app.getId()));
            }
        }
        permissionScopeCache.put(permissionScopeCacheKey(auth, companyId, userId, "systems", ""), ids);
    }

    public void assertFormVisible(String auth, Long companyId, Long userId, long systemId, long columnId) {
        assertSystemAccessible(auth, companyId, userId, systemId);
        Set<Long> visible = collectVisibleFormColumnIds(loadVisibleColumnTree(auth, companyId, userId, systemId));
        if (visible.contains(columnId)) {
            return;
        }
        // 可见树没有该栏目时：再查系统表单目录，区分「已删除」与「无权」
        // （删除后超级管理员也会从 visible-tree 消失，不能一律报无权）
        if (!formExistsInSystemCatalog(auth, companyId, userId, systemId, columnId)) {
            throw new ApiException(
                    HttpStatus.NOT_FOUND,
                    "FORM_NOT_FOUND",
                    "关联表单已删除");
        }
        throw new ApiException(
                HttpStatus.FORBIDDEN,
                "FORM_NOT_VISIBLE",
                "当前账号无权访问该表单");
    }

    /** 系统表单目录（designer data-sources）是否仍包含该栏目，用于与可见树交叉判断。 */
    private boolean formExistsInSystemCatalog(
            String auth, Long companyId, Long userId, long systemId, long columnId) {
        for (CubeFormDataSourceDto form : loadDesignerForms(auth, companyId, userId, systemId)) {
            if (form != null && form.getColumnId() != null && form.getColumnId() == columnId) {
                return true;
            }
        }
        return false;
    }

    public CubePublishAccessDto requireCanRead(
            String auth, Long companyId, Long userId, long systemId, long columnId) {
        CubePublishAccessDto access =
                cubeSystemAppClient.fetchPublishEffectiveAccess(auth, companyId, userId, systemId, columnId);
        if (!access.isReadable()) {
            throw new ApiException(
                    HttpStatus.FORBIDDEN,
                    "NO_DATA_READ_PERMISSION",
                    "当前账号无权读取该表单数据");
        }
        return access;
    }

    synchronized List<CubeFormDataSourceDto> listVisibleForms(String auth, Long companyId, Long userId, long systemId) {
        String resultKey = permissionScopeCacheKey(auth, companyId, userId, "visible-forms", String.valueOf(systemId));
        List<CubeFormDataSourceDto> cached = cachedList(resultKey);
        if (cached != null) {
            return cached;
        }
        CompletableFuture<List<CubeColumnTreeNodeDto>> treeFuture = CompletableFuture.supplyAsync(
                () -> loadVisibleColumnTree(auth, companyId, userId, systemId));
        CompletableFuture<List<CubeFormDataSourceDto>> catalogFuture = CompletableFuture.supplyAsync(
                () -> loadDesignerForms(auth, companyId, userId, systemId));
        Map<Long, CubeColumnTreeNodeDto> visibleNodes = collectVisibleFormNodes(joinCube(treeFuture));
        if (visibleNodes.isEmpty()) {
            permissionScopeCache.putValue(resultKey, List.of());
            return List.of();
        }
        List<CubeFormDataSourceDto> sources = joinCube(catalogFuture);
        Map<Long, CubeFormDataSourceDto> byColumn = new HashMap<>();
        for (CubeFormDataSourceDto source : sources) {
            if (source != null && source.getColumnId() != null) {
                byColumn.put(source.getColumnId(), source);
            }
        }
        List<CubeFormDataSourceDto> result = new ArrayList<>();
        for (Map.Entry<Long, CubeColumnTreeNodeDto> entry : visibleNodes.entrySet()) {
            Long columnId = entry.getKey();
            CubeColumnTreeNodeDto treeNode = entry.getValue();
            CubeFormDataSourceDto matched = byColumn.get(columnId);
            if (matched != null) {
                // data-sources 偶发无名称时，用可见树节点名称兜底，避免前端被滤掉。
                if (!StringUtils.hasText(matched.getName()) && StringUtils.hasText(treeNode.getName())) {
                    matched.setName(treeNode.getName().trim());
                }
                if (!StringUtils.hasText(matched.getCode()) && StringUtils.hasText(treeNode.getCode())) {
                    matched.setCode(treeNode.getCode().trim());
                }
                if (!StringUtils.hasText(matched.getNodeType()) && StringUtils.hasText(treeNode.getNodeType())) {
                    matched.setNodeType(treeNode.getNodeType().trim());
                }
                result.add(matched);
            } else {
                CubeFormDataSourceDto stub = new CubeFormDataSourceDto();
                stub.setColumnId(columnId);
                stub.setSystemId(systemId);
                stub.setNodeType(StringUtils.hasText(treeNode.getNodeType()) ? treeNode.getNodeType() : "form");
                if (StringUtils.hasText(treeNode.getName())) {
                    stub.setName(treeNode.getName().trim());
                }
                if (StringUtils.hasText(treeNode.getCode())) {
                    stub.setCode(treeNode.getCode().trim());
                }
                result.add(stub);
            }
        }
        List<CubeFormDataSourceDto> frozen = List.copyOf(result);
        permissionScopeCache.putValue(resultKey, frozen);
        return frozen;
    }

    private List<CubeColumnTreeNodeDto> loadVisibleColumnTree(
            String auth, Long companyId, Long userId, long systemId) {
        String key = permissionScopeCacheKey(auth, companyId, userId, "tree", String.valueOf(systemId));
        List<CubeColumnTreeNodeDto> cached = cachedList(key);
        if (cached != null) {
            return cached;
        }
        List<CubeColumnTreeNodeDto> tree =
                cubeSystemAppClient.listVisibleColumnTree(auth, companyId, userId, systemId);
        List<CubeColumnTreeNodeDto> frozen = List.copyOf(tree);
        permissionScopeCache.putValue(key, frozen);
        return frozen;
    }

    private List<CubeFormDataSourceDto> loadDesignerForms(
            String auth, Long companyId, Long userId, long systemId) {
        String key = permissionScopeCacheKey(auth, companyId, userId, "catalog", String.valueOf(systemId));
        List<CubeFormDataSourceDto> cached = cachedList(key);
        if (cached != null) {
            return cached;
        }
        List<CubeFormDataSourceDto> forms =
                cubeSystemAppClient.listFormsBySystem(auth, companyId, userId, systemId);
        List<CubeFormDataSourceDto> frozen = List.copyOf(forms);
        permissionScopeCache.putValue(key, frozen);
        return frozen;
    }

    @SuppressWarnings("unchecked")
    private <T> List<T> cachedList(String key) {
        return permissionScopeCache.getValue(key).map(value -> (List<T>) value).orElse(null);
    }

    private static <T> T joinCube(CompletableFuture<T> future) {
        try {
            return future.join();
        } catch (CompletionException ex) {
            Throwable cause = ex.getCause();
            if (cause instanceof ApiException apiException) {
                throw apiException;
            }
            if (cause instanceof RuntimeException runtimeException) {
                throw runtimeException;
            }
            throw ex;
        }
    }

    private CubeFormDataSourceDto findVisibleForm(
            String auth, Long companyId, Long userId, long systemId, long columnId) {
        for (CubeFormDataSourceDto form : listVisibleForms(auth, companyId, userId, systemId)) {
            if (form.getColumnId() != null && form.getColumnId() == columnId) {
                return form;
            }
        }
        assertFormVisible(auth, companyId, userId, systemId, columnId);
        // assertFormVisible 在不可见时会抛错；此处理论上不可达
        throw new ApiException(HttpStatus.FORBIDDEN, "FORM_NOT_VISIBLE", "当前账号无权访问该表单");
    }

    long resolveDefinitionId(
            String authorizationHeader,
            Long companyId,
            Long userId,
            String formId,
            Map<String, Object> body) {
        long columnId = parsePositiveLong(formId, "formId");
        long systemAppId = resolveSystemIdFromBody(body);
        List<CubeFormDataSourceDto> forms =
                listVisibleForms(authorizationHeader, companyId, userId, systemAppId);
        Long resolvedDefinitionId = null;
        for (CubeFormDataSourceDto form : forms) {
            if (form.getColumnId() != null && form.getColumnId() == columnId) {
                if (form.getDefinitionId() == null || form.getDefinitionId() <= 0) {
                    throw new ApiException(
                            HttpStatus.BAD_REQUEST,
                            "FORM_DEFINITION_MISSING",
                            "该表单尚未保存设计定义，无法查询业务数据");
                }
                resolvedDefinitionId = form.getDefinitionId();
                break;
            }
        }
        if (resolvedDefinitionId == null) {
            assertFormVisible(authorizationHeader, companyId, userId, systemAppId, columnId);
            throw new ApiException(
                    HttpStatus.FORBIDDEN,
                    "FORM_NOT_VISIBLE",
                    "未找到对应表单栏目或无权访问");
        }

        String definitionRaw = stringValue(body.get("definitionId"));
        if (!StringUtils.hasText(definitionRaw)) {
            definitionRaw = stringValue(body.get("definition_id"));
        }
        if (StringUtils.hasText(definitionRaw)) {
            long provided = parsePositiveLong(definitionRaw, "definitionId");
            if (provided != resolvedDefinitionId) {
                throw new ApiException(
                        HttpStatus.BAD_REQUEST,
                        "DEFINITION_MISMATCH",
                        "definitionId 与当前表单不匹配");
            }
        }
        return resolvedDefinitionId;
    }

    private long resolveSystemIdFromBody(Map<String, Object> body) {
        String systemRaw = stringValue(body.get("systemId"));
        if (!StringUtils.hasText(systemRaw)) {
            systemRaw = stringValue(body.get("system_id"));
        }
        if (!StringUtils.hasText(systemRaw)) {
            throw new ApiException(
                    HttpStatus.BAD_REQUEST,
                    "MISSING_SYSTEM_ID",
                    "缺少 systemId，无法查询业务数据");
        }
        return parsePositiveLong(systemRaw, "systemId");
    }

    public static Set<Long> collectVisibleFormColumnIds(List<CubeColumnTreeNodeDto> roots) {
        return collectVisibleFormNodes(roots).keySet();
    }

    /** 可见树中的可选表单节点（保留名称，供 data-sources 为空时展示）。 */
    static Map<Long, CubeColumnTreeNodeDto> collectVisibleFormNodes(List<CubeColumnTreeNodeDto> roots) {
        Map<Long, CubeColumnTreeNodeDto> nodes = new LinkedHashMap<>();
        if (roots == null) {
            return nodes;
        }
        for (CubeColumnTreeNodeDto root : roots) {
            walkFormNodes(root, nodes);
        }
        return nodes;
    }

    private static void walkFormNodes(CubeColumnTreeNodeDto node, Map<Long, CubeColumnTreeNodeDto> nodes) {
        if (node == null) {
            return;
        }
        List<CubeColumnTreeNodeDto> children =
                node.getChildren() == null ? List.of() : node.getChildren();
        String type = node.getNodeType() == null ? "" : node.getNodeType().trim().toLowerCase(Locale.ROOT);
        boolean typedForm = "form".equals(type) || "flow_form".equals(type);
        // 部分环境叶子栏目未标 form，而是空类型 / column；仍按可选表单收录。
        boolean leafColumn = children.isEmpty() && (type.isEmpty() || "column".equals(type));
        if ((typedForm || leafColumn) && node.getId() != null && node.getId() > 0) {
            if (!isDisabledStatus(node.getStatus())) {
                nodes.putIfAbsent(node.getId(), node);
            }
        }
        for (CubeColumnTreeNodeDto child : children) {
            walkFormNodes(child, nodes);
        }
    }

    private static boolean isDisabledStatus(String status) {
        if (!StringUtils.hasText(status)) {
            return false;
        }
        String normalized = status.trim().toLowerCase(Locale.ROOT);
        return "disabled".equals(normalized) || "inactive".equals(normalized) || "停用".equals(status.trim());
    }

    /** 以 token 指纹、企业和用户组成权限缓存键，避免不同租户之间复用权限范围。 */
    private String permissionScopeCacheKey(
            String authorization, Long companyId, Long userId, String scopeType, String resourceId) {
        if (!StringUtils.hasText(authorization)) {
            return null;
        }
        String fingerprint = AuthTokenFingerprint.fromAuthorization(authorization);
        return fingerprint + ":" + companyId + ":" + userId + ":" + scopeType + ":" + resourceId;
    }

    public String resolveAuthorization(HttpServletRequest request) {
        if (request != null) {
            String header = request.getHeader("Authorization");
            if (StringUtils.hasText(header)) {
                return header.trim();
            }
        }
        String localToken = properties.getCube().getLocalBearerToken();
        if (StringUtils.hasText(localToken)) {
            String token = localToken.trim();
            return token.regionMatches(true, 0, "Bearer ", 0, 7) ? token : "Bearer " + token;
        }
        return null;
    }

    public Long resolveCompanyId(HttpServletRequest request) {
        Long fromContext = TenantContext.getCompanyId();
        if (fromContext != null && fromContext > 0) {
            return fromContext;
        }
        if (properties.getAuth().isEnabled()) {
            return null;
        }
        if (request == null) {
            return null;
        }
        String raw = request.getHeader(TenantContextFilter.COMPANY_ID_HEADER);
        if (!StringUtils.hasText(raw)) {
            return null;
        }
        try {
            long value = Long.parseLong(raw.trim());
            return value > 0 ? value : null;
        } catch (NumberFormatException ex) {
            throw new ApiException(
                    HttpStatus.BAD_REQUEST,
                    "INVALID_COMPANY_ID",
                    TenantContextFilter.COMPANY_ID_HEADER + " 格式无效");
        }
    }

    public Long resolveUserId(HttpServletRequest request) {
        Long fromAuth = AuthContext.getUserId();
        if (fromAuth != null && fromAuth > 0) {
            return fromAuth;
        }
        // 开了登录校验就只认登录身份，不认请求头里自填的用户号
        if (properties.getAuth().isEnabled() || request == null) {
            return null;
        }
        String raw = request.getHeader(TenantContextFilter.USER_ID_HEADER);
        if (!StringUtils.hasText(raw)) {
            return null;
        }
        try {
            long value = Long.parseLong(raw.trim());
            return value > 0 ? value : null;
        } catch (NumberFormatException ex) {
            throw new ApiException(
                    HttpStatus.BAD_REQUEST,
                    "INVALID_USER_ID",
                    TenantContextFilter.USER_ID_HEADER + " 格式无效");
        }
    }

    private Long requireUserId(HttpServletRequest request) {
        Long userId = resolveUserId(request);
        if (userId == null || userId <= 0) {
            throw new ApiException(
                    HttpStatus.BAD_REQUEST,
                    "MISSING_USER_ID",
                    "缺少用户上下文，请在请求头携带 " + TenantContextFilter.USER_ID_HEADER);
        }
        return userId;
    }

    static Map<String, Object> toSystemFrontItem(CubeSystemAppDto app) {
        Map<String, Object> item = new LinkedHashMap<>();
        item.put("id", app.getId() == null ? "" : String.valueOf(app.getId()));
        item.put("name", app.getName() == null ? "" : app.getName());
        if (StringUtils.hasText(app.getCode())) {
            item.put("code", app.getCode());
        }
        return item;
    }

    static Map<String, Object> toFormFrontItem(CubeFormDataSourceDto form) {
        Map<String, Object> item = new LinkedHashMap<>();
        item.put("id", form.getColumnId() == null ? "" : String.valueOf(form.getColumnId()));
        item.put("name", resolveFormName(form));
        if (StringUtils.hasText(form.getCode())) {
            item.put("code", form.getCode());
        }
        if (StringUtils.hasText(form.getNodeType())) {
            item.put("nodeType", form.getNodeType().trim());
        }
        if (form.getDefinitionId() != null) {
            item.put("definitionId", String.valueOf(form.getDefinitionId()));
        }
        if (form.getHasDefinition() != null) {
            item.put("hasDefinition", form.getHasDefinition());
        }
        return item;
    }

    private static String resolveFormName(CubeFormDataSourceDto form) {
        if (StringUtils.hasText(form.getName())) {
            return form.getName().trim();
        }
        if (StringUtils.hasText(form.getDefinitionTitle())) {
            return form.getDefinitionTitle().trim();
        }
        return "";
    }

    static Map<String, Object> toFieldFrontItem(CubeDisplayFieldDto field) {
        boolean selectable = Boolean.TRUE.equals(field.getSelectable());
        boolean subformField = isSubformField(field);
        Map<String, Object> item = new LinkedHashMap<>();
        String id = StringUtils.hasText(field.getFieldId())
                ? field.getFieldId().trim()
                : (field.getCode() == null ? "" : field.getCode().trim());
        item.put("id", id);
        if (StringUtils.hasText(field.getCode())) {
            item.put("code", field.getCode().trim());
        }
        item.put("name", resolveFieldName(field));
        item.put("controlType", field.getType() == null ? "" : field.getType());
        item.put("qrSupported", selectable);
        item.put("status", selectable ? "enabled" : "disabled");
        item.put("isSubformField", subformField);
        if (field.getDepth() != null) {
            item.put("depth", field.getDepth());
        }
        if (StringUtils.hasText(field.getParentFieldId())) {
            item.put("parentFieldId", field.getParentFieldId().trim());
        }
        if (field.getSubformContainer() != null) {
            item.put("isSubformContainer", field.getSubformContainer());
        }
        if (StringUtils.hasText(field.getDisplayPath())) {
            item.put("displayPath", field.getDisplayPath().trim());
        }
        return item;
    }

    static Map<String, Object> toRecordFrontItem(CubeFormInstanceDto instance) {
        Map<String, Object> item = new LinkedHashMap<>();
        String id = StringUtils.hasText(instance.getMongoInstanceId())
                ? instance.getMongoInstanceId().trim()
                : (instance.getIndexId() == null ? "" : String.valueOf(instance.getIndexId()));
        item.put("id", id);
        Map<String, Object> rootValues = instance.getRootValues();
        if (rootValues != null) {
            for (Map.Entry<String, Object> entry : rootValues.entrySet()) {
                if (!StringUtils.hasText(entry.getKey()) || "id".equals(entry.getKey())) {
                    continue;
                }
                item.put(entry.getKey(), stringifyValue(entry.getValue()));
            }
        }
        return item;
    }

    /** 按指定展示字段搜索；未指定字段时兼容旧行为，在整条记录中匹配。 */
    static boolean matchesKeyword(Map<String, Object> item, String keyword, String searchField) {
        if (!StringUtils.hasText(keyword)) {
            return true;
        }
        String needle = keyword.trim().toLowerCase(Locale.ROOT);
        if (StringUtils.hasText(searchField)) {
            return valueMatchesKeyword(item.get(searchField.trim()), needle);
        }
        for (Object value : item.values()) {
            if (valueMatchesKeyword(value, needle)) {
                return true;
            }
        }
        return false;
    }

    private static boolean valueMatchesKeyword(Object value, String needle) {
        if (value == null) {
            return false;
        }
        if (value instanceof Map<?, ?> map && "assoc".equals(map.get("__type"))) {
            Object title = map.get("title");
            if (title != null && String.valueOf(title).toLowerCase(Locale.ROOT).contains(needle)) {
                return true;
            }
            Object entries = map.get("entries");
            if (entries instanceof List<?> list) {
                for (Object row : list) {
                    if (!(row instanceof Map<?, ?> entry)) {
                        continue;
                    }
                    Object label = entry.get("label");
                    Object text = entry.get("value");
                    if (label != null && String.valueOf(label).toLowerCase(Locale.ROOT).contains(needle)) {
                        return true;
                    }
                    if (text != null && String.valueOf(text).toLowerCase(Locale.ROOT).contains(needle)) {
                        return true;
                    }
                }
            }
            return false;
        }
        if (value instanceof List<?> list) {
            for (Object item : list) {
                if (valueMatchesKeyword(item, needle)) {
                    return true;
                }
            }
            return false;
        }
        return String.valueOf(value).toLowerCase(Locale.ROOT).contains(needle);
    }

    private static String resolveFieldName(CubeDisplayFieldDto field) {
        if (isSubformField(field) && StringUtils.hasText(field.getDisplayPath())) {
            return field.getDisplayPath().trim();
        }
        if (StringUtils.hasText(field.getLabel())) {
            return field.getLabel().trim();
        }
        if (StringUtils.hasText(field.getDisplayPath())) {
            return field.getDisplayPath().trim();
        }
        if (StringUtils.hasText(field.getCode())) {
            return field.getCode().trim();
        }
        return "";
    }

    private static boolean isSubformField(CubeDisplayFieldDto field) {
        return field != null
                && !Boolean.TRUE.equals(field.getSubformContainer())
                && ((field.getDepth() != null && field.getDepth() > 0)
                || StringUtils.hasText(field.getParentFieldId())
                || isNestedDisplayPath(field.getDisplayPath()));
    }

    /** Cube 子表路径为「父.子」；单独一个点或点在两端不算。 */
    private static boolean isNestedDisplayPath(String displayPath) {
        if (!StringUtils.hasText(displayPath)) {
            return false;
        }
        String path = displayPath.trim();
        int dot = path.indexOf('.');
        return dot > 0 && dot < path.length() - 1;
    }

    private static String stringValue(Object raw) {
        return raw == null ? null : String.valueOf(raw).trim();
    }

    private static int positiveInt(Object raw, int defaultValue) {
        if (raw == null) {
            return defaultValue;
        }
        try {
            int value = Integer.parseInt(String.valueOf(raw).trim());
            return value > 0 ? value : defaultValue;
        } catch (NumberFormatException ex) {
            return defaultValue;
        }
    }

    private static final List<String> DISPLAY_VALUE_KEYS = List.of(
            "displaySnapshot",
            "display_snapshot",
            "displaySnippet",
            "display_snippet",
            "showValue",
            "show_value",
            "dataLabel",
            "data_label",
            "summary",
            "path",
            "name",
            "label",
            "title",
            "text",
            "displayName",
            "display_name",
            "fullPath",
            "full_path",
            "value");

    private static final Set<String> INTERNAL_ID_KEYS = Set.of(
            "mongoInstanceId",
            "mongo_instance_id",
            "indexId",
            "index_id",
            "definitionId",
            "definition_id",
            "instanceId",
            "instance_id",
            "recordIndex",
            "record_index",
            "id");

    /**
     * 把 Cube 根字段压成前端可用结构。
     * 「选择数据」控件返回带 displaySnapshot 的引用对象时，保留 title + entries，
     * 供列表做成标签，点击后用弹窗展示，而不是收成空白或 toString。
     */
    static Object stringifyValue(Object value) {
        if (value == null) {
            return "";
        }
        if (value instanceof Map<?, ?> map) {
            if (isAssociationLike(map)) {
                return toAssociationView(map);
            }
            // 纯快照 Map（无内部 id）：拼成可读文本
            String snapshotText = joinSnapshotMapValues(map);
            if (StringUtils.hasText(snapshotText)) {
                return snapshotText;
            }
            String scanned = scanAssociationDisplayText(map);
            if (StringUtils.hasText(scanned)) {
                return scanned;
            }
            return "";
        }
        if (value instanceof List<?> list) {
            List<Object> parts = new ArrayList<>();
            for (Object item : list) {
                Object part = stringifyValue(item);
                if (part instanceof Map<?, ?> assoc && "assoc".equals(assoc.get("__type"))) {
                    parts.add(assoc);
                } else if (part != null && StringUtils.hasText(String.valueOf(part))) {
                    parts.add(part);
                }
            }
            if (parts.stream().anyMatch(part -> part instanceof Map<?, ?>)) {
                return parts;
            }
            return parts.stream().map(String::valueOf).collect(java.util.stream.Collectors.joining("、"));
        }
        return value;
    }

    private static boolean isAssociationLike(Map<?, ?> map) {
        return map.containsKey("mongoInstanceId")
                || map.containsKey("mongo_instance_id")
                || map.containsKey("displaySnapshot")
                || map.containsKey("display_snapshot")
                || map.containsKey("indexId")
                || map.containsKey("index_id")
                || map.containsKey("definitionId")
                || map.containsKey("definition_id");
    }

    /** 选择数据：结构化返回，前端可标签 + 弹窗展示。 */
    static Map<String, Object> toAssociationView(Map<?, ?> map) {
        List<Map<String, String>> entries = new ArrayList<>();
        String title = "";

        Object snapshot = firstMapValue(map, "displaySnapshot", "display_snapshot");
        if (snapshot instanceof Map<?, ?> snapMap) {
            for (Map.Entry<?, ?> entry : snapMap.entrySet()) {
                if (entry.getKey() == null || entry.getValue() == null) {
                    continue;
                }
                String label = String.valueOf(entry.getKey()).trim();
                String text = flattenDisplayText(entry.getValue());
                if (!StringUtils.hasText(label) || !StringUtils.hasText(text) || looksLikeInternalId(text)) {
                    continue;
                }
                Map<String, String> row = new LinkedHashMap<>();
                row.put("label", label);
                row.put("value", text);
                entries.add(row);
            }
            title = preferAssociationTitle(entries);
        } else if (snapshot != null && StringUtils.hasText(String.valueOf(snapshot))) {
            title = String.valueOf(snapshot).trim();
            Map<String, String> row = new LinkedHashMap<>();
            row.put("label", "名称");
            row.put("value", title);
            entries.add(row);
        }

        if (!StringUtils.hasText(title)) {
            for (String key : DISPLAY_VALUE_KEYS) {
                if ("displaySnapshot".equals(key) || "display_snapshot".equals(key)) {
                    continue;
                }
                Object candidate = map.get(key);
                String text = flattenDisplayText(candidate);
                if (StringUtils.hasText(text) && !looksLikeInternalId(text)) {
                    title = text;
                    if (entries.isEmpty()) {
                        Map<String, String> row = new LinkedHashMap<>();
                        row.put("label", "名称");
                        row.put("value", title);
                        entries.add(row);
                    }
                    break;
                }
            }
        }
        if (!StringUtils.hasText(title)) {
            title = associationFallbackLabel(map);
        }

        Map<String, Object> view = new LinkedHashMap<>();
        view.put("__type", "assoc");
        view.put("title", title);
        view.put("entries", entries);
        return view;
    }

    /** 标签标题优先编号类字段，其次名称类，否则拼接全部展示值。 */
    private static String preferAssociationTitle(List<Map<String, String>> entries) {
        if (entries == null || entries.isEmpty()) {
            return "";
        }
        String codeLike = null;
        String nameLike = null;
        for (Map<String, String> row : entries) {
            if (row == null) {
                continue;
            }
            String label = row.getOrDefault("label", "");
            String value = row.getOrDefault("value", "");
            if (!StringUtils.hasText(value)) {
                continue;
            }
            String lower = label.toLowerCase(Locale.ROOT);
            if (codeLike == null
                    && (label.contains("编号")
                            || lower.contains("code")
                            || lower.contains("no")
                            || lower.endsWith("id"))) {
                codeLike = value;
            }
            if (nameLike == null
                    && (label.contains("名称")
                            || label.contains("标题")
                            || lower.contains("name")
                            || lower.contains("title")
                            || lower.contains("label"))) {
                nameLike = value;
            }
        }
        if (StringUtils.hasText(codeLike)) {
            return codeLike;
        }
        if (StringUtils.hasText(nameLike)) {
            return nameLike;
        }
        return entries.stream()
                .map(row -> row.get("value"))
                .filter(StringUtils::hasText)
                .collect(java.util.stream.Collectors.joining("、"));
    }

    private static String flattenDisplayText(Object value) {
        if (value == null) {
            return "";
        }
        if (value instanceof Map<?, ?> || value instanceof List<?>) {
            Object nested = stringifyValue(value);
            if (nested instanceof Map<?, ?> assoc && "assoc".equals(assoc.get("__type"))) {
                Object title = assoc.get("title");
                return title == null ? "" : String.valueOf(title).trim();
            }
            return nested == null ? "" : String.valueOf(nested).trim();
        }
        return String.valueOf(value).trim();
    }

    /**
     * Cube「选择数据」的 displaySnapshot 往往是 { "产品属性": "产品属性-样例3", "产品类型": "..." }。
     * 这种 Map 不含 mongoInstanceId，把各展示值拼起来即可，不能当成空。
     */
    private static String joinSnapshotMapValues(Map<?, ?> map) {
        for (String idKey : INTERNAL_ID_KEYS) {
            if (map.containsKey(idKey)) {
                return "";
            }
        }
        List<String> parts = new ArrayList<>();
        for (Object raw : map.values()) {
            if (raw == null) {
                continue;
            }
            if (raw instanceof Map<?, ?> || raw instanceof List<?>) {
                Object nested = stringifyValue(raw);
                if (nested != null && StringUtils.hasText(String.valueOf(nested))) {
                    String text = String.valueOf(nested).trim();
                    if (!looksLikeInternalId(text)) {
                        parts.add(text);
                    }
                }
                continue;
            }
            String text = String.valueOf(raw).trim();
            if (StringUtils.hasText(text) && !looksLikeInternalId(text)) {
                parts.add(text);
            }
        }
        return parts.isEmpty() ? "" : String.join("、", parts);
    }

    /**
     * 兜底扫描：选择数据对象里可能用自定义 key 塞了展示文案。
     * 跳过 mongoInstanceId / indexId 等内部 id。
     */
    private static String scanAssociationDisplayText(Map<?, ?> map) {
        List<String> parts = new ArrayList<>();
        for (Map.Entry<?, ?> entry : map.entrySet()) {
            if (entry.getKey() == null || entry.getValue() == null) {
                continue;
            }
            String key = String.valueOf(entry.getKey()).trim();
            if (!StringUtils.hasText(key) || INTERNAL_ID_KEYS.contains(key)) {
                continue;
            }
            String keyLower = key.toLowerCase(Locale.ROOT);
            boolean looksDisplay =
                    keyLower.contains("display")
                            || keyLower.contains("snapshot")
                            || keyLower.contains("title")
                            || keyLower.contains("label")
                            || keyLower.contains("name")
                            || keyLower.contains("show")
                            || keyLower.contains("summary")
                            || keyLower.contains("text")
                            || keyLower.contains("path");
            if (!looksDisplay) {
                continue;
            }
            Object nested = stringifyValue(entry.getValue());
            if (nested != null && StringUtils.hasText(String.valueOf(nested))) {
                String text = String.valueOf(nested).trim();
                if (!looksLikeInternalId(text)) {
                    parts.add(text);
                }
            }
        }
        return parts.isEmpty() ? "" : String.join("、", parts);
    }

    private static boolean looksLikeInternalId(String text) {
        if (!StringUtils.hasText(text)) {
            return true;
        }
        String trimmed = text.trim();
        // 短数字编号（如供应商编号 00001）是合法展示值；仅过滤长十六进制串等内部 id。
        return trimmed.matches("(?i)[a-f0-9]{20,}");
    }

    /** 实在没有展示文案时用短占位，保证不空格子、也不刷技术字段。 */
    private static String associationFallbackLabel(Map<?, ?> map) {
        Object indexId = firstMapValue(map, "indexId", "index_id", "recordIndex", "record_index");
        if (indexId != null && StringUtils.hasText(String.valueOf(indexId))) {
            return "关联数据 #" + String.valueOf(indexId).trim();
        }
        if (firstMapValue(map, "definitionId", "definition_id", "mongoInstanceId", "mongo_instance_id") != null) {
            return "关联数据";
        }
        return map.isEmpty() ? "" : "关联数据";
    }

    private static Object firstMapValue(Map<?, ?> map, String... keys) {
        for (String key : keys) {
            if (map.containsKey(key) && map.get(key) != null) {
                return map.get(key);
            }
        }
        return null;
    }

    private static long parsePositiveLong(String raw, String field) {
        if (!StringUtils.hasText(raw)) {
            throw new ApiException(HttpStatus.BAD_REQUEST, "INVALID_" + field.toUpperCase(), field + " 无效");
        }
        try {
            long value = Long.parseLong(raw.trim());
            if (value <= 0) {
                throw new ApiException(HttpStatus.BAD_REQUEST, "INVALID_" + field.toUpperCase(), field + " 无效");
            }
            return value;
        } catch (NumberFormatException ex) {
            throw new ApiException(HttpStatus.BAD_REQUEST, "INVALID_" + field.toUpperCase(), field + " 无效");
        }
    }
}
