<?php

namespace Tests;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * 测试用的假平台：顶替 company-service 和 forms-service。
 * 两家企业（1、2）各有一个系统 4，里面是同样编号的栏目 188（随手拍记录）和 185（隐患上报与治理）——
 * 故意用一样的编号，串数据的话一测就露出来。
 */
class FakePlatform
{
    public const TOKEN = 'test-internal-token';

    /** [企业][用户] => 等级 */
    public array $levels = [1 => [1 => 'super_admin', 2 => 'employee', 3 => 'employee'], 2 => [9 => 'super_admin']];

    /** [企业][用户][栏目] => effective-access 的返回；没写的按没权限 */
    public array $access = [];

    /** [企业][栏目] => 发布的定义号 */
    public array $published = [1 => [188 => 201, 185 => 200], 2 => [188 => 201, 185 => 200]];

    /** [企业][定义号] => ['column_id' => , 'fields' => fieldSchema] */
    public array $definitions = [];

    /** 按栏目取最新定义（definition_id 为空时的回退）被调了几次；接口坏了时置 true */
    public int $latestLookups = 0;

    public bool $latestDown = false;

    /** [企业][栏目][记录号] => ['created_by' => , 'status' => , 'root_values' => , 'subform_values' => ] */
    public array $records = [];

    /** 内部建单入口收到的请求（按顺序） */
    public array $creates = [];

    /** [企业][防重复键] => 记录号 */
    public array $idem = [];

    /** 下一次内部建单的回答：null 正常；'uncertain' / 'in_progress' / 'invalid' / 'down' */
    public ?string $nextCreate = null;

    /** company-service 锁表接口收到的请求体（按顺序） */
    public array $lockPushes = [];

    /** 锁表接口是不是坏的（回 503） */
    public bool $locksDown = false;

    /** 栏目的类型和名称；没写的按普通表单 */
    public array $columns = [
        188 => ['随手拍记录', 'form'], 185 => ['隐患上报与治理', 'flow_form'],
        190 => ['整改单', 'flow_form'], 191 => ['检查单', 'flow_form'], 192 => ['复核单', 'flow_form'],
        195 => ['分派人员设置', 'form'], 196 => ['隐患上报', 'flow_form'], 197 => ['分派单', 'flow_form'],
    ];

    /** 表单服务列记录的接口是不是坏的（回 500） */
    public bool $listDown = false;

    /** 列记录的接口收到的请求头（按顺序） */
    public array $listCalls = [];

    /** [企业][组织成员号] => 平台用户号（成员字段里存的是组织成员号，故意和平台用户号不一样） */
    public array $orgMembers = [1 => [101 => 1, 102 => 2, 103 => 3], 2 => [101 => 9]];

    /** 组织成员号 => [主部门号, 主部门名]；没列的成员没有主部门 */
    public array $memberDepts = [103 => [7, '设备部']];

    /** [企业][系统] => 审批服务里结束了的流程实例（finishFlow() 往里加） */
    public array $finished = [];

    /** 审批服务的内部入口收到的查询（按顺序） */
    public array $workflowQueries = [];

    /** 审批服务是不是坏的（回 503） */
    public bool $workflowDown = false;

    /** 表单服务读记录是不是坏的（回 500） */
    public bool $detailDown = false;

    /** 内部回写入口收到的请求体（按顺序） */
    public array $writes = [];

    /** 内部回写入口是不是坏的（回 503） */
    public bool $writeDown = false;

    private int $seq = 0;

    private int $instanceSeq = 0;

    /** [企业] => ['closed' => 系统号, 'gone' => 系统号, 'names' => ]；null = 接口坏了（回 503） */
    public ?array $shut = [];

    public function __construct()
    {
        $all = ['data_scope' => 'manage_all', 'created_by_user_ids' => null, 'can_create' => true, 'can_read' => true, 'can_mutate' => true, 'is_super_admin' => true];
        foreach ([1 => 1, 2 => 9] as $company => $admin) {
            $this->access[$company][$admin] = [188 => $all, 185 => $all, 190 => $all, 191 => $all, 192 => $all, 195 => $all, 196 => $all, 197 => $all];
            $this->published[$company] += [190 => 220, 191 => 221, 192 => 222, 195 => 230, 196 => 231, 197 => 232];
            $this->definitions[$company][222] = ['column_id' => 192, 'fields' => self::reviewFields()];
            $this->definitions[$company][230] = ['column_id' => 195, 'fields' => self::assignRuleFields()];
            $this->definitions[$company][231] = ['column_id' => 196, 'fields' => self::reportFields()];
            $this->definitions[$company][232] = ['column_id' => 197, 'fields' => self::dispatchFields()];
            $this->definitions[$company][201] = ['column_id' => 188, 'fields' => self::snapFields()];
            $this->definitions[$company][200] = ['column_id' => 185, 'fields' => self::hazardFields()];
            $this->definitions[$company][220] = ['column_id' => 190, 'fields' => self::rectifyFields()];
            $this->definitions[$company][221] = ['column_id' => 191, 'fields' => self::checkFields()];
        }
        // 企业 1 的普通成员 2：两张表都只能看自己建的
        $own = ['data_scope' => 'manage_own', 'created_by_user_ids' => [2], 'can_create' => true, 'can_read' => true, 'can_mutate' => true, 'is_super_admin' => false];
        $this->access[1][2] = [188 => $own, 185 => $own];
    }

