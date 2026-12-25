<?php
/**
 * 把老表单里「手填的到期日」改成自动计算（product/52 方案 C4）。通用工具，不认行业。
 *
 * 顺序固定：先把老记录的到期日搬到「手填优先」那一项，再把到期日改成公式，所以每条记录的到期日都不变。
 * 默认只预演；--apply 才动数据；可以重复跑；--rollback=备份文件 退回。
 *
 *   sudo -u nginx php 44-date-upgrade.php --forms=<forms-service 目录> --company=24 --system=34 --column=722 \
 *     --result=review_due_date --start=valid_from:有效期起始日 --months=valid_months:有效期（月）:72 \
 *     --manual=cert_printed_expire_date:证上写的到期日 [--label=到期日] [--backup-dir=目录] [--apply]
 *
 * --start 的编码如果表里已有就直接用，没有就新加（老记录留空，靠手填优先那一项）。
 * 发布时固定了表单版本的栏目，改完要在页面上重新发布一次。
 */
$o = getopt('', ['forms:', 'company:', 'system:', 'column:', 'result:', 'start:', 'months:', 'manual:', 'label:', 'backup-dir:', 'user:', 'rollback:', 'apply']);
$fail = static function (string $m): never { fwrite(STDERR, $m."\n"); exit(1); };
is_file(($o['forms'] ?? '').'/vendor/autoload.php') || $fail('--forms 要写 forms-service 的目录');
require $o['forms'].'/vendor/autoload.php';
(require $o['forms'].'/bootstrap/app.php')->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$back = isset($o['rollback']) ? json_decode((string) file_get_contents($o['rollback']), true, 512, JSON_THROW_ON_ERROR) : null;
[$company, $system, $column] = array_map(static fn (string $k): int => (int) ($back[$k] ?? $o[$k] ?? 0), ['company', 'system', 'column']);
min($company, $system, $column) > 0 || $fail('--company、--system、--column 都要写');

$defs = app(App\Domain\Forms\FormDesignerDefinitionService::class);
$conn = app(App\Services\Tenant\TenantConnectionManager::class);
$mongo = new MongoDB\Driver\Manager($conn->buildMongoDsn());
$ns = $conn->tenantMysqlDatabaseName($company).'.'.app(App\Services\Tenant\AppObjectNames::class)->mongoFormInstances($system);
$scope = ['system_id' => $system, 'column_id' => $column];
$read = static fn (): array => $defs->getRawSchema($company, $defs->resolveLatestDefinitionId($company, $system, $column) ?? 0, null, $system)['schema'];
$write = static function (array $updates) use ($mongo, $ns): int {
    $n = 0;
    foreach (array_chunk($updates, 500) as $part) {
        $bulk = new MongoDB\Driver\BulkWrite;
        foreach ($part as [$filter, $set]) {
            $bulk->update($filter, $set);
        }
        $n += $mongo->executeBulkWrite($ns, $bulk)->getModifiedCount();
    }

    return $n;
};
$user = (int) ($o['user'] ?? 1);

if ($back !== null) {
    // 先退表单，再清搬过去的值；搬完以后被人改过的不动
    $defs->store($company, $user, $system, $column, $back['schema']);
    $n = $write(array_map(static fn (string $id, mixed $v): array => [
        ['_id' => new MongoDB\BSON\ObjectId($id), 'root_values.'.$back['manual'] => $v],
        ['$unset' => ['root_values.'.$back['manual'] => '']],
    ], array_keys($back['moved']), $back['moved']));
    echo '已退回：表单恢复到改之前，清掉搬过去的值 '.$n.'/'.count($back['moved'])." 条\n";
    exit;
}

$result = (string) ($o['result'] ?? '');
[$startCode, $startLabel] = explode(':', ($o['start'] ?? '').':');
[$monthsCode, $monthsLabel, $monthsDefault] = explode(':', ($o['months'] ?? '').'::');
[$manualCode, $manualLabel] = explode(':', ($o['manual'] ?? '').':');
foreach ([$result, $startCode, $monthsCode, $manualCode] as $code) {
    preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $code) || $fail('--result、--start、--months、--manual 的编码只能用字母、数字、下划线');
}

$schema = $read();
$fields = $schema['fieldSchema'];
$at = null;
$byCode = [];
foreach ($fields as $i => $f) {
    if (empty($f['parentId'])) {
        $byCode[$f['code']] = $f;
        $at = $f['code'] === $result ? $i : $at;
    }
}
$at !== null || $fail("表里没有编码为 $result 的字段");
$fields[$at]['type'] === 'date_time' || $fail("$result 不是日期字段");
$already = ($fields[$at]['specialSettings']['defaultMode'] ?? '') === 'formula';

