<?php

namespace Tests\Modules\Flow;

use App\Modules\Flow\Services\ExamService;
use Illuminate\Support\Facades\DB;

/**
 * X4（R3 复核修复）：考试 / 培训节点能走完（P1-1）、批量审核逐条结果（P1-8）、复制流程（P1-9）、审核工作台筛选（P1-15）、
 * 自然人申请在企业里也能列出（P1-4）。
 */
class X4FlowFixTest extends FlowTestCase
{
    /** 建一个「恢复」流程：唯一的企业节点是考试 / 培训，后面接审核；返回 [实例号, 当前运行] */
    private function examFlow(array $examConfig): array
    {
        $this->adm('POST', 'flows', ['flow_code' => 'T_X4', 'name' => '恢复（考试）', 'purpose' => 'reactivate'])->assertStatus(201);
        $graph = ['nodes' => [
            ['id' => 's', 'type' => 'start', 'name' => '开始'], ['id' => 'ex', 'type' => 'exam', 'name' => '考试', 'config' => $examConfig],
            ['id' => 'rv', 'type' => 'review', 'name' => '审核', 'config' => ['post_code' => 'PARTNER_REVIEW', 'mode' => 'any']], ['id' => 'end', 'type' => 'end_pass', 'name' => '通过'],
        ], 'edges' => [['source' => 's', 'target' => 'ex'], ['source' => 'ex', 'target' => 'rv', 'port' => 'pass'], ['source' => 'rv', 'target' => 'end', 'port' => 'pass']]];
        $this->adm('PUT', 'flows/T_X4/draft', ['graph' => $graph])->assertOk();
        $this->adm('POST', 'flows/T_X4/publish')->assertOk();
        $this->adm('PUT', 'bindings', ['items' => [['role_type_code' => 'SW_SP', 'purpose' => 'reactivate', 'flow_code' => 'T_X4']]])->assertOk();
        $mid = $this->activeMembership(self::CO);
        DB::table('pt_memberships')->where('id', $mid)->update(['status' => 'SUSPENDED']);
        $no = (string) $this->co('POST', 'flow/applications', ['purpose' => 'reactivate', 'role_type_code' => 'SW_SP', 'membership_id' => $mid])->assertStatus(201)->json('data.instance_no');

        return [$no, $this->currentRun($no)];
    }

    private function paper(): void
    {
        $this->adm('PUT', 'exam-banks/B1', ['name' => '题库', 'questions' => [
            ['type' => 'single', 'stem' => '1+1=?', 'options' => [['key' => 'A', 'text' => '2'], ['key' => 'B', 'text' => '3']], 'answer' => ['A'], 'score' => 100],
        ]])->assertOk();
        // 试卷自己的及格分 60、3 次；节点上改成 90 分、1 次、只许超管考
        $this->adm('PUT', 'exam-papers/P1', ['name' => '试卷', 'rules' => [['bank_code' => 'B1', 'count' => 1]], 'pass_score' => 60, 'time_limit_min' => 30, 'max_attempts' => 3])->assertOk();
    }

    public function test_training_node_completes_with_backend_shape(): void
    {
        $this->adm('PUT', 'trainings/T1', ['name' => '入门培训', 'items' => [['id' => 'v1', 'title' => '视频一', 'min_seconds' => 30], ['id' => 'd1', 'title' => '文档', 'min_seconds' => 0]]])->assertOk();
        [$no, $run] = $this->examFlow(['mode' => 'training', 'training_code' => 'T1']);
        $page = $this->co('GET', "flow/applications/{$no}/nodes/{$run->id}")->assertOk();
        // 前端 examStateOf 读的就是这个形状：training.items[{id,title,min_seconds,seconds,confirmed}]
        $page->assertJsonPath('data.exam.training.items.0.id', 'v1')->assertJsonPath('data.exam.training.items.0.confirmed', false)
            ->assertJsonPath('data.exam.training.items.0.seconds', 0)->assertJsonPath('data.exam.training.done', false);

        // 时长不够不能确认
        $this->co('POST', "flow/applications/{$no}/nodes/{$run->id}/training/confirm", ['item_id' => 'v1'])->assertStatus(409);
        $this->co('POST', "flow/applications/{$no}/nodes/{$run->id}/training/progress", ['item_id' => 'v1', 'seconds' => 30])->assertOk()
            ->assertJsonPath('data.items.0.seconds', 30);
        $this->co('POST', "flow/applications/{$no}/nodes/{$run->id}/training/confirm", ['item_id' => 'v1'])->assertOk()->assertJsonPath('data.done', false);
        $this->co('POST', "flow/applications/{$no}/nodes/{$run->id}/training/confirm", ['item_id' => 'd1'])->assertOk()
            ->assertJsonPath('data.done', true)->assertJsonPath('data.node_result', 'pass');
        // 节点完成，流程进入平台审核
        $this->assertSame('rv', $this->currentRun($no)->node_id);
    }

