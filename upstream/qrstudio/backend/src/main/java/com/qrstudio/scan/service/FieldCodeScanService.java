package com.qrstudio.scan.service;

import com.baomidou.mybatisplus.core.conditions.query.LambdaQueryWrapper;
import com.fasterxml.jackson.databind.JsonNode;
import com.fasterxml.jackson.databind.ObjectMapper;
import com.fasterxml.jackson.databind.node.ObjectNode;
import com.qrstudio.common.ApiException;
import com.qrstudio.integration.cube.client.CubeAuthClient;
import com.qrstudio.integration.cube.client.CubeSystemAppClient;
import com.qrstudio.integration.cube.dto.CubeAuthMeDto;
import com.qrstudio.qrcode.ShortCodeRouteRepository;
import com.qrstudio.qrcode.ShortCodeRouteRepository.ShortCodeRoute;
import com.qrstudio.qrconfig.entity.QrConfigDisplayField;
import com.qrstudio.qrconfig.mapper.QrConfigDisplayFieldMapper;
import com.qrstudio.scan.service.FieldCodeSchemaFilter.DisplayChoice;
import com.qrstudio.scan.service.FieldCodeSchemaFilter.Projected;
import com.qrstudio.scan.service.ScanResolveService.UsableScan;
import java.util.ArrayList;
import java.util.LinkedHashMap;
import java.util.List;
import java.util.Map;
import org.springframework.http.HttpStatus;
import org.springframework.stereotype.Service;
import org.springframework.util.StringUtils;

/**
 * 字段码扫码后的详情：用扫码人自己的登录凭证向津点云取表单和记录，再按展示配置筛选。
 * 不使用二维码管理权限，也不换管理员身份。
 */
@Service
public class FieldCodeScanService {

    private final ShortCodeRouteRepository shortCodeRouteRepository;
    private final ScanResolveService scanResolveService;
    private final CubeAuthClient cubeAuthClient;
    private final CubeSystemAppClient cubeSystemAppClient;
    private final QrConfigDisplayFieldMapper displayFieldMapper;
    private final ObjectMapper objectMapper;

    public FieldCodeScanService(
            ShortCodeRouteRepository shortCodeRouteRepository,
            ScanResolveService scanResolveService,
            CubeAuthClient cubeAuthClient,
            CubeSystemAppClient cubeSystemAppClient,
            QrConfigDisplayFieldMapper displayFieldMapper,
            ObjectMapper objectMapper) {
        this.shortCodeRouteRepository = shortCodeRouteRepository;
        this.scanResolveService = scanResolveService;
        this.cubeAuthClient = cubeAuthClient;
        this.cubeSystemAppClient = cubeSystemAppClient;
        this.displayFieldMapper = displayFieldMapper;
        this.objectMapper = objectMapper;
    }

