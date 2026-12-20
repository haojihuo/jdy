<?php

namespace App\Modules\Score\Services;

use App\Modules\Score\Support\Defaults;
use App\Modules\Score\Support\S;
use App\Support\PartnerException;
use Illuminate\Support\Facades\DB;

/**
 * 评分模型与版本（P4 §2）。同一角色同时只有一个 ACTIVE；SCHEDULED 到点由日结切换；
 * 事件分值在写入时按当时版本冻结（ps_score_events.points），改模型不追溯。
 */
class Models
{
    private array $memo = [];

    /** 角色当前生效模型（没有专属的用 '*'；都没有用内置默认，避免空库时整个评分不可用） */
    public function active(string $roleCode): object
    {
        if (isset($this->memo[$roleCode])) {
            return $this->memo[$roleCode];
        }
        $m = DB::table('ps_models')->where('role_type_code', $roleCode)->where('status', 'ACTIVE')->orderByDesc('version')->first()
            ?? DB::table('ps_models')->where('role_type_code', '*')->where('status', 'ACTIVE')->orderByDesc('version')->first();
        if ($m === null) {
            $m = (object) ['id' => 0, 'role_type_code' => '*', 'version' => 0, 'status' => 'ACTIVE', 'config' => json_encode(Defaults::modelConfig()), 'effective_at' => null, 'created_at' => null];
        }

        return $this->memo[$roleCode] = $m;
    }

    public function config(object $model): array
    {
        $cfg = S::arr($model->config);

        return $cfg + Defaults::modelConfig();
    }

    /** @return array<string, array> code → 事件类型 */
    public function eventTypes(object $model): array
    {
        if ((int) $model->id === 0) {
            $rows = Defaults::eventTypes();
        } else {
            $rows = DB::table('ps_event_types')->where('model_id', $model->id)->get()->map(fn ($r) => (array) $r)->all();
        }
        $out = [];
        foreach ($rows as $r) {
            $r['points'] = (float) $r['points'];
            $r['cap_30d'] = $r['cap_30d'] !== null ? (float) $r['cap_30d'] : null;
            $r['appealable'] = (bool) $r['appealable'];
            $r['incident_exempt'] = (bool) $r['incident_exempt'];
            $r['enabled'] = (bool) $r['enabled'];
            $out[$r['code']] = $r;
        }

        return $out;
    }

    public function view(object $m): array
    {
        return [
            'id' => (int) $m->id, 'role_type_code' => (string) $m->role_type_code, 'version' => (int) $m->version, 'status' => (string) $m->status,
            'config' => $this->config($m), 'event_types' => array_values(array_map(fn ($e) => array_intersect_key($e, array_flip(['code', 'name', 'trigger_event', 'points', 'full_days', 'decay_days', 'cap_30d', 'scope', 'appealable', 'incident_exempt', 'enabled'])), $this->eventTypes($m))),
            'effective_at' => S::iso($m->effective_at ?? null), 'published_by' => isset($m->published_by) ? (int) $m->published_by ?: null : null,
            'approved_by' => isset($m->approved_by) ? (int) $m->approved_by ?: null : null, 'created_at' => S::iso($m->created_at ?? null),
        ];
    }

    /** 新建一个模型版本（种子与「复制为草稿」共用） */
    public function create(string $roleCode, array $config, array $eventTypes, string $status, ?int $userId = null): int
    {
        $version = (int) DB::table('ps_models')->where('role_type_code', $roleCode)->max('version') + 1;
        $id = DB::table('ps_models')->insertGetId([
            'role_type_code' => $roleCode, 'version' => $version, 'status' => $status, 'config' => json_encode($config, JSON_UNESCAPED_UNICODE),
            'effective_at' => $status === 'ACTIVE' ? now() : null, 'created_by' => $userId, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->saveEventTypes($id, $eventTypes);

        return $id;
    }

    public function saveEventTypes(int $modelId, array $types): void
    {
        DB::table('ps_event_types')->where('model_id', $modelId)->delete();
        foreach ($types as $e) {
            DB::table('ps_event_types')->insert([
                'model_id' => $modelId, 'code' => mb_substr((string) $e['code'], 0, 32), 'name' => mb_substr((string) ($e['name'] ?? $e['code']), 0, 64),
                'trigger_event' => ($e['trigger_event'] ?? null) ?: null, 'points' => (float) ($e['points'] ?? 0),
                'full_days' => (int) ($e['full_days'] ?? 30), 'decay_days' => (int) ($e['decay_days'] ?? 60),
                'cap_30d' => isset($e['cap_30d']) && $e['cap_30d'] !== '' ? abs((float) $e['cap_30d']) : null,
                'scope' => ($e['scope'] ?? 'ROLE') === 'PARTNER' ? 'PARTNER' : 'ROLE', 'appealable' => (bool) ($e['appealable'] ?? true),
                'incident_exempt' => (bool) ($e['incident_exempt'] ?? false), 'enabled' => (bool) ($e['enabled'] ?? true),
            ]);
        }
    }

    /** 校验草稿：启用维度权重合计 > 0、分档线递减、指标聚合方式合法 */
    public function validate(array $cfg): void
    {
        $errors = [];
        $sum = 0;
        foreach ((array) ($cfg['dims'] ?? []) as $d) {
            if (! empty($d['enabled'])) {
                $sum += (float) ($d['weight'] ?? 0);
            }
            foreach ((array) ($d['indicators'] ?? []) as $i) {
                if (! in_array($i['agg'] ?? '', ['AVG', 'MEDIAN', 'COUNT', 'SUM', 'LATEST', 'REVIEW_BAYES', 'COMPLAINT_RATE', 'VIOLATIONS', 'TENURE', 'ACTIVE_DAYS', 'EFFECTIVE_CLIENTS'], true)) {
                    $errors['dims'][] = '指标 '.($i['code'] ?? '?').' 的聚合方式不支持';
                }
            }
        }
        if ($sum <= 0) {
            $errors['dims'][] = '至少启用一个权重大于 0 的维度';
        }
        $b = (array) ($cfg['bands'] ?? []);
        if (! ((float) ($b['S'] ?? 0) > (float) ($b['A'] ?? 0) && (float) ($b['A'] ?? 0) > (float) ($b['B'] ?? 0) && (float) ($b['B'] ?? 0) > (float) ($b['C'] ?? 0))) {
            $errors['bands'][] = '分档线必须 S > A > B > C';
        }
        if ($errors !== []) {
            throw PartnerException::validation($errors);
        }
    }

    /** 到点切换：SCHEDULED 且 effective_at 已到 → ACTIVE，旧 ACTIVE → ARCHIVED。@return list<object> 本次生效的模型 */
    public function activateDue(): array
    {
        $out = [];
        $due = DB::table('ps_models')->where('status', 'SCHEDULED')->where('effective_at', '<=', now())->orderBy('effective_at')->get();
        foreach ($due as $m) {
            DB::transaction(function () use ($m) {
                DB::table('ps_models')->where('role_type_code', $m->role_type_code)->where('status', 'ACTIVE')->update(['status' => 'ARCHIVED', 'updated_at' => now()]);
                DB::table('ps_models')->where('id', $m->id)->update(['status' => 'ACTIVE', 'updated_at' => now()]);
            });
            $out[] = $m;
        }
        $this->memo = [];

        return $out;
    }

    public function flush(): void
    {
        $this->memo = [];
    }
}
