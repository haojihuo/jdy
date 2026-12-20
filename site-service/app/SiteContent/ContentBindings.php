<?php

namespace App\SiteContent;

use App\Site\Support\SiteException;
use App\SiteAdmin\Support\AdminJson;
use Illuminate\Support\Facades\DB;

/**
 * 企业的 5 类内容各绑定到哪张表单（site_content_bindings；一家一类一行）。
 *   source = provisioned（开通时一键创建）/ selected（企业选了已有表单，兜底方案）。
 * 只记「哪张表单」与建议的字段映射，**不改站点配置**：区块的 source、lead_form 由企业在编辑器里绑定（S3 拿这里的建议值预填）。
 */
final class ContentBindings
{
    /** @return array{kinds: list<array<string, mixed>>, provision: array<string, mixed>} */
    public function state(int $companyId): array
    {
        $rows = DB::table('site_content_bindings')->where('company_id', $companyId)->get()->keyBy('kind');
        $kinds = [];
        foreach (ContentKinds::all() as $key => $k) {
            $b = $rows->get($key);
            $kinds[] = [
                'kind' => $key,
                'title' => $k['title'],
                'section' => $k['section'],
                'bound' => $b === null ? null : [
                    'system_id' => (int) $b->system_id,
                    'column_id' => (int) $b->column_id,
                    'definition_id' => $b->definition_id !== null ? (int) $b->definition_id : null,
                    'name' => $b->name,
                    'source' => (string) $b->source,
                    'field_map' => json_decode((string) ($b->field_map ?? 'null'), true) ?: (object) [],
                    'filter' => $b->source === 'provisioned' ? $k['filter'] : [],
                    'sort' => $b->source === 'provisioned' ? $k['sort'] : null,
                    'updated_at' => AdminJson::iso($b->updated_at),
                ],
            ];
        }
        $p = DB::table('site_content_provisions')->where('company_id', $companyId)->first();

        return [
            'kinds' => $kinds,
            'provision' => $p === null ? ['status' => 'none', 'app_id' => null, 'error' => null, 'attempts' => 0, 'updated_at' => null] : [
                'status' => (string) $p->status,
                'app_id' => $p->app_id !== null ? (int) $p->app_id : null,
                'error' => $p->error,
                'attempts' => (int) $p->attempts,
                'updated_at' => AdminJson::iso($p->updated_at),
            ],
        ];
    }

    public function record(int $companyId, string $kind, int $systemId, int $columnId, ?int $definitionId, string $source, string $name, array $fieldMap, int $userId): void
    {
        $vals = [
            'system_id' => $systemId,
            'column_id' => $columnId,
            'definition_id' => $definitionId,
            'source' => $source,
            'name' => mb_substr($name, 0, 100),
            'field_map' => json_encode($fieldMap === [] ? (object) [] : $fieldMap, JSON_UNESCAPED_UNICODE),
            'updated_by' => $userId,
            'updated_at' => now(),
        ];
        $q = DB::table('site_content_bindings')->where('company_id', $companyId)->where('kind', $kind);
        if ((clone $q)->exists()) {
            $q->update($vals);
        } else {
            DB::table('site_content_bindings')->insert($vals + ['company_id' => $companyId, 'kind' => $kind, 'created_at' => now()]);
        }
    }

    /**
     * 兜底：企业选一张自己已有的表单当某类内容的来源（必须是本企业应用下的表单栏目）。
     * 字段映射留空（企业在编辑器里按区块映射）。
     */
    public function bindExisting(int $companyId, int $userId, string $kind, int $systemId, int $columnId): void
    {
        if (! in_array($kind, ContentKinds::KEYS, true)) {
            throw new SiteException(404, 'CONTENT_KIND_NOT_FOUND', '没有这类内容');
        }
        if ($systemId <= 0 || $columnId <= 0) {
            throw new SiteException(422, 'SITE_INVALID', '请选择表单', ['errors' => [['path' => 'column_id', 'code' => 'required', 'message' => '请选择表单']]]);
        }
        $client = new AtomicClient($companyId, $userId);
        $name = null;
        foreach ($client->formColumns($systemId) as $c) {
            if ($c['id'] === $columnId) {
                $name = $c['name'];
                break;
            }
        }
        if ($name === null) {
            throw new SiteException(422, 'CONTENT_FORM_NOT_FOUND', '没有找到这张表单（只能选本企业应用里的表单）');
        }
        $this->record($companyId, $kind, $systemId, $columnId, null, 'selected', $name, [], $userId);
    }

    /** @return array{items: list<array{system_id: int, system_name: string, columns: list<array{column_id: int, name: string}>}>} */
    public function candidates(int $companyId, int $userId): array
    {
        $client = new AtomicClient($companyId, $userId);
        $out = [];
        foreach (array_slice($client->apps(), 0, 50) as $app) {
            $forms = $client->formColumns($app['id']);
            if ($forms !== []) {
                $out[] = ['system_id' => $app['id'], 'system_name' => $app['name'],
                    'columns' => array_map(fn (array $f): array => ['column_id' => $f['id'], 'name' => $f['name']], array_slice($forms, 0, 200))];
            }
        }

        return ['items' => $out];
    }
}
