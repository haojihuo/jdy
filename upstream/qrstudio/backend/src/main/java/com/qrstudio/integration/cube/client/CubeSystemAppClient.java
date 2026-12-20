package com.qrstudio.integration.cube.client;

import com.qrstudio.common.ApiException;
import com.qrstudio.config.QrStudioProperties;
import com.qrstudio.integration.cube.dto.CubeColumnTreeNodeDto;
import com.qrstudio.integration.cube.dto.CubeDisplayFieldDto;
import com.qrstudio.integration.cube.dto.CubeDisplayFieldsResponse;
import com.qrstudio.integration.cube.dto.CubeFormDataSourceDto;
import com.qrstudio.integration.cube.dto.CubeFormDataSourcesResponse;
import com.qrstudio.integration.cube.dto.CubeFormInstanceDto;
import com.qrstudio.integration.cube.dto.CubeFormInstancesResponse;
import com.qrstudio.integration.cube.dto.CubePublishAccessDto;
import com.qrstudio.integration.cube.dto.CubeSystemAppDto;
import com.qrstudio.tenant.context.TenantContextFilter;
import java.util.ArrayList;
import java.util.Arrays;
import java.util.List;
import java.util.function.Consumer;
import org.slf4j.Logger;
import org.slf4j.LoggerFactory;
import org.springframework.http.HttpHeaders;
import org.springframework.http.HttpStatus;
import org.springframework.http.MediaType;
import org.springframework.http.client.SimpleClientHttpRequestFactory;
import org.springframework.stereotype.Component;
import org.springframework.util.StringUtils;
import org.springframework.web.client.RestClient;
import org.springframework.web.client.RestClientResponseException;

/**
 * 津点云网关只读调用：系统 / 表单 / 字段 / 业务实例 / 发布权限。
 * <p>须转发 Authorization、X-Company-Id、X-User-Id（按人过滤接口强依赖）。</p>
 */
@Component
public class CubeSystemAppClient {

    private static final Logger log = LoggerFactory.getLogger(CubeSystemAppClient.class);

    private final QrStudioProperties properties;
    private final RestClient.Builder restClientBuilder;

    public CubeSystemAppClient(QrStudioProperties properties, RestClient.Builder restClientBuilder) {
        this.properties = properties;
        this.restClientBuilder = restClientBuilder;
    }

    /**
     * 当前用户可访问系统：GET /api/v1/system-apps/accessible
     */
    public List<CubeSystemAppDto> listAccessibleSystemApps(
            String authorizationHeader, Long companyId, Long userId, String keyword) {
        if (!properties.getCube().isEnabled()) {
            return List.of();
        }
        ensureReady(authorizationHeader, companyId, userId, true, true, "系统列表");
        try {
            CubeSystemAppDto[] body = buildClient().get()
                    .uri(uriBuilder -> {
                        uriBuilder.path("/api/v1/system-apps/accessible");
                        if (StringUtils.hasText(keyword)) {
                            uriBuilder.queryParam("keyword", keyword.trim());
                        }
                        return uriBuilder.build();
                    })
                    .headers(authHeaders(authorizationHeader, companyId, userId))
                    .accept(MediaType.APPLICATION_JSON)
                    .retrieve()
                    .body(CubeSystemAppDto[].class);
            if (body == null || body.length == 0) {
                return List.of();
            }
            return Arrays.asList(body);
        } catch (RestClientResponseException ex) {
            log.warn("CUBE system-apps/accessible 上游失败 status={} body={}",
                    ex.getStatusCode().value(), truncate(ex.getResponseBodyAsString()));
            throw mapUpstream(ex, "系统列表");
        } catch (ApiException ex) {
            throw ex;
        } catch (RuntimeException ex) {
            log.warn("CUBE system-apps/accessible 调用异常", ex);
            throw new ApiException(
                    HttpStatus.BAD_GATEWAY,
                    "CUBE_UPSTREAM_ERROR",
                    "调用津点云系统列表失败：" + ex.getMessage());
        }
    }

