<?php

namespace App\Market\Console;

use App\Market\Support\MixedUpColumns;
use App\Models\Task;
use App\Tenant\TenantConnections;
use App\Tenant\WriterFactory;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Jdy2\TenantKit\Merge\ProductionStateReader;

/**
 * installer:undo-heal <任务号>：把某次任务自动恢复过的栏目退回恢复之前的样子（见 MixedUpColumns，记录在任务步骤 put_back / put_right 里）。
 * 不带 --apply 只说会怎么改。之后又有人改过设计、填过数据的不退。退一次记一次，不重复退。
 */
final class UndoHeal extends Command
{
    protected $signature = 'installer:undo-heal {task : 恢复栏目的那个任务号} {--apply : 真的退；不带只看}';

    protected $description = '退回一次自动恢复';

    public function handle(TenantConnections $tenants, WriterFactory $writers): int
    {
        $id = (int) $this->argument('task');
        $task = Task::query()->find($id);
        $rows = DB::table('ins_task_steps')->where('task_id', $id)->where('status', 'DONE')->where(static fn ($q) => $q->where('step_key', 'like', 'put_back:%')->orWhere('step_key', 'like', 'put_right:%'))->orderBy('id')->get(['step_key', 'detail_json']);
        if ($task === null || $rows->isEmpty()) {
            $this->error('这个任务没有自动恢复过栏目');

            return self::FAILURE;
        }
        $company = (int) ($task->payload['company_id'] ?? 0);
        $db = $tenants->db($company);
        $n = $tenants->names();
        $bad = 0;
        foreach ($rows as $r) {
            $x = json_decode((string) $r->detail_json, true) ?: [];
            [$app, $col, $name] = [(int) ($x['app'] ?? 0), (int) ($x['col'] ?? 0), (string) ($x['name'] ?? '')];
            $key = 'undo_'.$r->step_key;
            if (DB::table('ins_task_steps')->where('task_id', $id)->where('step_key', $key)->exists()) {
                $this->line('「'.$name.'」已经退过');

                continue;
            }
            $rows2 = $db->hasTable($n->instancesIndex($app)) ? (int) ($db->first('SELECT COUNT(*) AS n FROM '.$db->q($n->instancesIndex($app)).' WHERE column_id = ?'.(($x['healed'] ?? '') === 'form' ? ' AND definition_id = ?' : ''), ($x['healed'] ?? '') === 'form' ? [$col, (int) $x['after']['definition_id']] : [$col])['n'] ?? 0) : 0;
            $last = (int) ($db->first('SELECT MAX(id) AS id FROM '.$db->q($n->definitions($app)).' WHERE system_id = ? AND column_id = ?', [$app, $col])['id'] ?? 0);
            $why = $rows2 > 0 ? '里面已经有 '.$rows2.' 条数据' : (($x['healed'] ?? '') === 'form' && $last !== (int) $x['after']['definition_id'] ? '恢复以后又改过设计' : null);
            $to = ($x['healed'] ?? '') === 'form' ? MixedUpColumns::before($tenants, $company, $app, $col, (int) $x['before']['definition_id'] + 1) : null;
            if ($why === null && ($x['healed'] ?? '') === 'form' && ($to === null || $to[0] !== (int) $x['before']['definition_id'])) {
                $why = '恢复之前的那一版找不到了';
            }
            if ($why !== null) {
                $this->error('「'.$name.'」不退：'.$why);
                $bad++;

                continue;
            }
            $this->line('「'.$name.'」（系统 '.$app.' 栏目 '.$col.'）'.($to === null ? '重新放进回收站' : '另存一版第 '.$to[0].' 版的设计，并发布到这一版').($this->option('apply') ? '' : '（只看，没有改）'));
            if (! $this->option('apply')) {
                continue;
            }
            $w = $writers->make($company, (int) ($task->payload['operator_id'] ?? 0));
            $new = null;
            if ($to === null) {
                $w->deleteColumn($app, $col);
            } else {
                $new = $w->createDefinition($app, $col, $to[1]);
                $scopes = $w instanceof ProductionStateReader ? $w->currentPublishScopes($app, $col) : null;
                if ($scopes !== null && $scopes !== []) {
                    $w->publishForm($app, $col, $scopes);
                }
            }
            DB::table('ins_task_steps')->insert(['task_id' => $id, 'step_key' => $key, 'status' => 'DONE', 'started_at' => now(), 'finished_at' => now(),
                'detail_json' => json_encode(['undone' => $r->step_key, 'app' => $app, 'col' => $col, 'definition_id' => $new], JSON_UNESCAPED_UNICODE)]);
        }

        return $bad === 0 ? self::SUCCESS : self::FAILURE;
    }
}
