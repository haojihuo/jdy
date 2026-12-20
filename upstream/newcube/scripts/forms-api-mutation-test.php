<?php
/**
 * 表单实例 / 子表 增删改联调。
 * 先运行 forms-api-smoke-test.php，再：
 *   $env:DEFINITION_ID='3'; $env:MONGO_INSTANCE_ID='...'; php scripts/forms-api-mutation-test.php
 */
declare(strict_types=1);

$formsBase = rtrim(getenv('FORMS_BASE') ?: 'http://127.0.0.1:9112', '/');
$companyId = (int) (getenv('COMPANY_ID') ?: '1');
$userId = (int) (getenv('USER_ID') ?: '5');
$definitionId = (int) (getenv('DEFINITION_ID') ?: '0');
$mongoInstanceId = getenv('MONGO_INSTANCE_ID') ?: '';
$subformFieldId = getenv('SUBFORM_FIELD_ID') ?: 'field_1777453000000_subform';

if ($definitionId <= 0 || strlen($mongoInstanceId) !== 24) {
    fwrite(STDERR, "Set DEFINITION_ID and MONGO_INSTANCE_ID (24 hex) from smoke test output.\n");
    exit(2);
}

function req(string $method, string $url, ?array $body, array $headers): array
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
    curl_close($ch);
    $decoded = json_decode((string) $raw, true);

    return ['status' => $code, 'body' => is_array($decoded) ? $decoded : ['raw' => $raw]];
}

$hdr = ["X-Company-Id: {$companyId}", "X-User-Id: {$userId}"];

echo "Mutation test definition_id={$definitionId} instance={$mongoInstanceId}\n\n";

$patch = req('PATCH', "{$formsBase}/api/v1/forms/instances", [
    'definition_id' => $definitionId,
    'mongo_instance_id' => $mongoInstanceId,
    'root_values' => ['field_1' => '主表文本-已修改'],
], $hdr);
echo "PATCH instance HTTP {$patch['status']}\n";
echo json_encode($patch['body'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)."\n\n";
if ($patch['status'] !== 200) {
    exit(1);
}

$addLine = req('POST', "{$formsBase}/api/v1/forms/instances/subform-lines", [
    'definition_id' => $definitionId,
    'mongo_instance_id' => $mongoInstanceId,
    'subform_field_id' => $subformFieldId,
    'values' => ['field_10' => '子表第3行-新增', 'field_11' => 77, 'field_12' => '2026-04-03'],
], $hdr);
echo "POST subform line HTTP {$addLine['status']}\n";
echo json_encode($addLine['body'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)."\n\n";
if ($addLine['status'] !== 201) {
    exit(1);
}
$newLineId = (string) ($addLine['body']['mongo_line_id'] ?? '');

$patchLine = req('PATCH', "{$formsBase}/api/v1/forms/instances/subform-lines", [
    'definition_id' => $definitionId,
    'mongo_instance_id' => $mongoInstanceId,
    'mongo_line_id' => $newLineId,
    'values' => ['field_10' => '子表第3行-已改', 'field_11' => 77, 'field_12' => '2026-04-03'],
], $hdr);
echo "PATCH subform line HTTP {$patchLine['status']}\n";
echo json_encode($patchLine['body'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)."\n\n";
if ($patchLine['status'] !== 200) {
    exit(1);
}

$delLine = req('DELETE', "{$formsBase}/api/v1/forms/instances/subform-lines?".http_build_query([
    'definition_id' => $definitionId,
    'mongo_instance_id' => $mongoInstanceId,
    'mongo_line_id' => $newLineId,
]), null, $hdr);
echo "DELETE subform line HTTP {$delLine['status']}\n";
echo json_encode($delLine['body'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)."\n\n";
if ($delLine['status'] !== 200) {
    exit(1);
}

$delInst = req('DELETE', "{$formsBase}/api/v1/forms/instances?".http_build_query([
    'definition_id' => $definitionId,
    'mongo_instance_id' => $mongoInstanceId,
]), null, $hdr);
echo "DELETE instance HTTP {$delInst['status']}\n";
echo json_encode($delInst['body'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)."\n\n";

$list = req('GET', "{$formsBase}/api/v1/forms/instances?definition_id={$definitionId}", null, $hdr);
$total = (int) ($list['body']['pagination']['total'] ?? -1);
echo "List total after delete (expect 0): {$total}\n";

exit($delInst['status'] === 200 && $total === 0 ? 0 : 1);