    /**
     * 企业下全量系统（仅后台依赖复检等非「系统选择」场景；用户选择必须走 accessible）。
     */
    public List<CubeSystemAppDto> listSystemApps(String authorizationHeader, Long companyId, String keyword) {
        if (!properties.getCube().isEnabled()) {
            return List.of();
        }
        ensureReady(authorizationHeader, companyId, null, false, false, "系统列表");
        try {
            CubeSystemAppDto[] body = buildClient().get()
                    .uri(uriBuilder -> {
                        uriBuilder.path("/api/v1/system-apps");
                        if (StringUtils.hasText(keyword)) {
                            uriBuilder.queryParam("keyword", keyword.trim());
                        }
                        return uriBuilder.build();
                    })
                    .headers(authHeaders(authorizationHeader, companyId, null))
                    .accept(MediaType.APPLICATION_JSON)
                    .retrieve()
                    .body(CubeSystemAppDto[].class);
            if (body == null || body.length == 0) {
                return List.of();
            }
            return Arrays.asList(body);
        } catch (RestClientResponseException ex) {
            log.warn("CUBE system-apps 上游失败 status={} body={}",
                    ex.getStatusCode().value(), truncate(ex.getResponseBodyAsString()));
            throw mapUpstream(ex, "系统列表");
        } catch (ApiException ex) {
            throw ex;
        } catch (RuntimeException ex) {
            log.warn("CUBE system-apps 调用异常", ex);
            throw new ApiException(
                    HttpStatus.BAD_GATEWAY,
                    "CUBE_UPSTREAM_ERROR",
                    "调用津点云系统列表失败：" + ex.getMessage());
        }
    }

    /**
     * 当前用户可见栏目树：GET /api/v1/system-apps/{id}/columns/visible-tree
     */
    public List<CubeColumnTreeNodeDto> listVisibleColumnTree(
            String authorizationHeader, Long companyId, Long userId, long systemId) {
        if (!properties.getCube().isEnabled()) {
            return List.of();
        }
        ensureReady(authorizationHeader, companyId, userId, true, true, "表单列表");
        try {
            CubeColumnTreeNodeDto[] body = buildClient().get()
                    .uri("/api/v1/system-apps/{systemId}/columns/visible-tree", systemId)
                    .headers(authHeaders(authorizationHeader, companyId, userId))
                    .accept(MediaType.APPLICATION_JSON)
                    .retrieve()
                    .body(CubeColumnTreeNodeDto[].class);
            if (body == null || body.length == 0) {
                return List.of();
            }
            return Arrays.asList(body);
        } catch (RestClientResponseException ex) {
            log.warn("CUBE visible-tree 上游失败 systemId={} status={} body={}",
                    systemId, ex.getStatusCode().value(), truncate(ex.getResponseBodyAsString()));
            throw mapUpstream(ex, "表单列表");
        } catch (ApiException ex) {
            throw ex;
        } catch (RuntimeException ex) {
            log.warn("CUBE visible-tree 调用异常 systemId={}", systemId, ex);
            throw new ApiException(
                    HttpStatus.BAD_GATEWAY,
                    "CUBE_UPSTREAM_ERROR",
                    "调用津点云可见表单树失败：" + ex.getMessage());
        }
    }

