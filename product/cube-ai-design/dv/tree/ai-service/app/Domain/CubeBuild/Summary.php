<?php

namespace App\Domain\CubeBuild;

use App\Domain\CubeBuild\Models\CubeBatch;
use App\Domain\CubeBuild\Models\CubeRun;

/** 搭完以后的清单：搭了什么、没搭成什么、发布之前还要人做什么（契约 37 · 6.4 summary） */
class Summary
{
    public function __construct(private readonly BatchStore $store, private readonly SystemReader $reader) {}

    /** @return array<string, mixed> */
    public function of(CubeRun $run, int $userId): array
    {
        $app = $run->system_app_id;
        $built = $todo = $checks = [];
        foreach (CubeBatch::query()->where('run_id', $run->id)->orderBy('seq')->get() as $b) {
            $brief = $this->store->brief($run, $b);
            $item = ['batch_id' => $b->uid(), 'kind' => $b->kind, 'name' => $b->title, 'column_id' => $brief['target']['column_id'], 'status' => $b->status];
            $b->status === 'done' ? $built[] = $item : $todo[] = $item + ['reason' => $b->error ?? '还没有做'];
        }
        $columns = $this->reader->columns($run->company_id, $userId, $app);
        $live = array_column($columns, 'name', 'id');
        $add = static function (string $text, string $go, ?int $column) use (&$checks): void {
            $checks[] = ['text' => $text, 'go' => $go, 'column_id' => $column];
        };
        $forms = array_values(array_unique(array_map(static fn ($i) => $i['column_id'], array_filter($built, static fn ($i) => $i['kind'] === 'form' && isset($live[$i['column_id']])))));
        $published = $this->reader->published($run->company_id, $userId, $app, $forms);
        foreach ($built as $i) {
            $column = $i['column_id'];
            if ($i['kind'] === 'approval' && isset($live[$column])) {
                $flow = $this->reader->flow($run->company_id, $userId, $app, $column);
                if ($flow['status'] === 'draft') {
                    $add('「'.$live[$column].'」的审批流还是草稿，看过没问题后请您点「启用」', 'approval', $column);
                }
            }
        }
        $flows = array_column(array_filter($built, static fn ($i) => $i['kind'] === 'approval'), 'column_id');
        foreach ($columns as $c) {
            if (in_array((int) $c['id'], $forms, true) && ($c['node_type'] ?? '') === 'flow_form' && ! in_array((int) $c['id'], $flows, true)) {
                $add('「'.$c['name'].'」是流程表单，但还没有审批流', 'approval', (int) $c['id']);
            }
        }
        $left = array_diff($forms, $published);
        // 新系统默认谁都没授权：不先加人，发布时没有人可选，员工也看不到这个系统
        if ($left !== [] && $this->reader->hasMembers($run->company_id, $userId, $app) === false) {
            $add('还没有给这个系统加能用它的人。请您先到「组织权限 → 系统管理」里加人，发布时才选得到', 'members', null);
        }
        foreach ($left as $column) {
            $add('「'.$live[$column].'」还没有发布，选好谁能用之后请您点「发布」', 'publish', $column);
        }

        return ['run' => $this->store->presentRun($run), 'built' => $built, 'todo' => $todo, 'checks' => $checks, 'notes' => $run->checklist_json['notes'] ?? []];
    }
}