    public function test_exam_uses_node_settings_and_reports_remaining_attempts(): void
    {
        $this->paper();
        [$no, $run] = $this->examFlow(['mode' => 'exam', 'paper_code' => 'P1', 'pass_score' => 90, 'time_limit_minutes' => 10, 'max_attempts' => 2, 'taker' => 'admin']);
        $page = $this->co('GET', "flow/applications/{$no}/nodes/{$run->id}")->assertOk();
        $page->assertJsonPath('data.exam.paper.pass_score', 90)->assertJsonPath('data.exam.paper.max_attempts', 2)
            ->assertJsonPath('data.exam.paper.time_limit_minutes', 10)->assertJsonPath('data.exam.who', 'super_admin');

        // taker=admin → 只许超管本人考
        $this->co('POST', "flow/applications/{$no}/nodes/{$run->id}/exam/start", [], self::CO, 11, 'employee')->assertStatus(403);

        $a = $this->co('POST', "flow/applications/{$no}/nodes/{$run->id}/exam/start")->assertOk();
        $qid = (string) $a->json('data.questions.0.id');
        $deadline = strtotime((string) $a->json('data.deadline_at'));
        $this->assertLessThanOrEqual(time() + 10 * 60 + 5, $deadline, '限时按节点的 10 分钟');
        $r = $this->co('POST', 'flow/exam-attempts/'.$a->json('data.attempt_id').'/submit', ['answers' => [$qid => ['B']]])->assertOk();
        $r->assertJsonPath('data.passed', false)->assertJsonPath('data.remaining_attempts', 1)->assertJsonPath('data.node_result', null);

        $a = $this->co('POST', "flow/applications/{$no}/nodes/{$run->id}/exam/start")->assertOk();
        $r = $this->co('POST', 'flow/exam-attempts/'.$a->json('data.attempt_id').'/submit', ['answers' => [(string) $a->json('data.questions.0.id') => ['A']]])->assertOk();
        $r->assertJsonPath('data.passed', true)->assertJsonPath('data.pass_score', 90)->assertJsonPath('data.node_result', 'pass');
        $this->assertSame('rv', $this->currentRun($no)->node_id);
    }

    public function test_exam_settings_helper_maps_designer_fields(): void
    {
        $paper = (object) ['pass_score' => 60, 'time_limit_min' => 30, 'max_attempts' => 3];
        $this->assertSame(['who' => 'super_admin', 'pass_score' => 60, 'time_limit_min' => 30, 'max_attempts' => 3, 'min_people' => 1], ExamService::settings(['taker' => 'admin', 'min_people' => 5], $paper));
        $this->assertSame(['who' => 'any', 'pass_score' => 80, 'time_limit_min' => 1440, 'max_attempts' => 1, 'min_people' => 3],
            ExamService::settings(['taker' => 'members', 'min_people' => 3, 'pass_score' => 80, 'time_limit_minutes' => 0, 'max_attempts' => 1], $paper));
        // 旧字段 who 仍然认
        $this->assertSame('super_admin', ExamService::settings(['who' => 'super_admin'], $paper)['who']);
    }

    public function test_copy_flow_copies_full_definition(): void
    {
        $src = $this->adm('GET', 'flows/SW_CERT_JOIN/draft')->assertOk();
        $graph = $src->json('data.graph');
        $this->assertGreaterThan(2, count($graph['nodes']));

        $r = $this->adm('POST', 'flows', ['flow_code' => 'SW_CERT_JOIN_COPY', 'name' => '副本', 'purpose' => 'onboard', 'copy_from' => ['flow_code' => 'SW_CERT_JOIN', 'version' => null]]);
        $r->assertStatus(201);
        $this->assertSame($graph, $r->json('data.graph'));
        $this->assertSame($src->json('data.settings'), $r->json('data.settings'));
        $this->assertSame('draft', $r->json('data.status'));
        // 指定版本也行
        $this->adm('POST', 'flows', ['flow_code' => 'SW_CERT_JOIN_V1', 'name' => '副本2', 'purpose' => 'onboard', 'copy_from' => ['flow_code' => 'SW_CERT_JOIN', 'version' => 1]])->assertStatus(201);
        // 不带 copy_from 还是空流程
        $blank = $this->adm('POST', 'flows', ['flow_code' => 'BLANK_ONE', 'name' => '空', 'purpose' => 'onboard'])->assertStatus(201);
        $this->assertCount(2, $blank->json('data.graph.nodes'));
        // 来源不存在 → 404，且没有建出流程
        $this->adm('POST', 'flows', ['flow_code' => 'NO_SRC', 'name' => 'x', 'purpose' => 'onboard', 'copy_from' => ['flow_code' => 'NOPE']])->assertStatus(404);
        $this->assertFalse(DB::table('pf_flows')->where('flow_code', 'NO_SRC')->exists());
    }