    /**
     * 栏目发布有效访问：GET .../columns/{columnId}/publish/effective-access
     */
    public CubePublishAccessDto fetchPublishEffectiveAccess(
            String authorizationHeader, Long companyId, Long userId, long systemId, long columnId) {
        if (!properties.getCube().isEnabled()) {
            throw new ApiException(
                    HttpStatus.SERVICE_UNAVAILABLE,
                    "CUBE_DISABLED",
                    "津点云对接未开启，无法校验数据权限");
        }
        ensureReady(authorizationHeader, companyId, userId, true, true, "数据权限");
        try {
            CubePublishAccessDto body = buildClient().get()
                    .uri("/api/v1/system-apps/{systemId}/columns/{columnId}/publish/effective-access",
                            systemId, columnId)
                    .headers(authHeaders(authorizationHeader, companyId, userId))
                    .accept(MediaType.APPLICATION_JSON)
                    .retrieve()
                    .body(CubePublishAccessDto.class);
            if (body == null) {
                throw new ApiException(
                        HttpStatus.BAD_GATEWAY,
                        "CUBE_UPSTREAM_ERROR",
                        "津点云数据权限接口返回为空");
            }
            return body;
        } catch (RestClientResponseException ex) {
            log.warn("CUBE effective-access 上游失败 systemId={} columnId={} status={} body={}",
                    systemId, columnId, ex.getStatusCode().value(), truncate(ex.getResponseBodyAsString()));
            int status = ex.getStatusCode().value();
            if (status == 403) {
                throw new ApiException(
                        HttpStatus.FORBIDDEN,
                        "NO_DATA_READ_PERMISSION",
                        "当前账号无权读取该表单数据");
            }
            throw mapUpstream(ex, "数据权限");
        } catch (ApiException ex) {
            throw ex;
        } catch (RuntimeException ex) {
            log.warn("CUBE effective-access 调用异常 systemId={} columnId={}", systemId, columnId, ex);
            throw new ApiException(
                    HttpStatus.BAD_GATEWAY,
                    "CUBE_UPSTREAM_ERROR",
                    "调用津点云数据权限失败：" + ex.getMessage());
        }
    }

    public List<CubeDisplayFieldDto> listDisplayFields(
            String authorizationHeader,
            Long companyId,
            Long userId,
            long systemId,
            long columnId) {
        return listDisplayFields(authorizationHeader, companyId, userId, systemId, columnId, null);
    }

    /**
     * 查询显示字段。有 {@code definitionId} 时优先按 definition_id（流程表单必需）；
     * 否则兼容普通表单的 system_id + column_id。
     */
    public List<CubeDisplayFieldDto> listDisplayFields(
            String authorizationHeader,
            Long companyId,
            Long userId,
            long systemId,
            long columnId,
            Long definitionId) {
        if (!properties.getCube().isEnabled()) {
            return List.of();
        }
        ensureReady(authorizationHeader, companyId, userId, true, false, "字段列表");
        boolean byDefinition = definitionId != null && definitionId > 0;
        try {
            CubeDisplayFieldsResponse body = buildClient().get()
                    .uri(uriBuilder -> {
                        uriBuilder.path("/api/v1/forms/designer/data-sources/display-fields");
                        if (byDefinition) {
                            // 津点云要求三选一：definition_id 与 system_id+column_id 不能混传。
                            uriBuilder.queryParam("definition_id", definitionId);
                        } else {
                            uriBuilder
                                    .queryParam("system_id", systemId)
                                    .queryParam("column_id", columnId);
                        }
                        return uriBuilder.build();
                    })
                    .headers(authHeaders(authorizationHeader, companyId, userId, systemId))
                    .accept(MediaType.APPLICATION_JSON)
                    .retrieve()
                    .body(CubeDisplayFieldsResponse.class);
            if (body == null || body.getItems() == null || body.getItems().isEmpty()) {
                return List.of();
            }
            return body.getItems();
        } catch (RestClientResponseException ex) {
            int status = ex.getStatusCode().value();
            log.warn("CUBE display-fields 上游失败 systemId={} columnId={} definitionId={} status={} body={}",
                    systemId,
                    columnId,
                    definitionId,
                    status,
                    truncate(ex.getResponseBodyAsString()));
            // 空表单 / 未配置数据源时 Cube 常回 404、422，按「无字段」处理，避免入口码选表单被误报成参数错误。
            if (status == 404 || status == 422) {
                return List.of();
            }
            throw mapUpstream(ex, "字段列表");
        } catch (ApiException ex) {
            throw ex;
        } catch (RuntimeException ex) {
            log.warn("CUBE display-fields 调用异常 systemId={} columnId={} definitionId={}",
                    systemId, columnId, definitionId, ex);
            throw new ApiException(
                    HttpStatus.BAD_GATEWAY,
                    "CUBE_UPSTREAM_ERROR",
                    "调用津点云字段列表失败：" + ex.getMessage());
        }
    }

