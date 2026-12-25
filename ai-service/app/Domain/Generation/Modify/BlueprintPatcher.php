<?php

namespace App\Domain\Generation\Modify;

use App\Domain\Generation\Artifacts\ApprovalFlowBuilder;
use App\Domain\Generation\Artifacts\DataFlowBuilder;
use App\Domain\Generation\Artifacts\DataFlowCatalog;
use App\Domain\Generation\Artifacts\PageBuilder;
use App\Domain\Generation\Artifacts\PatternCatalog;
use App\Domain\Generation\Artifacts\PrintLayout;
use App\Domain\Generation\Artifacts\PrintTemplateBuilder;
use App\Domain\Generation\Artifacts\RankingDataFlows;
use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Contract\FieldCodeGenerator;
use App\Domain\Generation\Contract\FieldMutator;
use App\Domain\Generation\Contract\FieldNormalizer;
use App\Domain\Generation\Contract\FieldTypeVocabulary;
use App\Domain\Generation\Contract\FormDocumentFactory;
use App\Domain\Generation\Contract\ValidationIssue;
use App\Domain\Generation\Contract\ValidationResult;
use App\Tools\Definition\ToolDefinition;

/**
 * 把一组操作应用到蓝图上。
 *
 * 这里是 AI 修改能力的安全边界：模型能表达的每一种改动都必须在这个类里有一段
 * 对应的、写死了约束的代码。模型给不出的东西（比如直接改字段 code、直接塞一份
 * 手写的审批流 JSON）就是改不了的，哪怕它在 reply 里说自己改了。
 *
 * 三条贯穿全类的规则：
 *  1. 字段 id 只增不改。已发布的系统里，字段 id 是打印模板绑定和审批条件引用的
 *     锚点，改一个 id 等于把所有引用悄悄指空。
 *  2. 被直接编辑过的审批流打上 __frozen，后续确定性重展开时原样保留 —— 否则
 *     「把第二级改成安全管理员」会在下一次重展开时被骨架原样覆盖回去。
 *  3. 任何拒绝都要留一条给用户看得懂的 note，不能静默丢弃。
 */
class BlueprintPatcher
{
    /** update_field 的 set 认的属性（FieldMutator 和这里一起处理的） */
    private const FIELD_SET_KEYS = ['label', 'required', 'readonly', 'visible', 'description', 'span', 'type', 'options', 'options_from', 'format', 'semantic', 'precision', 'relation', 'default', 'voiceInput'];

    /** 语音输入（说话转文字）能开的类型：单行文本、多行文本，和前端 views/voice-input/shared/voice.ts 一致 */
    public const VOICE_INPUT_TYPES = ['input_text', 'textarea'];

    /** 模型常写的语音输入别名 → voiceInput */
    private const VOICE_INPUT_ALIASES = ['voice_input', 'voice', 'speechInput', 'speech_input', 'speechToText', 'speech_to_text', 'asr', '语音输入', '语音转文字'];

    /**
     * 平台表单设计器里有、但对话里还没开放的设置：驳回时不能说「平台不支持」（会话 120 前后用户被这句话误导），
     * 要说「对话里改不了，发布后在表单设计器里设」。
     */
    private const DESIGNER_ONLY_KEYS = [
        'placeholder' => '提示文字', 'maxLength' => '最多字数', 'max_length' => '最多字数', 'rows' => '显示行数',
        'unique' => '字段唯一', 'isUnique' => '字段唯一', 'allowWeekdaysOnly' => '只能选工作日',
        'enableMinTime' => '最早可选日期', 'enableMaxTime' => '最晚可选日期', 'minTime' => '最早可选日期', 'maxTime' => '最晚可选日期',
        'showThousandsSeparator' => '千分位', 'keepDecimalDigits' => '保留小数位', 'enableOptionColor' => '选项颜色', 'direction' => '选项排列方向',
    ];

    /** 驳回原因里带上它，ModifyService 认出「又在设不存在的属性」 */
    public const UNSUPPORTED_MARK = '这一项没有改';

    /** 「手机上一页太长 / 要折叠 / 分页」：平台没有这种开关，能做的就这几样 */
    public const LAYOUT_HINT = '用户嫌页面太长、手机上要一直往下划、想折叠或分页时，平台没有折叠、分页、分步填写的属性，真实做法只有：'
        .'① reorder_fields 把常填的几项挪到最前面；② add_field 加 type=divider 的分割线，把页面分成几段（label 写段名）；'
        .'③ update_field 把不常用的项设 required=false，确实用不上的设 visible=false；④ 明细（subform）本身不能折叠，列太多就把不常填的列设成选填或不显示。'
        .'挑一两样做，并在 reply 里说清楚做了哪样、平台没有折叠开关。';

    /** 审批节点的默认按钮，和 Artifacts\ApprovalFlowBuilder::approvalNode 生成的一致 */
    private const DEFAULT_BUTTONS = [
        ['key' => 'approve', 'name' => '同意', 'label' => '同意', 'enabled' => true],
        ['key' => 'reject', 'name' => '拒绝', 'label' => '拒绝', 'enabled' => true],
        ['key' => 'transfer', 'name' => '转交', 'label' => '转交', 'enabled' => true],
    ];

    /** 平台允许的栏目类型 */
    private const NODE_TYPES = ['group', 'form', 'flow_form'];

    /** @var array<int, array{level: string, code: string, message: string}> */
    private array $notes = [];

    /** @var array<string, true> 新增出来、还没有字段的表单 */
    private array $formsAdded = [];

    /** @var array<string, array<string, string>> 同一批里给新表单计划的项：formKey => [模型写的 key / 名字 => 名字] */
    private array $plannedLabels = [];

    /** @var array<string, true> 字段被动过的表单 */
    private array $formsChanged = [];

    /** @var array<string, true> 审批流被直接编辑过的表单 */
    private array $flowsPatched = [];

    private bool $columnsChanged = false;

    private int $applied = 0;

    /**
     * @param  array<int, array{id: int, name: string, version: int, definition: ToolDefinition, has_judgement: bool}>  $tools  企业已发布的 AI 小工具（ToolCatalog::forCompany）
     */
    public function __construct(
        private readonly PatternCatalog $patterns,
        private readonly DataFlowCatalog $dataFlows = new DataFlowCatalog,
        private readonly array $tools = [],
        // 已发布：普通单据不能再改成审批单据（平台的栏目类型建好就定了，同步也不改它）
        private readonly bool $published = false,
    ) {}

    /**
     * @param  array<int, array>  $ops
     * @param  array<string, mixed>  $selection  前端选区 { kind, formKey?, flowCode?, ids[] }；给了就按它做硬边界
     * @return array{
     *     blueprint: Blueprint,
     *     notes: array<int, array>,
     *     applied: int,
     *     effects: array{forms_added: array<int, string>, forms_changed: array<int, string>, flows_patched: array<int, string>, columns_changed: bool},
     *     validation: ValidationResult
     * }
     */
    public function apply(Blueprint $blueprint, array $ops, array $selection = []): array
    {
        $this->notes = [];
        $this->formsAdded = [];
        $this->plannedLabels = [];
        $this->formsChanged = [];
        $this->flowsPatched = [];
        $this->columnsChanged = false;
        $this->applied = 0;

        $validation = new ValidationResult;
        $scope = ModifyScope::fromSelection($blueprint, $selection);
        /** @var array<int, array{0: array, 1: PatchRejectedException}> $pending */
        $pending = [];

        foreach ($ops as $index => $op) {
            if (! is_array($op)) {
                continue;
            }

            try {
                $blueprint = $this->applyOne($blueprint, $scope, $ops, $op);
            } catch (PatchRejectedException $e) {
                $pending[$index] = [$op, $e];
            }
        }

        // 狠测 P2：同一批里后面几步引用的正是前面刚建出来的东西（先转流程单再改节点、先建表再加字段 / 关联、
        // 拆表 = 建新表 + 挪字段），模型排错了先后也不该整批驳回。被拒的在改完的中间蓝图上再试，直到没有进展
        while ($pending !== []) {
            $progress = false;

            foreach ($pending as $index => [$op]) {
                try {
                    $blueprint = $this->applyOne($blueprint, $scope, $ops, $op);
                    unset($pending[$index]);
                    $progress = true;
                } catch (PatchRejectedException $e) {
                    $pending[$index] = [$op, $e];
                }
            }

            if (! $progress) {
                break;
            }
        }

        ksort($pending);

        foreach ($pending as $index => [, $e]) {
            // 复测 F7 · R1：同名字段已经有了——只跳过这一条，同一句里其余照做，回复里照实说一次，不进修复环
            if ($e->skipNote !== null) {
                $this->note('info', 'modify.op_deferred', $e->skipNote);

                continue;
            }
            // 单条越界不该让整批失败：记下来回灌给模型，它还有一轮机会改对
            $validation->add(ValidationIssue::error(
                'modify.rejected',
                $e->getMessage(),
                'ops.'.$index,
                $e->hint,
            ));
        }

        // R2：单据生成规则跟着这一批改动对齐（单据删了整条去掉、字段删了去掉那一处、新加的同名项自动带过去）
        [$blueprint, $docRuleNotes] = \App\Domain\Generation\DocRules\DocRules::settle($blueprint);

        foreach ($docRuleNotes as $docRuleNote) {
            $this->note('info', 'modify.doc_rule_settled', $docRuleNote);
        }

        return [
            'blueprint' => $this->prunePages($this->dropDanglingStepFields($blueprint)),
            'notes' => $this->notes,
            'applied' => $this->applied,
            'effects' => [
                'forms_added' => array_keys($this->formsAdded),
                'forms_changed' => array_keys($this->formsChanged),
                'flows_patched' => array_keys($this->flowsPatched),
                'columns_changed' => $this->columnsChanged,
            ],
            'validation' => $validation,
        ];
    }

    /**
     * 应用一条操作。被拒时把这一条留下的记录（notes、改动标记）退回去，好让它稍后在新的蓝图上重试。
     *
     * @param  array<int, array>  $ops
     *
     * @throws PatchRejectedException
     */
    private function applyOne(Blueprint $blueprint, ?ModifyScope $scope, array $ops, array $op): Blueprint
    {
        $name = (string) ($op['op'] ?? '');
        $saved = [$this->notes, $this->formsAdded, $this->formsChanged, $this->flowsPatched, $this->columnsChanged];

        try {
            $op = $this->resolveRefs($blueprint, $op);
            $this->assertInScope($blueprint, $scope, $ops, $op, $name);
            $next = $this->planOnNewFlowForm($blueprint, $name, $op)
                ?? $this->deferOnNewForm($blueprint, $name, $op)
                ?? $this->dispatch($blueprint, $name, $op);
        } catch (PatchRejectedException $e) {
            [$this->notes, $this->formsAdded, $this->formsChanged, $this->flowsPatched, $this->columnsChanged] = $saved;

            throw $e;
        }

        if ($next === null) {
            return $blueprint;
        }

        $this->applied++;

        return $next;
    }

    /**
     * 模型写的引用对不上编号、但和某一项的 code / 名字一字不差时，换成真正的编号。
     * 只认完全相同，不猜：猜错了改的就是别的栏。
     */
    private function resolveRefs(Blueprint $blueprint, array $op): array
    {
        $formKey = trim((string) ($op['formKey'] ?? ''));

        if ($formKey !== '' && $blueprint->findColumn($formKey) === null) {
            $bare = \App\Support\Text::trim($formKey, " 「」\"'");

            foreach ($blueprint->columns() as $column) {
                if ((string) ($column['name'] ?? '') === $bare) {
                    $op['formKey'] = (string) $column['key'];
                    break;
                }
            }
        }

        $formKey = (string) ($op['formKey'] ?? '');

        if ($formKey === '' || ! $blueprint->isFormColumn($formKey)) {
            return $op;
        }

        $fields = $blueprint->fields($formKey);

        if (isset($op['fieldId']) && is_string($op['fieldId'])) {
            $op['fieldId'] = $this->fieldIdFor($fields, $op['fieldId']);
        }

        if (isset($op['afterFieldId']) && is_string($op['afterFieldId']) && $op['afterFieldId'] !== '') {
            $op['afterFieldId'] = $this->fieldIdFor($fields, $op['afterFieldId']);
        }

        if (isset($op['parentFieldId']) && is_string($op['parentFieldId']) && $op['parentFieldId'] !== '') {
            $op['parentFieldId'] = $this->fieldIdFor($fields, $op['parentFieldId']);
        }

        if (is_array($op['fieldIds'] ?? null)) {
            $op['fieldIds'] = array_map(fn ($id) => is_string($id) ? $this->fieldIdFor($fields, $id) : $id, $op['fieldIds']);
        }

        if (($op['op'] ?? '') === 'set_node_fields' && is_array($op['fields'] ?? null)) {
            foreach ($op['fields'] as $i => $item) {
                if (is_array($item) && is_string($item['fieldId'] ?? null)) {
                    $op['fields'][$i]['fieldId'] = $this->fieldIdFor($fields, $item['fieldId']);
                }
            }
        }

        return $op;
    }

    /** @param array<int, array> $fields */
    private function fieldIdFor(array $fields, string $ref): string
    {
        $ref = trim($ref);

        if ($ref === '' || $this->indexOfField($fields, $ref) !== null) {
            return $ref;
        }

        $bare = \App\Support\Text::trim($ref, " 「」\"'");

        foreach (['code', 'label'] as $key) {
            $hits = array_values(array_filter($fields, static fn (array $f): bool => (string) ($f[$key] ?? '') === $bare));

            if (count($hits) === 1) {
                return (string) $hits[0]['id'];
            }
        }

        return $ref;
    }

    /** 驳回时附上这张表现有的项，让模型下一轮直接照抄，不再编 */
    private static function fieldList(array $fields, ?array $types = null, int $limit = 40): string
    {
        $items = [];

        foreach ($fields as $f) {
            if ($types !== null && ! in_array((string) ($f['type'] ?? ''), $types, true)) {
                continue;
            }

            $items[] = ($f['id'] ?? '').'（code='.($f['code'] ?? '').'）「'.($f['label'] ?? '').'」';
        }

        return $items === [] ? '（没有）' : implode('、', array_slice($items, 0, $limit));
    }

    /** 只对已有字段的表单才说得通的字段级操作：同一批刚建的新表单上，记进用途，字段生成时照着建（W3 · 问题 1） */
    private const NEW_FORM_DEFERRABLE = ['update_field', 'remove_field', 'reorder_fields', 'bind_ai_tool', 'unbind_ai_tool', ...Ops\FormOps::OPS];

    /**
     * 同一批里刚 add_form、还没生成字段的单据上的字段级操作。
     *
     * 大系统验证问题 1：「再加一张危化品储存区专项检查单…发现问题要能拍照」，模型在新表上接着排了一条
     * 字段级操作，补丁器回「表单还没有生成字段，改不了」，三轮修正输出一模一样，白花 46 点。
     * 新表的字段本来就是同意后按用途生成的：这里把这条操作要的东西写进用途，照实告诉用户，整批照样成立。
     */
    private function deferOnNewForm(Blueprint $blueprint, string $name, array $op): ?Blueprint
    {
        $formKey = (string) ($op['formKey'] ?? '');

        if (! in_array($name, self::NEW_FORM_DEFERRABLE, true) || ! isset($this->formsAdded[$formKey]) || $blueprint->form($formKey) !== null) {
            return null;
        }

        $column = $blueprint->findColumn($formKey);

        if ($column === null) {
            return null;
        }

        $planned = $this->plannedLabels[$formKey] ?? [];
        $named = static function (mixed $ref) use ($planned): string {
            $ref = trim((string) $ref);

            return $planned[$ref] ?? $ref;
        };
        $set = is_array($op['set'] ?? null) ? $op['set'] : [];

        $want = match ($name) {
            'update_field' => '「'.$named($op['fieldId'] ?? '').'」'.trim(implode('，', array_filter([
                isset($set['label']) ? '叫「'.trim((string) $set['label']).'」' : '',
                isset($set['type']) ? '用'.FieldTypeVocabulary::label((string) $set['type']) : '',
                is_array($set['options'] ?? null) ? '选项：'.implode('/', array_slice(array_map(static fn ($o): string => is_array($o) ? (string) ($o['label'] ?? '') : (string) $o, $set['options']), 0, 8)) : '',
                ($set['required'] ?? null) === true ? '必填' : '',
                isset($set['default']) && is_scalar($set['default']) ? '默认「'.$set['default'].'」' : '',
                isset($set['description']) ? '说明：'.mb_substr((string) $set['description'], 0, 40) : '',
            ]))),
            'remove_field' => '不要「'.$named($op['fieldId'] ?? '').'」',
            'reorder_fields' => '填写顺序：'.implode('、', array_map($named, array_slice(is_array($op['fieldIds'] ?? null) ? $op['fieldIds'] : [], 0, 15))),
            'bind_ai_tool' => '「'.trim((string) ($op['hostLabel'] ?? $named($op['hostFieldId'] ?? '') ?: '图片')).\App\Domain\Generation\ExtWords::of('」上传后要用 AI 小工具识别'),
            'unbind_ai_tool' => '',
            default => Ops\FormOps::describeDeferred($name, $op, $named),
        };

        if (trim($want) === '' || trim($want) === '「」') {
            return $blueprint;
        }

        $columns = $blueprint->columns();

        foreach ($columns as $i => $item) {
            if (($item['key'] ?? '') === $formKey) {
                $purpose = (string) ($item['purpose'] ?? '');
                $columns[$i]['purpose'] = mb_substr(trim($purpose.(str_contains($purpose, '还要：') ? '；' : ' 还要：').$want), 0, 1500);
            }
        }

        $what = $name === 'bind_ai_tool'
            ? '新单据「'.($column['name'] ?? $formKey).'」的填写项还没生成，'.\App\Domain\Generation\ExtWords::of('AI 小工具').'要等填写项生成后再挂：生成完说一句「把识别工具挂到'.trim((string) ($op['hostLabel'] ?? '照片')).'上」就行。'
            : '新单据「'.($column['name'] ?? $formKey).'」的填写项会在生成时按这条要求建：'.$want.'。';
        $this->note($name === 'bind_ai_tool' ? 'warning' : 'info', 'modify.op_deferred', $what);

        return $blueprint->with('columns', $columns);
    }

    /** 审批节点类操作 */
    private const NODE_OPS = ['update_node_approver', 'rename_node', 'insert_node', 'remove_node', 'move_node', 'set_node_fields', 'set_node_rollback'];

