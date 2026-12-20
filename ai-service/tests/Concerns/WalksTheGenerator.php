<?php

namespace Tests\Concerns;

use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Blueprint\BlueprintRepository;
use App\Domain\Generation\SessionService;
use App\Domain\Generation\Stages\ArtifactsService;
use App\Domain\Generation\Stages\ClarifyService;
use App\Domain\Generation\Stages\FieldsService;
use App\Domain\Generation\Stages\OutlineService;
use App\Domain\Generation\Stages\PrecheckService;
use App\Domain\Generation\Stages\RelationsService;
use App\Models\AiGenSession;

/**
 * 把会话推到某个阶段的公共步骤。
 *
 * 后面几个阶段（产物、校验、导入）都需要一份完整的蓝图才测得动，
 * 每个测试类各走一遍七步流程的话，改一处提示词要跟着改五个文件。
 *
 * 用例里的固定数据是一套两表单的小 CRM：客户档案（普通表单）+ 销售合同（流程表单，
 * 带子表和金额字段），足够覆盖关联、审批条件、打印明细三件事。
 */
trait WalksTheGenerator
{
    protected function blueprintOf(AiGenSession $session): Blueprint
    {
        return $this->app->make(BlueprintRepository::class)->latest($session);
    }

    /** 推到产物阶段（阶段 6）起点 */
    protected function walkToArtifacts(): AiGenSession
    {
        $this->deepseek->pushJson([
            'domain' => 'crm',
            'app' => ['name' => 'Sales'],
            'modules' => [
                ['key' => 'customer', 'name' => 'Customers'],
                ['key' => 'contract', 'name' => 'Contracts', 'needsApproval' => true],
                ['key' => 'aftersale', 'name' => 'Service'],
            ],
            'questions' => [],
        ]);

        $session = $this->app->make(SessionService::class)->create(7, 42, 'A CRM with customers and contracts');

        $clarify = $this->app->make(ClarifyService::class);
        $clarify->generate($session);
        $clarify->submitAnswers($session, ['customer', 'contract', 'aftersale'], [], true, 42);

        $this->deepseek->pushJson([
            'app' => ['name' => 'Sales CRM'],
            'columns' => [
                ['key' => 'grp_sales', 'name' => 'Sales', 'node_type' => 'group'],
                ['key' => 'frm_customer', 'name' => '客户档案', 'node_type' => 'form', 'parent_key' => 'grp_sales', 'module' => 'customer'],
                ['key' => 'frm_contract', 'name' => '销售合同', 'node_type' => 'flow_form', 'parent_key' => 'grp_sales', 'module' => 'contract'],
                ['key' => 'frm_ticket', 'name' => '售后工单', 'node_type' => 'form', 'parent_key' => 'grp_sales', 'module' => 'aftersale'],
            ],
        ]);

        $outline = $this->app->make(OutlineService::class);
        $outline->generate($session);
        $outline->updateColumns($session->refresh(), $this->blueprintOf($session)->columns(), null, true, 42);

        $this->deepseek
            ->pushJson($this->customerFieldsPayload())
            ->pushJson($this->contractFieldsPayload())
            ->pushJson($this->ticketFieldsPayload());

        $fields = $this->app->make(FieldsService::class);
        $fields->generate($session->refresh());
        $fields->confirm($session->refresh(), 42);

        $this->app->make(RelationsService::class)->resolve($session->refresh(), 42);
        $this->app->make(SessionService::class)->confirmStage($session->refresh(), 42);

        return $session->refresh();
    }

    /** 推到校验阶段（阶段 7）起点：产物已生成并确认 */
    protected function walkToPrecheck(): AiGenSession
    {
        $session = $this->walkToArtifacts();

        $this->deepseek->pushJson($this->artifactsPayload());

        $artifacts = $this->app->make(ArtifactsService::class);
        $artifacts->generate($session);
        $artifacts->confirm($session->refresh(), 42);

        return $session->refresh();
    }

    /** 推到导入阶段（阶段 8）起点：校验全绿并已人工确认 */
    protected function walkToImport(): AiGenSession
    {
        $session = $this->walkToPrecheck();

        $precheck = $this->app->make(PrecheckService::class);
        $precheck->run($session, 42);
        $precheck->confirm($session->refresh(), 42);

        return $session->refresh();
    }

