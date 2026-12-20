package com.qrstudio.integration.cube.controller;

import com.qrstudio.common.PageResult;
import com.qrstudio.integration.cube.service.CubeSystemService;
import jakarta.servlet.http.HttpServletRequest;
import java.util.Map;
import org.springframework.web.bind.annotation.GetMapping;
import org.springframework.web.bind.annotation.PathVariable;
import org.springframework.web.bind.annotation.PostMapping;
import org.springframework.web.bind.annotation.RequestBody;
import org.springframework.web.bind.annotation.RequestMapping;
import org.springframework.web.bind.annotation.RequestParam;
import org.springframework.web.bind.annotation.RestController;

/**
 * CUBE 数据访问接口：系统 / 表单 / 字段 / 业务数据。
 */
@RestController
@RequestMapping("/api/v1/cube")
public class CubeController {

    private final CubeSystemService cubeSystemService;

    public CubeController(CubeSystemService cubeSystemService) {
        this.cubeSystemService = cubeSystemService;
    }

    @GetMapping("/systems")
    public PageResult<Map<String, Object>> systems(
            HttpServletRequest request,
            @RequestParam(required = false) String keyword) {
        return cubeSystemService.listSystems(request, keyword);
    }

    @GetMapping("/systems/{systemId}/forms")
    public PageResult<Map<String, Object>> forms(
            HttpServletRequest request,
            @PathVariable String systemId) {
        return cubeSystemService.listForms(request, systemId);
    }

    /** formId 为 column_id；systemId 必填。definitionId 可选，流程表单优先传。 */
    @GetMapping("/forms/{formId}/fields")
    public PageResult<Map<String, Object>> fields(
            HttpServletRequest request,
            @PathVariable String formId,
            @RequestParam String systemId,
            @RequestParam(required = false) String definitionId) {
        return cubeSystemService.listFields(request, formId, systemId, definitionId);
    }

    /**
     * formId 为 column_id。body 建议传 systemId，或直接传 definitionId。
     * 可选 keyword / searchField / page / pageSize；searchField 为空时按整条记录匹配。
     */
    @PostMapping("/forms/{formId}/records/query")
    public PageResult<Map<String, Object>> records(
            HttpServletRequest request,
            @PathVariable String formId,
            @RequestBody(required = false) Map<String, Object> body) {
        return cubeSystemService.listRecords(request, formId, body);
    }
}