    /**
     * 业务实例列表。带 system_id+column_id 时网关会按 effective-access 强制 data_scope。
     */
    public CubeFormInstancesResponse listFormInstances(
            String authorizationHeader,
            Long companyId,
            Long userId,
            long definitionId,
            Long systemId,
            Long columnId,
            int page,
            int perPage) {
        if (!properties.getCube().isEnabled()) {
            CubeFormInstancesResponse empty = new CubeFormInstancesResponse();
            empty.getPagination().setPage(Math.max(page, 1));
            empty.getPagination().setPerPage(Math.max(perPage, 1));
            return empty;
        }
        ensureReady(authorizationHeader, companyId, userId, true, false, "业务数据");
        int safePage = Math.max(page, 1);
        int safePerPage = Math.min(Math.max(perPage, 1), 100);
        try {
            CubeFormInstancesResponse body = buildClient().get()
                    .uri(uriBuilder -> {
                        uriBuilder.path("/api/v1/forms/instances")
                                .queryParam("definition_id", definitionId)
                                .queryParam("page", safePage)
                                .queryParam("per_page", safePerPage);
                        if (systemId != null && systemId > 0 && columnId != null && columnId > 0) {
                            uriBuilder.queryParam("system_id", systemId).queryParam("column_id", columnId);
                        }
                        return uriBuilder.build();
                    })
                    .headers(authHeaders(authorizationHeader, companyId, userId, systemId))
                    .accept(MediaType.APPLICATION_JSON)
                    .retrieve()
                    .body(CubeFormInstancesResponse.class);
            if (body == null) {
                return new CubeFormInstancesResponse();
            }
            if (body.getItems() == null) {
                body.setItems(List.of());
            }
            if (body.getPagination() == null) {
                body.setPagination(new CubeFormInstancesResponse.Pagination());
            }
            return body;
        } catch (RestClientResponseException ex) {
            log.warn("CUBE instances 上游失败 definitionId={} page={} status={} body={}",
                    definitionId, safePage, ex.getStatusCode().value(), truncate(ex.getResponseBodyAsString()));
            int status = ex.getStatusCode().value();
            if (status == 403) {
                throw new ApiException(
                        HttpStatus.FORBIDDEN,
                        "NO_DATA_READ_PERMISSION",
                        "当前账号无权读取该表单数据");
            }
            throw mapUpstream(ex, "业务数据");
        } catch (ApiException ex) {
            throw ex;
        } catch (RuntimeException ex) {
            log.warn("CUBE instances 调用异常 definitionId={}", definitionId, ex);
            throw new ApiException(
                    HttpStatus.BAD_GATEWAY,
                    "CUBE_UPSTREAM_ERROR",
                    "调用津点云业务数据失败：" + ex.getMessage());
        }
    }

    public FormInstanceBatch listFormInstancesAll(
            String authorizationHeader,
            Long companyId,
            Long userId,
            long definitionId,
            Long systemId,
            Long columnId,
            int maxPages) {
        int pages = Math.max(maxPages, 1);
        List<CubeFormInstanceDto> all = new ArrayList<>();
        int lastPage = 1;
        long upstreamTotal = 0;
        for (int page = 1; page <= pages && page <= lastPage; page++) {
            CubeFormInstancesResponse response = listFormInstances(
                    authorizationHeader, companyId, userId, definitionId, systemId, columnId, page, 100);
            if (response.getPagination() != null) {
                upstreamTotal = Math.max(response.getPagination().getTotal(), 0);
                lastPage = Math.max(response.getPagination().getLastPage(), 1);
            }
            if (response.getItems() != null && !response.getItems().isEmpty()) {
                all.addAll(response.getItems());
            } else {
                break;
            }
        }
        boolean complete = lastPage <= pages;
        return new FormInstanceBatch(all, upstreamTotal, complete);
    }