$max = 0;
foreach ($fields as $f) {
    $max = max($max, preg_match('/(\d+)$/', (string) $f['id'], $m) ? (int) $m[1] : 0);
}
$new = [];
$label = [];
foreach ([[$startCode, $startLabel, 'date_time', ''], [$monthsCode, $monthsLabel, 'number', $monthsDefault], [$manualCode, $manualLabel, 'date_time', '']] as [$code, $text, $type, $default]) {
    if (isset($byCode[$code])) {
        $byCode[$code]['type'] === $type || $fail("$code 已经有了，但类型不对");
        $label[$code] = $byCode[$code]['label'];

        continue;
    }
    $text !== '' || $fail("$code 表里没有，要新加就写上名称");
    // 照到期日那一项的版式新加
    $new[] = ['id' => 'fld_'.(++$max), 'code' => $code, 'label' => $text, 'type' => $type, 'typeLabel' => $type === 'number' ? '数字' : $fields[$at]['typeLabel'] ?? '日期时间',
        'required' => false, 'readonly' => false,
        'specialSettings' => $type === 'number'
            ? ['placeholder' => '请输入数字', 'precision' => 0, 'numberFormat' => 'number', 'defaultMode' => 'custom', 'defaultValue' => $default, 'defaultLinkage' => null, 'defaultFormulaText' => '']
            : ['defaultMode' => 'custom', 'defaultValue' => '', 'defaultFormulaText' => ''] + $fields[$at]['specialSettings']] + $fields[$at];
    $label[$code] = $text;
}
$labels = array_count_values(array_map(static fn (array $f): string => $f['label'], array_filter(array_merge($fields, $new), static fn (array $f): bool => empty($f['parentId']))));
foreach ($label as $text) {
    $labels[$text] === 1 || $fail("「{$text}」有重名，公式分不清，先改名");
}

$moved = [];
$kept = $blank = 0;
foreach ($mongo->executeQuery($ns, new MongoDB\Driver\Query($scope, ['projection' => ["root_values.$result" => 1, "root_values.$manualCode" => 1]])) as $doc) {
    $v = (array) ($doc->root_values ?? []);
    $old = $v[$result] ?? null;
    if (! is_scalar($old) || trim((string) $old) === '') {
        $blank++;
    } elseif (trim((string) ($v[$manualCode] ?? '')) !== '') {
        $kept++;
    } else {
        $moved[(string) $doc->_id] = $old;
    }
}

$formula = "IF(ISEMPTY([{$label[$manualCode]}]),EDATE([{$label[$startCode]}],[{$label[$monthsCode]}]),[{$label[$manualCode]}])";
echo '新加字段：', $new === [] ? '无' : implode('、', array_column($new, 'label')), "\n到期日公式：$formula\n",
    '要搬到期日的记录 ', count($moved), " 条；手填优先项已有值 $kept 条；本来就没有到期日 $blank 条\n";
if ($already) {
    exit("这一项已经是公式了，不再改。\n");
}
if (! isset($o['apply'])) {
    exit("以上是预演，没有改动。加 --apply 才执行。\n");
}

$dir = $o['backup-dir'] ?? $fail('--apply 要写 --backup-dir');
$file = rtrim($dir, '/')."/date-upgrade-$company-$system-$column-".date('YmdHis').'.json';
umask(0077);
file_put_contents($file, json_encode(['company' => $company, 'system' => $system, 'column' => $column, 'manual' => $manualCode, 'schema' => $schema, 'moved' => $moved], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)) !== false || $fail('备份写不进去，没有改动');
echo "备份：$file\n";

$n = $write(array_map(static fn (string $id, mixed $v): array => [
    ['_id' => new MongoDB\BSON\ObjectId($id), "root_values.$result" => $v],
    ['$set' => ["root_values.$manualCode" => $v]],
], array_keys($moved), $moved));
$n === count($moved) || $fail("只搬了 $n/".count($moved).' 条，表单没有改；重跑一次即可，或用备份退回');

$fields[$at] = ['readonly' => true, 'required' => false, 'label' => ($o['label'] ?? '') ?: $fields[$at]['label'],
    'specialSettings' => ['defaultMode' => 'formula', 'defaultFormulaText' => $formula] + $fields[$at]['specialSettings']] + $fields[$at];
array_splice($fields, $at, 0, $new);
foreach ($fields as $i => &$f) {
    $f['order'] = $i + 1;
}
unset($f);
$defs->store($company, $user, $system, $column, ['fieldSchema' => $fields] + $schema);
echo "已搬 $n 条，表单已改成自动计算。\n";