    /** 两家企业各一条到审核节点的申请 */
    private function twoAtReview(): array
    {
        $nos = [];
        foreach ([self::CO, self::OTHER] as $c) {
            [, $i] = $this->apply('SW_CERT', $c);
            foreach ([$this->profileData(), $this->filesData()] as $d) {
                $run = $this->currentRun($i->instance_no);
                $this->co('POST', "flow/applications/{$i->instance_no}/nodes/{$run->id}/submit", ['data' => $d, 'rev' => (int) $run->rev], $c)->assertOk();
            }
            $nos[$c] = $i->instance_no;
        }

        return $nos;
    }

    public function test_task_filters_apply(): void
    {
        $nos = $this->twoAtReview();
        $count = fn (string $qs) => (int) $this->adm('GET', 'tasks?scope=all&'.$qs, [], 901)->assertOk()->json('data.total');
        $this->assertSame(2, $count(''));
        $this->assertSame(2, $count('flow_code=SW_CERT_JOIN'));
        $this->assertSame(0, $count('flow_code=EXIT_DEFAULT'));
        $this->assertSame(2, $count('role_id=SW_SP'));
        $this->assertSame(0, $count('role_id=CHANNEL'));
        $this->assertSame(2, $count('purpose=onboard'));
        $this->assertSame(0, $count('purpose=renew'));
        $this->assertSame(2, $count('node_type=review'));
        $this->assertSame(0, $count('node_type=payment'));
        $this->assertSame(1, $count('keyword='.urlencode($nos[self::OTHER])));
        $this->assertSame(1, $count('keyword='.self::OTHER));
        $items = $this->adm('GET', 'tasks?scope=all&keyword='.urlencode($nos[self::CO]), [], 901)->json('data.items');
        $this->assertSame($nos[self::CO], $items[0]['instance']['instance_no']);
        // LIKE 通配符不生效
        $this->assertSame(2, $count('keyword=%25'));
    }

    public function test_batch_reports_each_result(): void
    {
        $nos = $this->twoAtReview();
        $tasks = DB::table('pf_tasks')->where('status', 'pending')->orderBy('id')->pluck('id')->all();
        $this->assertCount(2, $tasks);
        // 第二条先被 902 认领：901 批量时这一条应失败，第一条照常通过
        $this->adm('POST', "tasks/{$tasks[1]}/claim", [], 902)->assertOk();
        $r = $this->adm('POST', 'tasks/batch-actions', ['task_ids' => $tasks, 'action' => 'approve', 'comment' => ''], 901)->assertOk();
        $items = $r->json('data');
        $this->assertCount(2, $items);
        $this->assertSame([(int) $tasks[0], true], [$items[0]['task_id'], $items[0]['ok']]);
        $this->assertSame([(int) $tasks[1], false], [$items[1]['task_id'], $items[1]['ok']]);
        $this->assertNotEmpty($items[1]['message']);
        $this->assertSame('done', DB::table('pf_tasks')->where('id', $tasks[0])->value('status'));
        $this->assertSame('pending', DB::table('pf_tasks')->where('id', $tasks[1])->value('status'));
    }

    public function test_person_applications_listed_inside_company(): void
    {
        $r = $this->co('POST', 'memberships', ['role_type_code' => 'CHANNEL', 'plan_code' => 'CHANNEL_STD', 'subject_type' => 'NATURAL_PERSON', 'display_name' => '张三'], self::CO, 10, 'employee');
        $r->assertStatus(201);
        $mid = (int) $r->json('data.membership.id');
        $no = (string) DB::table('pf_instances')->where('membership_id', $mid)->value('instance_no');
        $nos = fn (array $items) => array_column($items, 'instance_no');

        // 默认只看本企业（兼容原行为）
        $this->assertNotContains($no, $nos($this->co('GET', 'flow/applications', [], self::CO, 10, 'employee')->json('data.items')));
        $this->assertContains($no, $nos($this->co('GET', 'flow/applications?include_person=1', [], self::CO, 10, 'employee')->json('data.items')));
        $this->assertSame([$no], $nos($this->co('GET', 'flow/applications?scope=person', [], self::CO, 10, 'employee')->json('data.items')));
        // 同企业的其他人看不到别人的个人申请
        $this->assertNotContains($no, $nos($this->co('GET', 'flow/applications?include_person=1', [], self::CO, 12, 'super_admin')->json('data.items')));
        // by-membership 本人能打开（前端申请后跳转用）
        $this->co('GET', "flow/by-membership/{$mid}", [], self::CO, 10, 'employee')->assertOk()->assertJsonPath('data.instance_no', $no);
        // /me 带 person_memberships，且带 current_flow_instance_no（前端「查看办理进度」）
        $me = $this->co('GET', 'me', [], self::CO, 10, 'employee')->assertOk();
        $this->assertSame('NATURAL_PERSON', $me->json('data.person_subject.subject_type'));
        $this->assertSame($no, $me->json('data.person_memberships.0.current_flow_instance_no'));
    }