    public static function snapFields(): array
    {
        $f = static fn (string $id, string $type, array $extra = []): array => $extra + [
            'id' => $id, 'code' => $id, 'label' => $id, 'type' => $type, 'parentId' => null,
            'required' => false, 'readonly' => false, 'specialSettings' => [],
        ];
        $opts = static fn (array $labels): array => ['options' => array_map(static fn ($l) => ['label' => $l, 'value' => $l], $labels)];

        return [
            $f('snap_no', 'serial_number', ['readonly' => true]),
            $f('reporter', 'member_picker'),
            $f('area', 'select', ['specialSettings' => $opts(['生产车间', '仓库'])]),
            $f('location', 'input_text', ['specialSettings' => ['maxLength' => 100]]),
            $f('photos', 'image_upload'),
            $f('hazards', 'subform'),
            $f('h_description', 'textarea', ['parentId' => 'hazards']),
            $f('h_category', 'select', ['parentId' => 'hazards', 'specialSettings' => $opts(['电气安全', '消防安全'])]),
            $f('h_risk_level', 'select', ['parentId' => 'hazards', 'specialSettings' => $opts(['一般', '较大', '重大'])]),
        ];
    }

    public static function hazardFields(): array
    {
        $f = static fn (string $id, string $type, array $extra = []): array => $extra + [
            'id' => $id, 'code' => $id, 'label' => $id, 'type' => $type, 'parentId' => null,
            'required' => false, 'readonly' => false, 'specialSettings' => [],
        ];
        $opts = static fn (array $labels): array => ['options' => array_map(static fn ($l) => ['label' => $l, 'value' => $l], $labels)];

        return [
            $f('hazard_no', 'serial_number', ['readonly' => true]),
            $f('source', 'select', ['specialSettings' => $opts(['员工随手拍', '日常巡查'])]),
            $f('reporter', 'member_picker', ['required' => true, 'readonly' => true]),
            $f('area', 'select', ['required' => true, 'specialSettings' => $opts(['生产车间', '仓库'])]),
            $f('location', 'input_text', ['required' => true, 'specialSettings' => ['maxLength' => 100]]),
            $f('category', 'select', ['required' => true, 'specialSettings' => $opts(['电气安全', '消防安全'])]),
            $f('risk_level', 'radio', ['required' => true, 'specialSettings' => $opts(['一般', '较大', '重大'])]),
            $f('description', 'textarea', ['required' => true]),
            $f('photos', 'image_upload', ['required' => true]),
            $f('snap_ref', 'input_text', ['readonly' => true]),
            $f('rectify_deadline', 'date_time', ['readonly' => true, 'specialSettings' => ['format' => 'YYYY-MM-DD']]),
        ];
    }

    /** 整改单（流程表单，栏目 190） */
    public static function rectifyFields(): array
    {
        $f = static fn (string $id, string $type, array $extra = []): array => $extra + [
            'id' => $id, 'code' => $id, 'label' => $id, 'type' => $type, 'parentId' => null,
            'required' => false, 'readonly' => false, 'specialSettings' => [],
        ];

        return [
            $f('r_no', 'serial_number', ['readonly' => true]),
            $f('title', 'input_text', ['required' => true, 'specialSettings' => ['maxLength' => 100]]),
            $f('handler', 'member_picker', ['label' => '整改人']),
            $f('checker', 'member_picker', ['label' => '检查人']),
            $f('result', 'select', ['label' => '整改结果', 'specialSettings' => ['options' => [['label' => '已整改', 'value' => '已整改'], ['label' => '无法整改', 'value' => '无法整改']]]]),
            $f('handlers', 'member_multi', ['label' => '整改人名单']),
            $f('deadline', 'date_time', ['label' => '整改期限']),
            $f('done_at', 'date_time', ['label' => '完成日期']),
            $f('penalty', 'number', ['label' => '扣分']),
            // 回写用的只读字段：治理状态、关闭日期、几个数、一句话
            $f('stage', 'select', ['label' => '治理状态', 'readonly' => true, 'specialSettings' => ['options' => array_map(
                static fn (string $l): array => ['label' => $l, 'value' => $l], ['待整改', '待检查', '待复核', '已关闭', '已退回'],
            )]]),
            $f('closed_at', 'date_time', ['label' => '关闭日期', 'readonly' => true, 'specialSettings' => ['format' => 'YYYY-MM-DD']]),
            $f('made', 'number', ['label' => '检查单张数', 'readonly' => true]),
            $f('passed', 'number', ['label' => '检查通过张数', 'readonly' => true]),
            $f('last_verdict', 'input_text', ['label' => '最近检查结论', 'readonly' => true, 'specialSettings' => ['maxLength' => 20]]),
            // 只读的标签页里的字段：自己没标只读，也算只读
            $f('ro_tab', 'tabs', ['label' => '程序维护', 'readonly' => true]),
            $f('tab_note', 'input_text', ['label' => '流转备注', 'parentId' => 'ro_tab']),
            // 公式字段：只读，但值是页面算的
            $f('calc', 'number', ['label' => '合计', 'readonly' => true, 'specialSettings' => ['formulaText' => 'penalty * 2']]),
        ];
    }

    /** 复核单（流程表单，栏目 192） */
    public static function reviewFields(): array
    {
        return [
            self::field('v_no', 'serial_number', ['readonly' => true]),
            self::field('title', 'input_text', ['required' => true, 'specialSettings' => ['maxLength' => 100]]),
            self::field('reviewer', 'member_picker', ['label' => '复核人']),
            self::field('review_date', 'date_time', ['label' => '复核日期', 'specialSettings' => ['format' => 'YYYY-MM-DD']]),
            self::field('review_result', 'select', ['label' => '复核结论', 'specialSettings' => self::options(['通过', '不通过'])]),
        ];
    }

