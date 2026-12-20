<?php

namespace Tests\Modules\Flow;

use App\Modules\Flow\Definition\FlowValidator;
use Illuminate\Support\Facades\DB;

/** P2 §3.4 发布校验 V1–V13：每条规则各一个反例，外加正例与「发布接口返回 422 + issues」 */
class PublishValidationTest extends FlowTestCase
{
    private static function n(string $id, string $type, ?string $name = null, array $config = []): array
    {
        return ['id' => $id, 'type' => $type, 'name' => $name ?? $id, 'config' => $config];
    }

    private static function e(string $s, string $t, string $port = 'next', bool $back = false): array
    {
        return ['source' => $s, 'target' => $t, 'port' => $port, 'back' => $back];
    }

    private function form(string $id = 'f'): array
    {
        return self::n($id, 'form', '表单'.$id, ['fields' => [['id' => 'a', 'code' => 'a', 'label' => 'A', 'type' => 'input_text']]]);
    }

    private function rnode(string $id = 'rv', array $c = []): array
    {
        return self::n($id, 'review', '审核'.$id, $c + ['post_code' => 'PARTNER_REVIEW', 'mode' => 'any']);
    }

    /** 合法基线：开始 → 表单 → 审核 → 通过 */
    private function base(): array
    {
        return ['nodes' => [self::n('s', 'start'), $this->form(), $this->rnode(), self::n('end', 'end_pass')],
            'edges' => [self::e('s', 'f'), self::e('f', 'rv'), self::e('rv', 'end', 'pass')]];
    }

    private function rules(array $graph, string $purpose = 'onboard', string $level = 'error'): array
    {
        $issues = (new FlowValidator($purpose, 'T'))->validate($graph);

        return array_values(array_unique(array_column(array_filter($issues, static fn ($i) => $i['level'] === $level), 'rule')));
    }

    public function test_baseline_is_valid(): void
    {
        $this->assertSame([], $this->rules($this->base()));
    }

    public function test_v1_exactly_one_start_and_an_end_pass(): void
    {
        $g = $this->base();
        $g['nodes'][] = self::n('s2', 'start', '开始2');
        $g['edges'][] = self::e('s2', 'f');
        $this->assertContains('V1', $this->rules($g));
        $g = $this->base();
        $g['nodes'][3] = self::n('end', 'end_reject', '驳回');
        $this->assertContains('V1', $this->rules($g));
    }

    public function test_v2_unreachable_and_dead_end(): void
    {
        $g = $this->base();
        $g['nodes'][] = $this->form('lonely');
        $this->assertContains('V2', $this->rules($g));
    }

    public function test_v3_port_and_config(): void
    {
        $g = $this->base();
        array_pop($g['edges']); // 审核的必需出口 pass 没连线
        $this->assertContains('V3', $this->rules($g));
        $g = $this->base();
        $g['nodes'][1]['config'] = [];
        $this->assertContains('V3', $this->rules($g));
    }

    public function test_v4_condition_needs_default(): void
    {
        $g = $this->base();
        $g['nodes'][] = self::n('c', 'condition', '判断', ['branches' => [['id' => 'b1', 'name' => '大', 'when' => ['logic' => 'AND', 'items' => [['var' => 'form.f.a', 'cmp' => 'eq', 'value' => 'x']]]]]]);
        $g['edges'] = [self::e('s', 'f'), self::e('f', 'c'), self::e('c', 'rv', 'b1'), self::e('rv', 'end', 'pass')];
        $this->assertContains('V4', $this->rules($g));
    }

    public function test_v5_return_target_must_be_ancestor(): void
    {
        $g = $this->base();
        $g['nodes'][2]['config']['return_targets'] = ['end'];
        $this->assertContains('V5', $this->rules($g));
    }

    public function test_v6_pure_automatic_loop(): void
    {
        $g = $this->base();
        $g['nodes'][] = self::n('a', 'action', '动作', ['actions' => [['type' => 'notify']]]);
        $g['nodes'][] = self::n('g', 'goto', '跳回', ['target' => 'a']);
        $g['edges'] = [self::e('s', 'a'), self::e('a', 'g'), self::e('f', 'rv'), self::e('rv', 'end', 'pass')];
        $this->assertContains('V6', $this->rules($g));
    }

