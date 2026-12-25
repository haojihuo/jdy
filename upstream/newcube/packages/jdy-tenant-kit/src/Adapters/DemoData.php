<?php

namespace Jdy2\TenantKit\Adapters;

use Jdy2\TenantKit\Adapters\Ports\AssetPort;
use Jdy2\TenantKit\Adapters\Ports\DemoDataPort;
use Jdy2\TenantKit\Portable\LocalizeException;
use Jdy2\TenantKit\Portable\Portabilizer;

/**
 * 示例数据（二批，M3 §3.5）：导出向导勾选的表单（options.demo_forms = ['col:12']），每张最多 500 条，附件合计 ≤ 50MB。
 * 只允许平台或伙伴自己合成的数据（不得来自客户）—— 人审确认，kit 用 PiiScanner 再扫一遍。
 *
 * 成员 / 部门字段的值跨企业没有意义：导出时清空（报 warning）；图片 / 附件按 sha256 收进 assets/，安装时上传到目标企业 oss 再回填。
 * 安装放在最后（phase=final）：表单发布、审批启用之后再录，录入走 forms 实例接口（提交模式由 options.demo_submit_mode 定，默认草稿，
 * 不触发审批与消息）。
 */
final class DemoData implements Adapter
{
    public const MAX_RECORDS = 500;

    public const MAX_BYTES = 50 * 1024 * 1024;

    private const MEMBER_TYPES = ['member', 'member_picker', 'members', 'member_multi', 'member_multi_picker', 'department', 'department_picker'];

    private const FILE_TYPES = ['image', 'file', 'attachment', 'upload_image', 'upload_file', 'signature'];

    public function __construct(private readonly DemoDataPort $port, private readonly ?AssetPort $assets = null) {}

    public function type(): string
    {
        return 'demo';
    }

    public function phase(): string
    {
        return 'final';
    }

    public function batch(): int
    {
        return 2;
    }

    public function prepare(ExportContext $ctx): void
    {
        foreach ((array) ($ctx->options['demo_forms'] ?? []) as $colKey) {
            $col = (int) preg_replace('/\D+/', '', (string) $colKey);
            $form = $ctx->logical->get('form:'.$col);
            if ($form === null || ! $ctx->hasColumn($col)) {
                continue;
            }
            $sys = (int) substr((string) $form['system'], 4);
            $ctx->raw['demo'][$col] = ['sys' => $sys, 'rows' => $this->port->listInstances($sys, $col, self::MAX_RECORDS), 'fields' => (array) ($form['data']['fieldSchema'] ?? [])];
        }
    }

    public function export(ExportContext $ctx): void
    {
        $bytes = 0;
        foreach ($ctx->raw['demo'] ?? [] as $col => $x) {
            $colBiz = (string) $ctx->scope->keys->known('col:'.$col);
            $biz = 'demo:'.substr($colBiz, 4);
            $types = [];
            $subTypes = [];
            foreach ($x['fields'] as $f) {
                if (! is_array($f)) {
                    continue;
                }
                if (($f['parentId'] ?? null) !== null) {
                    $subTypes[(string) $f['code']] = (string) $f['type'];
                } else {
                    $types[(string) ($f['code'] ?? '')] = (string) ($f['type'] ?? '');
                }
            }
            $records = [];
            foreach (array_slice($x['rows'], 0, self::MAX_RECORDS) as $row) {
                $records[] = [
                    'root' => $this->clean((array) ($row['root_values'] ?? []), $types, $ctx, $biz, $bytes),
                    'sub' => array_map(fn ($lines) => array_map(fn ($l) => $this->clean((array) $l, $subTypes, $ctx, $biz, $bytes), (array) $lines), (array) ($row['subform_values'] ?? [])),
                ];
            }
            if ($bytes > self::MAX_BYTES) {
                $ctx->scope->report->error('DEMO_TOO_LARGE', '示例数据附件合计超过 50MB', $biz);
            }
            $ctx->package->put($biz, 'demo', '示例数据', $colBiz, ['form' => ['$ref' => 'form:'.substr($colBiz, 4)], 'records' => $records]);
        }
    }