    /**
     * 同一批里刚建、还没生成字段的单据上的审批步骤（拆表时「完工」这一张）：现在还没有字段和审批流，
     * 节点改不了，也不该让整批失败。记进单据用途，产物阶段给它选审批时照着配，并照实告诉用户。
     */
    private function planOnNewFlowForm(Blueprint $blueprint, string $name, array $op): ?Blueprint
    {
        $formKey = (string) ($op['formKey'] ?? '');

        if (! in_array($name, self::NODE_OPS, true) || ! isset($this->formsAdded[$formKey]) || $blueprint->form($formKey) !== null) {
            return null;
        }

        $column = $blueprint->findColumn($formKey);

        if ($column === null || ($column['node_type'] ?? '') !== 'flow_form') {
            return null;
        }

        $step = trim((string) ($op['name'] ?? ''));
        $want = match ($name) {
            'insert_node' => '加一步「'.($step !== '' ? $step : '审批').'」',
            'rename_node' => '有一步叫「'.$step.'」',
            'update_node_approver' => '审批人按单据上填的人来',
            'set_node_fields' => '审批那一步能填处理结果',
            'set_node_rollback' => '不合格可以退回',
            default => '',
        };

        if ($want === '') {
            return $blueprint;
        }

        $columns = $blueprint->columns();

        foreach ($columns as $i => $item) {
            if (($item['key'] ?? '') === $formKey) {
                $purpose = (string) ($item['purpose'] ?? '');
                $columns[$i]['purpose'] = mb_substr(trim($purpose.(str_contains($purpose, '审批要求：') ? '；' : ' 审批要求：').$want), 0, 1500);
            }
        }

        // 复测 F6 · 轻微：同一张新单据记了几步（审批人 + 改名）时并成一句，不再一步一整句重复
        $head = '新单据「'.($column['name'] ?? $formKey).'」的填写项还没生成，审批步骤（';
        $merged = false;
        foreach ($this->notes as $i => $n) {
            if (($n['code'] ?? '') === 'modify.flow_deferred' && str_starts_with((string) $n['message'], $head)) {
                $inner = mb_substr((string) $n['message'], mb_strlen($head));
                $inner = mb_substr($inner, 0, (int) mb_strpos($inner, '）会在生成时'));
                if (! str_contains($inner, $want)) {
                    $this->notes[$i]['message'] = $head.$inner.'；'.$want.'）会在生成时一起配上，配好后可以在右边看一眼。';
                }
                $merged = true;
                break;
            }
        }
        if (! $merged) {
            $this->note('warning', 'modify.flow_deferred', $head.$want.'）会在生成时一起配上，配好后可以在右边看一眼。');
        }

        return $blueprint->with('columns', $columns);
    }

    /**
     * 清掉没了依托的页面。
     *
     * 只删不建：页面是产物阶段按报表推导出来的（见 PageBuilder），这里再生成一遍
     * 就会把用户刚删掉的驾驶舱又长回去。但删报表、删表单之后留着一个点开没数据的
     * 入口更糟，所以反过来这一侧必须做。
     */
    private function prunePages(Blueprint $blueprint): Blueprint
    {
        $codes = array_column($blueprint->dataFlows(), 'pattern_code');

        $pages = array_values(array_filter(
            $blueprint->aggregatePages(),
            static fn (array $page): bool => in_array((string) ($page['pattern_code'] ?? ''), $codes, true),
        ));

        // 仪表盘的组件绑在表单上，表单删了这个组件就该走
        // W1：文字组件（分区标题）不绑表单，留着；用到的字段被删了的组件也走（发布时它会取不到数）；
        // 只剩文字组件的看板整块走；剩下的重新排版，不留空洞
        $dashboards = [];
        $widgetsDropped = false;

        foreach ($blueprint->dashboards() as $dashboard) {
            $before = is_array($dashboard['widgets'] ?? null) ? $dashboard['widgets'] : [];
            $widgets = array_values(array_filter(
                $before,
                fn (array $widget): bool => ($widget['kind'] ?? '') === 'text'
                    || ($blueprint->isFormColumn((string) ($widget['column_key'] ?? ''))
                        && \App\Domain\Generation\Artifacts\Dashboard\WidgetSpec::stillValid($blueprint, $widget)),
            ));

            if (count($widgets) !== count($before)) {
                $widgetsDropped = true;
                $widgets = \App\Domain\Generation\Artifacts\Dashboard\DashboardLayout::pack($widgets);
            }

            if (array_filter($widgets, static fn (array $w): bool => ($w['kind'] ?? '') !== 'text') !== []) {
                $dashboards[] = array_replace($dashboard, ['widgets' => $widgets]);
            }
        }

        if (count($pages) === count($blueprint->aggregatePages())
            && count($dashboards) === count($blueprint->dashboards())) {
            return $widgetsDropped ? $blueprint->with('dashboards', $dashboards) : $blueprint;
        }

        $alive = array_merge(
            array_map(static fn (array $p): string => (string) ($p['__columnKey'] ?? ''), $pages),
            array_map(static fn (array $d): string => (string) ($d['__columnKey'] ?? ''), $dashboards),
        );

        $columns = array_values(array_filter(
            $blueprint->columns(),
            static fn (array $column): bool => ! in_array($column['node_type'] ?? '', ['dashboard', 'aggregate'], true)
                || in_array((string) ($column['key'] ?? ''), $alive, true),
        ));

        // 装页面的那两个一级分组是 PageBuilder 摆的，页面删光了分组也得走，
        // 否则目录最上面留着一个点开什么都没有的空壳
        $emptyGroups = [];

        if ($dashboards === []) {
            $emptyGroups[] = PageBuilder::COCKPIT_GROUP_KEY;
        }

        if ($pages === []) {
            $emptyGroups[] = PageBuilder::ANALYTICS_GROUP_KEY;
        }

        if ($emptyGroups !== []) {
            $columns = array_values(array_filter(
                $columns,
                static fn (array $column): bool => ! in_array((string) ($column['key'] ?? ''), $emptyGroups, true),
            ));
        }

        return $blueprint->withMerge([
            'columns' => $columns,
            'dashboards' => $dashboards,
            'aggregate_pages' => $pages,
        ]);
    }

    /**
     * 选区是硬边界，不是建议。
     *
     * 之前选区只写进提示词，模型「顺手」改到选区之外的东西时没人拦，用户的体感就是
     * 「选了也没用」。这里按 op 的目标栏目判定：不在选区（分组展开到后代）里就驳回，
     * 驳回原因回灌给模型重试。两类例外：
     *  - 在选中的分组（或选中表单所在的分组）下新建栏目；
     *  - 带 because 说明的连带改动，且这一批里至少有一条 op 落在选区内 ——
     *    例如「这级审批改成安全管理员」要先在表单上加一个人员字段。
     *
     * @param  array<int, array>  $ops
     */
    private function assertInScope(Blueprint $blueprint, ?ModifyScope $scope, array $ops, array $op, string $name): void
    {
        if ($scope === null) {
            return;
        }

        // 同一批里刚建的表单：建它的那条已经过了选区，往里加字段不算越界
        if (isset($this->formsAdded[(string) ($op['formKey'] ?? '')])) {
            return;
        }

        $verdict = $scope->judge($blueprint, $op, $name);

        if ($verdict === ModifyScope::IN_SCOPE) {
            return;
        }

        $because = trim((string) ($op['because'] ?? ''));

        if ($because !== '' && $scope->anyInScope($blueprint, $ops)) {
            $this->note('warning', 'modify.out_of_scope_linked', '连带改动（选区之外）：'.$because);

            return;
        }

        throw PatchRejectedException::of(
            '操作 '.$name.' 的目标「'.$scope->describeTarget($blueprint, $op).'」不在用户选中的范围内（'.$scope->label().'）。',
            '只改用户选中的对象；如果这一步是为了让选区内的改动成立而必须连带做的，在这条 op 上加 because 字段说明原因。',
        );
    }

    private function dispatch(Blueprint $blueprint, string $name, array $op): ?Blueprint
    {
        return match ($name) {
            'add_group', 'add_form' => $this->addColumn($blueprint, $op, $name === 'add_group'),
            'rename_column' => $this->renameColumn($blueprint, $op),
            'move_column' => $this->moveColumn($blueprint, $op),
            'remove_column' => $this->removeColumn($blueprint, $op),
            'add_field', 'add_subform' => $this->addField($blueprint, $op),
            'update_field' => $this->updateField($blueprint, $op),
            'remove_field' => $this->removeField($blueprint, $op),
            'reorder_fields' => $this->reorderFields($blueprint, $op),
            'set_pattern' => $this->setPattern($blueprint, $op),
            'update_node_approver' => $this->updateNodeApprover($blueprint, $op),
            'rename_node' => $this->renameNode($blueprint, $op),
            'insert_node' => $this->insertNode($blueprint, $op),
            'remove_node' => $this->removeNode($blueprint, $op),
            'move_node' => $this->moveNode($blueprint, $op),
            'set_node_fields' => $this->setNodeFields($blueprint, $op),
            'set_node_rollback' => $this->setNodeRollback($blueprint, $op),
            'convert_to_flow' => $this->convertToFlow($blueprint, $op),
            'regenerate_print' => $this->regeneratePrint($blueprint, $op),
            'regenerate_data_flow' => $this->regenerateDataFlow($blueprint, $op),
            'remove_data_flow' => $this->removeDataFlow($blueprint, $op),
            'bind_ai_tool' => $this->bindAiTool($blueprint, $op),
            'unbind_ai_tool' => $this->unbindAiTool($blueprint, $op),
            // ---- W3 表单 / 审批 / 打印（实现在 Modify/Ops/，这里只分派）----
            'set_formula', 'set_serial_rule', 'set_fill' => Ops\FormOps::apply($this, $blueprint, $name, $op),
            'add_condition_branch', 'set_node_cc', 'set_node_signature', 'set_branch_condition' => Ops\ApprovalOps::apply($this, $blueprint, $name, $op),
            'update_print' => Ops\PrintOps::apply($this, $blueprint, $name, $op),
            // ---- W2 统计报表（实现在 Modify/Ops/ReportOps）----
            'set_report' => Ops\ReportOps::apply($this, $blueprint, $name, $op),
            // ---- W1 驾驶舱 / 看板（实现在 Modify/Ops/DashboardOps.php，这里只分派）----
            'add_widget', 'update_widget', 'remove_widget', 'move_widget', 'set_dashboard_theme',
            'add_dashboard', 'remove_dashboard' => Ops\DashboardOps::apply($blueprint, $name, $op),
            // ---- R2 单据生成规则（实现在 Modify/Ops/DocRuleOps.php，这里只分派）----
            'set_doc_rule', 'remove_doc_rule' => Ops\DocRuleOps::apply($this, $blueprint, $name, $op),
            default => null,
        };
    }

    // ---------- AI 小工具挂载 ----------

    /**
     * ParamSpec 类型 → 设计器控件类型。新建出参目标字段 / 入参承载字段时用。
     *
     * @var array<string, string>
     */
    private const PARAM_FIELD_TYPES = [
        'text' => 'input_text', 'long_text' => 'textarea', 'number' => 'number',
        'date' => 'date_time', 'datetime' => 'date_time', 'boolean' => 'radio',
        'enum' => 'select', 'multi_enum' => 'checkbox',
        'image' => 'image_upload', 'images' => 'image_upload', 'file' => 'attachment', 'files' => 'attachment',
        'member' => 'member_picker', 'department' => 'department_picker', 'table' => 'subform',
    ];

    /** 出参类型 → 能接住它的控件类型（与前端 binding.ts::fieldCanReceiveParam 保持一致） */
    private const PARAM_RECEIVERS = [
        'text' => ['input_text', 'textarea', 'rich_text', 'radio', 'select'],
        'long_text' => ['input_text', 'textarea', 'rich_text'],
        'number' => ['number', 'input_text', 'textarea', 'rich_text'],
        'date' => ['date_time', 'input_text', 'textarea', 'rich_text'],
        'datetime' => ['date_time', 'input_text', 'textarea', 'rich_text'],
        'boolean' => ['input_text', 'textarea', 'rich_text', 'radio', 'select'],
        'enum' => ['radio', 'select', 'input_text', 'textarea', 'rich_text'],
        'multi_enum' => ['checkbox', 'multi_select', 'input_text', 'textarea', 'rich_text'],
        'member' => ['input_text', 'textarea', 'rich_text'],
        'department' => ['input_text', 'textarea', 'rich_text'],
        'table' => ['subform'],
    ];

    /** 入参类型 → 能喂给它的控件类型（与前端 binding.ts::fieldCanFeedParam 保持一致） */
    private const PARAM_FEEDERS = [
        'image' => ['image_upload'], 'images' => ['image_upload'],
        'file' => ['attachment'], 'files' => ['attachment'],
        'text' => ['input_text', 'serial_number', 'textarea', 'rich_text', 'number', 'date_time', 'date_range', 'radio', 'select', 'checkbox', 'multi_select', 'member_picker', 'member_multi', 'department_picker', 'department_multi', 'select_data'],
        'long_text' => ['input_text', 'serial_number', 'textarea', 'rich_text', 'number', 'date_time', 'date_range', 'radio', 'select', 'checkbox', 'multi_select', 'member_picker', 'member_multi', 'department_picker', 'department_multi', 'select_data', 'subform'],
        'number' => ['number'], 'date' => ['date_time'], 'datetime' => ['date_time'],
        'boolean' => [], 'enum' => ['radio', 'select'], 'multi_enum' => ['checkbox', 'multi_select'],
        'member' => ['member_picker', 'member_multi'], 'department' => ['department_picker', 'department_multi'],
        'table' => ['subform'], 'record' => ['select_data'], 'json' => [],
    ];

    /**
     * 把一个已发布的 AI 小工具挂到表单字段上。
     *
     * 产出的是前端 ai-tools/shared/binding.ts 定义的 AiBinding，存在承载字段的
     * specialSettings.aiBindings 里（forms-service 不解析、原样存取；发布时 FormDocumentFactory
     * 只剥 __ 前缀键，这段会原样到设计器）。
     *
     * 没有的字段这里顺手建：主入参没承载字段就新建一个（图片工具 = 图片控件），
     * 出参没有目标就按出参类型新建。字段建出来都是普通字段，用户在设计器里能改能删。
     */
    private function bindAiTool(Blueprint $blueprint, array $op): Blueprint
    {
        [$formKey, $column] = $this->requireForm($blueprint, $op);
        $tool = $this->requireTool($op);
        /** @var ToolDefinition $def */
        $def = $tool['definition'];

        $fields = $blueprint->fields($formKey);
        $createdLabels = [];

        // 1. 主入参 + 承载字段
        $primary = $this->primaryInput($def);
        $hostId = trim((string) ($op['hostFieldId'] ?? ''));
        if ($hostId !== '') {
            $at = $this->indexOfField($fields, $hostId);
            if ($at === null) {
                throw PatchRejectedException::of('表单「'.($column['name'] ?? $formKey)."」里没有字段 {$hostId}。", 'hostFieldId 必须是这张表单字段清单里的 id，或者给 null 让系统新建。');
            }
            $host = $fields[$at];
            if (($host['parentId'] ?? null) !== null) {
                throw PatchRejectedException::of('承载字段不能是子表单里的列。');
            }
            $feeders = self::PARAM_FEEDERS[$primary->type] ?? [];
            if (! in_array((string) ($host['type'] ?? ''), $feeders, true)) {
                throw PatchRejectedException::of(
                    '字段「'.($host['label'] ?? $hostId).'」（'.($host['type'] ?? '').'）喂不了工具的主入参「'.$primary->label.'」（'.$primary->typeLabel().'）。',
                    '换一个类型匹配的字段，或 hostFieldId 给 null 让系统新建。',
                );
            }
        } else {
            $hostLabel = trim((string) ($op['hostLabel'] ?? '')) ?: $primary->label;
            $feeders = self::PARAM_FEEDERS[$primary->type] ?? [];
            // 模型常常只报名字不报 id：先按名字找同类型的已有字段，再看是不是全表唯一的图片字段，都没有才新建
            $hostId = $this->matchFieldByLabel($fields, $hostLabel, $feeders);
            if ($hostId === '' && $primary->isImage()) {
                $hostId = $this->soleTopLevelFieldOfTypes($fields, $feeders);
            }
            if ($hostId === '') {
                $spec = ['key' => $primary->key, 'label' => $hostLabel, 'type' => self::PARAM_FIELD_TYPES[$primary->type] ?? 'input_text', 'required' => false, 'description' => $primary->description];
                [$fields, $host] = $this->appendField($fields, $spec, (string) ($op['afterFieldId'] ?? ''));
                $hostId = (string) $host['id'];
                $createdLabels[] = $hostLabel;
            }
        }

        // 2. 其它入参：模型指了就用，没指的必填项要报出来
        $inputs = [$primary->key => ['source' => 'self']];
        $given = is_array($op['inputs'] ?? null) ? $op['inputs'] : [];
        foreach ($def->inputs as $p) {
            if ($p->key === $primary->key) {
                continue;
            }
            $ref = $given[$p->key] ?? null;
            $fieldId = is_array($ref) ? (string) ($ref['fieldId'] ?? '') : (string) ($ref ?? '');
            if ($fieldId === '' || $fieldId === $hostId) {
                if ($p->required) {
                    throw PatchRejectedException::of("工具「{$tool['name']}」的必填入参「{$p->label}」没有指定来源字段。", 'inputs 里给 "'.$p->key.'": "<fieldId>"。');
                }

                continue;
            }
            $at = $this->indexOfField($fields, $fieldId);
            if ($at === null) {
                throw PatchRejectedException::of("入参「{$p->label}」指向的字段 {$fieldId} 不存在。");
            }
            $src = $fields[$at];
            if (! in_array((string) ($src['type'] ?? ''), self::PARAM_FEEDERS[$p->type] ?? [], true)) {
                throw PatchRejectedException::of('字段「'.($src['label'] ?? $fieldId).'」的类型喂不了入参「'.$p->label.'」（'.$p->typeLabel().'）。');
            }
            $inputs[$p->key] = ['source' => 'field', 'fieldId' => $fieldId];
        }

        // 3. 出参 → 目标字段
        $outputs = [];
        $wanted = is_array($op['outputs'] ?? null) ? array_values(array_filter($op['outputs'], 'is_array')) : null;
        if ($def->dynamicOutputs) {
            if ($wanted === null || $wanted === []) {
                throw PatchRejectedException::of("工具「{$tool['name']}」的出参由目标字段决定，outputs 不能为空。", '列出要回填的字段：[{ "targetFieldId": "fld_x" }, ...]。');
            }
            foreach ($wanted as $i => $w) {
                $targetId = trim((string) ($w['targetFieldId'] ?? ''));
                $at = $targetId !== '' ? $this->indexOfField($fields, $targetId) : null;
                if ($at === null) {
                    throw PatchRejectedException::of("outputs 第 ".($i + 1)." 项的目标字段 {$targetId} 不存在。", '动态出参工具只能回填已有字段，先用 add_field 建好再挂。');
                }
                if ($fields[$at]['id'] === $hostId) {
                    throw PatchRejectedException::of('出参不能写回承载字段本身。');
                }
                $key = preg_match('/^[a-z][a-z0-9_]{0,31}$/', (string) ($w['paramKey'] ?? '')) === 1 ? (string) $w['paramKey'] : 'f'.($i + 1);
                $outputs[] = ['paramKey' => $key, 'targetFieldId' => $targetId, 'mode' => $this->writeMode($w)];
            }
        } else {
            $byKey = [];
            foreach ($def->outputs as $p) {
                $byKey[$p->key] = $p;
            }
            // 没给 outputs = 全部出参都要，目标按名字找、找不到就建
            $plan = $wanted ?? array_map(static fn (\App\Tools\Definition\ParamSpec $p): array => ['paramKey' => $p->key, 'targetFieldId' => null], $def->outputs);
            foreach ($plan as $i => $w) {
                $key = (string) ($w['paramKey'] ?? '');
                $p = $byKey[$key] ?? null;
                if ($p === null) {
                    throw PatchRejectedException::of("工具「{$tool['name']}」没有出参 {$key}。", '可选：'.implode(' / ', array_keys($byKey)).'。');
                }
                $targetId = isset($w['targetFieldId']) ? trim((string) $w['targetFieldId']) : '';
                if ($targetId === '') {
                    // 模型没指 id（或只给了 label）：先按名字找同类型的已有字段，避免同名字段建两份
                    $receivers = self::PARAM_RECEIVERS[$p->type] ?? [];
                    $label = trim((string) ($w['label'] ?? ''));
                    $targetId = $label !== '' ? $this->matchFieldByLabel($fields, $label, $receivers) : '';
                    if ($targetId === '') {
                        $targetId = $this->matchFieldByLabel($fields, $p->label, $receivers);
                    }
                    if ($targetId === $hostId) {
                        $targetId = '';
                    }
                }
                if ($targetId !== '') {
                    $at = $this->indexOfField($fields, $targetId);
                    if ($at === null) {
                        throw PatchRejectedException::of("出参「{$p->label}」的目标字段 {$targetId} 不存在。", 'targetFieldId 给 null 让系统新建。');
                    }
                    $target = $fields[$at];
                    if ($target['id'] === $hostId) {
                        throw PatchRejectedException::of('出参不能写回承载字段本身。');
                    }
                    if (! in_array((string) ($target['type'] ?? ''), self::PARAM_RECEIVERS[$p->type] ?? [], true)) {
                        throw PatchRejectedException::of('字段「'.($target['label'] ?? $targetId).'」（'.($target['type'] ?? '').'）接不住出参「'.$p->label.'」（'.$p->typeLabel().'）。', 'targetFieldId 给 null 让系统按出参类型新建。');
                    }
                } else {
                    [$fields, $created] = $this->appendField($fields, $this->fieldSpecForOutput($p), '');
                    $targetId = (string) $created['id'];
                    $createdLabels[] = $p->label;
                }
                $outputs[] = ['paramKey' => $key, 'targetFieldId' => $targetId, 'mode' => $this->writeMode($w)];
            }
        }
        if ($outputs === []) {
            throw PatchRejectedException::of('这次挂载一个出参都没有，没意义。');
        }

        // 4. 写绑定
        $trigger = ($op['trigger'] ?? '') === 'button' ? 'button' : ($primary->isImage() ? 'auto_on_upload' : 'button');
        $binding = [
            'id' => 'aib_'.substr(md5($formKey.'|'.$tool['id'].'|'.$hostId.'|'.count($fields)), 0, 10),
            'toolId' => (int) $tool['id'],
            // 判断类工具锁版本（业务方案 §7.4）：升级要人确认，不跟随最新
            'toolVersion' => ! empty($tool['has_judgement']) ? (int) $tool['version'] : null,
            'toolName' => (string) $tool['name'],
            'label' => trim((string) ($op['label'] ?? '')) ?: ($primary->isImage() ? (\App\Domain\Generation\ExtWords::on() ? '识别并填写' : 'AI 识别') : 'AI 填写'),
            'trigger' => $trigger,
            // 一律先预览再写：直接写入是人在设计器里有意识打开的开关，不该由模型替他开
            'confirm' => 'preview',
            'inputs' => $inputs,
            'outputs' => $outputs,
        ];

        $hostAt = $this->indexOfField($fields, $hostId);
        $settings = is_array($fields[$hostAt]['specialSettings'] ?? null) ? $fields[$hostAt]['specialSettings'] : [];
        $existing = is_array($settings['aiBindings'] ?? null) ? $settings['aiBindings'] : [];
        // 同一个字段同一个工具只挂一次：再来就是替换
        $existing = array_values(array_filter($existing, static fn ($b): bool => ! is_array($b) || (int) ($b['toolId'] ?? 0) !== (int) $tool['id']));
        $existing[] = $binding;
        $settings['aiBindings'] = $existing;
        $fields[$hostAt]['specialSettings'] = $settings;

        $hostLabel = (string) ($fields[$hostAt]['label'] ?? $hostId);
        $how = $trigger === 'auto_on_upload' ? '上传后自动运行' : '点按钮运行';
        $msg = '表单「'.($column['name'] ?? $formKey)."」：把「{$tool['name']}」挂到字段「{$hostLabel}」，{$how}，回填 ".count($outputs).' 个字段';
        if ($createdLabels !== []) {
            $msg .= '（新建：'.implode('、', $createdLabels).'）';
        }
        if (! empty($tool['has_judgement'])) {
            $msg .= '；含判断类出参，已锁定 v'.$tool['version'];
        }
        $this->note('info', 'modify.ai_tool_bound', $msg.'。');
        $this->formsChanged[$formKey] = true;

        return $this->putFields($blueprint, $formKey, $this->reindexOrder($fields));
    }