    public function test_v7_payment_in_return_loop_warns(): void
    {
        $g = ['nodes' => [self::n('s', 'start'), $this->form(), self::n('p', 'payment', '缴费', ['fee_source' => 'custom', 'items' => [['fee_kind' => 'other', 'amount' => ['source' => 'fixed', 'cents' => 100]]]]),
            $this->rnode(), self::n('end', 'end_pass')],
            'edges' => [self::e('s', 'f'), self::e('f', 'p'), self::e('p', 'rv', 'paid'), self::e('rv', 'end', 'pass'), self::e('rv', 'f', 'return', true)]];
        $this->assertSame([], $this->rules($g, 'reactivate'));
        $this->assertContains('V7', $this->rules($g, 'reactivate', 'warning'));
    }

    public function test_v8_payment_items(): void
    {
        $g = $this->base();
        $g['nodes'][] = self::n('p', 'payment', '缴费', ['fee_source' => 'custom', 'items' => [['fee_kind' => 'deposit', 'amount' => ['source' => 'fixed', 'cents' => 0]]]]);
        $g['edges'] = [self::e('s', 'f'), self::e('f', 'p'), self::e('p', 'rv', 'paid'), self::e('rv', 'end', 'pass')];
        $this->assertContains('V8', $this->rules($g));
        // 入驻用 A 的身份订单时可以不配费用项
        $g['nodes'][4]['config'] = ['fee_source' => 'auto'];
        $this->assertNotContains('V8', $this->rules($g));
        $this->assertContains('V8', $this->rules($g, 'reactivate'));
    }

    public function test_v9_review_post_must_have_members(): void
    {
        DB::table('pf_review_posts')->insert(['code' => 'EMPTY_POST', 'name' => '空岗', 'status' => 'ACTIVE', 'created_at' => now(), 'updated_at' => now()]);
        $g = $this->base();
        $g['nodes'][2]['config']['post_code'] = 'EMPTY_POST';
        $this->assertContains('V9', $this->rules($g));
        $g['nodes'][2]['config'] = ['mode' => 'any'];
        $this->assertContains('V9', $this->rules($g));
    }

    public function test_v10_purpose_node_limits(): void
    {
        $g = $this->base();
        $g['nodes'][] = self::n('a', 'action', '开通', ['actions' => [['type' => 'activate_role']]]);
        $g['edges'] = [self::e('s', 'f'), self::e('f', 'rv'), self::e('rv', 'a', 'pass'), self::e('a', 'end')];
        $this->assertContains('V10', $this->rules($g, 'exit'));
        $this->assertContains('V10', $this->rules($g, 'profile_change'));
    }

    public function test_v11_reserved_nodes(): void
    {
        $g = $this->base();
        $g['nodes'][] = self::n('es', 'esign', '签署');
        $g['edges'] = [self::e('s', 'f'), self::e('f', 'es'), self::e('es', 'rv'), self::e('rv', 'end', 'pass')];
        $this->assertContains('V11', $this->rules($g));
    }

    public function test_v12_auto_pass_path_warns(): void
    {
        $g = ['nodes' => [self::n('s', 'start'), $this->form(), self::n('end', 'end_pass')], 'edges' => [self::e('s', 'f'), self::e('f', 'end')]];
        $this->assertContains('V12', $this->rules($g, 'onboard', 'warning'));
    }

    public function test_v13_unique_names_and_node_limit(): void
    {
        $g = $this->base();
        $g['nodes'][1]['name'] = '审核rv';
        $this->assertContains('V13', $this->rules($g));
        $g = $this->base();
        for ($k = 0; $k < 60; $k++) {
            $g['nodes'][] = self::n('x'.$k, 'notify', '通知'.$k);
        }
        $this->assertContains('V13', $this->rules($g));
    }

    public function test_publish_api_rejects_with_issues_and_versions(): void
    {
        $this->adm('POST', 'flows', ['flow_code' => 'T_V', 'name' => '校验', 'purpose' => 'onboard'])->assertStatus(201);
        $bad = $this->base();
        array_pop($bad['edges']);
        $this->adm('PUT', 'flows/T_V/draft', ['graph' => $bad])->assertOk();
        $this->adm('POST', 'flows/T_V/validate')->assertOk()->assertJsonPath('data.ok', false);
        $this->adm('POST', 'flows/T_V/publish')->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $this->adm('PUT', 'flows/T_V/draft', ['graph' => $this->base()])->assertOk();
        $this->adm('POST', 'flows/T_V/publish')->assertOk()->assertJsonPath('data.version', 1);
        $this->adm('GET', 'flows/T_V/versions')->assertOk();
    }
}
