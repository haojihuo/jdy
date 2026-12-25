<?php

namespace Tests\Concerns;

use App\Domain\Generation\SessionService;
use App\Domain\Generation\Stages\ArtifactsService;
use App\Domain\Generation\Stages\ClarifyService;
use App\Domain\Generation\Stages\FieldsService;
use App\Domain\Generation\Stages\OutlineService;
use App\Domain\Generation\Stages\RelationsService;
use App\Models\AiGenSession;

/** 报销 / 隐患整改 / 采购 / 不带审批的四套小系统：假模型按固定答案回放，从第一步走到审批和打印 */
trait WalksStepSystems
{
    use WalksTheGenerator;

    /** @return array<string, array{app: string, forms: array<string, array{name: string, flow: bool, fields: list<array>}>, flows: list<array>}> */
    protected static function stepSystems(): array
    {
        $f = static fn (string $key, string $label, string $type, bool $required = false, array $more = []): array => ['key' => $key, 'label' => $label, 'type' => $type, 'required' => $required] + $more;
        $flow = static fn (string $form, string $pattern, array $params = []): array => ['columnKey' => $form, 'patternCode' => $pattern, 'params' => $params];

        return [
            'expense' => ['app' => '费用报销', 'forms' => [
                'frm_type' => ['name' => '费用类型', 'flow' => false, 'fields' => [$f('type_name', '类型名称', 'input_text', true), $f('remark', '备注', 'textarea')]],
                'frm_expense' => ['name' => '费用报销单', 'flow' => true, 'fields' => [
                    $f('reason', '报销事由', 'textarea', true), $f('amount', '报销金额', 'money', true), $f('invoice', '发票附件', 'attachment'),
                    $f('remark', '备注', 'textarea'), $f('opinion', '审批意见', 'textarea', true), $f('gm_opinion', '总经理意见', 'textarea'),
                    $f('score', '审批评分', 'number'), $f('approved_amount', '核准金额', 'money'),
                ]],
            ], 'flows' => [$flow('frm_expense', 'amount_threshold', ['amountFieldKey' => 'amount', 'thresholds' => [5000, 50000], 'approverMode' => 'deptLeader', 'deptLeaderLevel' => 1])]],
            'hazard' => ['app' => '隐患整改', 'forms' => [
                'frm_area' => ['name' => '区域', 'flow' => false, 'fields' => [$f('area_name', '区域名称', 'input_text', true), $f('remark', '备注', 'textarea')]],
                'frm_hazard' => ['name' => '隐患整改单', 'flow' => true, 'fields' => [
                    $f('desc', '隐患描述', 'textarea', true), $f('demand', '整改要求', 'textarea', true),
                    $f('fixer', '整改责任人', 'member_picker', true), $f('checker', '验收人', 'member_picker', true),
                    $f('fix_result', '整改结果', 'textarea', true), $f('fix_photo', '整改后照片', 'image_upload'),
                    $f('check_result', '验收结论', 'select', true, ['options' => ['合格', '不合格']]), $f('check_note', '验收说明', 'textarea'),
                ]],
            ], 'flows' => [$flow('frm_hazard', 'owner_then_safety', ['memberFieldKey' => 'fixer', 'secondMemberFieldKey' => 'checker'])]],
            'purchase' => ['app' => '采购管理', 'forms' => [
                'frm_supplier' => ['name' => '供应商', 'flow' => false, 'fields' => [$f('supplier_name', '供应商名称', 'input_text', true), $f('phone', '联系电话', 'input_text')]],
                'frm_purchase' => ['name' => '采购申请单', 'flow' => true, 'fields' => [
                    $f('title', '采购事由', 'input_text', true), $f('total', '采购金额', 'money', true), $f('supplier_text', '供应商名称', 'input_text'),
                    $f('dept_opinion', '部门负责人意见', 'textarea'), $f('opinion', '审批意见', 'textarea'), $f('supplier_opinion', '供应商反馈意见', 'textarea'),
                ]],
            ], 'flows' => [$flow('frm_purchase', 'two_level')]],
            'plain' => ['app' => '客户台账', 'forms' => [
                'frm_customer' => ['name' => '客户档案', 'flow' => false, 'fields' => [$f('customer_name', '客户名称', 'input_text', true), $f('phone', '联系电话', 'input_text'), $f('opinion', '审批意见', 'textarea', true)]],
                'frm_ticket' => ['name' => '售后工单', 'flow' => false, 'fields' => [$f('issue', '问题描述', 'textarea', true), $f('result', '处理结果', 'textarea'), $f('check', '验收结论', 'input_text', true)]],
            ], 'flows' => []],
        ];
    }

