<?php

/*
 * jdy2 审计修复（C 包）：网关上表单 / 审批守卫的开关（overlay 新增文件，框架自动加载为 config('jdy2_forms.*')）。
 * 放成配置文件而不是在 Provider 里读 env()：网关 config:cache 之后 env() 在运行期取不到 .env 的值，
 * 写在 Provider 里的开关会永远停在缺省值上（关不掉）。写在这里，缓存时就把 .env 的值固化进去了
 * （改了 .env 要重新 config:cache 或 optimize:clear）。
 */
return [
    // Z-018：表单实例接口的数据权限按「定义真正所属的栏目」算（App\Http\Middleware\Jdy2FormsInstanceScope）。
    // 缺省 on；只有明确写 off 才关掉（回到修复前「不带栏目就不设限」的行为），只用于排障。写错的值按 on 处理。
    'scope_guard' => strtolower(trim((string) env('JDY2_FORMS_SCOPE_GUARD', 'on'))) !== 'off',

    // FD8 E02 F-02 / E03 P0-1：运行态（填表、看列表、审批详情、打印、选择数据）按栏目发布授权或审批参与人只读表单定义，
    // 不再要求搭建权限（App\Http\Middleware\Jdy2RuntimeDefinitionRead）。缺省 on；写 off 回到修复前（只有搭建者能读）。
    'runtime_definition_read' => strtolower(trim((string) env('JDY2_FORMS_RUNTIME_DEF_READ', 'on'))) !== 'off',
];