    /** 规则：检查单流程通过 → 自动生成复核单，以检查单创建人的名义 */
    public static function checkToReview(array $override = []): array
    {
        return array_replace_recursive([
            'name' => '检查通过后生成复核单',
            'source_system_id' => 4, 'source_column_id' => 191,
            'target_system_id' => 4, 'target_column_id' => 192,
            'split_mode' => 'record', 'source_subform_id' => null,
            'config' => [
                'mappings' => [
                    ['target' => 'title', 'source' => ['kind' => 'root', 'field' => 'title']],
                ],
                'manual' => ['enabled' => false],
                'auto' => ['enabled' => true, 'on' => 'approved'],
                'actor' => ['mode' => 'source_creator'],
                'submit_mode' => 'submit',
                'max_items' => 50,
            ],
        ], $override);
    }

    /** 检查单（流程表单，栏目 191） */
    public static function checkFields(): array
    {
        $f = static fn (string $id, string $type, array $extra = []): array => $extra + [
            'id' => $id, 'code' => $id, 'label' => $id, 'type' => $type, 'parentId' => null,
            'required' => false, 'readonly' => false, 'specialSettings' => [],
        ];

        return [
            $f('c_no', 'serial_number', ['readonly' => true]),
            $f('title', 'input_text', ['required' => true, 'specialSettings' => ['maxLength' => 100]]),
            $f('handler', 'member_picker', ['label' => '整改人']),
            $f('checker', 'member_picker', ['label' => '检查人']),
            $f('verdict', 'select', ['label' => '检查结论', 'specialSettings' => ['options' => [['label' => '通过', 'value' => '通过'], ['label' => '不通过', 'value' => '不通过']]]]),
            $f('late_days', 'number', ['label' => '超期天数']),
            $f('handler_dept', 'department_picker', ['label' => '整改人部门']),
        ];
    }

    private static function field(string $id, string $type, array $extra = []): array
    {
        return $extra + [
            'id' => $id, 'code' => $id, 'label' => $id, 'type' => $type, 'parentId' => null,
            'required' => false, 'readonly' => false, 'specialSettings' => [],
        ];
    }

    private static function options(array $labels): array
    {
        return ['options' => array_map(static fn ($l) => ['label' => $l, 'value' => $l], $labels)];
    }

    /** 分派人员设置（普通表单，栏目 195）：一条记录是一条「谁来分派」的规则 */
    public static function assignRuleFields(): array
    {
        return [
            self::field('rule_name', 'input_text', ['label' => '规则名称']),
            self::field('enabled', 'radio', ['label' => '启用状态', 'specialSettings' => self::options(['启用', '停用'])]),
            self::field('levels', 'multi_select', ['label' => '限定隐患级别', 'specialSettings' => self::options(['一般', '较大', '重大'])]),
            self::field('depts', 'department_multi', ['label' => '适用部门']),
            self::field('assignees', 'member_multi', ['label' => '承接目标人员']),
            self::field('owner', 'member_picker', ['label' => '责任人']),
            self::field('limit_days', 'number', ['label' => '限时处理']),
            self::field('priority', 'number', ['label' => '匹配优先级权重']),
        ];
    }

    /** 隐患上报（流程表单，栏目 196）：一次上报，子表里一行一条隐患 */
    public static function reportFields(): array
    {
        return [
            self::field('report_no', 'serial_number', ['readonly' => true]),
            self::field('reporter', 'member_picker'),
            self::field('dept', 'department_picker', ['label' => '上报部门']),
            self::field('location', 'input_text', ['specialSettings' => ['maxLength' => 100]]),
            self::field('hazards', 'subform', ['label' => '隐患明细清单']),
            self::field('h_description', 'textarea', ['parentId' => 'hazards', 'label' => '隐患描述']),
            self::field('h_risk_level', 'select', ['parentId' => 'hazards', 'label' => '风险等级', 'specialSettings' => self::options(['一般', '较大', '重大'])]),
            self::field('h_photos', 'image_upload', ['parentId' => 'hazards']),
            self::field('h_owner', 'member_picker', ['parentId' => 'hazards', 'label' => '指定责任人']),
        ];
    }

    /** 分派单（流程表单，栏目 197）：一次上报一张，带着全部隐患 */
    public static function dispatchFields(): array
    {
        return [
            self::field('d_no', 'serial_number', ['readonly' => true]),
            self::field('source_no', 'input_text', ['required' => true]),
            self::field('dispatchers', 'member_multi', ['label' => '分派人', 'required' => true]),
            self::field('limit_days', 'number', ['label' => '限时处理']),
            self::field('matched_rule', 'input_text', ['label' => '匹配规则']),
            self::field('items', 'subform', ['label' => '隐患清单', 'required' => true]),
            self::field('i_no', 'serial_number', ['parentId' => 'items']),
            self::field('i_description', 'textarea', ['parentId' => 'items', 'label' => '隐患描述', 'required' => true]),
            self::field('i_level', 'select', ['parentId' => 'items', 'label' => '风险等级', 'specialSettings' => self::options(['一般', '较大', '重大'])]),
            self::field('i_photos', 'image_upload', ['parentId' => 'items']),
        ];
    }

