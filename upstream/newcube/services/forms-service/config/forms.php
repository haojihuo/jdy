<?php

return [
    /**
     * 单实例详情接口最多加载的子表行总数（Mongo form_instance_lines）。
     * 超出则返回 422，客户端应改用 GET .../subform-lines 分页。
     */
    'instance_detail_max_lines' => (int) env('FORMS_INSTANCE_DETAIL_MAX_LINES', 10000),
];
