package com.qrstudio.qrconfig.dto;

import jakarta.validation.constraints.NotBlank;
import jakarta.validation.constraints.NotEmpty;
import java.util.ArrayList;
import java.util.List;

/** 单条数据二维码的批量预览请求。 */
public class QrConfigBatchPreviewRequest {

    @NotEmpty(message = "请选择需要预览的业务数据")
    private List<@NotBlank(message = "业务数据ID不能为空") String> recordIds = new ArrayList<>();

    public List<String> getRecordIds() {
        return recordIds;
    }

    public void setRecordIds(List<String> recordIds) {
        this.recordIds = recordIds == null ? new ArrayList<>() : recordIds;
    }
}
