<?php

namespace Jdy2\TenantKit\Adapters;

use Jdy2\TenantKit\Adapters\Ports\QrCodePort;

/**
 * 二维码配置（qrstudio，二批，E3 方案 B）。source_system_id / source_form_id 换引用，source_field_id（字段）不动；
 * purpose=view_single（查看单条）的配置整条跳过（报 QR_VIEW_SINGLE_SKIPPED）；其余类型绑定的具体业务记录（target_record）导出时去掉并提示；jump_url 外链由 ContentScanner 检查。
 * 打印模板引用二维码配置（qrConfigId）时，那张打印模板推迟到二维码装好之后补装（Localizer → PostInstaller）。
 */
final class QrCode implements Adapter
{
    private const DROP = ['id', 'company_id', 'version', 'client_request_id', 'status', 'abnormal_reason', 'created_by', 'updated_by', 'created_at', 'updated_at', 'deleted_at', 'expires_at', 'target_record', 'target_records', 'scan_count', 'code_count'];

    public function __construct(private readonly QrCodePort $port) {}

    public function type(): string
    {
        return 'qrcode';
    }

    public function phase(): string
    {
        return 'post';
    }

    public function batch(): int
    {
        return 2;
    }

    public function prepare(ExportContext $ctx): void
    {
        if (! in_array($ctx->kind(), ['system', 'template.form'], true)) {
            return;
        }
        foreach ($ctx->systemIds as $sys) {
            foreach ($this->port->listConfigs($sys) as $c) {
                $id = (int) ($c['id'] ?? 0);
                if ($id <= 0 || ! $ctx->hasColumn((int) ($c['source_form_id'] ?? 0))) {
                    continue;
                }
                // 「查看单条」绑的是源企业的具体记录，跨企业没有意义（qrstudio raw-create 会 422）：不随包走
                if (($c['purpose'] ?? '') === 'view_single') {
                    $ctx->scope->report->warn('QR_VIEW_SINGLE_SKIPPED', '二维码「'.($c['name'] ?? $id).'」是「查看单条」类型，绑定的是具体记录，不随包走', 'qr:'.$id);

                    continue;
                }
                $ctx->scope->keys->assign('qr:'.$id, 'qr', (string) ($c['name'] ?? $c['purpose'] ?? 'qr'.$id));
                $ctx->raw['qrcode'][$id] = $c;
            }
        }
    }

    public function export(ExportContext $ctx): void
    {
        foreach ($ctx->raw['qrcode'] ?? [] as $id => $c) {
            $biz = (string) $ctx->scope->keys->known('qr:'.$id);
            if (! empty($c['target_record']) || ! empty($c['target_records'])) {
                $ctx->scope->report->warn('QR_TARGET_RECORD_DROPPED', '二维码「'.($c['name'] ?? $id).'」绑定的具体记录不随包走，安装后需重新绑定', $biz);
            }
            $data = array_diff_key($c, array_flip(self::DROP));
            $data['enabled'] = ($c['status'] ?? 'enabled') === 'enabled';
            $col = (string) $ctx->scope->keys->known('col:'.(int) $c['source_form_id']);
            $ctx->package->put($biz, 'qrcode', (string) ($c['name'] ?? $biz), $col, $ctx->refs->toPortable($data, $ctx->scope, $biz, true));
        }
    }

    public function install(InstallContext $ctx): void
    {
        foreach ($ctx->package->ofType('qrcode') as $biz => $o) {
            try {
                $d = $ctx->decode($o['data'], $biz);
                $enabled = (bool) ($d['enabled'] ?? true);
                unset($d['enabled']);
                $id = $this->port->createConfig($d);
                $ctx->installed[$biz] = 'qr:'.$id;
                $ctx->record(['adapter' => $this->type(), 'op' => 'qr_created', 'id' => $id, 'name' => (string) $o['name']], '新建二维码配置「'.$o['name'].'」');
                if (! $enabled) {
                    $this->port->setEnabled($id, false);
                }
            } catch (\Throwable $e) {
                $ctx->fail('qrcodes', $biz, $e);
            }
        }
    }

    public function undo(array $entry): ?string
    {
        if (($entry['op'] ?? '') === 'qr_created') {
            $this->port->deleteConfig((int) $entry['id']);

            return '删除二维码配置「'.($entry['name'] ?? $entry['id']).'」';
        }

        return null;
    }
}
