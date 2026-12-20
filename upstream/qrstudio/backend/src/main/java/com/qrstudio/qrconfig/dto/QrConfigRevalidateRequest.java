package com.qrstudio.qrconfig.dto;

import java.util.ArrayList;
import java.util.List;

/**
 * 列表页批量依赖复检请求：当前页配置 ID 列表。
 */
public class QrConfigRevalidateRequest {

    private List<String> ids = new ArrayList<>();

    public List<String> getIds() {
        return ids;
    }

    public void setIds(List<String> ids) {
        this.ids = ids == null ? new ArrayList<>() : ids;
    }
}