    /**
     * 单条业务数据详情：GET /api/v1/forms/instances/detail。
     * <p>200 表示存在；404 抛 {@code CUBE_RECORD_NOT_FOUND}；401/403/5xx 走临时失败码。</p>
     */
    public CubeFormInstanceDto getFormInstanceDetail(
            String authorizationHeader,
            Long companyId,
            Long userId,
            long definitionId,
            long systemId,
            long columnId,
            String mongoInstanceId) {
        if (!properties.getCube().isEnabled()) {
            throw new ApiException(
                    HttpStatus.SERVICE_UNAVAILABLE,
                    "CUBE_NOT_CONFIGURED",
                    "CUBE 未启用，无法校验业务数据");
        }
        ensureReady(authorizationHeader, companyId, userId, true, false, "业务数据");
        if (!StringUtils.hasText(mongoInstanceId)) {
            throw new ApiException(HttpStatus.NOT_FOUND, "CUBE_RECORD_NOT_FOUND", "业务数据不存在");
        }
        String recordId = mongoInstanceId.trim();
        try {
            CubeFormInstanceDto body = buildClient().get()
                    .uri(uriBuilder -> uriBuilder
                            .path("/api/v1/forms/instances/detail")
                            .queryParam("definition_id", definitionId)
                            .queryParam("mongo_instance_id", recordId)
                            .queryParam("system_id", systemId)
                            .queryParam("column_id", columnId)
                            .build())
                    .headers(authHeaders(authorizationHeader, companyId, userId, systemId))
                    .accept(MediaType.APPLICATION_JSON)
                    .retrieve()
                    .body(CubeFormInstanceDto.class);
            if (body == null) {
                throw new ApiException(HttpStatus.NOT_FOUND, "CUBE_RECORD_NOT_FOUND", "业务数据不存在");
            }
            return body;
        } catch (RestClientResponseException ex) {
            int status = ex.getStatusCode().value();
            log.warn("CUBE instance detail 上游失败 definitionId={} recordId={} status={} body={}",
                    definitionId, recordId, status, truncate(ex.getResponseBodyAsString()));
            if (status == 404) {
                throw new ApiException(HttpStatus.NOT_FOUND, "CUBE_RECORD_NOT_FOUND", "业务数据不存在");
            }
            if (status == 403) {
                throw new ApiException(
                        HttpStatus.FORBIDDEN,
                        "NO_DATA_READ_PERMISSION",
                        "当前账号无权读取该表单数据");
            }
            throw mapUpstream(ex, "业务数据");
        } catch (ApiException ex) {
            throw ex;
        } catch (RuntimeException ex) {
            log.warn("CUBE instance detail 调用异常 definitionId={} recordId={}", definitionId, recordId, ex);
            throw new ApiException(
                    HttpStatus.BAD_GATEWAY,
                    "CUBE_UPSTREAM_ERROR",
                    "调用津点云业务数据详情失败：" + ex.getMessage());
        }
    }