    /**
     * 规则：隐患上报流程通过 → 一张分派单，隐患明细整表带过去，分派人按「分派人员设置」匹配。
     * 匹配条件：启用状态 = 启用；限定隐患级别和这次上报里各条隐患的级别有交集（留空 = 不限）；适用部门包含上报部门（留空 = 不限）。
     */
    public static function reportToDispatch(array $override = []): array
    {
        return array_replace_recursive([
            'name' => '上报后生成分派单',
            'source_system_id' => 4, 'source_column_id' => 196,
            'target_system_id' => 4, 'target_column_id' => 197,
            'split_mode' => 'record', 'source_subform_id' => null,
            'config' => [
                'mappings' => [
                    ['target' => 'source_no', 'source' => ['kind' => 'root', 'field' => 'report_no']],
                ],
                'subforms' => [[
                    'target' => 'items', 'source' => 'hazards',
                    'columns' => [
                        ['target' => 'i_description', 'source' => 'h_description'],
                        ['target' => 'i_level', 'source' => 'h_risk_level'],
                        ['target' => 'i_photos', 'source' => 'h_photos'],
                    ],
                ]],
                'lookups' => [[
                    'system_id' => 4, 'column_id' => 195,
                    'where' => [
                        ['field' => 'enabled', 'source' => ['kind' => 'const', 'value' => '启用']],
                        ['field' => 'levels', 'source' => ['kind' => 'rows', 'subform' => 'hazards', 'field' => 'h_risk_level'], 'blank' => 'any'],
                        ['field' => 'depts', 'source' => ['kind' => 'root', 'field' => 'dept'], 'blank' => 'any'],
                    ],
                    'order' => ['field' => 'priority', 'dir' => 'desc'],
                    'takes' => [
                        ['target' => 'dispatchers', 'field' => 'assignees', 'fallback' => ['members' => [101]]],
                        ['target' => 'limit_days', 'field' => 'limit_days'],
                        ['target' => 'matched_rule', 'field' => 'rule_name'],
                    ],
                ]],
                'manual' => ['enabled' => false],
                'auto' => ['enabled' => true, 'on' => 'approved'],
                'actor' => ['mode' => 'source_creator'],
                'submit_mode' => 'submit',
                'max_items' => 50,
            ],
        ], $override);
    }

    /** 往「分派人员设置」里放一条规则 */
    public function addAssignRule(int $company, string $id, array $root): void
    {
        $this->addRecord($company, 195, $id, $company === 1 ? 1 : 9, $root + [
            'rule_name' => '规则'.substr($id, -2), 'enabled' => '启用', 'levels' => [], 'depts' => [], 'assignees' => [], 'limit_days' => null, 'priority' => 0,
        ]);
    }

    /** 一次上报：$rows 是隐患明细的各行 */
    public function addReport(int $company, string $id, int $createdBy, array $rows, array $root = []): void
    {
        $this->records[$company][196][$id] = [
            'created_by' => $createdBy, 'status' => 'submitted',
            'root_values' => $root + ['report_no' => 'SB'.substr($id, -4), 'reporter' => ['id' => '101', 'name' => '成员101'], 'dept' => ['id' => '5', 'name' => '生产部'], 'location' => '2 号车间'],
            'subform_values' => ['hazards' => $rows],
        ];
    }

    /** 规则：整改单流程通过 → 自动生成检查单，以整改单里「检查人」的名义 */
    public static function rectifyToCheck(array $override = []): array
    {
        return array_replace_recursive([
            'name' => '整改完成后生成检查单',
            'source_system_id' => 4, 'source_column_id' => 190,
            'target_system_id' => 4, 'target_column_id' => 191,
            'split_mode' => 'record', 'source_subform_id' => null,
            'config' => [
                'mappings' => [
                    ['target' => 'title', 'source' => ['kind' => 'root', 'field' => 'title']],
                    ['target' => 'handler', 'source' => ['kind' => 'root', 'field' => 'handler']],
                    ['target' => 'checker', 'source' => ['kind' => 'root', 'field' => 'checker']],
                ],
                'manual' => ['enabled' => false],
                'auto' => ['enabled' => true, 'on' => 'approved'],
                'require' => ['checker'],
                'actor' => ['mode' => 'field', 'field' => 'checker'],
                'submit_mode' => 'submit',
                'max_items' => 50,
            ],
        ], $override);
    }

    /** 规则：检查单结论是「不通过」→ 自动生成新的整改单（回头路），以检查单里「整改人」的名义 */
    public static function checkToRectify(array $override = []): array
    {
        return array_replace_recursive([
            'name' => '检查不通过退回整改',
            'source_system_id' => 4, 'source_column_id' => 191,
            'target_system_id' => 4, 'target_column_id' => 190,
            'split_mode' => 'record', 'source_subform_id' => null,
            'config' => [
                'mappings' => [
                    ['target' => 'title', 'source' => ['kind' => 'root', 'field' => 'title']],
                    ['target' => 'handler', 'source' => ['kind' => 'root', 'field' => 'handler']],
                    ['target' => 'checker', 'source' => ['kind' => 'root', 'field' => 'checker']],
                ],
                'manual' => ['enabled' => false],
                'auto' => ['enabled' => true, 'on' => 'approved'],
                'conditions' => [['field' => 'verdict', 'op' => 'eq', 'value' => '不通过']],
                'require' => ['handler'],
                'actor' => ['mode' => 'field', 'field' => 'handler'],
                'submit_mode' => 'submit',
                'max_items' => 50,
            ],
        ], $override);
    }

    /** 往某个栏目放一条已提交的记录 */
    public function addRecord(int $company, int $column, string $id, int $createdBy, array $root): void
    {
        $this->records[$company][$column][$id] = [
            'created_by' => $createdBy, 'status' => 'submitted', 'root_values' => $root, 'subform_values' => [],
        ];
    }

