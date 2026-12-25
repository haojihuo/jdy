<?php

namespace App\Release;

use App\Services\Tenant\AppObjectNames;
use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Jdy2\Release\Export\Job;
use Jdy2\Release\Export\Names;
use Jdy2\Release\Export\Unit;
use Jdy2\Release\Export\Workbook;

/**
 * 第一步：组织和人员，同时定下系统、表单的目录名和人名对照，后面各步（审批、页面）都用这一份，目录才对得上。
 * 手机号、邮箱、头像不放：契约只要姓名、工号、部门、状态。
 */
final class ExportOrg
{
    public function __construct(
        private readonly TenantConnectionManager $tenants,
        private readonly AppObjectNames $names,
    ) {}

    public function run(Job $job): void
    {
        $job->each('org', static fn (): array => [['org' => 1]], function (array $u, Unit $out) use ($job): void {
            $this->tenants->configureMysql($job->company);
            $db = DB::connection(TenantConnectionManager::MYSQL_CONNECTION);
            $this->systems($db, $out);
            $this->people($db, $out);
        });
    }

    private function systems(ConnectionInterface $db, Unit $out): void
    {
        $systems = $columns = $used = [];
        foreach ($db->table('system_apps')->orderBy('id')->get(['id', 'name']) as $s) {
            $sid = (int) $s->id;
            $dir = Names::unique($used, Names::clean($s->name, '系统'.$sid, 30));
            $systems[] = ['id' => $sid, 'name' => (string) $s->name, 'dir' => $dir];
            $table = $this->names->columns($sid);
            if (! $this->has($table)) {
                continue;
            }
            $inside = [];
            foreach ($db->table($table)->where('system_app_id', $sid)->whereNull('deleted_at')->orderBy('id')->get(['id', 'node_type', 'name']) as $c) {
                $columns[] = ['id' => (int) $c->id, 'system' => $sid, 'type' => (string) $c->node_type, 'name' => (string) $c->name,
                    'dir' => Names::unique($inside, Names::clean($c->name, '栏目'.$c->id, 40))];
            }
        }
        $out->shared('systems', $systems);
        $out->shared('columns', $columns);
        $out->add('systems', count($systems));
    }

    private function people(ConnectionInterface $db, Unit $out): void
    {
        $depts = $byUser = $byIam = $depOf = [];
        if ($this->has('org_dept')) {
            foreach ($db->table('org_dept')->orderBy('id')->get(['id', 'name', 'parent_id', 'status', 'deleted_at']) as $d) {
                $depts[(int) $d->id] = ['name' => (string) $d->name, 'parent' => (int) $d->parent_id, 'on' => (int) $d->status === 1, 'gone' => $d->deleted_at !== null];
            }
        }
        if ($this->has('org_user_dept')) {
            foreach ($db->table('org_user_dept')->orderBy('id')->get(['iam_user_id', 'dept_id']) as $r) {
                $depOf[(int) $r->iam_user_id][] = (int) $r->dept_id;
            }
        }
        $path = static function (int $id) use ($depts): string {
            $names = [];
            for ($i = 0; $id > 0 && isset($depts[$id]) && $i < 32; $i++) {
                array_unshift($names, $depts[$id]['name']);
                $id = $depts[$id]['parent'];
            }

            return implode(' / ', $names);
        };

        $wb = new Workbook($out->file('组织和人员.xlsx'));
        $s = $wb->sheet('员工', ['姓名', '工号', '部门', '状态']);
        if ($this->has('iam_user')) {
            foreach ($db->table('iam_user')->orderBy('id')->lazyById(1000) as $u) {
                // 已删除的人不列进名单，但单据里还引用着，名字要留着
                $byIam[(int) $u->id] = (string) $u->display_name;
                if ((int) $u->user_id > 0) {
                    $byUser[(int) $u->user_id] = (string) $u->display_name;
                }
                if ($u->deleted_at !== null) {
                    continue;
                }
                $ids = array_unique(array_filter([(int) $u->primary_dept_id, ...($depOf[(int) $u->id] ?? [])]));
                $live = array_filter($ids, static fn (int $d): bool => isset($depts[$d]) && ! $depts[$d]['gone']);
                $wb->row($s, [(string) $u->display_name, (string) $u->employee_no, implode('；', array_map($path, $live)), (int) $u->employment_status === 1 ? '在职' : '离职']);
                $out->add('people', 1);
            }
        }
        $s = $wb->sheet('部门', ['部门', '完整路径', '状态']);
        foreach ($depts as $id => $d) {
            if (! $d['gone']) {
                $wb->row($s, [$d['name'], $path($id), $d['on'] ? '启用' : '停用']);
            }
        }
        $wb->close();
        // 键前面加字母：全是数字的键存成 JSON 再读回来会变成列表
        $key = static fn (string $p, array $m): array => array_combine(array_map(static fn (int $k): string => $p.$k, array_keys($m)), array_values($m));
        $out->shared('people', ['user' => $key('u', $byUser), 'iam' => $key('i', $byIam), 'dept' => $key('d', array_map(static fn (array $d): string => $d['name'], $depts))]);
    }

    private function has(string $table): bool
    {
        return Schema::connection(TenantConnectionManager::MYSQL_CONNECTION)->hasTable($table);
    }
}