    private function unbindAiTool(Blueprint $blueprint, array $op): Blueprint
    {
        [$formKey, $column] = $this->requireForm($blueprint, $op);
        $fieldId = (string) ($op['fieldId'] ?? '');
        $toolId = (int) ($op['toolId'] ?? 0);
        $fields = $blueprint->fields($formKey);
        $removed = 0;

        foreach ($fields as $i => $field) {
            if ($fieldId !== '' && (string) ($field['id'] ?? '') !== $fieldId) {
                continue;
            }
            $settings = is_array($field['specialSettings'] ?? null) ? $field['specialSettings'] : [];
            $bindings = is_array($settings['aiBindings'] ?? null) ? $settings['aiBindings'] : [];
            if ($bindings === []) {
                continue;
            }
            $kept = array_values(array_filter($bindings, static fn ($b): bool => $toolId > 0 && is_array($b) && (int) ($b['toolId'] ?? 0) !== $toolId));
            $removed += count($bindings) - count($kept);
            if ($kept === []) {
                unset($settings['aiBindings']);
            } else {
                $settings['aiBindings'] = $kept;
            }
            $fields[$i]['specialSettings'] = $settings;
        }

        if ($removed === 0) {
            throw PatchRejectedException::of('表单「'.($column['name'] ?? $formKey).'」'.($fieldId !== '' ? "的字段 {$fieldId} " : '').\App\Domain\Generation\ExtWords::of('上没有挂着的 AI 小工具。'));
        }

        $this->note('info', 'modify.ai_tool_unbound', '表单「'.($column['name'] ?? $formKey)."」：摘掉了 {$removed} ".\App\Domain\Generation\ExtWords::of('个 AI 小工具绑定。'));
        $this->formsChanged[$formKey] = true;

        return $this->putFields($blueprint, $formKey, $fields);
    }

    /** @return array{id: int, name: string, version: int, definition: ToolDefinition, has_judgement: bool} */
    private function requireTool(array $op): array
    {
        $toolId = (int) ($op['toolId'] ?? 0);
        if ($this->tools === []) {
            throw PatchRejectedException::of(\App\Domain\Generation\ExtWords::of('现在不能往表单上挂 AI 小工具。'), '去掉 bind_ai_tool 这条操作，其它操作不变；reply 里不要说已经挂好。');
        }
        if ($toolId <= 0 || ! isset($this->tools[$toolId])) {
            throw PatchRejectedException::of(\App\Domain\Generation\ExtWords::of("没有 toolId={$toolId} 这个 AI 小工具。"), 'toolId 只能取可用工具清单里的：'.implode('、', array_map(static fn (array $t): string => $t['id'].'='.$t['name'], $this->tools)).'。');
        }

        return $this->tools[$toolId];
    }

    /** 主入参：第一个图片类入参，否则第一个必填，否则第一个 */
    private function primaryInput(ToolDefinition $def): \App\Tools\Definition\ParamSpec
    {
        foreach ($def->inputs as $p) {
            if ($p->isImage()) {
                return $p;
            }
        }
        foreach ($def->inputs as $p) {
            if ($p->required) {
                return $p;
            }
        }

        return $def->inputs[0];
    }

    /** @return array<string, mixed> FieldNormalizer 认的字段规格 */
    private function fieldSpecForOutput(\App\Tools\Definition\ParamSpec $p): array
    {
        $spec = [
            'key' => $p->key,
            'label' => $p->label,
            'type' => self::PARAM_FIELD_TYPES[$p->type] ?? 'input_text',
            'required' => false,
            'description' => $p->description,
        ];
        if ($p->type === 'enum' || $p->type === 'multi_enum') {
            $spec['options'] = array_map(static fn (string $v): array => ['label' => $v], $p->enum);
        } elseif ($p->type === 'boolean') {
            $spec['options'] = [['label' => '是'], ['label' => '否']];
        } elseif ($p->type === 'date') {
            $spec['format'] = 'YYYY-MM-DD';
        } elseif ($p->type === 'table') {
            $spec['children'] = array_map(fn (\App\Tools\Definition\ParamSpec $c): array => $this->fieldSpecForOutput($c), $p->item);
        }

        return $spec;
    }

    /**
     * 经 FieldNormalizer 建一个字段并接到表单末尾（或某字段之后）。
     *
     * @param  array<int, array>  $fields
     * @return array{0: array<int, array>, 1: array} 新字段表、新建的顶层字段
     */
    private function appendField(array $fields, array $spec, string $afterFieldId): array
    {
        $codes = new FieldCodeGenerator(array_column($fields, 'code'));
        $normalized = (new FieldNormalizer)->normalize([$spec], $codes);
        if ($normalized['fields'] === []) {
            throw PatchRejectedException::of('字段「'.($spec['label'] ?? '').'」没能建出来。');
        }
        $this->notes = array_merge($this->notes, $normalized['notes']);
        $added = $this->rekey($normalized['fields'], $fields);
        $top = null;
        foreach ($added as $f) {
            if (($f['parentId'] ?? null) === null) {
                $top = $f;
                break;
            }
        }

        return [$this->insertAfter($fields, $added, $afterFieldId), $top ?? $added[0]];
    }

    /** 按名字在顶层字段里找一个类型合适的目标（忽略空白与标点） */
    private function matchFieldByLabel(array $fields, string $label, array $types): string
    {
        $fold = static fn (string $s): string => mb_strtolower((string) preg_replace('/[\s\p{P}]+/u', '', $s));
        $want = $fold($label);
        if ($want === '') {
            return '';
        }
        foreach ($fields as $f) {
            if (($f['parentId'] ?? null) !== null || ! in_array((string) ($f['type'] ?? ''), $types, true)) {
                continue;
            }
            if ($fold((string) ($f['label'] ?? '')) === $want) {
                return (string) $f['id'];
            }
        }

        return '';
    }

    /** 顶层字段里这些类型只有一个时返回它的 id（有歧义就返回空，交给新建） */
    private function soleTopLevelFieldOfTypes(array $fields, array $types): string
    {
        $hits = [];
        foreach ($fields as $f) {
            if (($f['parentId'] ?? null) === null && in_array((string) ($f['type'] ?? ''), $types, true)) {
                $hits[] = (string) $f['id'];
            }
        }

        return count($hits) === 1 ? $hits[0] : '';
    }

    private function writeMode(array $w): string
    {
        return in_array($w['mode'] ?? '', ['fill_empty', 'overwrite', 'append'], true) ? (string) $w['mode'] : 'fill_empty';
    }

    // ---------- 栏目 ----------

    private function addColumn(Blueprint $blueprint, array $op, bool $isGroup): Blueprint
    {
        $columns = $blueprint->columns();
        $existing = array_column($columns, 'key');

        $key = $this->slug(
            (string) ($op['key'] ?? ''),
            $isGroup ? 'grp' : 'frm',
            $existing,
        );

        $name = trim((string) ($op['name'] ?? ''));

        if ($name === '') {
            throw PatchRejectedException::of('新增栏目必须有名称。', '给 name 一个不超过 20 字的中文名。');
        }

        $nodeType = $isGroup ? 'group' : (string) ($op['nodeType'] ?? 'form');

        foreach ($columns as $existingColumn) {
            if (trim((string) ($existingColumn['name'] ?? '')) === mb_substr($name, 0, 20) && in_array($existingColumn['node_type'] ?? '', ['group', 'form', 'flow_form'], true)) {
                throw PatchRejectedException::of(
                    '已经有一个叫「'.$name.'」的'.(($existingColumn['node_type'] ?? '') === 'group' ? '分组' : '单据').'了（'.($existingColumn['key'] ?? '').'），不能再建一个同名的。',
                    '要改它就直接对 '.($existingColumn['key'] ?? '').' 用 add_field / update_field；确实是另一张单据就换个能区分的名字。',
                );
            }
        }

        if (! $isGroup) {
            FakeCapability::assertFormIsReal($name, (string) ($op['purpose'] ?? ''));
        }

        if (! in_array($nodeType, self::NODE_TYPES, true)) {
            throw PatchRejectedException::of(
                "栏目类型 {$nodeType} 不存在。",
                'nodeType 只能是 form 或 flow_form（分组请用 add_group）。',
            );
        }

        $parentKey = $this->resolveParentKey($blueprint, $op['parentKey'] ?? null);

        $column = [
            'key' => $key,
            'name' => mb_substr($name, 0, 20),
            'node_type' => $nodeType,
            'parent_key' => $parentKey,
        ];

        if (! $isGroup) {
            $column['purpose'] = mb_substr(trim((string) ($op['purpose'] ?? '')), 0, 200);
            $column['needs_print'] = (bool) ($op['needsPrint'] ?? false);
            $planned = is_array($op['fields'] ?? null) ? array_values(array_filter($op['fields'], 'is_array')) : [];

            if (($op['__ready'] ?? false) === true && $planned !== []) {
                // 程序按附件建的基础资料表：字段已经定了，不再花一轮模型去生成
                $blueprint = $blueprint->with('forms', $blueprint->forms() + [
                    $key => FormDocumentFactory::make($name, (new FieldNormalizer)->normalize($planned)['fields']),
                ]);
            } else {
                // 字段要另外跑一轮生成才有，这里只是把节点占上。方案里列过的字段写进用途，免得生成时丢掉
                $labels = array_filter(array_map(static fn (array $f): string => trim((string) (is_string($f['label'] ?? null) ? $f['label'] : '')), $planned));

                if ($labels !== []) {
                    $column['purpose'] = mb_substr(trim($column['purpose'].' 要有这些字段：'.implode('、', $labels)), 0, 400);
                }

                $this->formsAdded[$key] = true;
            }
        }

        $columns[] = $column;
        $this->columnsChanged = true;
        $this->note('info', 'modify.column_added', "已新增{$this->nodeTypeLabel($nodeType)}「{$column['name']}」。");

        return $blueprint->with('columns', $columns);
    }

    /**
     * 父栏目只能是 group。
     *
     * 这不是我们的偏好，是平台的硬约束（company-service SystemColumnService
     * 的 assertParentValid）：form 底下挂节点，导入时直接 422。
     */
    private function resolveParentKey(Blueprint $blueprint, mixed $raw): ?string
    {
        $parentKey = is_string($raw) && trim($raw) !== '' ? trim($raw) : null;

        if ($parentKey === null) {
            return null;
        }

        $parent = $blueprint->findColumn($parentKey);

        if ($parent === null) {
            throw PatchRejectedException::of(
                "父栏目 {$parentKey} 不存在。",
                'parentKey 要么是 null（放在顶层），要么是一个已存在的分组 key。',
            );
        }

        if (($parent['node_type'] ?? '') !== 'group') {
            throw PatchRejectedException::of(
                '「'.($parent['name'] ?? $parentKey).'」是一张表单，表单下面不能再挂栏目。',
                '把 parentKey 指向一个分组，或者先用 add_group 建一个分组。',
            );
        }

        return $parentKey;
    }

    private function renameColumn(Blueprint $blueprint, array $op): Blueprint
    {
        $key = (string) ($op['key'] ?? '');
        $name = trim((string) ($op['name'] ?? ''));

        if ($name === '') {
            throw PatchRejectedException::of('重命名必须给出新名称。');
        }

        $columns = $blueprint->columns();
        $found = false;

        foreach ($columns as $i => $column) {
            if (($column['key'] ?? '') !== $key) {
                continue;
            }

            $old = (string) ($column['name'] ?? '');
            $columns[$i]['name'] = mb_substr($name, 0, 20);
            $found = true;
            $this->note('info', 'modify.column_renamed', "栏目「{$old}」已改名为「{$columns[$i]['name']}」。");

            // 审批流和打印模板里都存了一份表单名做标题，一起跟上
            $blueprint = $this->renameInArtifacts($blueprint, $key, $columns[$i]['name']);

            break;
        }

        if (! $found) {
            throw PatchRejectedException::of("栏目 {$key} 不存在。");
        }

        $this->columnsChanged = true;

        return $blueprint->with('columns', $columns);
    }

    private function renameInArtifacts(Blueprint $blueprint, string $columnKey, string $name): Blueprint
    {
        $flows = $blueprint->approvalFlows();

        foreach ($flows as $i => $flow) {
            if (($flow['__columnKey'] ?? '') === $columnKey) {
                $flows[$i]['form_name'] = $name;
            }
        }

        $templates = $blueprint->printTemplates();

        foreach ($templates as $i => $template) {
            if (($template['__columnKey'] ?? '') === $columnKey) {
                $templates[$i]['form_name'] = $name;
            }
        }

        $dataFlows = $blueprint->dataFlows();

        foreach ($dataFlows as $i => $flow) {
            if (($flow['__columnKey'] ?? '') === $columnKey) {
                $dataFlows[$i]['form_name'] = $name;
            }
        }

        return $blueprint
            ->with('approval_flows', $flows)
            ->with('print_templates', $templates)
            ->with('data_flows', $dataFlows);
    }

    private function moveColumn(Blueprint $blueprint, array $op): Blueprint
    {
        $key = (string) ($op['key'] ?? '');
        $column = $blueprint->findColumn($key);

        if ($column === null) {
            throw PatchRejectedException::of("栏目 {$key} 不存在。");
        }

        $parentKey = $this->resolveParentKey($blueprint, $op['parentKey'] ?? null);

        if ($parentKey === $key) {
            throw PatchRejectedException::of('栏目不能挂到自己下面。');
        }

        if (($column['node_type'] ?? '') === 'group' && $parentKey !== null) {
            // 平台的栏目树只有两层，分组套分组导进去就是一棵渲染不出来的树
            throw PatchRejectedException::of(
                '分组只能放在顶层，不能挂到别的分组下面。',
                '把 parentKey 设为 null。',
            );
        }

        $columns = $blueprint->columns();

        foreach ($columns as $i => $item) {
            if (($item['key'] ?? '') === $key) {
                $columns[$i]['parent_key'] = $parentKey;
            }
        }

        $this->columnsChanged = true;
        $this->note('info', 'modify.column_moved', '栏目「'.($column['name'] ?? $key).'」已移动。');

        return $blueprint->with('columns', $columns);
    }

    private function removeColumn(Blueprint $blueprint, array $op): Blueprint
    {
        $key = (string) ($op['key'] ?? '');
        $column = $blueprint->findColumn($key);

        if ($column === null) {
            throw PatchRejectedException::of("栏目 {$key} 不存在。");
        }

        $doomed = $this->keyWithDescendants($blueprint, $key);
        $referenced = $this->formsReferencing($blueprint, $doomed);

        if ($referenced !== []) {
            // 删掉被别人当数据源的表单，会让那些表单的关联字段指向空，
            // 导入后是一个点开就报错的下拉框
            throw PatchRejectedException::of(
                '「'.($column['name'] ?? $key).'」正被这些表单关联引用：'.implode('、', $referenced).'，不能删。',
                '先把引用它的关联字段删掉或改指向，再删这张表单。',
            );
        }

        $columns = array_values(array_filter(
            $blueprint->columns(),
            static fn (array $item): bool => ! in_array((string) ($item['key'] ?? ''), $doomed, true),
        ));

        $forms = $blueprint->forms();

        foreach ($doomed as $doomedKey) {
            unset($forms[$doomedKey]);
        }

        $blueprint = $blueprint
            ->with('columns', $columns)
            ->with('forms', $forms)
            ->with('approval_flows', $this->withoutColumnKeys($blueprint->approvalFlows(), $doomed))
            ->with('print_templates', $this->withoutColumnKeys($blueprint->printTemplates(), $doomed))
            ->with('data_flows', $this->withoutColumnKeys($blueprint->dataFlows(), $doomed));

        $this->columnsChanged = true;
        $this->note('warning', 'modify.column_removed', '已删除「'.($column['name'] ?? $key).'」'
            .(count($doomed) > 1 ? '及其下属 '.(count($doomed) - 1).' 个栏目' : '').'。');

        return $blueprint;
    }