    /**
     * 审批服务那边：这条记录的流程结束了。返回实例号。
     *
     * @param  int|null  $endedTs  结束的时刻；不给就是现在
     */
    public function finishFlow(int $company, int $system, int $column, string $recordId, string $status = 'approved', ?int $endedTs = null, int $finisher = 0): int
    {
        $id = ++$this->instanceSeq;
        $ts = $endedTs ?? time();
        $this->finished[$company][$system][] = [
            'finisher_id' => $finisher,
            'id' => $id, 'column_id' => $column, 'form_instance_id' => $recordId, 'form_definition_id' => $this->published[$company][$column] ?? null,
            'status' => $status, 'initiator_id' => (int) ($this->records[$company][$column][$recordId]['created_by'] ?? 0),
            'ended_ts' => $ts, 'updated_at' => date('Y-m-d H:i:s', $ts),
        ];

        return $id;
    }

    /** 规则：随手拍记录的子表一行 → 一条隐患 */
    public static function ruleInput(array $override = []): array
    {
        return array_replace_recursive([
            'name' => '按识别结果生成隐患',
            'source_system_id' => 4, 'source_column_id' => 188,
            'target_system_id' => 4, 'target_column_id' => 185,
            'split_mode' => 'row', 'source_subform_id' => 'hazards',
            'config' => [
                'mappings' => [
                    ['target' => 'source', 'source' => ['kind' => 'const', 'value' => '员工随手拍']],
                    ['target' => 'reporter', 'source' => ['kind' => 'root', 'field' => 'reporter']],
                    ['target' => 'area', 'source' => ['kind' => 'root', 'field' => 'area']],
                    ['target' => 'location', 'source' => ['kind' => 'root', 'field' => 'location']],
                    ['target' => 'category', 'source' => ['kind' => 'row', 'field' => 'h_category']],
                    ['target' => 'risk_level', 'source' => ['kind' => 'row', 'field' => 'h_risk_level']],
                    ['target' => 'description', 'source' => ['kind' => 'row', 'field' => 'h_description']],
                    ['target' => 'photos', 'source' => ['kind' => 'root', 'field' => 'photos']],
                    ['target' => 'snap_ref', 'source' => ['kind' => 'root', 'field' => 'snap_no']],
                ],
                'actor' => ['mode' => 'trigger'],
                'submit_mode' => 'submit',
                'max_items' => 50,
            ],
        ], $override);
    }

    public function addSnap(int $company, string $id, int $createdBy, array $rows, array $root = [], string $status = 'submitted'): void
    {
        $this->records[$company][188][$id] = [
            'created_by' => $createdBy,
            'status' => $status,
            'root_values' => $root + [
                'snap_no' => 'SP'.substr($id, -4), 'reporter' => ['id' => (string) $createdBy, 'name' => '成员'.$createdBy],
                'area' => '生产车间', 'location' => '2 号车间', 'photos' => [['id' => 7, 'name' => 'a.jpg']],
            ],
            'subform_values' => ['hazards' => $rows],
        ];
    }

    /** 规则表很大时按条件找：每次请求的内容；设了 $lookupStatus 就一律回这个状态码 */
    public array $lookupCalls = [];

    public ?int $lookupStatus = null;

    public function install(): void
    {
        Http::fake(fn (Request $request) => $this->handle($request));
    }

    /**
     * 和真的 forms-service 一样（Jdy2LookupCandidatesController）：只认内部口令；草稿不算；
     * 表太大回 too_big，找到的超过 max 条回 too_many；同一组里的条件都要满足，几组满足一组就要。
     */
    private function lookupCandidates(Request $request)
    {
        $in = $request->data();
        $this->lookupCalls[] = $in;
        if (($request->header('X-Docgen-Internal-Token')[0] ?? '') !== self::TOKEN) {
            return Http::response(['message' => 'forbidden'], 403);
        }
        if ($this->lookupStatus !== null) {
            return Http::response(['message' => 'fake'], $this->lookupStatus);
        }
        $def = $this->definitions[(int) $in['company_id']][(int) $in['definition_id']] ?? null;
        if ($def === null || (int) $in['system_id'] !== 4) {
            return Http::response(['code' => 'NOT_FOUND', 'message' => 'definition not found'], 404);
        }
        $rows = array_filter($this->records[(int) $in['company_id']][$def['column_id']] ?? [], static fn (array $r): bool => $r['status'] !== 'draft');
        if (count($rows) > (int) $in['scan_max']) {
            return Http::response(['state' => 'too_big', 'total' => count($rows), 'items' => []]);
        }
        $items = [];
        $n = 0;
        foreach ($rows as $id => $r) {
            $created = sprintf('2026-12-01T00:00:%02d+00:00', $n++);
            foreach ($in['queries'] as $query) {
                $hit = true;
                foreach ($query as $c) {
                    $own = [];
                    foreach (array_filter((array) ($r['root_values'][$c['code']] ?? []), static fn ($v): bool => $v !== null && $v !== '') as $v) {
                        $own[] = trim((string) (is_array($v) ? ($v['id'] ?? $v['value'] ?? '') : $v));
                    }
                    $hit = $hit && ($own === [] ? $c['blank_any'] : array_intersect($own, $c['given']) !== []);
                }
                if ($hit) {
                    $items[] = ['id' => (string) $id, 'created_at' => $created, 'root_values' => $r['root_values']];
                    break;
                }
            }
        }

        return Http::response(count($items) > (int) $in['max']
            ? ['state' => 'too_many', 'total' => count($rows), 'items' => []]
            : ['state' => 'ok', 'total' => count($rows), 'items' => array_reverse($items)]);
    }