    /** 走到审批和打印这一步，还没生成 */
    protected function walkStepSystem(string $code): AiGenSession
    {
        $sys = self::stepSystems()[$code];
        // 平台要求一套系统至少三个模块
        $sys['forms'] += ['frm_notice' => ['name' => '通知公告', 'flow' => false, 'fields' => [
            ['key' => 'notice_title', 'label' => '公告标题', 'type' => 'input_text', 'required' => true], ['key' => 'notice_body', 'label' => '公告内容', 'type' => 'textarea', 'required' => false],
        ]]];
        // 平台要求一张表至少四个字段
        foreach ($sys['forms'] as $key => $x) {
            for ($i = 1; count($sys['forms'][$key]['fields']) < 4; $i++) {
                $sys['forms'][$key]['fields'][] = ['key' => "extra_{$i}", 'label' => ['', '登记日期', '登记人', '补充信息'][$i], 'type' => ['', 'date', 'member_picker', 'textarea'][$i], 'required' => false];
            }
        }
        $modules = array_map(static fn (string $k, array $x): array => ['key' => substr($k, 4), 'name' => $x['name'], 'needsApproval' => $x['flow']], array_keys($sys['forms']), $sys['forms']);
        $this->deepseek->pushJson(['domain' => 'general', 'app' => ['name' => $sys['app']], 'modules' => $modules, 'questions' => []]);
        $session = $this->app->make(SessionService::class)->create(7, 42, '做一个'.$sys['app'].'系统');
        $clarify = $this->app->make(ClarifyService::class);
        $clarify->generate($session);
        $clarify->submitAnswers($session, array_column($modules, 'key'), [], true, 42);

        $columns = [['key' => 'grp_main', 'name' => $sys['app'], 'node_type' => 'group']];
        foreach ($sys['forms'] as $key => $x) {
            $columns[] = ['key' => $key, 'name' => $x['name'], 'node_type' => $x['flow'] ? 'flow_form' : 'form', 'parent_key' => 'grp_main', 'module' => substr($key, 4)];
        }
        $this->deepseek->pushJson(['app' => ['name' => $sys['app']], 'columns' => $columns]);
        $outline = $this->app->make(OutlineService::class);
        $outline->generate($session);
        $outline->updateColumns($session->refresh(), $this->blueprintOf($session)->columns(), null, true, 42);

        foreach ($sys['forms'] as $x) {
            $this->deepseek->pushJson(['title' => $x['name'], 'fields' => $x['fields']]);
        }
        $fields = $this->app->make(FieldsService::class);
        $fields->generate($session->refresh());
        $fields->confirm($session->refresh(), 42);
        $this->app->make(RelationsService::class)->resolve($session->refresh(), 42);
        $this->app->make(SessionService::class)->confirmStage($session->refresh(), 42);

        return $session->refresh();
    }

    /** 首次生成完 */
    protected function generateStepSystem(string $code): AiGenSession
    {
        $session = $this->walkStepSystem($code);
        $this->deepseek->pushJson(['approval_flows' => self::stepSystems()[$code]['flows'], 'print_templates' => []]);
        $this->app->make(ArtifactsService::class)->generate($session);

        return $session->refresh();
    }
}
