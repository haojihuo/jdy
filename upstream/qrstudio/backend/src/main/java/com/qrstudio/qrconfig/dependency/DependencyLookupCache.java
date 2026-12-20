package com.qrstudio.qrconfig.dependency;

import com.qrstudio.integration.cube.dto.CubeDisplayFieldDto;
import com.qrstudio.integration.cube.dto.CubeFormDataSourceDto;
import com.qrstudio.integration.cube.dto.CubeSystemAppDto;
import java.util.HashMap;
import java.util.List;
import java.util.Map;
import java.util.function.Supplier;

/**
 * 批量依赖校验时的远程查询缓存，避免同一系统/表单/字段列表被重复请求。
 */
public class DependencyLookupCache {

    private List<CubeSystemAppDto> systems;
    private List<CubeSystemAppDto> accessibleSystems;
    private final Map<Long, List<CubeFormDataSourceDto>> formsBySystem = new HashMap<>();
    private final Map<Long, java.util.Set<Long>> visibleFormIdsBySystem = new HashMap<>();
    private final Map<String, List<CubeDisplayFieldDto>> fieldsByForm = new HashMap<>();

    public List<CubeSystemAppDto> systems(Supplier<List<CubeSystemAppDto>> loader) {
        if (systems == null) {
            systems = loader.get();
        }
        return systems;
    }

    public List<CubeSystemAppDto> accessibleSystems(Supplier<List<CubeSystemAppDto>> loader) {
        if (accessibleSystems == null) {
            accessibleSystems = loader.get();
        }
        return accessibleSystems;
    }

    public List<CubeFormDataSourceDto> forms(long systemId, Supplier<List<CubeFormDataSourceDto>> loader) {
        return formsBySystem.computeIfAbsent(systemId, ignored -> loader.get());
    }

    public java.util.Set<Long> visibleFormIds(long systemId, Supplier<java.util.Set<Long>> loader) {
        return visibleFormIdsBySystem.computeIfAbsent(systemId, ignored -> loader.get());
    }

    public List<CubeDisplayFieldDto> fields(
            long systemId,
            long formId,
            Supplier<List<CubeDisplayFieldDto>> loader) {
        String key = systemId + ":" + formId;
        return fieldsByForm.computeIfAbsent(key, ignored -> loader.get());
    }
}