    /** @return array<int, string> 自己 + 所有后代的 key */
    private function keyWithDescendants(Blueprint $blueprint, string $key): array
    {
        $keys = [$key];

        foreach ($blueprint->columns() as $column) {
            if (($column['parent_key'] ?? null) === $key) {
                $keys = array_merge($keys, $this->keyWithDescendants($blueprint, (string) ($column['key'] ?? '')));
            }
        }

        return array_values(array_unique($keys));
    }

    /**
     * 哪些表单通过 select_data 指向了这批 key。
     *
     * @param  array<int, string>  $targetKeys
     * @return array<int, string> 表单名
     */
    private function formsReferencing(Blueprint $blueprint, array $targetKeys): array
    {
        $names = [];
        $targets = array_flip($targetKeys);

        foreach ($blueprint->formColumns() as $column) {
            $key = (string) ($column['key'] ?? '');

            if (isset($targets[$key])) {
                continue;
            }

            foreach ($blueprint->fields($key) as $field) {
                $to = (string) ($field['specialSettings']['__targetFormKey'] ?? '');

                if ($to !== '' && isset($targets[$to])) {
                    $names[] = (string) ($column['name'] ?? $key);

                    break;
                }
            }
        }

        return array_values(array_unique($names));
    }

    /**
     * @param  array<int, array>  $items
     * @param  array<int, string>  $columnKeys
     * @return array<int, array>
     */
    private function withoutColumnKeys(array $items, array $columnKeys): array
    {
        return array_values(array_filter(
            $items,
            static fn (array $item): bool => ! in_array((string) ($item['__columnKey'] ?? ''), $columnKeys, true),
        ));
    }

    // ---------- 字段 ----------

    /** 拿到一张表单，顺带校验它确实是表单 */
    private function requireForm(Blueprint $blueprint, array $op): array
    {
        $formKey = (string) ($op['formKey'] ?? '');
        $column = $blueprint->findColumn($formKey);

        if ($column === null) {
            // 会话 120：空 key 驳回成「栏目  不存在」，再被说话层换成「菜单不存在」，后面的问答就以为是建菜单失败了
            $forms = implode('、', array_slice(array_map(
                static fn (array $c): string => (string) ($c['key'] ?? '').'「'.(string) ($c['name'] ?? '').'」',
                $blueprint->formColumns(),
            ), 0, 30));

            throw PatchRejectedException::of(
                trim($formKey) === ''
                    ? self::opLabel((string) ($op['op'] ?? '')).'没说是哪张单据，没有改。'
                    : '要改的单据「'.$formKey.'」在这套系统里找不到，没有改。',
                'formKey 必须是栏目清单里某张表单的 key：'.($forms === '' ? '（这套系统还没有表单）' : $forms).'。',
            );
        }

        if (! $blueprint->isFormColumn($formKey)) {
            throw PatchRejectedException::of(
                '「'.($column['name'] ?? $formKey).'」不是表单，没有字段。',
            );
        }

        return [$formKey, $column];
    }

    /** 驳回原因里说「哪一步」用的业务叫法 */
    private static function opLabel(string $op): string
    {
        return match (true) {
            str_contains($op, 'data_flow'), str_contains($op, 'report') => '这张报表',
            str_contains($op, 'field') => '这一项改动',
            str_contains($op, 'print') => '这份打印模板',
            str_contains($op, 'approval'), str_contains($op, 'node'), str_contains($op, 'flow') => '这一步审批改动',
            default => '这一步改动',
        };
    }

    private function addField(Blueprint $blueprint, array $op): Blueprint
    {
        [$formKey, $column] = $this->requireForm($blueprint, $op);

        $spec = is_array($op['field'] ?? null) ? $op['field'] : [];

        if ($spec === []) {
            throw PatchRejectedException::of('新增字段缺少 field 定义。');
        }

        // W3：漏写类型、照片 / 金额 / 日期写成单行文本的，按名字纠正
        $spec = Ops\FieldSense::refine($spec);

        if (isset($this->formsAdded[$formKey]) && $blueprint->form($formKey) === null) {
            return $this->planFieldOnNewForm($blueprint, $formKey, $column, $spec);
        }

        $existing = $blueprint->fields($formKey);
        $parentFieldId = trim((string) ($op['parentFieldId'] ?? ''));
        $parentField = null;

        if ($parentFieldId !== '') {
            $at = $this->indexOfField($existing, $parentFieldId);
            $parentField = $at === null ? null : $existing[$at];

            if ($parentField === null || ($parentField['type'] ?? '') !== 'subform') {
                throw PatchRejectedException::of(
                    '表单「'.($column['name'] ?? $formKey).'」里没有明细（子表）'.$parentFieldId.'。',
                    'parentFieldId 必须是这张表单里某个 subform 字段的 id；不往明细里加就去掉 parentFieldId。',
                );
            }

            if (($spec['type'] ?? '') === 'subform') {
                throw PatchRejectedException::of('明细里不能再套明细。');
            }
        }

        // 复用 FieldNormalizer 走一遍：选项、金额语义、日期格式、子表嵌套限制
        // 这些规则只应该有一处实现，patcher 自己再写一遍必然和它走偏
        $codes = new FieldCodeGenerator(array_column($existing, 'code'));
        $normalized = (new FieldNormalizer)->normalize([$spec], $codes);

        if ($normalized['fields'] === []) {
            throw PatchRejectedException::of(
                '这个字段的类型不被支持，没能建出来。',
                'type 必须取自平台字段类型清单。',
            );
        }

        $this->notes = array_merge($this->notes, $normalized['notes']);

        $added = $this->rekey($normalized['fields'], $existing);

        if ($parentField !== null) {
            foreach ($added as $i => $f) {
                if (($f['parentId'] ?? null) === null) {
                    $added[$i]['parentId'] = (string) $parentField['id'];
                }
            }
        }

        $this->assertFieldsAreReal($existing, $added, (string) ($column['name'] ?? $formKey));

        $after = (string) ($op['afterFieldId'] ?? '');

        if ($parentField !== null && ($after === '' || $this->indexOfField($existing, $after) === null || ($existing[$this->indexOfField($existing, $after)]['parentId'] ?? null) !== $parentField['id'])) {
            // 明细里的新列放在这张明细最后一列后面
            $after = (string) $parentField['id'];
        }

        $fields = $this->insertAfter($existing, $added, $after);

        $labels = implode('、', array_map(
            static fn (array $f): string => (string) $f['label'],
            array_filter($added, static fn (array $f): bool => $f['parentId'] === null),
        ));

        $this->note('info', 'modify.field_added', '表单「'.($column['name'] ?? $formKey)."」新增字段：{$labels}。");
        $this->formsChanged[$formKey] = true;

        return $this->putFields($blueprint, $formKey, $fields);
    }

    /**
     * 把新字段的 id 换成表单内没用过的，并同步修正子字段的 parentId。
     *
     * FieldNormalizer 每次都从 fld_1 开始编号，直接拼进去会和已有字段撞 id ——
     * 撞了之后打印模板和审批条件会绑到错误的字段上，而且不报错。
     *
     * @param  array<int, array>  $added
     * @param  array<int, array>  $existing
     * @return array<int, array>
     */
    private function rekey(array $added, array $existing): array
    {
        $next = 0;

        foreach (array_merge($existing, $added) as $field) {
            if (preg_match('/^fld_(\d+)$/', (string) ($field['id'] ?? ''), $m) === 1) {
                $next = max($next, (int) $m[1]);
            }
        }

        $map = [];

        foreach ($added as $i => $field) {
            $map[(string) $field['id']] = 'fld_'.(++$next);
            $added[$i]['id'] = $map[(string) $field['id']];
        }

        foreach ($added as $i => $field) {
            $parentId = $field['parentId'] ?? null;

            if ($parentId !== null && isset($map[$parentId])) {
                $added[$i]['parentId'] = $map[$parentId];
            }
        }

        return $added;
    }

    /**
     * 插到指定字段后面；子表字段紧跟父字段，否则设计器按 order 排序后会串行。
     *
     * @param  array<int, array>  $fields
     * @param  array<int, array>  $added
     * @return array<int, array>
     */
    private function insertAfter(array $fields, array $added, string $afterFieldId): array
    {
        if ($afterFieldId === '') {
            return $this->reindexOrder(array_merge($fields, $added));
        }

        $at = null;

        foreach ($fields as $i => $field) {
            if ((string) ($field['id'] ?? '') === $afterFieldId) {
                $at = $i;
            }

            // 锚点是子表时，要跳到它最后一个子字段之后
            if ($at !== null && $i > $at && ($field['parentId'] ?? null) === $afterFieldId) {
                $at = $i;
            }
        }

        if ($at === null) {
            return $this->reindexOrder(array_merge($fields, $added));
        }

        return $this->reindexOrder(array_merge(
            array_slice($fields, 0, $at + 1),
            $added,
            array_slice($fields, $at + 1),
        ));
    }

    /**
     * order 必须是整个数组内的全局序号：设计器 inflateFields() 先按 order 全局
     * 排序再按 parentId 组树，父子各自从 1 开始编号会把子表内容排到主表里。
     *
     * @param  array<int, array>  $fields
     * @return array<int, array>
     */
    private function reindexOrder(array $fields): array
    {
        $order = 0;

        foreach ($fields as $i => $field) {
            $fields[$i]['order'] = ++$order;
        }

        return array_values($fields);
    }

    private function updateField(Blueprint $blueprint, array $op): Blueprint
    {
        [$formKey, $column] = $this->requireForm($blueprint, $op);

        $fieldId = (string) ($op['fieldId'] ?? '');
        $set = is_array($op['set'] ?? null) ? $op['set'] : [];

        if ($set === []) {
            throw PatchRejectedException::of('update_field 没给出要改什么。', '在 set 里写上要改的属性。');
        }

        $fields = $blueprint->fields($formKey);
        $at = $this->indexOfField($fields, $fieldId);

        if ($at === null) {
            throw PatchRejectedException::of(
                '表单「'.($column['name'] ?? $formKey)."」里没有字段 {$fieldId}。",
                'fieldId 必须是这张表单现有的：'.self::fieldList($fields).'。不要自己编编号。',
            );
        }

        $field = $fields[$at];
        $changes = [];

        if (isset($set['label']) && is_string($set['label']) && trim($set['label']) !== '') {
            $changes[] = '标签改为「'.trim($set['label']).'」';
            $field['label'] = mb_substr(trim($set['label']), 0, 60);
        }

        foreach (['required', 'readonly', 'visible'] as $flag) {
            if (array_key_exists($flag, $set)) {
                $field[$flag] = (bool) $set[$flag];
                $changes[] = $flag.'='.($field[$flag] ? 'true' : 'false');
            }
        }

        if (array_key_exists('description', $set) && is_string($set['description'])) {
            $field['description'] = mb_substr(trim($set['description']), 0, 200);
            $changes[] = '更新了说明';
        }

        if (isset($set['span']) && in_array($set['span'], ['1/4', '1/3', '1/2', '2/3', '3/4', 'full'], true)) {
            $field['layoutSpan'] = $set['span'];
            $field['effectiveSpan'] = $set['span'];
            $field['layoutSpanCustomized'] = true;
            $changes[] = '宽度改为 '.$set['span'];
        }

        $field = FieldMutator::apply($field, $set, $changes);

        // 语音输入：放在类型改完之后判断，「改成多行文本并开语音」一句里两样都能落
        $set = self::voiceInputAliases($set);
        $field = $this->applyVoiceInput($field, $set, $changes);

        $unknown = array_values(array_diff(array_map('strval', array_keys($set)), self::FIELD_SET_KEYS));

        if ($changes === [] && $unknown !== []) {
            // 实测 R9：模型连着 3 轮给明细设「折叠 / 手机分行」这种不存在的属性。驳回时把能用的说清楚，别让它再试同一个
            throw PatchRejectedException::of(
                self::unknownSettingMessage((string) ($field['label'] ?? $fieldId), $unknown),
                '不要再设 '.implode(' / ', $unknown).'。update_field 的 set 只认：'.implode(' / ', self::FIELD_SET_KEYS).'。'
                .self::LAYOUT_HINT,
            );
        }

        if ($changes === []) {
            throw PatchRejectedException::of(
                '字段「'.($field['label'] ?? $fieldId).'」没有任何可识别的改动。',
                'set 里只支持 '.implode(' / ', self::FIELD_SET_KEYS).'。',
            );
        }

        $optionsTouched = array_key_exists('type', $set) || array_key_exists('options', $set) || array_key_exists('options_from', $set);

        if ($optionsTouched && FieldTypeVocabulary::supportsOptions((string) ($field['type'] ?? '')) && self::placeholderOptions($field)) {
            throw PatchRejectedException::of(
                '字段「'.($field['label'] ?? $fieldId).'」改完选项还是「'.implode(' / ', FieldMutator::optionLabels($field)).'」这种占位，用户拿到没法用。',
                '在 set.options 里给出真实的选项：用户没说就按这一项已有的内容或行业惯例推荐一组（3~6 个），并在 reply 里列出来请他确认。',
            );
        }

        FakeCapability::assertFieldIsReal($field);

        // 复测 N1：这一项改成「从另一张单据里选」，原来往它里带值的规则就要去掉，否则落地后它既是选的、又被带值盖掉
        $reSourced = self::reSourced($fields[$at], $field);

        // code 刻意不允许改：它是 Mongo 里的存储键，改了等于把已有数据抛掉
        $fields[$at] = $field;

        if ($reSourced) {
            [$fields, $dropped] = self::withoutCarriesInto($fields, $fieldId);
            foreach ($dropped as $holder) {
                $changes[] = '不再从「'.$holder.'」带过来';
            }
        }

        $this->note('info', 'modify.field_updated', '表单「'.($column['name'] ?? $formKey)
            .'」的字段「'.($field['label'] ?? $fieldId).'」：'.implode('，', $changes).'。');
        $this->formsChanged[$formKey] = true;

        return $this->putFields($blueprint, $formKey, $fields);
    }

    /** set 里写成 voice / 语音输入 这类别名的，统一成 voiceInput */
    private static function voiceInputAliases(array $set): array
    {
        foreach (self::VOICE_INPUT_ALIASES as $alias) {
            if (array_key_exists($alias, $set)) {
                $set['voiceInput'] ??= $set[$alias];
                unset($set[$alias]);
            }
        }

        return $set;
    }

