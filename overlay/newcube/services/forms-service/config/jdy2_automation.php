<?php

/*
 * jdy2 overlay 新增文件：「自动化」总开关（表单服务这一侧）。
 *   JDY2_AUTOMATION_ENABLED    默认 false。关着时提交路径和没有这个功能时一样：不多一次查询、不多一次写库。
 *   JDY2_AUTOMATION_COMPANIES  只对这几家企业开（企业号，逗号分隔）；留空 = 全部企业。总开关关着时不看它。
 * docgen-service 那一侧有同名含义的一对（DOCGEN_AUTOMATION_*），两边都开才会真的触发。
 */
return [
    'enabled' => filter_var(env('JDY2_AUTOMATION_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
    'companies' => array_values(array_filter(array_map('intval', explode(',', (string) env('JDY2_AUTOMATION_COMPANIES', ''))))),
    // 提交记录留多少天（docgen 每隔几秒来取，正常几秒内就取走；留久一点是给它停机补取用的）
    'keep_days' => 30,
];
