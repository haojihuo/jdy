<?php

namespace Jdy2\TenantKit\Adapters;

use Jdy2\TenantKit\Adapters\Ports\DocgenPort;

/**
 * 单据转换规则（docgen-service，M3 §3.5）。来源 / 目标的 system·column·definition 换引用；
 * config.mappings 全是字段 code，不动；actor.mode=member 的成员走角色（04 §1.3）。只导出来源和目标都在包里的规则。
 */
final class Docgen implements Adapter
{
    private const DROP = ['id', 'company_id', 'version', 'status', 'created_by', 'updated_by', 'created_at', 'updated_at', 'deleted_at', 'trigger_count', 'last_triggered_at'];

    public function __construct(private readonly DocgenPort $port) {}

    public function type(): string
    {
        return 'docgen';
    }

    public function phase(): string
    {
        return 'post';
    }

    public function batch(): int
    {
        return 1;
    }

    public function prepare(ExportContext $ctx): void
    {
        if (! in_array($ctx->kind(), ['system', 'template.form'], true)) {
            return;
        }
        foreach ($ctx->systemIds as $sys) {
            foreach ($this->port->listRules($sys) as $r) {
                $id = (int) ($r['id'] ?? 0);
                if ($id <= 0 || isset($ctx->raw['docgen'][$id]) || ! $ctx->hasColumn((int) ($r['source_column_id'] ?? 0)) || ! $ctx->hasColumn((int) ($r['target_column_id'] ?? 0))) {
                    continue;
                }
                $ctx->scope->keys->assign('dg:'.$id, 'dg', (string) ($r['name'] ?? 'rule'.$id));
                $ctx->raw['docgen'][$id] = $r;
            }
        }
    }

    public function export(ExportContext $ctx): void
    {
        foreach ($ctx->raw['docgen'] ?? [] as $id => $r) {
            $biz = (string) $ctx->scope->keys->known('dg:'.$id);
            $data = array_diff_key($r, array_flip(self::DROP));
            $data['enabled'] = in_array((string) ($r['status'] ?? ''), ['enabled', 'active', '1'], true) || ($r['enabled'] ?? false) === true;
            $ctx->package->put($biz, 'docgen', (string) ($r['name'] ?? $biz), 'sys', $ctx->refs->toPortable($data, $ctx->scope, $biz, true));
        }
    }

    public function install(InstallContext $ctx): void
    {
        foreach ($ctx->package->ofType('docgen') as $biz => $o) {
            try {
                $d = $ctx->decode($o['data'], $biz);
                $enabled = (bool) ($d['enabled'] ?? false);
                unset($d['enabled']);
                $id = $this->port->createRule($d);
                $ctx->installed[$biz] = 'dg:'.$id;
                $ctx->record(['adapter' => $this->type(), 'op' => 'rule_created', 'id' => $id, 'name' => (string) $o['name']], '新建单据转换规则「'.$o['name'].'」');
                if ($enabled) {
                    $this->port->setEnabled($id, true);
                }
            } catch (\Throwable $e) {
                $ctx->fail('docgen', $biz, $e);
            }
        }
    }

    public function undo(array $entry): ?string
    {
        if (($entry['op'] ?? '') === 'rule_created') {
            $this->port->deleteRule((int) $entry['id']);

            return '删除单据转换规则「'.($entry['name'] ?? $entry['id']).'」';
        }

        return null;
    }
}