    /**
     * 开 / 关语音输入（specialSettings.voiceInput，和表单设计器里的开关是同一个）。
     * 只有单行、多行文本能开：别的类型开不了，有其它改动时记一条说明照做其它的，只有这一项就驳回并说清楚。
     *
     * @param  list<string>  $changes
     *
     * @throws PatchRejectedException
     */
    private function applyVoiceInput(array $field, array $set, array &$changes): array
    {
        if (! array_key_exists('voiceInput', $set)) {
            return $field;
        }

        $raw = $set['voiceInput'];
        $on = is_bool($raw) ? $raw : (filter_var($raw, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? (in_array($raw, ['开', '开启', '打开', '是'], true)));
        $type = (string) ($field['type'] ?? '');
        $label = (string) ($field['label'] ?? '');

        if (! in_array($type, self::VOICE_INPUT_TYPES, true)) {
            if (! $on) {
                return $field;
            }

            $message = '「'.$label.'」是'.FieldTypeVocabulary::label($type).'，语音输入（说话转文字）只能给单行文字、多行文字的项开，这一项没有开';

            if ($changes === []) {
                throw PatchRejectedException::of(
                    $message.'。',
                    'voiceInput 只对 type=input_text / textarea 的字段生效；要语音填写就挑这张表单里的文字项开，或者先把这一项改成文本类型（会丢掉它原来的选项 / 数字格式，先问用户）。',
                );
            }

            $this->note('warning', 'modify.voice_input_type', $message.'，其它改动照做了。');

            return $field;
        }

        $settings = is_array($field['specialSettings'] ?? null) ? $field['specialSettings'] : [];
        $was = ($settings['voiceInput'] ?? false) === true;
        $settings['voiceInput'] = $on;
        $field['specialSettings'] = $settings;
        $changes[] = $on
            ? ($was ? '语音输入本来就开着' : '开了语音输入（填的时候可以点「语音输入」说话转文字）')
            : ($was ? '关了语音输入' : '语音输入本来就没开');

        return $field;
    }

    /** update_field 里认不出的设置：平台设计器里有的说「对话里还改不了」，平台确实没有的才说「平台没有」 */
    private static function unknownSettingMessage(string $label, array $unknown): string
    {
        $designer = [];
        $absent = [];

        foreach ($unknown as $key) {
            if (isset(self::DESIGNER_ONLY_KEYS[$key])) {
                $designer[self::DESIGNER_ONLY_KEYS[$key]] = true;
            } else {
                $absent[] = $key;
            }
        }

        $parts = [];

        if ($designer !== []) {
            $parts[] = '的「'.implode('、', array_keys($designer)).'」平台的表单设计器里有，但在对话里还改不了，发布后到表单设计器里点这一项、在右侧属性里设置';
        }

        if ($absent !== []) {
            $parts[] = ($designer !== [] ? '；另外' : '').'没有「'.implode('、', $absent).'」这种设置，平台不支持';
        }

        return '字段「'.$label.'」'.implode('', $parts).'，'.self::UNSUPPORTED_MARK.'。';
    }

    /** 这次把这一项改成了从某张单据里选：原来不是选择数据，或者改选了另一张单据 */
    private static function reSourced(array $old, array $new): bool
    {
        if (($new['type'] ?? '') !== 'select_data') {
            return false;
        }
        $target = static fn (array $f): string => (string) ($f['specialSettings']['__targetFormKey'] ?? $f['specialSettings']['targetFormKey'] ?? '');

        return ($old['type'] ?? '') !== 'select_data' || ($target($new) !== '' && $target($new) !== $target($old));
    }

    /**
     * 去掉同一张单里往 $fieldId 带值的规则（mappingRules 挂在「关联某单」那一项上，targetFieldId 指向本单的项）。
     *
     * @param  list<array>  $fields
     * @return array{0: list<array>, 1: list<string>} 改后的字段、被去掉规则所在项的名字
     */
    public static function withoutCarriesInto(array $fields, string $fieldId): array
    {
        $holders = [];
        foreach ($fields as $i => $f) {
            if ((string) ($f['id'] ?? '') === $fieldId || ! is_array($f['specialSettings']['mappingRules'] ?? null)) {
                continue;
            }
            $rules = $f['specialSettings']['mappingRules'];
            $keep = array_values(array_filter(
                $rules,
                static fn ($r): bool => ! is_array($r) || (string) ($r['targetFieldId'] ?? '') !== $fieldId,
            ));
            if (count($keep) !== count($rules)) {
                $fields[$i]['specialSettings']['mappingRules'] = $keep;
                $holders[] = (string) ($f['label'] ?? $f['id'] ?? '');
            }
        }

        return [$fields, $holders];
    }

    private function removeField(Blueprint $blueprint, array $op): Blueprint
    {
        [$formKey, $column] = $this->requireForm($blueprint, $op);

        $fieldId = (string) ($op['fieldId'] ?? '');
        $fields = $blueprint->fields($formKey);
        $at = $this->indexOfField($fields, $fieldId);

        if ($at === null) {
            throw PatchRejectedException::of('表单「'.($column['name'] ?? $formKey)."」里没有字段 {$fieldId}。", 'fieldId 必须是这张表单现有的：'.self::fieldList($fields).'。');
        }

        $field = $fields[$at];
        $doomed = [$fieldId];

        // 删子表就要连它的列一起删，留下孤儿列会让设计器渲染出一个没有父级的输入框
        foreach ($fields as $candidate) {
            if (($candidate['parentId'] ?? null) === $fieldId) {
                $doomed[] = (string) $candidate['id'];
            }
        }

        $remaining = array_values(array_filter(
            $fields,
            static fn (array $f): bool => ! in_array((string) ($f['id'] ?? ''), $doomed, true),
        ));

        if ($remaining === []) {
            throw PatchRejectedException::of('不能把表单「'.($column['name'] ?? $formKey).'」的字段全部删掉。');
        }

        $this->note('warning', 'modify.field_removed', '表单「'.($column['name'] ?? $formKey)
            .'」已删除字段「'.($field['label'] ?? $fieldId).'」'
            .(count($doomed) > 1 ? '及其 '.(count($doomed) - 1).' 个子字段' : '').'。');
        $this->formsChanged[$formKey] = true;

        return $this->putFields($blueprint, $formKey, $this->reindexOrder($remaining));
    }

    private function reorderFields(Blueprint $blueprint, array $op): Blueprint
    {
        [$formKey, $column] = $this->requireForm($blueprint, $op);

        $wanted = is_array($op['fieldIds'] ?? null) ? array_map('strval', $op['fieldIds']) : [];

        if ($wanted === []) {
            throw PatchRejectedException::of('reorder_fields 需要 fieldIds。');
        }

        $fields = $blueprint->fields($formKey);
        $byId = [];
        $children = [];

        foreach ($fields as $field) {
            $parentId = $field['parentId'] ?? null;

            if ($parentId === null) {
                $byId[(string) $field['id']] = $field;
            } else {
                $children[$parentId][] = $field;
            }
        }

        $ordered = [];

        // 先按给定顺序摆，没提到的按原顺序补在后面 —— 模型少写一个 id
        // 不该导致那个字段凭空消失
        foreach ($wanted as $id) {
            if (isset($byId[$id])) {
                $ordered[] = $byId[$id];

                foreach ($children[$id] ?? [] as $child) {
                    $ordered[] = $child;
                }

                unset($byId[$id]);
            }
        }

        foreach ($byId as $id => $field) {
            $ordered[] = $field;

            foreach ($children[$id] ?? [] as $child) {
                $ordered[] = $child;
            }
        }

        $this->note('info', 'modify.fields_reordered', '表单「'.($column['name'] ?? $formKey).'」的字段顺序已调整。');
        $this->formsChanged[$formKey] = true;

        return $this->putFields($blueprint, $formKey, $this->reindexOrder($ordered));
    }

    /** @param array<int, array> $fields */
    private function indexOfField(array $fields, string $fieldId): ?int
    {
        foreach ($fields as $i => $field) {
            if ((string) ($field['id'] ?? '') === $fieldId) {
                return $i;
            }
        }

        return null;
    }

    /** @param array<int, array> $fields */
    private function putFields(Blueprint $blueprint, string $formKey, array $fields): Blueprint
    {
        $forms = $blueprint->forms();

        if (! isset($forms[$formKey]) || ! is_array($forms[$formKey])) {
            throw PatchRejectedException::of("表单 {$formKey} 还没有生成字段，改不了。");
        }

        $forms[$formKey]['fieldSchema'] = $fields;

        return $blueprint->with('forms', $forms);
    }

    // ---------- 审批流 ----------

    private function setPattern(Blueprint $blueprint, array $op): Blueprint
    {
        [$formKey, $column] = $this->requireFlowForm($blueprint, $op);

        $patternCode = (string) ($op['patternCode'] ?? '');

        if ($this->patterns->approval($patternCode) === null) {
            throw PatchRejectedException::of(
                "审批骨架 {$patternCode} 不存在。",
                'patternCode 必须从我给出的审批骨架清单里选。',
            );
        }

        $flows = $blueprint->approvalFlows();
        $params = is_array($op['params'] ?? null) ? $op['params'] : [];
        $at = $this->indexOfColumnKey($flows, $formKey);

        $entry = [
            '__columnKey' => $formKey,
            'form_name' => (string) ($column['name'] ?? $formKey),
            'pattern_code' => $patternCode,
            'params' => $params,
            // 换骨架就重新按骨架展开，之前的逐节点微调不再保留
            'flow' => ['nodes' => [], 'settings' => []],
        ];

        if ($at === null) {
            $flows[] = $entry;
        } else {
            $flows[$at] = $entry;
        }

        $this->note('info', 'modify.pattern_set', '表单「'.($column['name'] ?? $formKey)
            ."」的审批流已改为 {$patternCode} 骨架，将按新骨架重新展开。");

        return $blueprint->with('approval_flows', $flows);
    }

    private function updateNodeApprover(Blueprint $blueprint, array $op): Blueprint
    {
        [$formKey, $column, $at, $flow] = $this->requireFlow($blueprint, $op);

        $nodeId = (string) ($op['nodeId'] ?? '');
        $approver = is_array($op['approver'] ?? null) ? $op['approver'] : [];
        $fields = $blueprint->fields($formKey);
        $label = null;

        $nodes = $this->mapNode(
            $flow['flow']['nodes'] ?? [],
            $nodeId,
            function (array $node) use ($approver, $fields, &$label): array {
                if (($node['type'] ?? '') !== 'approval') {
                    throw PatchRejectedException::of('条件分支节点没有审批人，不能改审批人。');
                }

                $node['approver'] = $this->buildApprover($approver, $fields, $node['approver'] ?? []);
                $label = (string) ($node['name'] ?? '');

                return $node;
            },
        );

        if ($label === null) {
            throw PatchRejectedException::of("审批流里没有节点 {$nodeId}。", 'nodeId 必须来自我给你的审批流节点清单。');
        }

        $flows = $blueprint->approvalFlows();
        $flows[$at]['flow']['nodes'] = $nodes;
        // 打上冻结标记，后续确定性重展开不会把这次微调覆盖回骨架默认值
        $flows[$at]['__frozen'] = true;

        $this->note('info', 'modify.node_approver_updated',
            '表单「'.($column['name'] ?? $formKey)."」的审批节点「{$label}」审批人已调整。");
        $this->flowsPatched[$formKey] = true;

        return $blueprint->with('approval_flows', $flows);
    }

    private function renameNode(Blueprint $blueprint, array $op): Blueprint
    {
        [$formKey, $column, $at, $flow] = $this->requireFlow($blueprint, $op);

        $nodeId = (string) ($op['nodeId'] ?? '');
        $name = trim((string) ($op['name'] ?? ''));

        if ($name === '') {
            throw PatchRejectedException::of('rename_node 必须给出 name。');
        }

        $hit = false;
        $nodes = $this->mapNode($flow['flow']['nodes'] ?? [], $nodeId, function (array $node) use ($name, &$hit): array {
            $node['name'] = mb_substr($name, 0, 30);
            $hit = true;

            return $node;
        });

        if (! $hit) {
            throw PatchRejectedException::of("审批流里没有节点 {$nodeId}。");
        }

        $flows = $blueprint->approvalFlows();
        $flows[$at]['flow']['nodes'] = $nodes;
        $flows[$at]['__frozen'] = true;

        $this->note('info', 'modify.node_renamed',
            '表单「'.($column['name'] ?? $formKey)."」的审批节点已改名为「{$name}」。");
        $this->flowsPatched[$formKey] = true;

        return $blueprint->with('approval_flows', $flows);
    }

    private function insertNode(Blueprint $blueprint, array $op): Blueprint
    {
        [$formKey, $column, $at, $flow] = $this->requireFlow($blueprint, $op);

        $name = trim((string) ($op['name'] ?? ''));

        if ($name === '') {
            throw PatchRejectedException::of('insert_node 必须给出 name。');
        }

        $nodes = $flow['flow']['nodes'] ?? [];
        $node = [
            'id' => $this->nextNodeId($nodes),
            'type' => 'approval',
            'name' => mb_substr($name, 0, 30),
            'approver' => $this->buildApprover(
                is_array($op['approver'] ?? null) ? $op['approver'] : [],
                $blueprint->fields($formKey),
                [],
            ),
            'cc' => $this->sourceConfig('member'),
            'fields' => [],
            'buttons' => [
                ['key' => 'approve', 'name' => '同意', 'label' => '同意', 'enabled' => true],
                ['key' => 'reject', 'name' => '拒绝', 'label' => '拒绝', 'enabled' => true],
                ['key' => 'transfer', 'name' => '转交', 'label' => '转交', 'enabled' => true],
            ],
            'advanced' => [
                'autoApprove' => ['initiator'],
                'emptyPolicy' => 'skip',
                'emptyPolicyMembers' => [],
            ],
            'signature' => ['enabled' => false, 'required' => false],
        ];
        // 复测 F23（HK23 · G-9）：按单上人员项 / 指定成员 / 角色审的，找不到人时流程暂停（不自动跳过）
        $node['advanced']['emptyPolicy'] = \App\Domain\Generation\Followthrough\ApproverFields::emptyPolicyFor((string) ($node['approver']['mode'] ?? ''));
        // 缺口 1（G1）：按人员项 / 指定成员 / 角色审的不「发起人本人自动同意」
        $node['advanced']['autoApprove'] = \App\Domain\Generation\Followthrough\ApproverFields::autoApproveFor((string) ($node['approver']['mode'] ?? ''));

        $afterNodeId = (string) ($op['afterNodeId'] ?? '');
        $beforeNodeId = (string) ($op['beforeNodeId'] ?? '');
        $first = ($op['position'] ?? '') === 'first';
        $inserted = [];
        $placed = false;

        if ($first) {
            $inserted[] = $node;
            $placed = true;
        }

        // 复测 F19（HK19 · S-A6）：锚点是条件分支节点本身（afterNodeId = cond_5），客户说的是「超过两千的那一档」——
        // 新步骤放进那一档的分支末尾（分支是空的也能放），不能放到所有分支后面（那样所有单子都要走它）。
        // 档位按 tier（出卡时按原话标上）或步骤名 / 说明里的「超过2000元」认；认不出档位的照旧放在条件节点后面，由核对照实说
        if (! $placed) {
            $anchor = $afterNodeId !== '' ? $afterNodeId : $beforeNodeId;
            foreach ($nodes as $k => $item) {
                if ($anchor === '' || (string) ($item['id'] ?? '') !== $anchor || ($item['type'] ?? '') !== 'condition' || ! is_array($item['branches'] ?? null)) {
                    continue;
                }
                $bi = self::branchForTier($item['branches'], self::opTier($op));
                if ($bi !== null) {
                    $children = is_array($item['branches'][$bi]['children'] ?? null) ? array_values($item['branches'][$bi]['children']) : [];
                    $nodes[$k]['branches'][$bi]['children'] = $beforeNodeId !== '' && $afterNodeId === '' ? [$node, ...$children] : [...$children, $node];
                    $inserted = $nodes;
                    $placed = true;
                    $nodes = [];
                }
                break;
            }
        }

        foreach ($nodes as $item) {
            if (! $placed && $beforeNodeId !== '' && (string) ($item['id'] ?? '') === $beforeNodeId) {
                $inserted[] = $node;
                $placed = true;
            }

            $inserted[] = $item;

            if (! $placed && $afterNodeId !== '' && (string) ($item['id'] ?? '') === $afterNodeId) {
                $inserted[] = $node;
                $placed = true;
            }
        }

        // 复测 F18（HK18 · G-A2）：顶层全是条件分支（「>8000 → 老板审批」）时，锚点在分支里——新步骤放进那个分支（锚点前 / 后）
        if (! $placed && ($afterNodeId !== '' || $beforeNodeId !== '')) {
            $nested = self::insertInBranch($nodes, $node, $beforeNodeId, $afterNodeId);
            if ($nested !== null) {
                $inserted = $nested;
                $placed = true;
            }
        }

        if (! $placed && ($afterNodeId !== '' || $beforeNodeId !== '')) {
            // 锚点写错了就驳回，不再悄悄放到最后 —— 实测里「复查放在区域经理审核之前」就是这样落到了最后
            throw PatchRejectedException::of(
                '审批流里没有顶层节点 '.($beforeNodeId !== '' ? $beforeNodeId : $afterNodeId).'，新步骤「'.$node['name'].'」不知道放哪。',
                '用节点清单里的 id：放某一步前面写 beforeNodeId，后面写 afterNodeId，放最前面写 "position": "first"。',
            );
        }

        if (! $placed) {
            // 没指定锚点就放在最后一级 —— 补一级终审是最常见的诉求
            $inserted[] = $node;
        }

        $flows = $blueprint->approvalFlows();
        $flows[$at]['flow']['nodes'] = $inserted;
        $flows[$at]['__frozen'] = true;

        $this->note('info', 'modify.node_inserted',
            '表单「'.($column['name'] ?? $formKey)."」新增审批节点「{$node['name']}」。");
        $this->flowsPatched[$formKey] = true;

        return $blueprint->with('approval_flows', $flows);
    }

    /**
     * 复测 F19：insert_node 要放进哪一档：op.tier = {op, number}（出卡时按客户原话标的），没有就从步骤名 / 说明里认（「老板审批（超过2000元）」）。
     *
     * @return array{op: string, number: float}|null
     */
    public static function opTier(array $op): ?array
    {
        if (is_array($op['tier'] ?? null) && in_array((string) ($op['tier']['op'] ?? ''), ['gt', 'gte', 'lt', 'lte'], true) && is_numeric($op['tier']['number'] ?? null)) {
            return ['op' => (string) $op['tier']['op'], 'number' => (float) $op['tier']['number']];
        }
        foreach ([(string) ($op['name'] ?? ''), (string) ($op['reply'] ?? '')] as $text) {
            $t = $text !== '' ? \App\Domain\Generation\Followthrough\ApprovalWish::tier($text) : null;
            if ($t !== null && ! \App\Domain\Generation\Followthrough\ApprovalWish::vague($text)) {
                return ['op' => (string) $t['op'], 'number' => (float) $t['number']];
            }
        }

        return null;
    }

    /**
     * 复测 F19：这一档（例如 > 2000）落在条件节点的哪个分支：取这一档里的一个金额，按分支条件（数值比较）挑第一个满足的；
     * 都不满足就是「其它情况」那支。条件看不懂（不是数值比较）时返回 null，不猜。
     *
     * @param  list<array<string, mixed>>  $branches
     * @param  array{op: string, number: float}|null  $tier
     */
    public static function branchForTier(array $branches, ?array $tier, bool $otherFieldsOff = false): ?int
    {
        if ($tier === null) {
            return null;
        }
        $n = $tier['number'];
        $sample = match ($tier['op']) {
            'gt' => $n + 1,
            'gte' => $n,
            'lt' => $n - 1,
            default => $n,
        };
        $default = null;
        $byPriority = $branches;
        uasort($byPriority, static fn ($a, $b): int => (int) ($a['priority'] ?? 0) <=> (int) ($b['priority'] ?? 0));
        foreach ($byPriority as $bi => $b) {
            if (! is_array($b)) {
                continue;
            }
            $rules = is_array($b['condition']['rules'] ?? null) ? $b['condition']['rules'] : [];
            if (($b['isDefault'] ?? false) === true || $rules === []) {
                $default ??= $bi;

                continue;
            }
            $all = (string) ($b['condition']['logic'] ?? 'all') !== 'any';
            $hits = [];
            foreach ($rules as $r) {
                // 复测 F24：「X 没填」这一支——拿来核的是一个有值的金额，不会走它
                $ro = (string) ($r['operator'] ?? '');
                if ($ro === 'empty' || $ro === 'notEmpty') {
                    $hits[] = $ro === 'notEmpty';

                    continue;
                }
                $v = $r['value'] ?? null;
                if (! is_numeric($v)) {
                    // 复测 F24（TierPaths 用）：按别的项分的支（「是否需校长加签 = 是」）按没触发算，只核金额这一条主路
                    if ($otherFieldsOff) {
                        $hits[] = false;

                        continue;
                    }

                    return null;
                }
                $v = (float) $v;
                $hits[] = match ((string) ($r['operator'] ?? '')) {
                    'gt' => $sample > $v,
                    'gte' => $sample >= $v,
                    'lt' => $sample < $v,
                    'lte' => $sample <= $v,
                    'eq' => $sample == $v,
                    'neq' => $sample != $v,
                    'between' => is_numeric($r['value2'] ?? null) && $sample >= $v && $sample <= (float) $r['value2'],
                    default => null,
                };
                if (end($hits) === null) {
                    return null;
                }
            }
            if ($all ? ! in_array(false, $hits, true) : in_array(true, $hits, true)) {
                return (int) $bi;
            }
        }

        return $default;
    }

    /**
     * 复测 F18（HK18 · G-A2）：在条件分支里找锚点，把新步骤放到它前面 / 后面；找不到返回 null。
     *
     * @param  list<array<string, mixed>>  $nodes
     * @return list<array<string, mixed>>|null
     */
    private static function insertInBranch(array $nodes, array $node, string $before, string $after): ?array
    {
        foreach ($nodes as $k => $item) {
            if (! is_array($item) || ! is_array($item['branches'] ?? null)) {
                continue;
            }
            foreach ($item['branches'] as $bi => $b) {
                if (! is_array($b)) {
                    continue;
                }
                $children = is_array($b['children'] ?? null) ? array_values($b['children']) : [];
                $out = [];
                $placed = false;
                foreach ($children as $c) {
                    if (! $placed && $before !== '' && (string) ($c['id'] ?? '') === $before) {
                        $out[] = $node;
                        $placed = true;
                    }
                    $out[] = $c;
                    if (! $placed && $after !== '' && (string) ($c['id'] ?? '') === $after) {
                        $out[] = $node;
                        $placed = true;
                    }
                }
                if (! $placed) {
                    $deeper = self::insertInBranch($children, $node, $before, $after);
                    if ($deeper !== null) {
                        $out = $deeper;
                        $placed = true;
                    }
                }
                if ($placed) {
                    $nodes[$k]['branches'][$bi]['children'] = $out;

                    return $nodes;
                }
            }
        }

        return null;
    }

    private function removeNode(Blueprint $blueprint, array $op): Blueprint
    {
        [$formKey, $column, $at, $flow] = $this->requireFlow($blueprint, $op);

        $nodeId = (string) ($op['nodeId'] ?? '');
        $nodes = $flow['flow']['nodes'] ?? [];
        $removed = null;

        $remaining = array_values(array_filter($nodes, static function (array $node) use ($nodeId, &$removed): bool {
            if ((string) ($node['id'] ?? '') === $nodeId) {
                $removed = $node;

                return false;
            }

            return true;
        }));

        if ($removed === null) {
            throw PatchRejectedException::of("审批流里没有顶层节点 {$nodeId}。",
                '只能删顶层节点；条件分支里的节点请改用 set_pattern 换骨架。');
        }

        if ($remaining === []) {
            // 一个节点都不剩的审批流在 workflow-service 那边启用会直接被拒
            throw PatchRejectedException::of(
                '审批流至少要有一个审批节点，不能把最后一级删掉。',
                '如果这张表单不需要审批，请把它改成普通表单。',
            );
        }

        $flows = $blueprint->approvalFlows();
        $flows[$at]['flow']['nodes'] = $remaining;
        $flows[$at]['__frozen'] = true;

        $this->note('warning', 'modify.node_removed', '表单「'.($column['name'] ?? $formKey)
            .'」已删除审批节点「'.($removed['name'] ?? $nodeId).'」。');
        $this->flowsPatched[$formKey] = true;

        return $blueprint->with('approval_flows', $flows);
    }

    /**
     * 调整审批顺序：把一步挪到最前、最后，或某一步的前 / 后。只动顶层节点。
     */
    private function moveNode(Blueprint $blueprint, array $op): Blueprint
    {
        [$formKey, $column, $at, $flow] = $this->requireFlow($blueprint, $op);

        $nodeId = (string) ($op['nodeId'] ?? '');
        $nodes = array_values($flow['flow']['nodes'] ?? []);
        $moving = null;
        $rest = [];

        foreach ($nodes as $node) {
            if ((string) ($node['id'] ?? '') === $nodeId) {
                $moving = $node;
            } else {
                $rest[] = $node;
            }
        }

        if ($moving === null) {
            throw PatchRejectedException::of("审批流里没有顶层节点 {$nodeId}。", '只能挪顶层节点；nodeId 从节点清单里取。');
        }

        $position = (string) ($op['position'] ?? '');
        $afterNodeId = (string) ($op['afterNodeId'] ?? '');
        $beforeNodeId = (string) ($op['beforeNodeId'] ?? '');
        $result = [];
        $placed = false;

        if ($position === 'first') {
            $result[] = $moving;
            $placed = true;
        }

        foreach ($rest as $node) {
            if (! $placed && $beforeNodeId !== '' && (string) ($node['id'] ?? '') === $beforeNodeId) {
                $result[] = $moving;
                $placed = true;
            }

            $result[] = $node;

            if (! $placed && $afterNodeId !== '' && (string) ($node['id'] ?? '') === $afterNodeId) {
                $result[] = $moving;
                $placed = true;
            }
        }

        if (! $placed) {
            if ($position !== 'last') {
                throw PatchRejectedException::of(
                    '没说把「'.($moving['name'] ?? $nodeId).'」挪到哪。',
                    'move_node 要给 "position": "first" / "last"，或 beforeNodeId / afterNodeId（节点清单里的 id）。',
                );
            }

            $result[] = $moving;
        }

        $flows = $blueprint->approvalFlows();
        $flows[$at]['flow']['nodes'] = $result;
        $flows[$at]['__frozen'] = true;

        $this->note('info', 'modify.node_moved', '表单「'.($column['name'] ?? $formKey).'」的审批步骤「'.($moving['name'] ?? $nodeId).'」已调整位置。');
        $this->flowsPatched[$formKey] = true;

        return $blueprint->with('approval_flows', $flows);
    }

    /**
     * 某一步审批人能填哪几项、看不到哪几项（平台的节点字段权限：editable / readonly / hidden）。
     *
     * 实测里「整改责任人提交整改结果」这一步一项都填不了，模型就把要填的东西写进节点名冒充。
     * 只列给出的字段，其余保持原来的设置；节点上没列的字段运行时按「只读」处理。
     */
    private function setNodeFields(Blueprint $blueprint, array $op): Blueprint
    {
        [$formKey, $column, $at, $flow] = $this->requireFlow($blueprint, $op);

        $nodeId = (string) ($op['nodeId'] ?? '');
        $wanted = is_array($op['fields'] ?? null) ? array_values(array_filter($op['fields'], 'is_array')) : [];

        if ($wanted === []) {
            throw PatchRejectedException::of('set_node_fields 需要 fields。', '写成 [{"fieldId": "fld_3", "visibility": "editable"}]，visibility 取 editable / readonly / hidden。');
        }

        $byId = array_column($blueprint->fields($formKey), null, 'id');
        $perms = [];

        foreach ($wanted as $item) {
            $fieldId = (string) ($item['fieldId'] ?? '');
            $visibility = (string) ($item['visibility'] ?? 'editable');

            if (! isset($byId[$fieldId])) {
                throw PatchRejectedException::of('表单「'.($column['name'] ?? $formKey)."」里没有字段 {$fieldId}。", 'fieldId 必须是这张表单现有的：'.self::fieldList(array_values($byId)).'。');
            }

            if (! in_array($visibility, ['editable', 'readonly', 'hidden'], true)) {
                throw PatchRejectedException::of("字段权限 {$visibility} 不存在。", 'visibility 只能是 editable（这一步能填）、readonly（能看不能改）、hidden（看不到）。');
            }

            // 复测 D4 · N7：自动算的（公式）、只读的项谁都填不了，设成「这一步能填」是假的：改成「能看」，回复里照实说
            if ($visibility === 'editable' && self::computedOrReadonly($byId[$fieldId])) {
                $visibility = 'readonly';
                $this->note('warning', 'modify.node_field_not_editable', '「'.(string) ($byId[$fieldId]['label'] ?? $fieldId).'」'
                    .(self::isFormula($byId[$fieldId]) ? '是自动算的' : '是只读的').'，审批那一步也填不了，设成了只能看。');
            }

            $perms[$fieldId] = ['fieldId' => $fieldId, 'label' => (string) ($byId[$fieldId]['label'] ?? ''), 'visibility' => $visibility];
        }

        $label = null;
        $nodes = $this->mapNode($flow['flow']['nodes'] ?? [], $nodeId, function (array $node) use ($perms, &$label): array {
            if (($node['type'] ?? '') !== 'approval') {
                throw PatchRejectedException::of('条件分支节点没有填写项。');
            }

            $current = [];

            foreach (is_array($node['fields'] ?? null) ? $node['fields'] : [] as $perm) {
                if (is_array($perm) && ($perm['fieldId'] ?? '') !== '') {
                    $current[(string) $perm['fieldId']] = $perm;
                }
            }

            $node['fields'] = array_values(array_replace($current, $perms));
            $label = (string) ($node['name'] ?? '');

            return $node;
        });

        if ($label === null) {
            throw PatchRejectedException::of("审批流里没有节点 {$nodeId}。", 'nodeId 必须来自审批流节点清单。');
        }

        $flows = $blueprint->approvalFlows();
        $flows[$at]['flow']['nodes'] = $nodes;
        $flows[$at]['__frozen'] = true;

        $this->note('info', 'modify.node_fields', '表单「'.($column['name'] ?? $formKey)."」审批步骤「{$label}」的填写项已设置。");
        $this->flowsPatched[$formKey] = true;

        return $blueprint->with('approval_flows', $flows);
    }

    /**
     * 「没弄好打回去重弄」：给这一步开「退回」。平台的退回按钮（rollback）可以退回上一步或之前任一步，
     * 退回后重新提交直接回到这一步（resumeMode = current），不用从头再批一遍。
     */
    private function setNodeRollback(Blueprint $blueprint, array $op): Blueprint
    {
        [$formKey, $column, $at, $flow] = $this->requireFlow($blueprint, $op);

        $nodeId = (string) ($op['nodeId'] ?? '');
        $enabled = (bool) ($op['enabled'] ?? true);
        $scope = in_array($op['scope'] ?? null, ['prev', 'all_before'], true) ? (string) $op['scope'] : 'prev';
        $label = null;

        $nodes = $this->mapNode($flow['flow']['nodes'] ?? [], $nodeId, function (array $node) use ($enabled, $scope, &$label): array {
            if (($node['type'] ?? '') !== 'approval') {
                throw PatchRejectedException::of('条件分支节点不能设置退回。');
            }

            $buttons = array_values(array_filter(is_array($node['buttons'] ?? null) ? $node['buttons'] : [], static fn ($b): bool => is_array($b) && ($b['key'] ?? '') !== 'rollback'));

            // 节点原来没配按钮（设计器按默认显示同意 / 拒绝 / 转交）：只写一个「退回」会把默认的冲掉，
            // 审批人就只剩退回、没法同意。先补上默认那几个，再加退回
            if ($buttons === []) {
                $buttons = self::DEFAULT_BUTTONS;
            }
            $buttons[] = ['key' => 'rollback', 'name' => '退回', 'label' => '退回重做', 'enabled' => $enabled, 'scope' => $scope, 'resumeMode' => 'current', 'commentRequired' => true];
            $node['buttons'] = $buttons;
            $label = (string) ($node['name'] ?? '');

            return $node;
        });

        if ($label === null) {
            throw PatchRejectedException::of("审批流里没有节点 {$nodeId}。", 'nodeId 必须来自审批流节点清单。');
        }

        $flows = $blueprint->approvalFlows();
        $flows[$at]['flow']['nodes'] = $nodes;
        $flows[$at]['__frozen'] = true;

        $this->note('info', 'modify.node_rollback', '表单「'.($column['name'] ?? $formKey)."」审批步骤「{$label}」".($enabled ? '可以退回重做' : '不再能退回').'。');
        $this->flowsPatched[$formKey] = true;

        return $blueprint->with('approval_flows', $flows);
    }

    /**
     * 普通单据改成要审批的单据。
     *
     * 只在系统还没发布时能做：平台的栏目类型建好就定了（company-service 没有改类型的接口，发布同步也不改它）。
     * 已发布的照实驳回，替代办法是另建一张要审批的单据。
     */
    private function convertToFlow(Blueprint $blueprint, array $op): Blueprint
    {
        [$formKey, $column] = $this->requireForm($blueprint, $op);

        if (($column['node_type'] ?? '') === 'flow_form') {
            throw PatchRejectedException::of('「'.($column['name'] ?? $formKey).'」本来就是要审批的单据。', '直接用 set_pattern / insert_node 调整它的审批。');
        }

        if ($this->published) {
            throw PatchRejectedException::of(
                '系统已经发布，「'.($column['name'] ?? $formKey).'」不能再从普通单据改成要审批的单据（平台不支持改栏目类型）。',
                '在 reply 里照实说明做不到，替代办法：新建一张要审批的单据（add_form nodeType=flow_form），让它选这张单据的记录。',
            );
        }

        $patternCode = (string) ($op['patternCode'] ?? 'single_approver');

        if ($this->patterns->approval($patternCode) === null) {
            throw PatchRejectedException::of("审批骨架 {$patternCode} 不存在。", 'patternCode 必须从审批骨架清单里选。');
        }

        $columns = $blueprint->columns();

        foreach ($columns as $i => $item) {
            if (($item['key'] ?? '') === $formKey) {
                $columns[$i]['node_type'] = 'flow_form';
            }
        }

        $flows = $blueprint->approvalFlows();
        $flows[] = [
            '__columnKey' => $formKey,
            'form_name' => (string) ($column['name'] ?? $formKey),
            'pattern_code' => $patternCode,
            'params' => is_array($op['params'] ?? null) ? $op['params'] : [],
            'flow' => ['nodes' => [], 'settings' => []],
        ];

        $this->columnsChanged = true;
        $this->flowsPatched[$formKey] = true;
        $this->note('info', 'modify.form_converted', '「'.($column['name'] ?? $formKey).'」改成了要审批的单据。');

        return $blueprint->with('columns', $columns)->with('approval_flows', $flows);
    }

    /**
     * 往同一批里刚建、还没生成字段的表单加字段：记进它的用途，字段生成那一步照着建。
     *
     * 以前直接驳回「表单还没有生成字段」，实测「新建门店档案并加店名」修了三轮都过不去。
     */
    private function planFieldOnNewForm(Blueprint $blueprint, string $formKey, array $column, array $spec): Blueprint
    {
        $label = trim((string) ($spec['label'] ?? ''));

        if ($label === '') {
            throw PatchRejectedException::of('新增字段缺少 label。');
        }

        $type = (string) ($spec['type'] ?? '');
        $options = array_values(array_filter(array_map(
            static fn ($o): string => trim((string) (is_array($o) ? ($o['label'] ?? '') : $o)),
            is_array($spec['options'] ?? null) ? $spec['options'] : [],
        )));
        $children = array_values(array_filter(array_map(
            static fn ($c): string => is_array($c) ? trim((string) ($c['label'] ?? '')).(($c['type'] ?? '') === 'image_upload' ? '（图片）' : '') : '',
            is_array($spec['children'] ?? null) ? $spec['children'] : [],
        )));
        $extra = [];
        if ($options !== []) {
            $extra[] = implode('/', array_slice($options, 0, 8));
        }
        if ($children !== []) {
            $extra[] = '每行填：'.implode('、', array_slice($children, 0, 12));
        }
        if (is_string($spec['formula'] ?? null) && trim($spec['formula']) !== '') {
            $extra[] = '自动算：'.mb_substr(trim($spec['formula']), 0, 60);
        }
        if (($spec['required'] ?? false) === true) {
            $extra[] = '必填';
        }
        $describe = $label.($type !== '' ? '（'.FieldTypeVocabulary::label($type).($extra !== [] ? '：'.implode('，', $extra) : '').'）' : '');
        $this->plannedLabels[$formKey][trim((string) ($spec['key'] ?? ''))] = $label;
        $this->plannedLabels[$formKey][$label] = $label;

        $columns = $blueprint->columns();

        foreach ($columns as $i => $item) {
            if (($item['key'] ?? '') !== $formKey) {
                continue;
            }

            $purpose = (string) ($item['purpose'] ?? '');
            // 大系统上一张新表常带十几项加一张明细（实测 17 项 + 8 列），600 字会把后面的截掉
            $columns[$i]['purpose'] = mb_substr(trim($purpose.(str_contains($purpose, '要有这些字段：') ? '、' : ' 要有这些字段：').$describe), 0, 1500);
        }

        $this->note('info', 'modify.field_planned', '新表单「'.($column['name'] ?? $formKey).'」生成字段时会带上「'.$label.'」。');

        return $blueprint->with('columns', $columns);
    }

    /**
     * 新加的字段不许是占位：选项「选项1 / 选项2」「待补充…」、和已有的同名（尤其同名明细表）、冒充自动能力的手填项。
     *
     * @param  array<int, array>  $existing
     * @param  array<int, array>  $added
     */
    private function assertFieldsAreReal(array $existing, array $added, string $formName): void
    {
        foreach ($added as $field) {
            $label = trim((string) ($field['label'] ?? ''));
            $parentId = $field['parentId'] ?? null;

            foreach ($existing as $other) {
                if (($other['parentId'] ?? null) === $parentId && trim((string) ($other['label'] ?? '')) === $label) {
                    throw new PatchRejectedException(
                        '表单「'.$formName.'」'.($parentId !== null ? '这张明细里' : '').'已经有「'.$label.'」了（'.($other['id'] ?? '').(($other['type'] ?? '') === 'subform' ? '，是一张明细表' : '').'），不能再加一个同名的。',
                        ($other['type'] ?? '') === 'subform'
                            ? '要往已有的明细里加列，用 add_field 并写 "parentFieldId": "'.($other['id'] ?? '').'"；要改它就用 update_field。'
                            : '要改它就用 update_field '.($other['id'] ?? '').'；确实是另一项就换个能区分的名字。',
                        // 明细表同名多半是模型想往明细里加列写错了，仍回灌给它改；普通字段同名就只跳过这一项
                        ($other['type'] ?? '') === 'subform' ? null : ($formName !== '' ? '「'.$formName.'」' : '这张表').($parentId !== null ? '这张明细里' : '').'已经有「'.$label.'」了，这次没有再加一个同名的。',
                    );
                }
                // 复测 F6：已有「物料或产品」又加「物料」—— 新名字正好是已有项名字里用 或 / 、/ / 分开的一段，就是同一项
                $otherLabel = trim((string) ($other['label'] ?? ''));
                if (($other['parentId'] ?? null) === $parentId && $label !== '' && mb_strlen($label) >= 2 && ($other['type'] ?? '') !== 'subform'
                    && preg_match('/或|\/|、|及/u', $otherLabel) === 1
                    && in_array($label, array_map('trim', preg_split('/或|\/|、|及/u', $otherLabel) ?: []), true)) {
                    throw new PatchRejectedException(
                        '表单「'.$formName.'」已经有「'.$otherLabel.'」了（'.($other['id'] ?? '').'），「'.$label.'」就是它，不能再加一个。',
                        '要改它（比如换成从别的表单里选）就用 update_field '.($other['id'] ?? '').'；确实是另一项就换个能区分的名字。',
                        ($formName !== '' ? '「'.$formName.'」' : '这张表').'已经有「'.$otherLabel.'」，「'.$label.'」就是它，这次没有再加。要改它（比如换成从别的表单里选）跟我说一声。',
                    );
                }
            }

            if (FieldTypeVocabulary::supportsOptions((string) ($field['type'] ?? '')) && self::placeholderOptions($field)) {
                throw PatchRejectedException::of(
                    '新字段「'.$label.'」的选项是「'.implode(' / ', FieldMutator::optionLabels($field)).'」这种占位，用户拿到没法用。',
                    '给出真实的选项：用户没说就按行业惯例或已有数据推荐一组（3~6 个），并在 reply 里列出来请他确认。',
                );
            }

            FakeCapability::assertFieldIsReal($field);
        }
    }

    /** 选项是设计器自带的「选项1 / 选项2」，或者「待补充门店一」这种没意义的占位 */
    private static function placeholderOptions(array $field): bool
    {
        $labels = FieldMutator::optionLabels($field);

        if ($labels === []) {
            return false;   // 关联选择这类没有本地选项的，不归这里管
        }

        if (FieldMutator::hasPlaceholderOptions($field)) {
            return true;
        }

        $placeholders = array_filter($labels, static fn (string $l): bool => preg_match('/^(选项|待补充|待定|待填|示例|样例|请选择|xx|XX|某)/u', trim($l)) === 1);

        return count($placeholders) * 2 >= count($labels);
    }

    /**
     * 递归找节点并替换（条件分支里的节点也能改到）。
     *
     * @param  array<int, array>  $nodes
     * @param  callable(array): array  $mutate
     * @return array<int, array>
     */
    private function mapNode(array $nodes, string $nodeId, callable $mutate): array
    {
        foreach ($nodes as $i => $node) {
            if ((string) ($node['id'] ?? '') === $nodeId) {
                $nodes[$i] = $mutate($node);

                continue;
            }

            foreach ($node['branches'] ?? [] as $j => $branch) {
                $nodes[$i]['branches'][$j]['children'] = $this->mapNode(
                    $branch['children'] ?? [],
                    $nodeId,
                    $mutate,
                );
            }
        }

        return $nodes;
    }

    /** @param array<int, array> $nodes */
    private function nextNodeId(array $nodes): string
    {
        $max = 0;

        // 复测 F18：分支里的步骤编号也算（新步骤可以放进分支，编号不能和分支里的撞）
        $walk = static function (array $list) use (&$walk, &$max): void {
            foreach ($list as $node) {
                if (! is_array($node)) {
                    continue;
                }
                if (preg_match('/_(\d+)$/', (string) ($node['id'] ?? ''), $m) === 1) {
                    $max = max($max, (int) $m[1]);
                }
                foreach ((array) ($node['branches'] ?? []) as $b) {
                    if (is_array($b)) {
                        if (preg_match('/_(\d+)$/', (string) ($b['id'] ?? ''), $m) === 1) {
                            $max = max($max, (int) $m[1]);
                        }
                        $walk((array) ($b['children'] ?? []));
                    }
                }
            }
        };
        $walk($nodes);

        return 'appr_'.($max + 1);
    }

    /**
     * 组一份完整的 SourceConfig。
     *
     * 键必须给全：设计器读到缺失的键会当 undefined，保存回去就是个残缺对象，
     * 下次打开审批人面板直接白屏。
     *
     * @param  array<int, array>  $fields
     */
    private function buildApprover(array $approver, array $fields, array $current): array
    {
        $mode = (string) ($approver['mode'] ?? ($current['mode'] ?? 'deptLeader'));

        // role 平台没实现，启用审批流时会被 workflow-service 直接拒掉
        if (! in_array($mode, ['member', 'memberField', 'initiator', 'deptLeader'], true)) {
            throw PatchRejectedException::of(
                "审批人模式 {$mode} 不被支持。",
                'mode 只能是 deptLeader（主管）、memberField（按表单人员字段）或 initiator（发起人）。',
            );
        }

        $strategy = (string) ($approver['strategy'] ?? ($current['strategy'] ?? 'all'));
        $config = $this->sourceConfig($mode);
        $config['strategy'] = in_array($strategy, ['all', 'any', 'order'], true) ? $strategy : 'all';

        if ($mode === 'deptLeader') {
            $level = (int) ($approver['deptLeaderLevel'] ?? $current['deptLeaderLevel'] ?? 1);
            $config['deptLeaderLevel'] = max(1, min(10, $level));

            return $config;
        }

        if ($mode === 'member') {
            // E4：指定到人只认用户 @ 过的（和这一步原来就有的），模型编的人名 / 编号驳回
            $config['members'] = \App\Domain\Composer\MentionApprover::members($approver, $current);

            return $config;
        }

        if ($mode !== 'memberField') {
            return $config;
        }

        $code = (string) ($approver['memberFieldCode'] ?? $approver['memberFieldKey'] ?? '');
        $field = $this->findMemberField($fields, $code);

        if ($field === null) {
            // 狠测 P1：以前一律提示「先 add_field 加人员字段」，可那一栏（维修师傅）明明已经有了，模型被带去重复建
            $members = self::fieldList($fields, ['member_picker', 'member_multi']);

            throw PatchRejectedException::of(
                $code === ''
                    ? '按人员字段取审批人时必须指定 memberFieldCode。'
                    : "表单里没有人员字段 {$code}。",
                $members !== '（没有）'
                    ? '这张表单现有的人员字段：'.$members.'。memberFieldCode 填其中一个的 code；确实都不对才 add_field 加一个 member_picker。'
                    : '这张表单还没有人员字段：同一批里先 add_field 加一个 member_picker 字段，再把它的 code 指定为审批人。',
            );
        }

        $config['memberFieldId'] = (string) $field['id'];
        $config['memberFieldLabel'] = (string) $field['label'];
        $config['memberFieldMulti'] = in_array((string) $field['type'], ['member_multi', 'department_multi'], true);

        return $config;
    }

    /**
     * 按 code 精确找人员字段。
     *
     * 刻意不做「找不到就挑一个」的兜底：审批人是谁属于业务判断，猜错了没人会发现，
     * 直到真有一张单子转到了错误的人手上。宁可驳回让模型说清楚。
     *
     * @param  array<int, array>  $fields
     */
    private function findMemberField(array $fields, string $code): ?array
    {
        if ($code === '') {
            return null;
        }

        $members = array_values(array_filter($fields, static fn (array $f): bool => in_array((string) ($f['type'] ?? ''), ['member_picker', 'member_multi'], true)));

        // code 一字不差优先；模型写成字段编号或字段名（也是一字不差）时一样认，这不是猜
        foreach (['code', 'id', 'label'] as $key) {
            $hits = array_values(array_filter($members, static fn (array $f): bool => (string) ($f[$key] ?? '') === \App\Support\Text::trim($code, " 「」")));

            if (count($hits) === 1) {
                return $hits[0];
            }
        }

        return null;
    }

    private function sourceConfig(string $mode): array
    {
        return [
            'mode' => $mode,
            'members' => [],
            'roles' => [],
            'memberFieldId' => '',
            'memberFieldLabel' => '',
            'memberFieldMulti' => false,
            'deptLeaderLevel' => 1,
        ];
    }

    /** @return array{0: string, 1: array} */
    private function requireFlowForm(Blueprint $blueprint, array $op): array
    {
        [$formKey, $column] = $this->requireForm($blueprint, $op);

        if (($column['node_type'] ?? '') !== 'flow_form') {
            throw PatchRejectedException::of(
                '「'.($column['name'] ?? $formKey).'」是普通表单，没有提交审批的入口，配了审批流也不会触发。',
                '如果这张表单确实要走审批，先把它改成流程表单。',
            );
        }

        return [$formKey, $column];
    }

    /**
     * 拿到这张单据的审批流。
     *
     * 同一批里刚 convert_to_flow / set_pattern 的单据只有骨架、还没展开节点（平时等产物阶段展开）。
     * 狠测 P2：「先转成流程单，再让派给的师傅审」整批被「还没有审批流」驳回。这里当场按骨架展开，
     * 后面的节点操作就落在展开出来的节点上（改过的流会打上 __frozen，产物阶段原样保留）。
     * 蓝图按引用传：展开后的流要留在调用方手里的蓝图上。
     *
     * @return array{0: string, 1: array, 2: int, 3: array}
     */
    private function requireFlow(Blueprint &$blueprint, array $op): array
    {
        [$formKey, $column] = $this->requireFlowForm($blueprint, $op);

        $flows = $blueprint->approvalFlows();
        $at = $this->indexOfColumnKey($flows, $formKey);

        if ($at !== null && ($flows[$at]['flow']['nodes'] ?? []) === []) {
            $expanded = $this->expandFlow($blueprint, $flows[$at], $formKey, (string) ($column['name'] ?? $formKey));

            if ($expanded !== null) {
                $flows[$at]['flow'] = $expanded;
                $blueprint = $blueprint->with('approval_flows', $flows);
            }
        }

        if ($at === null || ($flows[$at]['flow']['nodes'] ?? []) === []) {
            throw PatchRejectedException::of(
                '表单「'.($column['name'] ?? $formKey).'」还没有审批流。',
                '在同一批里先用 set_pattern 给它选一套审批骨架（普通单据先 convert_to_flow），后面的节点操作会接着在展开出来的节点上做。',
            );
        }

        return [$formKey, $column, $at, $flows[$at]];
    }

    /** 按骨架当场展开一条只有骨架的审批流；展开不出来返回 null */
    private function expandFlow(Blueprint $blueprint, array $entry, string $formKey, string $formName): ?array
    {
        $pattern = $this->patterns->approval((string) ($entry['pattern_code'] ?? ''));
        $fields = $blueprint->fields($formKey);

        if ($pattern === null || $fields === []) {
            return null;
        }

        try {
            $built = (new ApprovalFlowBuilder)->build($pattern, is_array($entry['params'] ?? null) ? $entry['params'] : [], $fields, $formName);
        } catch (\Throwable) {
            return null;
        }

        if (($built['flow']['nodes'] ?? []) === [] || ! ApprovalFlowBuilder::validate($built['flow'], $formName)->passed()) {
            return null;
        }

        return $built['flow'];
    }

    /** @param array<int, array> $items */
    private function indexOfColumnKey(array $items, string $columnKey): ?int
    {
        foreach ($items as $i => $item) {
            if ((string) ($item['__columnKey'] ?? '') === $columnKey) {
                return $i;
            }
        }

        return null;
    }

    // ---------- 打印模板 ----------

    private function regeneratePrint(Blueprint $blueprint, array $op): Blueprint
    {
        [$formKey, $column] = $this->requireForm($blueprint, $op);

        $patternCode = (string) ($op['patternCode'] ?? '');
        $pattern = $this->patterns->print($patternCode);

        if ($pattern === null) {
            throw PatchRejectedException::of(
                "打印骨架 {$patternCode} 不存在。",
                'patternCode 必须从我给出的打印骨架清单里选。',
            );
        }

        $formName = (string) ($column['name'] ?? $formKey);
        $params = PrintLayout::enrich($blueprint, $formKey, $patternCode, is_array($op['params'] ?? null) ? $op['params'] : []);
        $templates = $blueprint->printTemplates();
        $at = $this->indexOfColumnKey($templates, $formKey);
        $name = trim((string) ($op['name'] ?? ''));

        $entry = [
            '__columnKey' => $formKey,
            'form_name' => $formName,
            'pattern_code' => $patternCode,
            'name' => mb_substr($name !== '' ? $name : $formName.'打印模板', 0, 128),
            'is_default' => true,
            'params' => $params,
            // 网格当场展开。之前只落选型、指望后面的重展开去填，结果重展开一旦
            // 没跑成，用户在工作台看到的就是一份 0 行 0 列的空模板
            'data' => $this->expandPrintGrid($pattern, $params, $blueprint->fields($formKey), $formName),
        ];

        if ($at === null) {
            $templates[] = $entry;
        } else {
            $entry['is_default'] = (bool) ($templates[$at]['is_default'] ?? true);
            $templates[$at] = $entry;
        }

        $this->note('info', 'modify.print_regenerated',
            '表单「'.$formName.'」的打印模板已按「'.($pattern['name'] ?? $patternCode).'」版式重新生成。');

        return $blueprint->with('print_templates', $templates);
    }

    /**
     * 按骨架把打印网格展开出来；表单还没有字段时留空，等字段阶段跑完再由重展开补上。
     *
     * @param  array<int, array>  $fields
     * @return array<string, mixed>
     */
    private function expandPrintGrid(array $pattern, array $params, array $fields, string $formName): array
    {
        if ($fields === []) {
            return [];
        }

        $outcome = (new PrintTemplateBuilder)->build($pattern, $params, $fields, $formName);

        foreach ($outcome['notes'] as $note) {
            $this->note('warning', (string) $note['code'], (string) $note['message']);
        }

        if (! PrintTemplateBuilder::validate($outcome['data'], $formName)->passed()) {
            throw PatchRejectedException::of(
                '骨架「'.($pattern['name'] ?? '').'」按这些参数展开不出合法的网格。',
                '检查 headerFieldKeys / slotFieldKeys 是否都是这张表单里存在的字段 key。',
            );
        }

        return $outcome['data'];
    }

    // ---------- 数据流 ----------

    /**
     * 按版式重建一条数据流。
     *
     * 和打印模板一样当场展开成图，而不是只落一个选型等重展开去补：重展开一旦没跑成，
     * 用户在工作台上看到的就是一张空画布，而数据工厂那边会因为图不完整发布不了。
     */
    private function regenerateDataFlow(Blueprint $blueprint, array $op): Blueprint
    {
        $op = $this->correctDataFlowOp($blueprint, $op);
        $flowCode = (string) ($op['flowCode'] ?? $op['patternCode'] ?? '');
        $definition = $this->dataFlows->get($flowCode);

        if ($definition === null) {
            throw PatchRejectedException::of(
                "数据流版式 {$flowCode} 不存在。",
                'flowCode 只能取这些值：'.$this->legalFlowCodes($blueprint).'。'
                .'要按门店 / 小区 / 师傅这类某一项排名或统计，用 rank_count（数条数）或 rank_amount（再对一个数值求合计和平均），'
                .'给 formKey 和 params.slotFieldKeys.category（分组那一项的字段 code），rank_amount 再给 slotFieldKeys.amount。',
            );
        }

        $flows = $blueprint->dataFlows();
        $at = $this->indexOfDataFlow($flows, $flowCode);
        $reportName = trim((string) ($op['name'] ?? '')) ?: (string) ($definition['name'] ?? $flowCode);
        $params = is_array($op['params'] ?? null) ? $op['params'] : [];
        $effective = self::effectiveFlowDefinition($definition, $params);

        // 数据源多半不用重说：改一条已有的流就沿用它现在指的表单，新建的就按
        // 版式指名的那张找。模型只在「换个表统计」时才需要显式给 formKey
        $given = trim((string) ($op['formKey'] ?? ''));
        $formKey = $given !== '' && $blueprint->isFormColumn($given) ? $given
            : (string) (($at === null ? null : $flows[$at]['__columnKey'] ?? null) ?? $this->findDataFlowSource($blueprint, $definition) ?? '');

        // 会话 120：版式默认的「特种作业人员资质台账」在这套系统里叫「特种作业操作证台账」，以前 formKey 落成空串，
        // 驳回成「栏目  不存在」。现在按槽位在本系统表单里对得上几项挑最像的；挑不出就照实说要用户指定哪张表
        if ($formKey === '' || ! $blueprint->isFormColumn($formKey)) {
            $formKey = $this->pickDataFlowSource($blueprint, $effective, $params, $reportName, $definition, $given);
        }

        $op['formKey'] = $formKey;

        [$formKey, $column] = $this->requireForm($blueprint, $op);

        $formName = (string) ($column['name'] ?? $formKey);
        $fields = $blueprint->fields($formKey);

        if ($fields === []) {
            throw PatchRejectedException::of(
                '表单「'.$formName.'」还没有字段，建不出数据流。',
                '先让字段阶段跑完，再来配这条数据流。',
            );
        }

        // 名字差一点的槽位（「复审到期日」↔「证书有效期至」）补上映射；本来对得上的、模型指定的都不动
        $params = $this->fillFuzzySlots($effective, $params, $fields, $reportName);

        $outcome = (new DataFlowBuilder)->build($definition, $params, $fields, $formKey, $formName);

        foreach ($outcome['notes'] as $note) {
            $this->note('warning', (string) $note['code'], (string) $note['message']);
        }

        if ($outcome['data']['nodes'] === []) {
            // 被驳回的这一条留下的 note 会被撤回（applyOne），所以缺哪一项必须写进驳回原因本身：修正轮和最后「没做到」的人话都靠它
            throw PatchRejectedException::of(
                '报表「'.$reportName.'」在表单「'.$formName.'」上建不出来：'.self::flowNotesText($outcome['notes'], $formName).'。',
                self::flowRepairHint($effective, $fields, $params),
            );
        }

        $name = $reportName;

        if (! DataFlowBuilder::validate($outcome['data'], $name)->passed()) {
            throw PatchRejectedException::of(
                '报表「'.$name.'」按这些参数展开出的图不合法（多半是要求和的那一项不是数字）。',
                '检查 slotFieldKeys 指的字段类型对不对：求和的那一列必须是数值字段。',
            );
        }

        $entry = [
            '__columnKey' => $formKey,
            'form_name' => $formName,
            'pattern_code' => $flowCode,
            'name' => mb_substr($name, 0, 128),
            'kind' => (string) ($definition['kind'] ?? 'report'),
            'priority' => (int) ($definition['priority'] ?? 999),
            'schedule' => (string) ($op['schedule'] ?? $definition['schedule'] ?? 'daily_1'),
            'dataset_name' => (string) ($definition['output']['dataset_name'] ?? $name),
            'params' => $params,
            'slots' => $outcome['slots'],
            'data' => $outcome['data'],
        ];

        if (! in_array($entry['schedule'], DataFlowBuilder::SCHEDULES, true)) {
            throw PatchRejectedException::of(
                "调度周期 {$entry['schedule']} 不是数据工厂认识的预设。",
                'schedule 只能取 '.implode('、', DataFlowBuilder::SCHEDULES).'。',
            );
        }

        if ($at === null) {
            $flows[] = $entry;
        } else {
            $flows[$at] = $entry;
        }

        $this->note('info', 'modify.data_flow_regenerated',
            '数据流「'.$entry['name'].'」已按「'.($definition['name'] ?? $flowCode).'」版式重新生成。');

        return $blueprint->with('data_flows', array_values($flows));
    }

    /** 和 DataFlowBuilder::build 同一个规则：对话里改过 / 新搭的报表，完整版式在 params.definition */
    private static function effectiveFlowDefinition(array $definition, array $params): array
    {
        if (is_array($params['definition'] ?? null) && is_array($params['definition']['steps'] ?? null) && $params['definition']['steps'] !== []) {
            return $params['definition'] + ['name' => $definition['name'] ?? null];
        }

        return $definition;
    }

    /**
     * 版式默认的数据源表单在这套系统里找不到（名字、key 都对不上）时，按槽位命中率在本系统的表单里挑一张。
     *
     * 只在「每个槽位都对得上（一字不差或名字互相包含）、一字不差的占大头、而且明显比第二名好」时才挑：
     * 挑错了表，出来的是一张数据全错的报表，比不出更糟。挑不出就驳回，原因写成用户看得懂的话，并列出可选的表。
     *
     * @throws PatchRejectedException
     */
    private function pickDataFlowSource(Blueprint $blueprint, array $effective, array $params, string $reportName, array $definition, string $given = ''): string
    {
        $overrides = is_array($params['slotFieldKeys'] ?? null) ? $params['slotFieldKeys'] : [];
        $ranked = [];

        foreach ($blueprint->formColumns() as $column) {
            $key = (string) ($column['key'] ?? '');
            $fields = $key === '' ? [] : $blueprint->fields($key);

            if ($fields === []) {
                continue;
            }

            $m = DataFlowBuilder::matchSlots($effective, $fields, $overrides);

            if ($m['total'] === 0) {
                continue;
            }

            $ranked[] = [
                'key' => $key,
                'name' => (string) ($column['name'] ?? $key),
                'score' => (count($m['exact']) + 0.6 * count($m['fuzzy'])) / $m['total'],
                'covered' => $m['missing'] === [],
                'hit' => count($m['exact']) + count($m['fuzzy']),
                'total' => $m['total'],
                'missing' => array_values($m['missing']),
            ];
        }

        usort($ranked, static fn (array $a, array $b): int => [$b['covered'], $b['score']] <=> [$a['covered'], $a['score']]);

        $top = $ranked[0] ?? null;
        $second = $ranked[1] ?? null;
        $defaultName = trim((string) ($definition['source']['form_name'] ?? ''));

        if ($top !== null && $top['covered'] && $top['score'] >= 0.7
            && ($second === null || ! $second['covered'] || $top['score'] - $second['score'] >= 0.1)) {
            $this->note('info', 'modify.data_flow_source_picked',
                '报表「'.$reportName.'」'.($defaultName !== '' ? '默认用的「'.$defaultName.'」这套系统里没有，' : '')
                .'按要用到的项最对得上的「'.$top['name'].'」来做（'.$top['total'].' 项都对上了）。');

            return $top['key'];
        }

        $slotNames = array_values(array_filter(array_map(
            static fn ($spec, $slot): string => is_array($spec) ? (string) ($spec['label'] ?? $slot) : '',
            (array) ($effective['source']['slots'] ?? []),
            array_keys((array) ($effective['source']['slots'] ?? [])),
        )));
        $options = array_slice(array_map(
            static fn (array $r): string => '「'.$r['name'].'」（对上 '.$r['hit'].'/'.$r['total'].' 项）',
            array_values(array_filter($ranked, static fn (array $r): bool => $r['hit'] > 0)),
        ), 0, 5);

        if ($options === []) {
            $options = array_slice(array_map(static fn (array $c): string => '「'.(string) ($c['name'] ?? '').'」', $blueprint->formColumns()), 0, 8);
        }

        $why = $given !== ''
            ? '指定的数据来源「'.$given.'」不是这套系统里的表单'
            : ($defaultName !== '' ? '它默认用「'.$defaultName.'」，这套系统里没有这张表' : '没说用哪张表统计');
        $ambiguous = $top !== null && $top['covered'] && $second !== null && $second['covered'];

        throw PatchRejectedException::of(
            '报表「'.$reportName.'」没找到数据来源表单：'.$why
            .($ambiguous ? '，有好几张表都对得上，不好替您定' : '，其他表也对不全它要的'.($slotNames === [] ? '项' : '「'.implode('、', array_slice($slotNames, 0, 6)).'」'))
            .'。请告诉我用哪张表'.($options === [] ? '' : '（可选：'.implode('、', $options).'）').'。',
            '在这条 regenerate_data_flow 里写 formKey（栏目清单里的 key），并用 params.slotFieldKeys 把版式要的每一项（'
            .implode('、', array_map(static fn ($slot, $spec): string => $slot.'='.(is_array($spec) ? (string) ($spec['label'] ?? $slot) : $slot), array_keys((array) ($effective['source']['slots'] ?? [])), (array) ($effective['source']['slots'] ?? [])))
            .'）对到那张表单里的字段 code 或 fld_N 编号；这套系统里确实没有合适的表，就在 reply 里照实问用户用哪张表，不要编一张新表凑数。',
        );
    }

    /** 名字差一点的槽位补进 slotFieldKeys：只补版式默认名字和模型指定都对不上的，补了哪几项记 note */
    private function fillFuzzySlots(array $effective, array $params, array $fields, string $reportName): array
    {
        $overrides = is_array($params['slotFieldKeys'] ?? null) ? $params['slotFieldKeys'] : [];
        $m = DataFlowBuilder::matchSlots($effective, $fields, $overrides);

        if ($m['fuzzy'] === [] || $m['missing'] !== []) {
            // 还有对不上的：不补，让驳回原因把缺的项原样报出来（补了一半的映射只会让修正轮更乱）
            return $params;
        }

        $labels = [];
        foreach ($fields as $f) {
            $labels[(string) ($f['code'] ?? '')] = (string) ($f['label'] ?? '');
        }

        $said = [];
        foreach ($m['fuzzy'] as $slot => $code) {
            $overrides[$slot] = $code;
            $said[] = '「'.(string) ($effective['source']['slots'][$slot]['label'] ?? $slot).'」用「'.($labels[$code] ?? $code).'」';
        }

        $params['slotFieldKeys'] = $overrides;
        $this->note('info', 'modify.data_flow_slots_matched', '报表「'.$reportName.'」里名字不完全一样的几项按最接近的对上：'.implode('，', $said).'。');

        return $params;
    }

    /** DataFlowBuilder 的 notes 换成驳回原因里的一句话：缺哪几项、哪一项不对 */
    private static function flowNotesText(array $notes, string $formName): string
    {
        $missing = [];
        $other = [];

        foreach ($notes as $note) {
            $message = (string) ($note['message'] ?? '');

            if (($note['code'] ?? '') === 'data_flow.slot_unmapped' && preg_match('/里的「([^」]+)」/u', $message, $mm) === 1) {
                $missing[] = '「'.$mm[1].'」';
            } elseif ($message !== '') {
                $other[] = \App\Support\Text::rtrim((string) preg_replace('/^数据流「[^」]*」的?/u', '', $message), '。');
            }
        }

        $parts = [];
        if ($missing !== []) {
            $parts[] = '它要用到'.implode('、', array_unique($missing)).'，表单「'.$formName.'」里没有对应的项';
        }
        foreach (array_slice(array_unique($other), 0, 2) as $line) {
            $parts[] = $line;
        }

        return $parts === [] ? '这张表单的项对不上这张报表要的内容' : implode('；', $parts);
    }

    /** 给修正轮的提示：版式要哪些槽位、这张表单有哪些主表字段（编号、code、名字），照着填 slotFieldKeys */
    private static function flowRepairHint(array $effective, array $fields, array $params): string
    {
        $slots = [];
        foreach ((array) ($effective['source']['slots'] ?? []) as $slot => $spec) {
            $slots[] = $slot.'='.(is_array($spec) ? (string) ($spec['label'] ?? $slot).'('.(string) ($spec['type'] ?? 'string').')' : $slot);
        }

        $top = array_values(array_filter($fields, static fn (array $f): bool => ($f['parentId'] ?? null) === null && ($f['type'] ?? '') !== 'subform'));

        return '版式要的项：'.implode('、', $slots).'。用 params.slotFieldKeys 把每一项对到这张表单里真实存在的字段（写 fld_N 编号或 code 都行）：'
            .self::fieldList($top, null, 40).'。'
            .'这张表单里确实没有的项（例如隐患报表要「隐患编号」，证书台账里没有），说明这张表不是这张报表的数据来源：换 formKey 到对的表，'
            .'或者换一个对路的版式；都没有就在 reply 里照实告诉用户缺哪一项，不要硬套。';
    }

    /** 给模型看的合法 flowCode：版式清单 + 两条通用排名版式 + 系统里已有的报表 */
    private function legalFlowCodes(Blueprint $blueprint): string
    {
        $codes = array_merge(
            array_map('strval', array_keys($this->dataFlows->all())),
            [RankingDataFlows::COUNT, RankingDataFlows::AMOUNT],
            array_map(static fn (array $f): string => (string) ($f['pattern_code'] ?? ''), $blueprint->dataFlows()),
        );

        return implode('、', array_slice(array_values(array_unique(array_filter($codes))), 0, 40));
    }

    /**
     * 狠测 P2 B3：模型编了个 repair_rank_by_community。纠正到合法的版式，纠不了的原样留给驳回（驳回原因带上全部合法值）：
     *  - 看着是排名 / 按某一项统计（code 或名字里有 rank、排名、最多、最慢……）：换成通用排名版式，
     *    分组项、数值项从 slotFieldKeys、名字里认出来，code 按「表单 + 分组项 + 数值项」加后缀，一套系统可以有好几张；
     *  - 否则和合法 code 足够像（拼错一两个字母）：换成最像的那个。
     */
    private function correctDataFlowOp(Blueprint $blueprint, array $op): array
    {
        $code = trim((string) ($op['flowCode'] ?? $op['patternCode'] ?? ''));
        $known = $this->dataFlows->get($code) !== null;
        $name = trim((string) ($op['name'] ?? ''));

        if ($known && ! RankingDataFlows::isRanking($code)) {
            return $op;
        }

        // 拼错一两个字母的（和某个合法 code 足够像）：换成最像的那个
        if (! $known && $code !== '') {
            $best = null;
            $bestPct = 0.0;

            foreach (array_keys($this->dataFlows->all()) as $candidate) {
                similar_text(strtolower($code), strtolower((string) $candidate), $pct);

                if ($pct > $bestPct) {
                    [$best, $bestPct] = [(string) $candidate, $pct];
                }
            }

            if ($best !== null && $bestPct >= 85) {
                $this->note('info', 'modify.data_flow_corrected', "报表版式 {$code} 不存在，按最接近的「{$best}」做。");
                $op['flowCode'] = $best;
                unset($op['patternCode']);

                return $op;
            }
        }

        $looksRank = RankingDataFlows::isRanking($code)
            || preg_match('/(rank|top|_by_|per_|count|排名|排行|最多|最少|最慢|最快|最高|最低|哪个|各|每个|按.{1,8}(统计|汇总))/iu', $code.' '.$name) === 1;

        if (! $looksRank) {
            return $op;
        }

        return $this->rankingOp($blueprint, $op, $code, $name);
    }

    /** 把一条「按某一项排名」的操作补全成合法的通用排名版式；认不出分组项就原样返回，交给驳回 */
    private function rankingOp(Blueprint $blueprint, array $op, string $code, string $name): array
    {
        $params = is_array($op['params'] ?? null) ? $op['params'] : [];
        $slots = is_array($params['slotFieldKeys'] ?? null) ? $params['slotFieldKeys'] : [];
        $hint = trim($name.' '.(string) ($op['because'] ?? '').' '.implode(' ', array_filter(array_map(static fn ($v): string => is_scalar($v) ? (string) $v : '', $slots))));

        // 数据源：给了就用（认 key 或一字不差的名字），没给按名字找最像的单据
        $formKey = (string) ($op['formKey'] ?? '');

        if (! $blueprint->isFormColumn($formKey)) {
            $formKey = '';

            foreach ($blueprint->formColumns() as $column) {
                if ((string) ($column['name'] ?? '') === trim((string) ($op['formKey'] ?? ''))) {
                    $formKey = (string) $column['key'];
                }
            }

            if ($formKey === '' && $hint !== '') {
                $scores = array_filter(FieldLocator::formScores($blueprint, $hint), static fn (float $s): bool => $s >= 3);
                $formKey = (string) (array_key_first($scores) ?? '');
            }
        }

        if ($formKey === '') {
            return $op;
        }

        $fields = array_values(array_filter($blueprint->fields($formKey), static fn (array $f): bool => ($f['parentId'] ?? null) === null));
        $find = static function (string $ref, ?array $types) use ($fields): ?array {
            foreach (['code', 'id', 'label'] as $key) {
                foreach ($fields as $f) {
                    if ($ref !== '' && (string) ($f[$key] ?? '') === $ref && ($types === null || in_array((string) ($f['type'] ?? ''), $types, true))) {
                        return $f;
                    }
                }
            }

            return null;
        };
        $groupable = array_values(array_diff(array_unique(array_map(static fn (array $f): string => (string) ($f['type'] ?? ''), $fields)), RankingDataFlows::NOT_GROUPABLE, ['number']));
        $numeric = ['number'];

        // 分组项：slotFieldKeys.category → 其它槽位里能分组的 → groupBy / dimension → 名字里最像的那一项
        $category = $find((string) ($slots['category'] ?? ''), $groupable);

        foreach ($slots as $slot => $ref) {
            if ($category === null && $slot !== 'amount' && is_string($ref)) {
                $category = $find($ref, $groupable);
            }
        }

        foreach (['groupBy', 'group_by', 'dimension', 'categoryField'] as $key) {
            if ($category === null && is_string($op[$key] ?? $params[$key] ?? null)) {
                $category = $find((string) ($op[$key] ?? $params[$key]), $groupable);
            }
        }

        if ($category === null && $hint !== '') {
            foreach (FieldLocator::candidates($blueprint, $hint, '', 8, $groupable) as $c) {
                if ($c['formKey'] === $formKey) {
                    $category = $find($c['fieldId'], null);
                    break;
                }
            }
        }

        if ($category === null) {
            $op['formKey'] = $formKey;

            return $op;
        }

        // 数值项：slotFieldKeys.amount → 其它槽位里的数值项 → 名字里说了「最慢 / 费用 / 合计」时找最像的数值项
        $amount = $find((string) ($slots['amount'] ?? ''), $numeric);

        foreach ($slots as $slot => $ref) {
            if ($amount === null && $slot !== 'category' && is_string($ref)) {
                $amount = $find($ref, $numeric);
            }
        }

        if ($amount === null && RankingDataFlows::base($code) !== RankingDataFlows::COUNT
            && preg_match('/(慢|快|时长|耗时|多久|费用|金额|钱|合计|总额|平均|成本|数量|花了|amount|sum|avg|duration|cost)/iu', $code.' '.$name) === 1) {
            foreach (FieldLocator::candidates($blueprint, $name.' '.$code, '', 8, $numeric) as $c) {
                if ($c['formKey'] === $formKey) {
                    $amount = $find($c['fieldId'], null);
                    break;
                }
            }
        }

        $base = $amount !== null ? RankingDataFlows::AMOUNT : RankingDataFlows::COUNT;
        // 改一张已有的排名报表：沿用它的 code，原地换掉；新加的按「表单 + 分组项 + 数值项」起 code，一套系统可以有好几张
        $existing = str_contains($code, '__') && RankingDataFlows::base($code) === $base && $this->indexOfDataFlow($blueprint->dataFlows(), $code) !== null;
        $final = $existing ? $code : $base.'__'.substr(sha1($formKey.'|'.$category['code'].'|'.($amount['code'] ?? '')), 0, 6);
        $title = $name !== '' ? $name : '按'.$category['label'].'排名';

        if (! RankingDataFlows::isRanking($code)) {
            $this->note('info', 'modify.data_flow_corrected', "报表版式 {$code} 不存在，按「按".$category['label'].'排名」的通用报表做。');
        }

        $op['flowCode'] = $final;
        unset($op['patternCode']);
        $op['formKey'] = $formKey;
        $op['name'] = $title;
        $op['params'] = ['slotFieldKeys' => array_filter(['category' => (string) $category['code'], 'amount' => (string) ($amount['code'] ?? '')]), 'title' => $title];

        return $op;
    }

    private function removeDataFlow(Blueprint $blueprint, array $op): Blueprint
    {
        $flowCode = (string) ($op['flowCode'] ?? $op['patternCode'] ?? '');
        $flows = $blueprint->dataFlows();
        $at = $this->indexOfDataFlow($flows, $flowCode);

        if ($at === null) {
            throw PatchRejectedException::of("这套系统里没有数据流 {$flowCode}。", '现有的报表：'.(implode('、', array_map(static fn (array $f): string => (string) ($f['pattern_code'] ?? '').'「'.($f['name'] ?? '').'」', $flows)) ?: '（没有）').'。');
        }

        $name = (string) ($flows[$at]['name'] ?? $flowCode);
        unset($flows[$at]);

        $this->note('warning', 'modify.data_flow_removed', '已删除数据流「'.$name.'」。');

        return $blueprint->with('data_flows', array_values($flows));
    }

    /**
     * 版式指名的数据源表单在这套系统里叫什么 key。
     *
     * 先按 key 找，找不到按名字找 —— 目录阶段允许模型改 key，但表单的中文名
     * 通常是照着蓝本抄的。
     */
    private function findDataFlowSource(Blueprint $blueprint, array $definition): ?string
    {
        $formKey = (string) ($definition['source']['form_key'] ?? '');

        if ($formKey !== '' && $blueprint->isFormColumn($formKey)) {
            return $formKey;
        }

        $formName = (string) ($definition['source']['form_name'] ?? '');

        foreach ($blueprint->formColumns() as $candidate) {
            if ($formName !== '' && (string) ($candidate['name'] ?? '') === $formName) {
                return (string) ($candidate['key'] ?? '');
            }
        }

        return null;
    }

    /** @param array<int, array> $flows */
    private function indexOfDataFlow(array $flows, string $flowCode): ?int
    {
        foreach ($flows as $i => $flow) {
            if ((string) ($flow['pattern_code'] ?? '') === $flowCode) {
                return $i;
            }
        }

        return null;
    }

    // ---------- 杂项 ----------

    /**
     * 生成一个没被占用的栏目 key。
     *
     * @param  array<int, string>  $existing
     */
    private function slug(string $raw, string $prefix, array $existing): string
    {
        $slug = strtolower((string) preg_replace('/[^a-zA-Z0-9_]+/', '_', trim($raw)));
        $slug = trim((string) preg_replace('/_+/', '_', $slug), '_');

        if ($slug === '' || $slug === $prefix) {
            $slug = $prefix.'_new';
        }

        if (! str_starts_with($slug, $prefix.'_')) {
            $slug = $prefix.'_'.$slug;
        }

        $slug = mb_substr($slug, 0, 48);
        $taken = array_flip(array_map('strval', $existing));

        if (! isset($taken[$slug])) {
            return $slug;
        }

        for ($i = 2; $i < 1000; $i++) {
            $candidate = $slug.'_'.$i;

            if (! isset($taken[$candidate])) {
                return $candidate;
            }
        }

        return $slug.'_'.substr(bin2hex(random_bytes(3)), 0, 6);
    }

    private function nodeTypeLabel(string $nodeType): string
    {
        return match ($nodeType) {
            'group' => '分组',
            'flow_form' => '流程表单',
            default => '表单',
        };
    }

    /** 自动算（公式）或只读的项 */
    public static function computedOrReadonly(array $field): bool
    {
        return self::isFormula($field) || (bool) ($field['readonly'] ?? false);
    }

    public static function isFormula(array $field): bool
    {
        $settings = is_array($field['specialSettings'] ?? null) ? $field['specialSettings'] : [];

        return ($settings['defaultMode'] ?? null) === 'formula' && trim((string) ($settings['defaultFormulaText'] ?? '')) !== '';
    }

    /**
     * 复测 D4 · N5：字段删了 / 挪走了，审批步骤里它的「能填 / 能看」还挂着（「派单与完工」拆表后，「维修师傅接单」
     * 那一步可填项里还留着已经删掉的 10 项）。改完统一清掉，ChangeDiff 会把这一步可填项的变化说出来。
     */
    private function dropDanglingStepFields(Blueprint $blueprint): Blueprint
    {
        $flows = $blueprint->approvalFlows();
        $changed = false;

        foreach ($flows as $i => $flow) {
            $formKey = (string) ($flow['__columnKey'] ?? '');
            $nodes = $flow['flow']['nodes'] ?? null;

            if ($formKey === '' || ! is_array($nodes) || $nodes === [] || $blueprint->findColumn($formKey) === null) {
                continue;
            }

            $ids = array_flip(array_map(static fn (array $f): string => (string) ($f['id'] ?? ''), $blueprint->fields($formKey)));

            if ($ids === []) {
                continue;   // 字段还没生成（新表单），不动
            }

            $cleaned = $this->cleanNodeFields($nodes, $ids);

            if ($cleaned !== $nodes) {
                $flows[$i]['flow']['nodes'] = $cleaned;
                $changed = true;
            }
        }

        return $changed ? $blueprint->with('approval_flows', $flows) : $blueprint;
    }

    /**
     * @param  array<int, mixed>  $nodes
     * @param  array<string, int>  $ids
     * @return array<int, mixed>
     */
    private function cleanNodeFields(array $nodes, array $ids): array
    {
        foreach ($nodes as $i => $node) {
            if (! is_array($node)) {
                continue;
            }

            if (is_array($node['fields'] ?? null)) {
                $kept = array_values(array_filter($node['fields'], static fn ($perm): bool => ! is_array($perm) || ($perm['fieldId'] ?? '') === '' || isset($ids[(string) $perm['fieldId']])));

                if (count($kept) !== count($node['fields'])) {
                    $nodes[$i]['fields'] = $kept;
                }
            }

            foreach (is_array($node['branches'] ?? null) ? $node['branches'] : [] as $j => $branch) {
                if (is_array($branch) && is_array($branch['children'] ?? null)) {
                    $nodes[$i]['branches'][$j]['children'] = $this->cleanNodeFields($branch['children'], $ids);
                }
            }
        }

        return $nodes;
    }

    private function note(string $level, string $code, string $message): void
    {
        $this->notes[] = ['level' => $level, 'code' => $code, 'message' => $message];
    }

    // ---------- W3：给 Modify/Ops/ 里的操作用的几样（同一套校验和记账，不另写一份） ----------

    /** @return array{0: string, 1: array} */
    public function opsRequireForm(Blueprint $blueprint, array $op): array
    {
        return $this->requireForm($blueprint, $op);
    }

    /**
     * 拿审批流（只有骨架的当场展开）。展开后的流在返回的蓝图上。
     *
     * @return array{0: string, 1: array, 2: int, 3: array, 4: Blueprint}
     */
    public function opsRequireFlow(Blueprint $blueprint, array $op): array
    {
        [$formKey, $column, $at, $flow] = $this->requireFlow($blueprint, $op);

        return [$formKey, $column, $at, $flow, $blueprint];
    }

    /** @param array<int, array> $fields */
    public function opsApprover(array $approver, array $fields, array $current = []): array
    {
        return $this->buildApprover($approver, $fields, $current);
    }

    public function opsSourceConfig(string $mode): array
    {
        return $this->sourceConfig($mode);
    }

    /**
     * 按字段说明建出新字段（走 FieldNormalizer，编号接在已有的后面），插在 $after 后面。
     *
     * @param  array<int, array>  $existing
     * @param  array<int, array>  $specs
     * @return array{0: array<int, array>, 1: array<int, array>} 插好后的全部字段、新建的那几项
     */
    public function opsAddFields(array $existing, array $specs, string $after = ''): array
    {
        $codes = new FieldCodeGenerator(array_column($existing, 'code'));
        $normalized = (new FieldNormalizer)->normalize($specs, $codes);
        $this->notes = array_merge($this->notes, $normalized['notes']);
        $added = $this->rekey($normalized['fields'], $existing);
        $this->assertFieldsAreReal($existing, $added, '');

        return [$this->insertAfter($existing, $added, $after), $added];
    }

    public function opsPutFields(Blueprint $blueprint, string $formKey, array $fields): Blueprint
    {
        $this->formsChanged[$formKey] = true;

        return $this->putFields($blueprint, $formKey, $this->reindexOrder($fields));
    }

    public function opsFlowPatched(string $formKey): void
    {
        $this->flowsPatched[$formKey] = true;
    }

    public function opsNote(string $level, string $code, string $message): void
    {
        $this->note($level, $code, $message);
    }

    public function opsPatterns(): PatternCatalog
    {
        return $this->patterns;
    }

    /** 按骨架展开打印网格（表单还没字段时留空，等字段生成后重展开） */
    public function opsExpandPrint(array $pattern, array $params, array $fields, string $formName): array
    {
        return $this->expandPrintGrid($pattern, $params, $fields, $formName);
    }

    /** 驳回时附上的字段清单（与本类其它驳回同一种写法） */
    public static function opsFieldList(array $fields, ?array $types = null): string
    {
        return self::fieldList($fields, $types);
    }

    // ---------- W2：给 Modify/Ops/ReportOps 用的 ----------

    /** 这一单能用的数据流版式（和 regenerate_data_flow 同一份目录） */
    public function opsDataFlows(): DataFlowCatalog
    {
        return $this->dataFlows;
    }
}