    private function clean(array $values, array $types, ExportContext $ctx, string $biz, int &$bytes): array
    {
        foreach ($values as $code => $v) {
            $t = $types[(string) $code] ?? '';
            if (in_array($t, self::MEMBER_TYPES, true) && $v !== null && $v !== '' && $v !== []) {
                $ctx->scope->report->warn('DEMO_MEMBER_CLEARED', '示例数据里的成员 / 部门值跨企业没有意义，已清空（字段 '.$code.'）', $biz);
                $values[$code] = null;
            } elseif (in_array($t, self::FILE_TYPES, true) && is_array($v)) {
                $files = [];
                foreach ($v as $file) {
                    $fid = (int) (is_array($file) ? ($file['id'] ?? 0) : 0);
                    $got = $fid > 0 ? $this->assets?->fetch($fid) : null;
                    if ($got === null) {
                        $ctx->scope->report->warn('DEMO_FILE_DROPPED', '示例数据附件 #'.$fid.' 取不到，已去掉', $biz);

                        continue;
                    }
                    $bytes += strlen((string) $got['bytes']);
                    $sha = Portabilizer::addAsset($ctx->package, (string) $got['bytes'], (string) ($got['mime'] ?? 'application/octet-stream'), (string) ($file['name'] ?? $got['name'] ?? ''));
                    $files[] = ['$file' => $sha, 'name' => (string) ($file['name'] ?? ''), 'type' => (string) ($file['type'] ?? $got['mime'] ?? ''), 'size' => strlen((string) $got['bytes'])];
                }
                $values[$code] = $files;
            }
        }
        ksort($values, SORT_STRING);

        return $values;
    }

    public function install(InstallContext $ctx): void
    {
        foreach ($ctx->package->ofType('demo') as $biz => $o) {
            try {
                $colBiz = (string) $o['parent'];
                $col = (int) $ctx->idOf($colBiz);
                $def = (int) $ctx->idOf('form:'.substr($colBiz, 4));
                foreach ((array) $o['data']['records'] as $i => $r) {
                    $root = $this->files((array) $r['root'], $ctx);
                    $sub = array_map(fn ($lines) => array_map(fn ($l) => $this->files((array) $l, $ctx), (array) $lines), (array) ($r['sub'] ?? []));
                    $mongo = $this->port->createInstance($ctx->systemId, $col, $def, $root, $sub);
                    $ctx->record(['adapter' => $this->type(), 'op' => 'demo_created', 'sys' => $ctx->systemId, 'col' => $col, 'mongo' => $mongo], '录入示例数据 #'.($i + 1));
                }
            } catch (\Throwable $e) {
                $ctx->fail('demo', $biz, $e);
            }
        }
    }

    private function files(array $values, InstallContext $ctx): array
    {
        foreach ($values as $k => $v) {
            if (is_array($v) && $v !== [] && array_is_list($v) && is_array($v[0]) && isset($v[0]['$file'])) {
                $out = [];
                foreach ($v as $f) {
                    $a = $ctx->scope->assets[(string) $f['$file']] ?? null;
                    if ($a === null) {
                        throw new LocalizeException('示例数据附件 '.$f['$file'].' 没有上传', 'asset:'.$f['$file']);
                    }
                    $out[] = ['id' => (int) $a['id'], 'url' => (string) ($a['url'] ?? ''), 'name' => (string) $f['name'], 'type' => (string) $f['type'], 'size' => (int) $f['size']];
                }
                $values[$k] = $out;
            }
        }

        return $values;
    }

    public function undo(array $entry): ?string
    {
        if (($entry['op'] ?? '') === 'demo_created') {
            $this->port->deleteInstance((int) $entry['sys'], (int) $entry['col'], (string) $entry['mongo']);

            return '删除示例数据 '.$entry['mongo'];
        }

        return null;
    }
}
