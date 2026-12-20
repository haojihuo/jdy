<?php

namespace App\Domain\Actions\Data;

use App\Domain\Actions\ActionRefused;
use App\Domain\Generation\Blueprint\Blueprint;
use App\Models\AiGenBlueprint;
use App\Models\AiGenImportRun;
use App\Models\AiGenSession;

/**
 * 这个会话已经发布出去的表单：名称、是不是审批单、在正式系统里的位置。只认本企业、本会话自己发布的系统。
 */
class PublishedForms
{
    public function published(AiGenSession $session): bool
    {
        return (int) $session->target_system_app_id > 0 && $this->columns($session) !== [];
    }

    /** @return list<array{key: string, name: string, flow: bool, column_id: int, fields: list<array<string, mixed>>}> */
    public function all(AiGenSession $session): array
    {
        $columns = $this->columns($session);
        if ((int) $session->target_system_app_id <= 0 || $columns === []) {
            return [];
        }
        $record = AiGenBlueprint::query()->where('session_id', $session->id)->whereKey((int) $session->published_blueprint_id)->first()
            ?? $session->latestBlueprint();
        $blueprint = Blueprint::fromArray($record?->blueprint_json);
        $out = [];
        foreach ($blueprint->formColumns() as $c) {
            $key = (string) ($c['key'] ?? '');
            $id = (int) ($columns[$key] ?? 0);
            if ($key === '' || $id <= 0) {
                continue;
            }
            $out[] = [
                'key' => $key, 'name' => (string) ($c['name'] ?? $key), 'flow' => ($c['node_type'] ?? '') === 'flow_form',
                'column_id' => $id, 'fields' => $blueprint->fields($key),
            ];
        }

        return $out;
    }

    /** @return array{key: string, name: string, flow: bool, column_id: int, fields: list<array<string, mixed>>} */
    public function resolve(AiGenSession $session, string $name): array
    {
        $forms = $this->all($session);
        $name = trim($name);
        $norm = static fn (string $s): string => preg_replace('/[\s\p{P}]+|表单$|表$/u', '', $s) ?? $s;
        foreach ([static fn (array $f): bool => $f['name'] === $name,
            static fn (array $f): bool => $name !== '' && $norm($f['name']) === $norm($name)] as $test) {
            $hits = array_values(array_filter($forms, $test));
            if (count($hits) === 1) {
                return $hits[0];
            }
        }
        throw ActionRefused::ask('要动哪张表单里的数据？现有：'.implode('、', array_map(static fn (array $f): string => '「'.$f['name'].'」', array_slice($forms, 0, 20))).'。');
    }

    /** @return array<string, mixed>|null 确认执行时按 key 重新找 */
    public function byKey(AiGenSession $session, string $key): ?array
    {
        foreach ($this->all($session) as $f) {
            if ($f['key'] === $key) {
                return $f;
            }
        }

        return null;
    }

    /** @return array<string, int> */
    private function columns(AiGenSession $session): array
    {
        $run = AiGenImportRun::query()
            ->where('session_id', $session->id)
            ->where('company_id', $session->company_id)
            ->whereIn('kind', AiGenImportRun::STRUCTURAL_KINDS)
            ->whereNotNull('id_map_json')
            ->orderByDesc('id')->first();
        $columns = $run?->id_map_json['columns'] ?? null;

        return is_array($columns) ? array_map('intval', array_filter($columns, 'is_numeric')) : [];
    }
}
