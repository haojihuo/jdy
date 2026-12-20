<?php

namespace Tests\Modules\Flow;

use Illuminate\Support\Facades\DB;

/** C 包要的展示字段：企业 / 申请人、运行配置、my_task、return_targets、任务行岗位名与认领人、计数、考试节点公开信息 */
class PresenterTest extends FlowTestCase
{
    public function test_platform_detail_and_task_rows(): void
    {
        [, $i] = $this->apply();
        $no = $i->instance_no;
        $this->submitCurrent($no, $this->profileData())->assertOk();
        $this->submitCurrent($no, $this->filesData())->assertOk();

        $list = $this->adm('GET', 'tasks?scope=claimable', [], 901)->assertOk();
        $list->assertJsonPath('data.counts.claimable', 1)->assertJsonPath('data.items.0.post_name', '伙伴审核岗')
            ->assertJsonPath('data.items.0.instance.company.id', self::CO);
        $d = $this->adm('GET', "instances/{$no}", [], 901)->assertOk();
        $d->assertJsonPath('data.company.id', self::CO)->assertJsonPath('data.applicant.id', 10)
            ->assertJsonPath('data.my_task.can_claim', true);
        $this->assertNotEmpty(collect($d->json('data.runs'))->firstWhere('node_id', 'profile')['config']['fields']);
        $this->assertContains('files', array_column($d->json('data.return_targets'), 'node_id'));

        $task = (int) $d->json('data.my_task.task_id');
        $this->adm('POST', "tasks/{$task}/claim", [], 901)->assertOk()->assertJsonPath('data.claimed_by_name', '审核901');
        $this->adm('GET', "instances/{$no}", [], 901)->assertJsonPath('data.my_task.can_act', true);
        $this->adm('GET', "instances/{$no}", [], 902)->assertJsonPath('data.my_task', null);
        $this->adm('GET', 'tasks?scope=mine', [], 901)->assertJsonPath('data.counts.mine', 1);
    }

    public function test_exam_node_public_info_without_answers(): void
    {
        $this->adm('PUT', 'exam-banks/B1', ['name' => '题库', 'questions' => [
            ['type' => 'single', 'stem' => '1+1=?', 'options' => [['key' => 'A', 'text' => '2'], ['key' => 'B', 'text' => '3']], 'answer' => ['A'], 'score' => 100],
        ]])->assertOk();
        $this->adm('PUT', 'exam-papers/P1', ['name' => '试卷', 'rules' => [['bank_code' => 'B1', 'count' => 1]], 'pass_score' => 60, 'time_limit_min' => 30, 'max_attempts' => 2])->assertOk();
        $this->adm('POST', 'flows', ['flow_code' => 'T_EXAM', 'name' => '考试恢复', 'purpose' => 'reactivate'])->assertStatus(201);
        $graph = ['nodes' => [
            ['id' => 's', 'type' => 'start', 'name' => '开始'], ['id' => 'ex', 'type' => 'exam', 'name' => '考试', 'config' => ['mode' => 'exam', 'paper_code' => 'P1', 'min_people' => 1]],
            ['id' => 'rv', 'type' => 'review', 'name' => '审核', 'config' => ['post_code' => 'PARTNER_REVIEW', 'mode' => 'any']], ['id' => 'end', 'type' => 'end_pass', 'name' => '通过'],
        ], 'edges' => [['source' => 's', 'target' => 'ex'], ['source' => 'ex', 'target' => 'rv', 'port' => 'pass'], ['source' => 'rv', 'target' => 'end', 'port' => 'pass']]];
        $this->adm('PUT', 'flows/T_EXAM/draft', ['graph' => $graph])->assertOk();
        $this->adm('POST', 'flows/T_EXAM/publish')->assertOk();
        $this->adm('PUT', 'bindings', ['items' => [['role_type_code' => 'SW_SP', 'purpose' => 'reactivate', 'flow_code' => 'T_EXAM']]])->assertOk();
        $mid = $this->activeMembership(self::CO);
        DB::table('pt_memberships')->where('id', $mid)->update(['status' => 'SUSPENDED']);
        $no = (string) $this->co('POST', 'flow/applications', ['purpose' => 'reactivate', 'role_type_code' => 'SW_SP', 'membership_id' => $mid])->assertStatus(201)->json('data.instance_no');
        $run = $this->currentRun($no);
        $page = $this->co('GET', "flow/applications/{$no}/nodes/{$run->id}")->assertOk();
        $page->assertJsonPath('data.config.mode', 'exam')->assertJsonPath('data.exam.paper.pass_score', 60)
            ->assertJsonPath('data.exam.paper.time_limit_minutes', 30)->assertJsonPath('data.exam.attempts_used', 0);
        $this->co('POST', "flow/applications/{$no}/nodes/{$run->id}/exam/start")->assertOk();
        $page = $this->co('GET', "flow/applications/{$no}/nodes/{$run->id}")->assertOk();
        $page->assertJsonPath('data.exam.attempts_used', 1);
        $this->assertStringNotContainsString('"answer"', (string) $page->getContent());
    }

    public function test_fix_data_accepts_data_key(): void
    {
        [, $i] = $this->apply();
        $this->submitCurrent($i->instance_no, $this->profileData())->assertOk();
        $run = DB::table('pf_node_runs')->where('instance_id', $i->id)->where('node_id', 'profile')->first();
        $this->adm('POST', "instances/{$i->instance_no}/intervene", ['op' => 'fix_data', 'reason' => '更正', 'params' => ['run_id' => $run->id, 'data' => ['values' => ['regions' => '宁波']]]])->assertOk();
        $this->assertSame('宁波', json_decode(DB::table('pf_node_runs')->where('id', $run->id)->value('data'), true)['values']['regions']);
    }
}