    /**
     * 表单结构原文：GET /api/v1/forms/designer/definitions。
     * 保留完整 JSON，供字段码按展示配置筛选，不在这里改写字段。
     */
    public String getFormDefinitionRaw(
            String authorizationHeader,
            Long companyId,
            Long userId,
            long systemId,
            long columnId) {
        ensureReady(authorizationHeader, companyId, userId, true, false, "表单结构");
        try {
            String body = buildClient().get()
                    .uri(uriBuilder -> uriBuilder
                            .path("/api/v1/forms/designer/definitions")
                            .queryParam("system_id", systemId)
                            .queryParam("column_id", columnId)
                            .build())
                    .headers(authHeaders(authorizationHeader, companyId, userId, systemId))
                    .accept(MediaType.APPLICATION_JSON)
                    .retrieve()
                    .body(String.class);
            if (!StringUtils.hasText(body)) {
                throw new ApiException(HttpStatus.BAD_GATEWAY, "FORM_SCHEMA_MISSING", "津点云未返回表单结构");
            }
            return body;
        } catch (RestClientResponseException ex) {
            log.warn("CUBE definitions 上游失败 systemId={} columnId={} status={} body={}",
                    systemId, columnId, ex.getStatusCode().value(), truncate(ex.getResponseBodyAsString()));
            if (ex.getStatusCode().value() == 404) {
                throw new ApiException(HttpStatus.NOT_FOUND, "FORM_SCHEMA_MISSING", "关联表单结构不存在");
            }
            if (ex.getStatusCode().value() == 403) {
                throw new ApiException(HttpStatus.FORBIDDEN, "NO_DATA_READ_PERMISSION", "当前账号无权查看该表单");
            }
            throw mapUpstream(ex, "表单结构");
        } catch (ApiException ex) {
            throw ex;
        } catch (RuntimeException ex) {
            log.warn("CUBE definitions 调用异常 systemId={} columnId={}", systemId, columnId, ex);
            throw new ApiException(HttpStatus.BAD_GATEWAY, "CUBE_UPSTREAM_ERROR", "调用津点云表单结构失败：" + ex.getMessage());
        }
    }

    /** 记录详情原文，保留 subform_values 以及图片、附件等嵌套值。 */
    public String getFormInstanceDetailRaw(
            String authorizationHeader,
            Long companyId,
            Long userId,
            long definitionId,
            long systemId,
            long columnId,
            String mongoInstanceId) {
        ensureReady(authorizationHeader, companyId, userId, true, false, "业务数据");
        if (!StringUtils.hasText(mongoInstanceId)) {
            throw new ApiException(HttpStatus.NOT_FOUND, "CUBE_RECORD_NOT_FOUND", "业务数据不存在");
        }
        String recordId = mongoInstanceId.trim();
        try {
            String body = buildClient().get()
                    .uri(uriBuilder -> uriBuilder
                            .path("/api/v1/forms/instances/detail")
                            .queryParam("definition_id", definitionId)
                            .queryParam("mongo_instance_id", recordId)
                            .queryParam("system_id", systemId)
                            .queryParam("column_id", columnId)
                            .build())
                    .headers(authHeaders(authorizationHeader, companyId, userId, systemId))
                    .accept(MediaType.APPLICATION_JSON)
                    .retrieve()
                    .body(String.class);
            if (!StringUtils.hasText(body)) {
                throw new ApiException(HttpStatus.NOT_FOUND, "CUBE_RECORD_NOT_FOUND", "业务数据不存在");
            }
            return body;
        } catch (RestClientResponseException ex) {
            int status = ex.getStatusCode().value();
            log.warn("CUBE instance detail raw 上游失败 definitionId={} recordId={} status={} body={}",
                    definitionId, recordId, status, truncate(ex.getResponseBodyAsString()));
            if (status == 404) {
                throw new ApiException(HttpStatus.NOT_FOUND, "CUBE_RECORD_NOT_FOUND", "业务数据已删除");
            }
            if (status == 403) {
                throw new ApiException(HttpStatus.FORBIDDEN, "NO_DATA_READ_PERMISSION", "当前账号无权查看该业务数据");
            }
            throw mapUpstream(ex, "业务数据");
        } catch (ApiException ex) {
            throw ex;
        } catch (RuntimeException ex) {
            log.warn("CUBE instance detail raw 调用异常 definitionId={} recordId={}", definitionId, recordId, ex);
            throw new ApiException(HttpStatus.BAD_GATEWAY, "CUBE_UPSTREAM_ERROR", "调用津点云业务数据详情失败：" + ex.getMessage());
        }
    }

