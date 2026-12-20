<?php

namespace App\Domain\Rules;

use App\Domain\Rules\RuleTypes as T;

/**
 * 企业「从模板添加」用的规则模板（契约 30 · 2.7）。不入库，选了才建成企业规则。
 *
 * enforced（「程序会检查」）只有两种来源，不能手写：
 *   1. 类型 + 参数能被 RuleChecker 机检 → 由 RuleTypes::checkable() 算出来。这类模板的说明只写程序真会查的那部分，不多写一句；
 *   2. guard：程序里本来就有硬约束，跟这条规则开没开无关。GUARDS 里逐条写明约束在哪段代码，有用例对着验。
 * 其余都是「提醒 AI 遵守」。
 *
 * 写模板的约定：普通管理员看得懂；一条只说一件事；互不重复、互不矛盾（全选也能一起用）；code 定了就不改（去重靠它）。
 */
final class RuleTemplates
{
    public const GROUPS = [
        'safety' => '发布与安全',
        'naming' => '命名',
        'field' => '字段',
        'approval' => '审批',
        'print' => '打印',
        'dashboard' => '看板报表',
        'access' => '数据与权限',
        'ai' => '自定义页面与 AI 做法',
    ];

    /** guard => 由哪段代码保证 */
    public const GUARDS = [
        // AI 的回合里碰不到发布 / 同步 / 写数据的客户端（TenantWriter、AiRunClient、Data\FormsClient 都会拒绝）
        'ai_cannot_publish' => 'App\Domain\Actions\AiFlowGuard',
        'ai_cannot_write_data' => 'App\Domain\Actions\AiFlowGuard',
        // 没通过检查的系统领不到发布任务
        'publish_needs_precheck' => 'App\Domain\Generation\Import\ImportRunService',
        // 没有明确范围的改 / 删不出确认卡；一次最多 50 条
        'no_unbounded_change' => 'App\Domain\Actions\Data\Conditions',
        'change_limit' => 'App\Domain\Actions\Data\RecordPlanner',
        // 已提交审批的单据不改不删
        'no_flow_record_change' => 'App\Domain\Actions\Data\RecordPlanner',
    ];

    /** @var list<array<string, mixed>>|null */
    private static ?array $items = null;

    /** @return list<array{key: string, label: string}> */
    public static function groups(): array
    {
        $out = [];
        foreach (self::GROUPS as $key => $label) {
            $out[] = ['key' => $key, 'label' => $label];
        }

        return $out;
    }

    /** @return list<array{code: string, group: string, type: string, title: string, content: string, params: array<string, mixed>, stages: list<string>, guard: ?string, enforced: bool}> */
    public static function all(): array
    {
        if (self::$items !== null) {
            return self::$items;
        }

        $out = [];
        foreach (self::definitions() as $group => $rows) {
            foreach ($rows as $row) {
                [$code, $type, $title, $content] = $row;
                $params = RuleTypes::normalize($type, $row[4] ?? []);
                $guard = $row['guard'] ?? null;
                $item = [
                    'code' => $code, 'group' => $group, 'type' => $type, 'title' => $title, 'content' => $content,
                    'params' => $params, 'stages' => $row['stages'] ?? [], 'guard' => $guard,
                ];
                $item['enforced'] = $guard !== null || RuleTypes::checkable($item);
                $out[] = $item;
            }
        }

        return self::$items = $out;
    }

    /** @return array<string, mixed>|null */
    public static function find(string $code): ?array
    {
        foreach (self::all() as $item) {
            if ($item['code'] === $code) {
                return $item;
            }
        }

        return null;
    }

    /** 从这个模板加的规则，程序会不会检查 */
    public static function guarded(?string $code): bool
    {
        return $code !== null && $code !== '' && (self::find($code)['guard'] ?? null) !== null;
    }

