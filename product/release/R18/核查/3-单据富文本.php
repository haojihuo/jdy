<?php
/** 【只读】表单单据和表单定义里含 iframe、svg、weixin:// 的文档数。只发 listCollections 和 find；只输出企业库名、类别、数量。 */
require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use MongoDB\Driver\{Command, Manager, Query};
$m = new Manager($app->make(App\Services\Tenant\TenantConnectionManager::class)->buildMongoDsn(), ['serverSelectionTimeoutMS' => 5000]);
$prefix = (string) config('tenant.db_prefix', 'company_');
$sum = [0, 0, 0, 0];
echo "## 单据和表单定义（企业库 类别 iframe svg weixin:// 扫描文档数），只列不为 0 的\n";
foreach ($m->executeCommand('admin', new Command(['listDatabases' => 1, 'nameOnly' => true]))->toArray()[0]->databases as $d) {
    if (! str_starts_with($d->name, $prefix)) {
        continue;
    }
    $by = [];
    foreach ($m->executeCommand($d->name, new Command(['listCollections' => 1, 'nameOnly' => true])) as $c) {
        if (! preg_match('/(form_instances|form_instance_lines|form_schemas|form_designer_schemas)$/', $c->name, $k)) {
            continue;
        }
        $by[$k[1]] ??= [0, 0, 0, 0];
        foreach ($m->executeQuery($d->name.'.'.$c->name, new Query([], ['batchSize' => 200])) as $doc) {
            $s = strtolower((string) json_encode($doc, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
            foreach (['<iframe', '<svg', 'weixin://'] as $i => $w) {
                $by[$k[1]][$i] += str_contains($s, $w) ? 1 : 0;
            }
            $by[$k[1]][3]++;
        }
    }
    foreach ($by as $k => $n) {
        foreach ($n as $i => $v) {
            $sum[$i] += $v;
        }
        if ($n[0] + $n[1] + $n[2] > 0) {
            echo "  {$d->name}\t$k\t".implode("\t", $n)."\n";
        }
    }
}
echo '  合计'."\t\t".implode("\t", $sum)."\n";
echo "  说明：查的是整份文档，普通文本框里手打的也会算进来，所以只会多算、不会漏\n";