    /** Y（X4 遗留）：自然人申请（company_id=0）流程里有考试节点，本人能开考、交卷；同企业别人和别的企业都看不到这次作答 */
    public function test_natural_person_exam_attempt_checked_by_subject(): void
    {
        $this->paper();
        $this->adm('POST', 'flows', ['flow_code' => 'T_PX', 'name' => '个人入驻（考试）', 'purpose' => 'onboard'])->assertStatus(201);
        $graph = ['nodes' => [
            ['id' => 's', 'type' => 'start', 'name' => '开始'], ['id' => 'ex', 'type' => 'exam', 'name' => '考试', 'config' => ['mode' => 'exam', 'paper_code' => 'P1', 'taker' => 'admin', 'max_attempts' => 2]],
            ['id' => 'rv', 'type' => 'review', 'name' => '审核', 'config' => ['post_code' => 'PARTNER_REVIEW', 'mode' => 'any']], ['id' => 'end', 'type' => 'end_pass', 'name' => '通过'],
        ], 'edges' => [['source' => 's', 'target' => 'ex'], ['source' => 'ex', 'target' => 'rv', 'port' => 'pass'], ['source' => 'rv', 'target' => 'end', 'port' => 'pass']]];
        $this->adm('PUT', 'flows/T_PX/draft', ['graph' => $graph])->assertOk();
        $this->adm('POST', 'flows/T_PX/publish')->assertOk();
        $this->adm('PUT', 'bindings', ['items' => [['role_type_code' => 'CHANNEL', 'purpose' => 'onboard', 'flow_code' => 'T_PX']]])->assertOk();

        $r = $this->co('POST', 'memberships', ['role_type_code' => 'CHANNEL', 'plan_code' => 'CHANNEL_STD', 'subject_type' => 'NATURAL_PERSON', 'display_name' => '张三'], self::CO, 10, 'employee');
        $r->assertStatus(201);
        $inst = DB::table('pf_instances')->where('membership_id', (int) $r->json('data.membership.id'))->first();
        $this->assertSame(0, (int) $inst->company_id);
        $run = $this->currentRun((string) $inst->instance_no);
        $this->assertSame('ex', $run->node_id);

        // 普通员工以个人身份申请：考试节点 taker=admin 不按企业角色拦
        $a = $this->co('POST', "flow/applications/{$inst->instance_no}/nodes/{$run->id}/exam/start", [], self::CO, 10, 'employee')->assertOk();
        $aid = (int) $a->json('data.attempt_id');
        $qid = (string) $a->json('data.questions.0.id');
        // 同企业别人、别的企业：看不到这次作答
        $this->co('GET', "flow/exam-attempts/{$aid}", [], self::CO, 12, 'super_admin')->assertStatus(404);
        $this->co('POST', "flow/exam-attempts/{$aid}/submit", ['answers' => [$qid => ['A']]], self::CO + 1, 12, 'super_admin')->assertStatus(404);
        // 本人：查看、保存、交卷都通（原来按企业查 company_id 会 404）
        $this->co('GET', "flow/exam-attempts/{$aid}", [], self::CO, 10, 'employee')->assertOk();
        $this->co('PUT', "flow/exam-attempts/{$aid}/answers", ['answers' => [$qid => ['B']]], self::CO, 10, 'employee')->assertOk();
        $this->co('POST', "flow/exam-attempts/{$aid}/submit", ['answers' => [$qid => ['A']]], self::CO, 10, 'employee')->assertOk()
            ->assertJsonPath('data.passed', true)->assertJsonPath('data.node_result', 'pass');
        $this->assertSame('rv', $this->currentRun((string) $inst->instance_no)->node_id);
    }
}