    public record FormInstanceBatch(List<CubeFormInstanceDto> items, long upstreamTotal, boolean complete) {
        public FormInstanceBatch {
            items = items == null ? List.of() : List.copyOf(items);
        }
    }

    /**
     * 设计器 data-sources（含 definition_id）；须与 visible-tree 交集后才可作为可选表单。
     */
    public List<CubeFormDataSourceDto> listFormsBySystem(
            String authorizationHeader, Long companyId, Long userId, long systemId) {
        if (!properties.getCube().isEnabled()) {
            return List.of();
        }
        ensureReady(authorizationHeader, companyId, userId, true, false, "表单列表");
        try {
            CubeFormDataSourcesResponse body = buildClient().get()
                    .uri(uriBuilder -> uriBuilder
                            .path("/api/v1/forms/designer/data-sources")
                            .queryParam("system_id", systemId)
                            .queryParam("category", "form")
                            .build())
                    .headers(authHeaders(authorizationHeader, companyId, userId, systemId))
                    .accept(MediaType.APPLICATION_JSON)
                    .retrieve()
                    .body(CubeFormDataSourcesResponse.class);
            if (body == null || body.getItems() == null || body.getItems().isEmpty()) {
                return List.of();
            }
            return body.getItems();
        } catch (RestClientResponseException ex) {
            log.warn("CUBE data-sources 上游失败 systemId={} status={} body={}",
                    systemId, ex.getStatusCode().value(), truncate(ex.getResponseBodyAsString()));
            throw mapUpstream(ex, "表单列表");
        } catch (ApiException ex) {
            throw ex;
        } catch (RuntimeException ex) {
            log.warn("CUBE data-sources 调用异常 systemId={}", systemId, ex);
            throw new ApiException(
                    HttpStatus.BAD_GATEWAY,
                    "CUBE_UPSTREAM_ERROR",
                    "调用津点云表单列表失败：" + ex.getMessage());
        }
    }

    private void ensureReady(
            String authorizationHeader,
            Long companyId,
            Long userId,
            boolean requireCompanyId,
            boolean requireUserId,
            String resourceLabel) {
        QrStudioProperties.Cube cube = properties.getCube();
        if (!StringUtils.hasText(cube.getBaseUrl())) {
            throw new ApiException(
                    HttpStatus.SERVICE_UNAVAILABLE,
                    "CUBE_NOT_CONFIGURED",
                    "CUBE 网关地址未配置");
        }
        if (!StringUtils.hasText(authorizationHeader)) {
            throw new ApiException(
                    HttpStatus.UNAUTHORIZED,
                    "MISSING_HOST_TOKEN",
                    "缺少登录 Token，无法查询 CUBE " + resourceLabel);
        }
        if (requireCompanyId && (companyId == null || companyId <= 0)) {
            throw new ApiException(
                    HttpStatus.BAD_REQUEST,
                    "MISSING_COMPANY_ID",
                    "缺少企业上下文，请在请求头携带 " + TenantContextFilter.COMPANY_ID_HEADER);
        }
        if (requireUserId && (userId == null || userId <= 0)) {
            throw new ApiException(
                    HttpStatus.BAD_REQUEST,
                    "MISSING_USER_ID",
                    "缺少用户上下文，请在请求头携带 " + TenantContextFilter.USER_ID_HEADER);
        }
    }