    private function handle(Request $request)
    {
        $url = parse_url($request->url());
        $path = $url['path'] ?? '';
        parse_str($url['query'] ?? '', $query);
        $company = (int) ($request->header('X-Company-Id')[0] ?? 0);
        $user = (int) ($request->header('X-User-Id')[0] ?? 0);

        if (($url['host'] ?? '') === 'company.test') {
            if ($path === '/api/v1/internal/docgen/column-locks' && $request->method() === 'PUT') {
                if (($request->header('X-Docgen-Internal-Token')[0] ?? '') !== self::TOKEN) {
                    return Http::response(['message' => 'forbidden'], 403);
                }
                if ($this->locksDown) {
                    return Http::response(['message' => 'down'], 503);
                }
                $this->lockPushes[] = $request->data();

                return Http::response(['ok' => true, 'companies' => count($request->data()['companies'] ?? []), 'changed' => 0]);
            }
            if ($path === '/api/v1/internal/jdy2/system-apps/states') {
                return $this->shut === null ? Http::response(['message' => 'down'], 503)
                    : Http::response(($this->shut[$company] ?? []) + ['closed' => [], 'gone' => [], 'names' => []]);
            }
            if ($path === '/api/v1/internal/admin-perm/effective') {
                return Http::response(['permission_level' => $this->levels[$company][$user] ?? 'employee']);
            }
            if (preg_match('#^/api/v1/system-apps/(\d+)/columns/(\d+)/publish/effective-access$#', $path, $m)) {
                $access = $this->access[$company][$user][(int) $m[2]] ?? null;

                return $access === null
                    ? Http::response(['data_scope' => 'none', 'created_by_user_ids' => [], 'can_read' => false])
                    : Http::response($access);
            }
            if (preg_match('#^/api/v1/system-apps/(\d+)/columns/(\d+)/publish$#', $path, $m)) {
                $admin = in_array($this->levels[$company][$user] ?? '', ['super_admin', 'admin'], true);
                $def = $this->published[$company][(int) $m[2]] ?? null;

                return ! $admin ? Http::response(['message' => 'forbidden'], 403)
                    : Http::response(['id' => $def === null ? null : 1, 'definition_id' => $def ?: null]); // 0 = 有发布记录、没有表单版本号（AI 导入 / 栏目页发布）
            }
            if (preg_match('#^/api/v1/system-apps/(\d+)/columns/visible-tree$#', $path)) {
                $out = [];
                foreach ($this->access[$company][$user] ?? [] as $column => $_) {
                    $out[] = ['id' => $column, 'name' => $this->columns[$column][0] ?? '栏目'.$column, 'node_type' => $this->columns[$column][1] ?? 'form', 'children' => []];
                }

                return Http::response($out);
            }
            if (preg_match('#^/api/v1/org/members/(\d+)$#', $path, $m)) {
                $userId = $this->orgMembers[$company][(int) $m[1]] ?? null;

                return $userId === null
                    ? Http::response(['message' => 'not found'], 404)
                    : Http::response(['id' => (int) $m[1], 'user_id' => $userId, 'display_name' => '成员'.$m[1]]
                        + (isset($this->memberDepts[(int) $m[1]])
                            ? ['primary_dept_id' => $this->memberDepts[(int) $m[1]][0], 'primary_department_name' => $this->memberDepts[(int) $m[1]][1]]
                            : []));
            }
            if (preg_match('#^/api/v1/org/internal/platform-users/(\d+)/profile$#', $path, $m)) {
                return isset($this->levels[$company][(int) $m[1]])
                    ? Http::response(['user_id' => (int) $m[1], 'display_name' => 'x'])
                    : Http::response(['message' => 'not found'], 404);
            }
        }

        if (($url['host'] ?? '') === 'forms.test') {
            if ($path === '/api/v1/forms/designer/definitions') {
                if (! isset($query['definition_id']) && isset($query['column_id'])) { // 按栏目取最新保存的一版（真 forms-service 的 system_id + column_id 模式）
                    $this->latestLookups++;
                    if ($this->latestDown) {
                        return Http::response(['message' => 'query failed'], 500);
                    }
                    $ids = array_keys(array_filter($this->definitions[$company] ?? [], fn (array $d): bool => (int) $d['column_id'] === (int) $query['column_id']));
                    $query['definition_id'] = $ids === [] ? 0 : max($ids);
                }
                $def = $this->definitions[$company][(int) ($query['definition_id'] ?? 0)] ?? null;

                return $def === null ? Http::response(['message' => 'not found'], 404) : Http::response([
                    'definition' => ['id' => (int) $query['definition_id'], 'system_id' => 4, 'column_id' => $def['column_id']],
                    'schema' => ['formSchema' => [], 'fieldSchema' => $def['fields']],
                ]);
            }
            if ($path === '/api/v1/forms/instances/detail') {
                if ($this->detailDown) {
                    return Http::response(['message' => 'query failed'], 500);
                }
                $def = $this->definitions[$company][(int) ($query['definition_id'] ?? 0)] ?? null;
                // 和真的 forms-service 一样（Jdy2FormAccessColumnGuard，复核 R3-01）：带了权限头就必须把定义真正所属的应用和栏目带对
                if ($def !== null && ($request->header('X-Form-Access-Enforce')[0] ?? '') === '1'
                    && ((int) ($query['system_id'] ?? 0) !== 4 || (int) ($query['column_id'] ?? 0) !== (int) $def['column_id'])) {
                    return Http::response(['code' => 'FORM_ACCESS_SCOPE_MISMATCH', 'message' => 'instance access denied'], 403);
                }
                $record = $def === null ? null : ($this->records[$company][$def['column_id']][$query['mongo_instance_id'] ?? ''] ?? null);
                $in = $request->header('X-Form-Created-By-In')[0] ?? '';
                $enforced = ($request->header('X-Form-Access-Enforce')[0] ?? '') === '1';
                $visible = $record !== null && $enforced && ($request->header('X-Form-Can-Read')[0] ?? '') === '1'
                    && ($in === '*' || in_array((string) $record['created_by'], explode(',', $in), true));

                return ! $visible ? Http::response(['message' => 'instance not found'], 404) : Http::response([
                    'mongo_instance_id' => $query['mongo_instance_id'], 'definition_id' => (int) $query['definition_id'],
                    'status' => $record['status'], 'created_by' => $record['created_by'],
                    'root_values' => $record['root_values'], 'subform_values' => $record['subform_values'],
                ]);
            }
            if ($path === '/api/v1/internal/docgen/lookup-candidates' && $request->method() === 'POST') {
                return $this->lookupCandidates($request);
            }
            if ($path === '/api/v1/forms/instances' && $request->method() === 'GET') {
                // 和真的列表接口一样：按栏目列（不分定义的版本）、新的在前、带数据范围的头才给看、一页最多 100 条
                $this->listCalls[] = ['company' => $company, 'user' => $user, 'query' => $query];
                if ($this->listDown) {
                    return Http::response(['message' => 'query failed'], 500);
                }
                $def = $this->definitions[$company][(int) ($query['definition_id'] ?? 0)] ?? null;
                // 和真的 forms-service 一样（Jdy2FormAccessColumnGuard，复核 R3-01）：带了权限头就必须把定义真正所属的应用和栏目带对
                if ($def !== null && ($request->header('X-Form-Access-Enforce')[0] ?? '') === '1'
                    && ((int) ($query['system_id'] ?? 0) !== 4 || (int) ($query['column_id'] ?? 0) !== (int) $def['column_id'])) {
                    return Http::response(['code' => 'FORM_ACCESS_SCOPE_MISMATCH', 'message' => 'instance access denied'], 403);
                }
                $readable = ($request->header('X-Form-Access-Enforce')[0] ?? '') === '1' && ($request->header('X-Form-Can-Read')[0] ?? '') === '1'
                    && ($request->header('X-Form-Created-By-In')[0] ?? '') === '*';
                $rows = [];
                $n = 0;
                foreach ($def === null || ! $readable ? [] : ($this->records[$company][$def['column_id']] ?? []) as $id => $record) {
                    $rows[] = [
                        'mongo_instance_id' => (string) $id, 'definition_id' => (int) $query['definition_id'], 'status' => $record['status'],
                        'created_by' => $record['created_by'], 'created_at' => sprintf('2026-12-01T00:00:%02d+00:00', $n++),
                        'root_values' => $record['root_values'], 'subforms' => [],
                    ];
                }
                $rows = array_reverse($rows);
                $perPage = min(100, max(1, (int) ($query['per_page'] ?? 20)));
                $page = max(1, (int) ($query['page'] ?? 1));

                return Http::response([
                    'items' => array_slice($rows, ($page - 1) * $perPage, $perPage),
                    'pagination' => ['total' => count($rows), 'page' => $page, 'per_page' => $perPage, 'last_page' => max(1, (int) ceil(count($rows) / $perPage))],
                ]);
            }
            if ($path === '/api/v1/internal/docgen/instances/fields' && $request->method() === 'PATCH') {
                // 和 overlay 的 DocgenWritebackController 一样：只认内部口令；企业号在请求体里；
                // 记录要在这个栏目里；只能写主表的只读字段；值本来就是这个的不算改了
                if (($request->header('X-Docgen-Internal-Token')[0] ?? '') !== self::TOKEN) {
                    return Http::response(['message' => 'forbidden'], 403);
                }
                $data = $request->data();
                $this->writes[] = $data;
                if ($this->writeDown) {
                    return Http::response(['code' => 'DOCGEN_UNAVAILABLE', 'message' => '回写失败，请稍后重试'], 503);
                }
                $c = (int) ($data['company_id'] ?? 0);
                $column = (int) ($data['column_id'] ?? 0);
                $def = $this->definitions[$c][(int) ($data['definition_id'] ?? 0)] ?? null;
                if ($def === null || $def['column_id'] !== $column) {
                    return Http::response(['code' => 'DOCGEN_INVALID', 'reason' => 'definition', 'message' => '表单定义不是这个栏目的'], 422);
                }
                $recordId = (string) ($data['record_id'] ?? '');
                if (! isset($this->records[$c][$column][$recordId]) || $this->records[$c][$column][$recordId]['status'] === 'deleted') {
                    return Http::response(['code' => 'DOCGEN_NOT_FOUND', 'reason' => 'not_found', 'message' => '记录不存在或已删除'], 404);
                }
                $byId = array_column($def['fields'], null, 'id');
                $changed = [];
                foreach ((array) ($data['set'] ?? []) as $code => $value) {
                    $field = $byId[$code] ?? null;
                    $parent = $field === null ? null : ($byId[$field['parentId'] ?? ''] ?? null);
                    $readonly = $field !== null && (($field['readonly'] ?? false) === true || ($parent['readonly'] ?? false) === true);
                    if ($field === null || ($parent['type'] ?? '') === 'subform' || ! $readonly) {
                        return Http::response(['code' => 'DOCGEN_INVALID', 'reason' => 'field', 'message' => "「{$code}」不是只读字段，不能由程序回写"], 422);
                    }
                    if (($this->records[$c][$column][$recordId]['root_values'][$code] ?? null) !== $value) {
                        $changed[] = $code;
                    }
                    $this->records[$c][$column][$recordId]['root_values'][$code] = $value;
                }

                return Http::response(['ok' => true, 'changed' => $changed, 'unchanged' => array_values(array_diff(array_keys((array) $data['set']), $changed))]);
            }
            if ($path === '/api/v1/internal/docgen/instances' && $request->method() === 'POST') {
                if (($request->header('X-Docgen-Internal-Token')[0] ?? '') !== self::TOKEN) {
                    return Http::response(['message' => 'forbidden'], 403);
                }
                $data = $request->data();
                $this->creates[] = $data;
                $mode = $this->nextCreate;
                $this->nextCreate = null;
                if ($mode === 'uncertain') {
                    return Http::response(['code' => 'DOCGEN_UNCERTAIN'], 409);
                }
                if ($mode === 'in_progress') {
                    return Http::response(['code' => 'DOCGEN_IN_PROGRESS'], 409);
                }
                if ($mode === 'invalid') {
                    return Http::response(['code' => 'DOCGEN_INVALID', 'message' => '「隐患位置」不能超过 100 个字符'], 422);
                }
                if ($mode === 'down') {
                    return Http::response(['code' => 'DOCGEN_UNAVAILABLE'], 503);
                }
                $c = (int) $data['company_id'];
                if (isset($this->idem[$c][$data['idem_key']])) {
                    return Http::response(['mongo_instance_id' => $this->idem[$c][$data['idem_key']], 'replayed' => true, 'approval' => null]);
                }
                $id = sprintf('%024x', ++$this->seq + 0xabc000);
                $this->idem[$c][$data['idem_key']] = $id;
                $def = $this->definitions[$c][(int) $data['definition_id']] ?? ['column_id' => 0];
                $this->records[$c][$def['column_id']][$id] = [
                    'created_by' => (int) $data['created_by'], 'status' => 'submitted',
                    'root_values' => (array) $data['root_values'] + ['hazard_no' => 'HD'.$this->seq],
                    'subform_values' => is_array($data['subform_values'] ?? null) ? $data['subform_values'] : [],
                ];

                return Http::response(['mongo_instance_id' => $id, 'replayed' => false, 'approval' => ['started' => true]], 201);
            }
        }

        // 上游自己的审批详情接口：不是参与人（发起人、有任务的人）回 404
        if (($url['host'] ?? '') === 'workflow.test' && preg_match('#^/api/v1/approval-runtime/instances/(\d+)$#', $path, $m)) {
            $company = (int) ($request->header('X-Company-Id')[0] ?? 0);
            $user = (int) ($request->header('X-User-Id')[0] ?? 0);
            foreach ($this->finished[$company][(int) ($query['system_id'] ?? 0)] ?? [] as $row) {
                if ($row['id'] === (int) $m[1] && ($row['initiator_id'] === $user || in_array($user, $row['participants'] ?? [], true))) {
                    return Http::response(['id' => $row['id'], 'column_id' => $row['column_id'], 'form_instance_id' => $row['form_instance_id'], 'form_data' => ['secret' => 'x']]);
                }
            }

            return Http::response(['message' => 'approval instance not found'], 404);
        }
        if (($url['host'] ?? '') === 'workflow.test' && $path === '/api/v1/internal/docgen/finished-instances') {
            if (($request->header('X-Docgen-Internal-Token')[0] ?? '') !== self::TOKEN) {
                return Http::response(['message' => 'forbidden'], 403);
            }
            $this->workflowQueries[] = $query;
            if ($this->workflowDown) {
                return Http::response(['code' => 'QUERY_FAILED'], 503);
            }
            // 和真的入口一样：按企业、系统、栏目、状态、往回看多久来过滤，按 (updated_at, id) 排，翻页
            $columns = array_map('intval', explode(',', (string) ($query['column_ids'] ?? '')));
            $statuses = explode(',', (string) ($query['statuses'] ?? ''));
            $since = time() - (int) ($query['lookback'] ?? 0);
            $rows = array_values(array_filter(
                $this->finished[(int) ($query['company_id'] ?? 0)][(int) ($query['system_id'] ?? 0)] ?? [],
                static fn (array $r): bool => in_array($r['column_id'], $columns, true) && in_array($r['status'], $statuses, true) && $r['ended_ts'] >= $since,
            ));
            usort($rows, static fn (array $a, array $b): int => [$a['updated_at'], $a['id']] <=> [$b['updated_at'], $b['id']]);
            if (isset($query['after_updated_at'])) {
                $after = [(string) $query['after_updated_at'], (int) ($query['after_id'] ?? 0)];
                $rows = array_values(array_filter($rows, static fn (array $r): bool => [$r['updated_at'], $r['id']] > $after));
            }
            $limit = (int) ($query['limit'] ?? 200);
            $page = array_slice($rows, 0, $limit);
            $last = $page === [] ? null : $page[count($page) - 1];

            return Http::response([
                'now_ts' => time(),
                'items' => $page,
                'next' => count($rows) > $limit && $last !== null ? ['after_updated_at' => $last['updated_at'], 'after_id' => $last['id']] : null,
            ]);
        }

        return Http::response(['message' => 'unexpected call: '.$request->url()], 500);
    }
}