    public Map<String, Object> view(String shortCode, String authorizationHeader) {
        if (!StringUtils.hasText(authorizationHeader)) {
            throw new ApiException(HttpStatus.UNAUTHORIZED, "MISSING_HOST_TOKEN", "缺少登录凭证，无法查看字段码");
        }
        String authorization = authorizationHeader.trim();
        CubeAuthMeDto me = cubeAuthClient.fetchMe(authorization);
        long userCompanyId = me.getCompanyId() == null ? 0L : me.getCompanyId();
        long userId = me.getUserId() == null ? 0L : me.getUserId();
        if (userCompanyId <= 0 || userId <= 0) {
            throw new ApiException(HttpStatus.UNAUTHORIZED, "CUBE_UNAUTHORIZED", "登录身份无效，请重新登录后重试");
        }

        ShortCodeRoute route = shortCodeRouteRepository.find(normalize(shortCode));
        if (route == null) {
            throw new ApiException(HttpStatus.NOT_FOUND, "QR_NOT_FOUND", "该二维码不存在或已失效");
        }
        if (route.companyId() != userCompanyId) {
            throw new ApiException(HttpStatus.FORBIDDEN, "COMPANY_MISMATCH", "当前账号无权查看该企业的二维码");
        }

        UsableScan usable = scanResolveService.requireUsableScan(route.shortCode());
        if (usable.config() == null || !"field".equalsIgnoreCase(usable.config().getGenerationMode())) {
            throw new ApiException(HttpStatus.CONFLICT, "NOT_FIELD_CODE", "该二维码不是字段码");
        }
        long systemId = parseRequiredId(usable.config().getSourceSystemId(), "缺少系统，无法展示");
        long columnId = parseRequiredId(usable.config().getSourceFormId(), "缺少表单，无法展示");
        String recordId = usable.code().getSourceRecordId() == null ? "" : usable.code().getSourceRecordId().trim();
        if (!StringUtils.hasText(recordId)) {
            throw new ApiException(HttpStatus.CONFLICT, "RECORD_NOT_BOUND", "字段码未绑定业务数据");
        }

        List<QrConfigDisplayField> rows = displayFieldMapper.selectList(new LambdaQueryWrapper<QrConfigDisplayField>()
                .eq(QrConfigDisplayField::getConfigId, usable.config().getId())
                .orderByAsc(QrConfigDisplayField::getSortOrder)
                .orderByAsc(QrConfigDisplayField::getId));
        List<DisplayChoice> choices = new ArrayList<>();
        int index = 0;
        for (QrConfigDisplayField row : rows) {
            if (row == null || !StringUtils.hasText(row.getSourceFieldId())) {
                throw new ApiException(HttpStatus.CONFLICT, "DISPLAY_FIELD_MISSING", "展示字段缺少来源字段，无法展示");
            }
            int order = row.getSortOrder() == null ? index : row.getSortOrder();
            choices.add(new DisplayChoice(
                    row.getSourceFieldId(),
                    row.getItemType(),
                    row.getDisplayLabel(),
                    row.getSourceFieldName(),
                    order));
            index++;
        }

        String definitionRaw = cubeSystemAppClient.getFormDefinitionRaw(
                authorization, userCompanyId, userId, systemId, columnId);
        ObjectNode definition = parseObject(definitionRaw, "津点云表单结构无效");
        long definitionId = findDefinitionId(definition);
        String instanceRaw = cubeSystemAppClient.getFormInstanceDetailRaw(
                authorization, userCompanyId, userId, definitionId, systemId, columnId, recordId);
        JsonNode instance = parseNode(instanceRaw, "津点云业务数据无效");
        Projected projected = FieldCodeSchemaFilter.project(definition.deepCopy(), instance, choices);

        Map<String, Object> body = new LinkedHashMap<>();
        body.put("qrType", "field");
        body.put("shortCode", usable.code().getShortCode());
        body.put("companyId", usable.companyId());
        body.put("systemId", usable.config().getSourceSystemId());
        body.put("columnId", usable.config().getSourceFormId());
        body.put("recordId", recordId);
        body.put("definition", objectMapper.convertValue(projected.definition(), Map.class));
        body.put("record", objectMapper.convertValue(projected.record(), Map.class));
        return body;
    }

    private ObjectNode parseObject(String raw, String message) {
        JsonNode node = parseNode(raw, message);
        if (!(node instanceof ObjectNode objectNode)) {
            throw new ApiException(HttpStatus.BAD_GATEWAY, "FORM_SCHEMA_INVALID", message);
        }
        return objectNode;
    }

    private JsonNode parseNode(String raw, String message) {
        try {
            return objectMapper.readTree(raw);
        } catch (Exception ex) {
            throw new ApiException(HttpStatus.BAD_GATEWAY, "CUBE_UPSTREAM_ERROR", message);
        }
    }

    private static long findDefinitionId(JsonNode payload) {
        Long found = firstLong(
                payload.path("definition").path("id"),
                payload.path("definition").path("definition_id"),
                payload.path("definition_id"),
                payload.path("id"),
                payload.path("data").path("definition").path("id"),
                payload.path("schema").path("definitionId"));
        if (found == null || found <= 0) {
            throw new ApiException(HttpStatus.BAD_GATEWAY, "FORM_SCHEMA_INVALID", "津点云表单结构缺少定义编号");
        }
        return found;
    }

    private static Long firstLong(JsonNode... nodes) {
        for (JsonNode node : nodes) {
            if (node == null || node.isMissingNode() || node.isNull()) {
                continue;
            }
            if (node.isNumber()) {
                return node.longValue();
            }
            if (node.isTextual() && StringUtils.hasText(node.asText())) {
                try {
                    return Long.parseLong(node.asText().trim());
                } catch (NumberFormatException ignored) {
                    // 继续找下一个位置
                }
            }
        }
        return null;
    }

    private static long parseRequiredId(String raw, String message) {
        if (!StringUtils.hasText(raw)) {
            throw new ApiException(HttpStatus.CONFLICT, "ENTRY_TARGET_MISSING", message);
        }
        try {
            long value = Long.parseLong(raw.trim());
            if (value <= 0) {
                throw new NumberFormatException("non-positive");
            }
            return value;
        } catch (NumberFormatException ex) {
            throw new ApiException(HttpStatus.CONFLICT, "ENTRY_TARGET_MISSING", message);
        }
    }

    private static String normalize(String shortCode) {
        return shortCode == null ? "" : shortCode.trim();
    }
}