    private static Consumer<HttpHeaders> authHeaders(String authorizationHeader, Long companyId, Long userId) {
        return headers -> {
            headers.set(HttpHeaders.AUTHORIZATION, authorizationHeader);
            if (companyId != null && companyId > 0) {
                headers.set(TenantContextFilter.COMPANY_ID_HEADER, String.valueOf(companyId));
            }
            if (userId != null && userId > 0) {
                headers.set(TenantContextFilter.USER_ID_HEADER, String.valueOf(userId));
            }
        };
    }

    private static Consumer<HttpHeaders> authHeaders(
            String authorizationHeader, Long companyId, Long userId, Long systemId) {
        return headers -> {
            headers.set(HttpHeaders.AUTHORIZATION, authorizationHeader);
            if (companyId != null && companyId > 0) {
                headers.set(TenantContextFilter.COMPANY_ID_HEADER, String.valueOf(companyId));
            }
            if (userId != null && userId > 0) {
                headers.set(TenantContextFilter.USER_ID_HEADER, String.valueOf(userId));
            }
            if (systemId != null && systemId > 0) {
                // 津点云 forms-service 按系统隔离：必须通过请求头定位应用数据表
                headers.set("X-System-Id", String.valueOf(systemId));
            }
        };
    }

    private RestClient buildClient() {
        QrStudioProperties.Cube cube = properties.getCube();
        SimpleClientHttpRequestFactory factory = new SimpleClientHttpRequestFactory();
        factory.setConnectTimeout(Math.max(cube.getConnectTimeoutMs(), 500));
        factory.setReadTimeout(Math.max(cube.getReadTimeoutMs(), 500));
        String baseUrl = cube.getBaseUrl().trim();
        String normalized = baseUrl.endsWith("/") ? baseUrl.substring(0, baseUrl.length() - 1) : baseUrl;
        return restClientBuilder
                .clone()
                .baseUrl(normalized)
                .requestFactory(factory)
                .build();
    }

    private static ApiException mapUpstream(RestClientResponseException ex, String resourceLabel) {
        int status = ex.getStatusCode().value();
        if (status == 401 || status == 403) {
            return new ApiException(
                    HttpStatus.UNAUTHORIZED,
                    "CUBE_UNAUTHORIZED",
                    "津点云登录已失效或无权限，请重新登录后重试");
        }
        if (status == 404) {
            return new ApiException(
                    HttpStatus.BAD_GATEWAY,
                    "CUBE_NOT_FOUND",
                    switch (resourceLabel) {
                        case "字段列表" -> "该表单暂无字段定义，请换一张已配置字段的表单重试";
                        case "业务数据" -> "未找到该表单的业务数据，请确认表单已有数据后重试";
                        case "表单列表" -> "未找到该系统的表单，请更换系统后重试";
                        case "系统列表" -> "未找到可用系统，请稍后重试";
                        case "数据权限" -> "未找到该表单的数据权限配置";
                        default -> "未找到津点云" + resourceLabel + "，请稍后重试";
                    });
        }
        if (status == 422) {
            if ("字段列表".equals(resourceLabel)) {
                return new ApiException(
                        HttpStatus.BAD_REQUEST,
                        "CUBE_BAD_REQUEST",
                        "该表单暂无可用字段，请换一张已配置字段的表单");
            }
            return new ApiException(
                    HttpStatus.BAD_REQUEST,
                    "CUBE_BAD_REQUEST",
                    "津点云" + resourceLabel + "参数无效，请检查后重试");
        }
        if (status == 503 || status == 501) {
            return new ApiException(
                    HttpStatus.BAD_GATEWAY,
                    "CUBE_UNAVAILABLE",
                    "津点云系统服务暂不可用，请稍后重试");
        }
        return new ApiException(
                HttpStatus.BAD_GATEWAY,
                "CUBE_UPSTREAM_ERROR",
                "获取津点云" + resourceLabel + "失败，请稍后重试");
    }

    private static String truncate(String value) {
        if (!StringUtils.hasText(value)) {
            return "";
        }
        String text = value.trim();
        return text.length() <= 300 ? text : text.substring(0, 300);
    }
}