    /** @return array<string, list<array<int|string, mixed>>> */
    private static function definitions(): array
    {
        $flow = ['stages' => ['outline', 'artifacts']];
        $fields = ['stages' => ['fields']];
        $artifacts = ['stages' => ['artifacts']];
        $early = ['stages' => ['clarify', 'outline']];

        return [
            'safety' => [
                ['safe.no_auto_publish', T::OTHER, '不要 AI 自动发布', '系统只能由人点「发布」上线，AI 不能自己发布。', 'guard' => 'ai_cannot_publish', 'stages' => ['clarify']],
                ['safe.no_auto_sync', T::OTHER, '改动不自动同步到正式系统', '已经上线的系统，AI 改完先停在草稿里，由人点「同步」后才会影响正在使用的系统。', 'guard' => 'ai_cannot_publish', 'stages' => ['clarify']],
                ['safe.check_before_publish', T::OTHER, '发布前必须人工检查', '没有通过「检查」的系统发不出去，也只能由人点「发布」；点之前请人工看一遍检查结果。', 'guard' => 'publish_needs_precheck', 'stages' => ['clarify']],
                ['safe.data_needs_confirm', T::OTHER, '改业务数据前必须由人确认', 'AI 新增、修改、删除业务数据前，要先列出会动哪些记录，由人点「确认执行」后才动。', 'guard' => 'ai_cannot_write_data', 'stages' => ['clarify']],
                ['safe.no_bulk_delete', T::OTHER, '不接受「全部删除」这类要求', '没有说清楚是哪些记录的批量修改和删除，AI 一律不做，要先问清范围。', 'guard' => 'no_unbounded_change', 'stages' => ['clarify']],
                ['safe.batch_limit', T::OTHER, '一次最多改 50 条数据', '通过对话修改或删除数据，一次不超过 50 条，超过的要分批。', 'guard' => 'change_limit', 'stages' => ['clarify']],
                ['safe.no_touch_flow_records', T::OTHER, '已提交审批的单据不许改', '已经提交审批的单据，不能通过对话修改或删除。', 'guard' => 'no_flow_record_change', 'stages' => ['clarify']],
                ['safe.keep_existing', T::OTHER, '不擅自删除已有的表单和字段', '调整系统时，用户没有明说要删的表单和字段一律保留；觉得多余的先提出来，由用户决定。'],
                ['safe.explain_impact', T::OTHER, '改动要说明影响', '改了表单、审批或报表后，用一两句话说明影响到哪些地方。'],
                ['safe.no_fake_real_data', T::OTHER, '示例内容不写真实个人信息', '举例、说明和示例内容里不出现真实的姓名、手机号、身份证号和银行卡号。'],
            ],
            'naming' => [
                ['name.form_max', T::NAMING, '表单名不超过 12 个字', '表单名称不超过 12 个字。', ['target' => 'form', 'max_length' => 12]],
                ['name.field_max', T::NAMING, '字段名不超过 15 个字', '字段名称不超过 15 个字，说明文字写到字段提示里。', ['target' => 'field', 'max_length' => 15]],
                ['name.app_max', T::NAMING, '系统名不超过 15 个字', '系统名称不超过 15 个字。', ['target' => 'app', 'max_length' => 15]],
                ['name.no_test_words', T::FORBIDDEN, '名称里不出现测试字样', '系统、表单和字段的名称里不出现「测试」「临时」「demo」。', ['words' => ['测试', '临时', 'demo']]],
                ['name.no_numbering', T::FORBIDDEN, '名称里不带「新建」「副本」', '系统和表单的名称里不出现「新建」「副本」「未命名」。', ['words' => ['新建', '副本', '未命名'], 'targets' => ['form', 'app']]],
                ['name.form_no_symbols', T::NAMING, '表单名不带特殊符号', '表单名称里不出现 # @ * / \\ 这些符号。', ['target' => 'form', 'forbid_chars' => '#@*/\\']],
                ['name.field_no_symbols', T::NAMING, '字段名不带标点', '字段名称里不出现冒号、星号和问号。', ['target' => 'field', 'forbid_chars' => '：:*？?']],
                ['name.use_business_words', T::OTHER, '用业务人员平时的叫法', '名称用业务人员平时说的词，不用英文缩写和技术词。', 'stages' => ['outline', 'fields']],
                ['name.same_thing_same_name', T::OTHER, '同一个东西只用一个名字', '同一个对象在各张表单里叫法一致，比如都叫「客户名称」，不要一处叫「客户」一处叫「单位」。', 'stages' => ['outline', 'fields']],
                ['name.doc_suffix', T::OTHER, '单据和档案一眼分得清', '要走审批的叫「××申请」或「××单」，长期保存资料的叫「××档案」或「××台账」。', 'stages' => ['outline']],
            ],
            'field' => [
                ['field.remark', T::REQUIRED_FIELD, '每张表单都带备注', '每张表单都要有一个「备注」字段，用多行文本。', ['label' => '备注', 'field_type' => 'textarea', 'applies_to' => 'all']],
                ['field.amount_number', T::FIELD_TYPE, '金额用数字填写', '名称里带「金额」的字段一律用数字，不用文本。', ['label_contains' => '金额', 'field_type' => 'number']],
                ['field.quantity_number', T::FIELD_TYPE, '数量用数字填写', '名称里带「数量」的字段一律用数字，不用文本。', ['label_contains' => '数量', 'field_type' => 'number']],
                ['field.price_number', T::FIELD_TYPE, '单价用数字填写', '名称里带「单价」的字段一律用数字，不用文本。', ['label_contains' => '单价', 'field_type' => 'number']],
                ['field.date_control', T::FIELD_TYPE, '日期用日期控件', '名称里带「日期」的字段一律用日期控件，不让人手写。', ['label_contains' => '日期', 'field_type' => 'date_time']],
                ['field.photo_image', T::FIELD_TYPE, '照片用图片上传', '名称里带「照片」的字段一律用图片上传。', ['label_contains' => '照片', 'field_type' => 'image_upload']],
                ['field.attachment_upload', T::FIELD_TYPE, '附件用文件上传', '名称里带「附件」的字段一律用文件上传。', ['label_contains' => '附件', 'field_type' => 'attachment']],
                ['field.contract_no', T::REQUIRED_FIELD, '合同类表单都带合同编号', '名称里带「合同」的表单都要有「合同编号」字段。', ['label' => '合同编号', 'form_name_contains' => '合同']],
                ['field.customer_name', T::REQUIRED_FIELD, '客户类表单都带客户名称', '名称里带「客户」的表单都要有「客户名称」字段。', ['label' => '客户名称', 'form_name_contains' => '客户']],
                ['field.equipment_no', T::REQUIRED_FIELD, '设备类表单都带设备编号', '名称里带「设备」的表单都要有「设备编号」字段。', ['label' => '设备编号', 'form_name_contains' => '设备']],
                ['field.fixed_choice_select', T::OTHER, '选项固定的用下拉', '内容固定就那么几种的（状态、类型、级别等）做成下拉或单选，不让人手写。'] + $fields,
                ['field.other_option', T::OTHER, '选项里留一个「其他」', '选项列不全的下拉和单选，最后加一个「其他」，并配一个说明字段。'] + $fields,
                ['field.required_min', T::OTHER, '必填项只留关键的', '只把没有它就办不了事的字段设为必填，每张表单的必填项尽量不超过 8 个。'] + $fields,
                ['field.unit_in_name', T::OTHER, '数字字段写明单位', '重量、长度、时长这类数字，在字段名后面带上单位，比如「重量（千克）」。'] + $fields,
                ['field.auto_calc', T::OTHER, '能算出来的不让人填', '合计、小计、天数这类能算出来的字段设成自动计算。'] + $fields,
                ['field.order_by_fill', T::OTHER, '字段按填写顺序排', '先填基本信息，再填明细，最后是附件和备注；相关的字段放在一起。'] + $fields,
                ['field.detail_table', T::OTHER, '多条明细用明细表', '一张单子里要填多行的内容（物料、费用、人员等）用明细表，不要排成「物料1、物料2」。'] + $fields,
                ['field.pick_not_retype', T::OTHER, '已有资料用选择，不重复填', '客户、供应商、物料这些已经建过档案的，用「选择数据」从档案里带出来，不让人再打一遍。'] + $fields,
            ],
            'approval' => [
                ['flow.two_levels_amount', T::FLOW, '带金额的单据至少两级审批', '流程表单里有名称带「金额」的字段时，审批至少两级。', ['field_label_contains' => '金额', 'min_approval_nodes' => 2]],
                ['flow.applicant', T::REQUIRED_FIELD, '流程表单都带申请人', '每张流程表单都要有「申请人」字段，用成员选择。', ['label' => '申请人', 'field_type' => 'member_picker', 'applies_to' => 'flow_form']],
                ['flow.department', T::REQUIRED_FIELD, '流程表单都带申请部门', '每张流程表单都要有「申请部门」字段，用部门选择。', ['label' => '申请部门', 'field_type' => 'department_picker', 'applies_to' => 'flow_form']],
                ['flow.apply_date', T::REQUIRED_FIELD, '流程表单都带申请日期', '每张流程表单都要有「申请日期」字段，用日期控件。', ['label' => '申请日期', 'field_type' => 'date_time', 'applies_to' => 'flow_form']],
                ['flow.reason', T::REQUIRED_FIELD, '流程表单都写申请事由', '每张流程表单都要有「申请事由」字段，用多行文本。', ['label' => '申请事由', 'field_type' => 'textarea', 'applies_to' => 'flow_form']],
                ['flow.big_amount', T::OTHER, '大额多加一级领导审批', '单据金额超过 10000 元时，再多加一级分管领导审批。'] + $flow,
                ['flow.finance_last', T::OTHER, '花钱的单据要过财务', '报销、付款、借款、采购这类单据，部门负责人审批后要经过财务审核。'] + $flow,
                ['flow.dept_head_first', T::OTHER, '先由部门负责人审批', '第一级审批人是申请人所在部门的负责人。'] + $flow,
                ['flow.no_self_approve', T::OTHER, '不能自己审批自己', '审批人碰上申请人本人时，转给他的上级处理。'] + $flow,
                ['flow.by_position', T::OTHER, '审批人按岗位设，不写死人名', '审批人用部门负责人、角色来设，不指定某个人的名字，换人时不用改流程。'] + $flow,
                ['flow.max_five', T::OTHER, '审批最多五级', '一条审批流不超过五级，超过的改成抄送。'] + $flow,
                ['flow.return_reason', T::OTHER, '退回要写原因', '审批人退回或拒绝时要填写原因。'] + $flow,
                ['flow.leave_by_days', T::OTHER, '请假按天数分级', '请假 3 天以内由部门负责人批，超过 3 天再加一级分管领导。'] + $flow,
                ['flow.only_when_needed', T::OTHER, '只登记不决策的不走审批', '台账、档案、日常登记这类不需要谁拍板的，用普通表单，不设审批。', 'stages' => ['outline']],
            ],
            'print' => [
                ['print.flow_forms', T::OTHER, '要签字存档的单据都能打印', '报销单、合同审批单、出入库单这类要签字存档的单据，都配一个打印样式。'] + $artifacts,
                ['print.a4', T::OTHER, '打印按 A4 纸排版', '打印样式按 A4 纸竖版设计，内容尽量排在一页内。'] + $artifacts,
                ['print.header', T::OTHER, '打印件上有单据名称和编号', '打印件顶部居中写单据名称，右上角写单据编号。'] + $artifacts,
                ['print.sign_area', T::OTHER, '打印件留签字位置', '打印件底部留出经办人、审核人的签字和日期位置。'] + $artifacts,
                ['print.approval_trace', T::OTHER, '打印件带审批意见', '走审批的单据，打印件上列出每一级审批人的意见和时间。'] + $artifacts,
                ['print.amount_cn', T::OTHER, '打印件金额带大写', '涉及付款的单据，打印件上的合计金额同时写大写。'] + $artifacts,
                ['print.detail_total', T::OTHER, '打印明细带合计行', '有明细表的单据，打印时明细表最后一行是合计。'] + $artifacts,
            ],
            'dashboard' => [
                ['dash.at_least_one', T::DASHBOARD, '每套系统至少一个看板', '每套系统至少有 1 个看板。', ['min_dashboards' => 1]],
                ['dash.three_charts', T::DASHBOARD, '看板至少三张图', '看板里的柱状图、折线图、饼图合计至少 3 张。', ['min_charts' => 3]],
                ['dash.key_numbers_first', T::OTHER, '关键数字放最上面', '看板最上面一排放最关心的几个数字，比如本月总额、待处理数量，下面再放图。'] + $artifacts,
                ['dash.month_trend', T::OTHER, '看板带按月趋势', '看板里要有一张按月的变化趋势图，能看出涨跌。'] + $artifacts,
                ['dash.todo_visible', T::OTHER, '看板能看到没办完的事', '看板上能看到还没处理完的、快到期的和已经超期的数量。'] + $artifacts,
                ['dash.by_department', T::OTHER, '能按部门对比', '业务数据能按部门或负责人对比。'] + $artifacts,
                ['dash.real_fields_only', T::OTHER, '图表只用系统里有的数据', '图表里的每个数字都来自系统里真实存在的字段，没有的数据不画图，也不编数字。'] + $artifacts,
                ['dash.pie_limit', T::OTHER, '饼图不超过 8 块', '分类多于 8 个时用柱状图，不用饼图。'] + $artifacts,
            ],
            'access' => [
                ['access.own_data', T::OTHER, '普通员工只看自己的数据', '设计权限时，默认普通员工只看自己提交的记录，部门负责人看本部门的。'] + $early,
                ['access.sensitive_split', T::OTHER, '工资等敏感信息单独放', '工资、身份证号、银行卡号放在单独的表单里，只给指定人员看，不和普通资料放一张表。'] + $early,
                ['access.master_by_admin', T::OTHER, '基础资料由专人维护', '客户、供应商、物料、部门这类基础资料由指定人员维护，其他人只能选用。'] + $early,
                ['access.id_card_min', T::OTHER, '不用的个人信息不收集', '只收集办这件事必需的个人信息；用不上的身份证号、家庭住址等不要做成字段。'] + $fields,
                ['access.one_source', T::OTHER, '同一份资料只存一处', '同一份资料只在一张表单里维护，其他地方引用它，不重复建表。'] + $early,
                ['access.status_field', T::OTHER, '有进度的业务都带状态', '订单、工单、项目这类有进度的业务，都要有「状态」字段，能看出办到哪一步。'] + $fields,
                ['access.stop_not_delete', T::OTHER, '停用代替删除', '档案类资料加一个「是否启用」，不用了就停用，不直接删，保证以前的单据还查得到。'] + $fields,
                ['access.responsible', T::OTHER, '每条业务都有负责人', '客户、项目、任务这类要跟进的业务，都要有「负责人」字段。'] + $fields,
            ],
            'ai' => [
                ['ai.custom_page_limit', T::CUSTOM_PAGE, '自定义页面最多 3 个', '一套系统里自定义页面不超过 3 个。', ['max_pages' => 3]],
                ['ai.standard_first', T::OTHER, '能用标准功能就不做自定义页面', '表单、审批、看板、打印能做到的，不另做自定义页面。', 'stages' => ['fit', 'custom_page']],
                ['ai.page_mobile', T::OTHER, '自定义页面手机上也能用', '自定义页面在手机上也要能正常看和填。', 'stages' => ['custom_page']],
                ['ai.ask_when_unclear', T::OTHER, '没说清楚的先问', '影响业务做法的地方没说清楚时先问用户，不要自己猜；能合理默认的写明默认成了什么。', 'stages' => ['clarify']],
                ['ai.few_questions', T::OTHER, '一次最多问 5 个问题', '问用户问题时一次不超过 5 个，每个都给出可选答案。', 'stages' => ['clarify']],
                ['ai.start_small', T::OTHER, '先做够用的，不贪多', '先做用户提到的功能，其他规则没要求、用户也没提的功能只给建议，不直接加进去。'] + $early,
                ['ai.form_count', T::OTHER, '表单不要拆得太碎', '一次能填完的内容放在一张表单里，不为了分类拆成好几张。', 'stages' => ['outline']],
                ['ai.follow_files', T::OTHER, '有附件就照附件来', '用户给了表格或文档时，字段、选项和顺序以附件为准；和命名规则冲突的，按规则改名并说明。', 'stages' => ['clarify', 'outline', 'fields']],
                ['ai.say_cannot', T::OTHER, '做不到的直接说', '系统做不到的要求直接说明做不到，并给出替代做法，不要含糊带过。', 'stages' => ['clarify', 'fit']],
            ],
        ];
    }
}
