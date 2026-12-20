<?php
/**
 * 本机表单数据接口联调（正式 field_* 结构）：先清空租户表单数据，再写入并打印各接口 JSON。
 *
 * 用法：
 *   php scripts/forms-tenant-purge.php 1
 *   php scripts/forms-api-smoke-test.php
 *
 * 环境变量：FORMS_BASE（默认 http://127.0.0.1:9112）、COMPANY_ID（默认 1）
 */
declare(strict_types=1);

$formsBase = rtrim(getenv('FORMS_BASE') ?: 'http://127.0.0.1:9112', '/');
$companyId = (int) (getenv('COMPANY_ID') ?: '1');
$userId = (int) (getenv('USER_ID') ?: '5');

/** 与设计器 / Apifox 文档一致的子表容器 id */
const SUBFORM_FIELD_ID = 'field_1777453000000_subform';

function httpJson(string $method, string $url, ?array $body = null, array $headers = []): array
{
    $ch = curl_init($url);
    $h = array_merge(['Accept: application/json'], $headers);
    if ($body !== null) {
        $h[] = 'Content-Type: application/json; charset=utf-8';
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_UNESCAPED_UNICODE));
    }
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => $h,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 60,
    ]);
    $raw = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if ($raw === false) {
        return ['_http_status' => 0, '_error' => $err];
    }
    $decoded = json_decode($raw, true);
    if (! is_array($decoded)) {
        return ['_http_status' => $code, '_raw' => $raw];
    }
    $decoded['_http_status'] = $code;

    return $decoded;
}

function section(string $title, array $payload): void
{
    echo "\n======== {$title} ========\n";
    unset($payload['_http_status']);
    echo json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";
}

function stripStatus(array $payload): array
{
    $s = $payload['_http_status'] ?? 0;
    unset($payload['_http_status']);

    return [$s, $payload];
}

$commonHeaders = [
    "X-Company-Id: {$companyId}",
    "X-User-Id: {$userId}",
];

echo "Forms base: {$formsBase}\nCompany: {$companyId}\n";
echo "Data shape: root_values keys = field code (field_1); subform outer key = subform id (".SUBFORM_FIELD_ID."); row keys = field_10/11/12\n\n";

// —— 与 Apifox / 设计器约定一致的 fieldSchema ——
$schema = [
    'formSchema' => [
        'title' => '正式联调测试表单',
        'labelWidth' => 100,
    ],
    'fieldSchema' => [
        [
            'id' => 'field_1',
            'parentId' => null,
            'order' => 1,
            'code' => 'field_1',
            'type' => 'input_text',
            'label' => '主表文本',
        ],
        [
            'id' => SUBFORM_FIELD_ID,
            'parentId' => null,
            'order' => 2,
            'code' => 'field_9',
            'type' => 'subform',
            'label' => '明细子表',
        ],
        [
            'id' => 'field_10',
            'parentId' => SUBFORM_FIELD_ID,
            'order' => 10,
            'code' => 'field_10',
            'type' => 'input_text',
            'label' => '子表文本',
        ],
        [
            'id' => 'field_11',
            'parentId' => SUBFORM_FIELD_ID,
            'order' => 11,
            'code' => 'field_11',
            'type' => 'number',
            'label' => '子表数量',
        ],
        [
            'id' => 'field_12',
            'parentId' => SUBFORM_FIELD_ID,
            'order' => 12,
            'code' => 'field_12',
            'type' => 'date',
            'label' => '子表日期',
        ],
    ],
];

$defStore = httpJson(
    'POST',
    "{$formsBase}/api/v1/forms/designer/definitions",
    [
        'system_id' => 1,
        'column_id' => 1,
        'form_key' => 'formal_smoke_test',
        'schema' => $schema,
    ],
    $commonHeaders
);
[$stDef, $defBody] = stripStatus($defStore);
section("POST /forms/designer/definitions（HTTP {$stDef}）", $defBody);

if ($stDef !== 201) {
    fwrite(STDERR, "定义保存失败。请确认 forms-service 已启动（FORMS_BASE={$formsBase}）且租户库 company_{$companyId} 可用。\n");
    exit(1);
}

$definitionId = (int) ($defBody['id'] ?? 0);

$defShow = httpJson(
    'GET',
    "{$formsBase}/api/v1/forms/designer/definitions?definition_id={$definitionId}",
    null,
    $commonHeaders
);
[$stShow, $showBody] = stripStatus($defShow);
section("GET /forms/designer/definitions（HTTP {$stShow}）", $showBody);

$instancePayload = [
    'definition_id' => $definitionId,
    'submit_mode' => 'submit',
    'root_values' => [
        'field_1' => '主表文本',
    ],
    'subform_values' => [
        SUBFORM_FIELD_ID => [
            [
                'field_10' => '子表第1行-文本',
                'field_11' => 99,
                'field_12' => '2026-04-01',
            ],
            [
                'field_10' => '子表第2行-文本',
                'field_11' => 88,
                'field_12' => '2026-04-02',
            ],
        ],
    ],
];

echo "\n======== POST /forms/instances 请求体 ========\n";
echo json_encode($instancePayload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";

$instanceStore = httpJson(
    'POST',
    "{$formsBase}/api/v1/forms/instances",
    $instancePayload,
    $commonHeaders
);
[$stInst, $instBody] = stripStatus($instanceStore);
section("POST /forms/instances 响应（HTTP {$stInst}）", $instBody);

if ($stInst !== 201) {
    fwrite(STDERR, "实例提交失败。\n");
    exit(1);
}

$mongoInstanceId = (string) ($instBody['mongo_instance_id'] ?? $instBody['instance_id'] ?? '');

$list = httpJson(
    'GET',
    "{$formsBase}/api/v1/forms/instances?definition_id={$definitionId}&page=1&per_page=20",
    null,
    $commonHeaders
);
[$stList, $listBody] = stripStatus($list);
section("GET /forms/instances 列表（HTTP {$stList}）", $listBody);

$detail = httpJson(
    'GET',
    "{$formsBase}/api/v1/forms/instances/detail?definition_id={$definitionId}&mongo_instance_id={$mongoInstanceId}",
    null,
    $commonHeaders
);
[$stDetail, $detailBody] = stripStatus($detail);
section("GET /forms/instances/detail 详情（HTTP {$stDetail}）", $detailBody);

$lines = httpJson(
    'GET',
    "{$formsBase}/api/v1/forms/instances/subform-lines?definition_id={$definitionId}&mongo_instance_id={$mongoInstanceId}&subform_field_id=".SUBFORM_FIELD_ID.'&page=1&per_page=20',
    null,
    $commonHeaders
);
[$stLines, $linesBody] = stripStatus($lines);
section('GET /forms/instances/subform-lines 子表分页（HTTP '.$stLines.'）', $linesBody);

echo "\n联调完成。\n";
echo "  definition_id={$definitionId}\n";
echo "  mongo_instance_id={$mongoInstanceId}\n";
echo "  subform_field_id=".SUBFORM_FIELD_ID."\n";
echo "\nMongo 核对：php services/forms-service/tools/check_mongo_instance.php company_{$companyId} {$mongoInstanceId}\n";
