<?php

namespace App\Market\Services;

use App\Market\Ports\PortContext;
use App\Market\Ports\PortFactory;
use Jdy2\TenantKit\Archive\Jdpkg;
use ZipArchive;

/**
 * 实例数据导出（data_export；卸载 export_keep_30d / export_then_delete 也先跑它）：
 * 一个 zip = 每张表单一个 CSV（UTF-8 BOM，表头用字段名）+ config.jdpkg（客户现状的镜像配置包）+ manifest.json。
 * 平台没有 xlsx 库，用 CSV（Excel 能直接打开）——偏离见交接单。文件放 MARKET_EXPORT_DIR，0600，保留 MARKET_EXPORT_KEEP_DAYS 天。
 */
class DataExporter
{
    public function __construct(private readonly PortFactory $ports, private readonly Lifecycle $life) {}

    /** @return array{path: string, file_name: string, rows: int, forms: int, size: int, expires_at: string} */
    public function export(object $inst, PortContext $pc, int $taskId, ?callable $progress = null): array
    {
        $dir = (string) config('installer_market.export_dir');
        if (! is_dir($dir)) {
            mkdir($dir, 0700, true);
        }
        $path = $dir.'/inst'.$inst->id.'-t'.$taskId.'.zip';
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException('导出文件建不出来');
        }
        $cols = $this->life->formColumns($inst);
        $sys = (int) $inst->system_id;
        $logical = $sys > 0 ? $this->life->reader((int) $inst->company_id)->read([$sys]) : null;
        $forms = $this->ports->forms($pc);
        $rows = 0;
        $i = 0;
        foreach ($cols as $biz => $col) {
            $i++;
            $f = $logical?->get('form:'.$col);
            if ($f === null) {
                continue;
            }
            $labels = [];
            foreach ((array) ($f['data']['fieldSchema'] ?? []) as $fd) {
                if (isset($fd['id'])) {
                    $labels[(string) $fd['id']] = (string) ($fd['label'] ?? $fd['code'] ?? $fd['id']);
                }
            }
            $fh = fopen('php://temp', 'w+');
            fwrite($fh, "\xEF\xBB\xBF");
            fputcsv($fh, array_merge(['数据 id'], array_values($labels)));
            $cursor = null;
            do {
                $page = $forms->page($sys, (int) $col, $cursor, 500);
                foreach ((array) ($page['items'] ?? []) as $it) {
                    $vals = (array) ($it['values'] ?? $it['root_values'] ?? []);
                    $line = [(string) ($it['id'] ?? '')];
                    foreach (array_keys($labels) as $fid) {
                        $v = $vals[$fid] ?? '';
                        $line[] = is_scalar($v) || $v === null ? (string) $v : json_encode($v, JSON_UNESCAPED_UNICODE);
                    }
                    fputcsv($fh, $line);
                    $rows++;
                }
                $cursor = isset($page['next']) && $page['next'] !== '' ? (string) $page['next'] : null;
            } while ($cursor !== null);
            rewind($fh);
            $zip->addFromString('data/'.preg_replace('/[^\p{L}\p{N}_-]+/u', '_', (string) ($f['name'] ?? $biz)).'-'.$col.'.csv', (string) stream_get_contents($fh));
            fclose($fh);
            if ($progress !== null) {
                $progress($i, count($cols));
            }
        }
        if ($sys > 0) {
            try {
                $zip->addFromString('config.jdpkg', Jdpkg::write($this->life->mirror($inst, $this->life->installedPackage($inst), $pc)));
            } catch (\Throwable $e) {
                $zip->addFromString('config-error.txt', '配置快照没导出来：'.$e->getMessage());
            }
        }
        $zip->addFromString('manifest.json', json_encode(['installation_id' => (string) $inst->id, 'product_code' => $inst->product_code, 'version' => $inst->version,
            'rows' => $rows, 'forms' => count($cols), 'exported_at' => now()->toIso8601String()], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        $zip->close();
        @chmod($path, 0600);

        return ['path' => $path, 'file_name' => ($inst->product_code ?: 'app').'-'.$inst->id.'-data.zip', 'rows' => $rows, 'forms' => count($cols),
            'size' => (int) filesize($path), 'expires_at' => now()->addDays((int) config('installer_market.export_keep_days'))->toIso8601String()];
    }

    /** 数据量（MANAGED 无理由退款「业务数据 ≤ 20 行」判断用）：逐表数到 limit 为止 */
    public function count(object $inst, PortContext $pc, int $limit = 1000): array
    {
        $forms = $this->ports->forms($pc);
        $out = [];
        $total = 0;
        foreach ($this->life->formColumns($inst) as $biz => $col) {
            $n = 0;
            $cursor = null;
            do {
                $page = $forms->page((int) $inst->system_id, (int) $col, $cursor, 500);
                $n += count((array) ($page['items'] ?? []));
                $cursor = isset($page['next']) && $page['next'] !== '' ? (string) $page['next'] : null;
            } while ($cursor !== null && $n < $limit);
            $out[] = ['object_key' => (string) $biz, 'column_id' => (int) $col, 'rows' => $n, 'capped' => $cursor !== null];
            $total += $n;
        }

        return ['total_rows' => $total, 'capped' => $total >= $limit, 'forms' => $out];
    }
}