    protected function customerFieldsPayload(): array
    {
        return ['title' => '客户档案', 'fields' => [
            ['key' => 'customer_name', 'label' => '客户名称', 'type' => 'input_text', 'required' => true],
            ['key' => 'customer_code', 'label' => '客户编码', 'type' => 'serial_number'],
            ['key' => 'phone', 'label' => '联系电话', 'type' => 'input_text'],
            ['key' => 'level', 'label' => '客户等级', 'type' => 'select', 'options' => ['战略', '重点', '普通']],
            ['key' => 'owner', 'label' => '负责人', 'type' => 'member_picker'],
            ['key' => 'remark', 'label' => '备注', 'type' => 'textarea'],
        ]];
    }

    protected function contractFieldsPayload(): array
    {
        return ['title' => '销售合同', 'fields' => [
            ['key' => 'contract_no', 'label' => '合同编号', 'type' => 'serial_number', 'required' => true],
            ['key' => 'customer', 'label' => '关联客户', 'type' => 'select_data', 'required' => true, 'relation' => [
                'targetFormKey' => 'frm_customer',
                'displayFields' => ['客户名称', '客户编码'],
                'fillMappings' => [['from' => '联系电话', 'to' => 'contact_phone']],
            ]],
            ['key' => 'contact_phone', 'label' => '联系电话', 'type' => 'input_text'],
            ['key' => 'amount', 'label' => '合同金额', 'type' => 'money', 'required' => true],
            ['key' => 'owner', 'label' => '负责人', 'type' => 'member_picker'],
            ['key' => 'signed_at', 'label' => '签订日期', 'type' => 'date'],
            ['key' => 'remark', 'label' => '合同说明', 'type' => 'textarea'],
            ['key' => 'items', 'label' => '合同明细', 'type' => 'subform', 'children' => [
                ['key' => 'product', 'label' => '产品', 'type' => 'input_text'],
                ['key' => 'qty', 'label' => '数量', 'type' => 'number', 'precision' => 0],
                ['key' => 'price', 'label' => '单价', 'type' => 'number', 'semantic' => 'money'],
            ]],
        ]];
    }

    protected function ticketFieldsPayload(): array
    {
        return ['title' => '售后工单', 'fields' => [
            ['key' => 'ticket_no', 'label' => '工单号', 'type' => 'serial_number', 'required' => true],
            ['key' => 'issue', 'label' => '问题描述', 'type' => 'textarea'],
            ['key' => 'handler', 'label' => '处理人', 'type' => 'member_picker'],
            ['key' => 'closed_at', 'label' => '关闭时间', 'type' => 'date_time'],
        ]];
    }

    protected function artifactsPayload(array $overrides = []): array
    {
        return array_replace([
            'approval_flows' => [[
                'columnKey' => 'frm_contract',
                'patternCode' => 'amount_threshold',
                'params' => [
                    'amountFieldKey' => 'amount',
                    'thresholds' => [50000, 200000],
                    'approverMode' => 'deptLeader',
                    'deptLeaderLevel' => 1,
                ],
            ]],
            'print_templates' => [[
                'columnKey' => 'frm_contract',
                'patternCode' => 'standard_document',
                'name' => '销售合同打印模板',
                'params' => [
                    'titleText' => '销售合同',
                    'headerFieldKeys' => ['contract_no', 'amount', 'owner', 'signed_at'],
                    'subformFieldKey' => 'items',
                    'subformColumnKeys' => ['product', 'qty', 'price'],
                    'footerFieldKeys' => ['remark'],
                ],
            ], [
                'columnKey' => 'frm_customer',
                'patternCode' => 'simple_record',
                'name' => '客户档案打印模板',
                'params' => [
                    'titleText' => '客户档案',
                    'headerFieldKeys' => ['customer_name', 'customer_code', 'level', 'owner'],
                    'subformFieldKey' => null,
                    'footerFieldKeys' => ['remark'],
                ],
            ]],
        ], $overrides);
    }
}
