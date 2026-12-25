<?php

namespace App\Docgen\Rules;

use App\Docgen\Platform\CompanyClient;
use App\Docgen\Platform\FormsClient;
use App\Docgen\Notify\RuleNotifier;
use App\Models\DgRule;

/**
 * 规则保存前的整理和检查。输入是前端提交的内容，输出是能直接落库的字段 + 错误 + 提醒。
 *
 * 不信前端给的任何编号：来源、目标栏目当前发布的定义号由这里用配规则的人的身份去问；
 * 字段是不是真在表单里、类型对不对得上，都对着取回来的表单定义查。
 * 规则里只有「取哪个字段的值 / 固定值 / 当前时间」三种取值方式，不执行用户写的任何代码。
 */
class RuleValidator
{
    private const TEXT = ['input_text', 'textarea'];

    private const CHOICE = ['select', 'radio'];

    /** 表单服务当数字校验的三种（FormSubmittedValueChecker::NUMERIC_FIELD_TYPES） */
    public const NUMERIC = ['number', 'currency', 'percent'];

    /** 能转成一段文字的来源类型 */
    private const SCALAR = ['input_text', 'textarea', 'serial_number', 'select', 'radio', 'number', 'currency', 'percent', 'date_time'];

    /** 生成条件里能比「等于 / 不等于」的来源类型 */
    private const COMPARABLE = ['input_text', 'textarea', 'serial_number', 'select', 'radio', 'number', 'currency', 'percent'];

    /** 成员字段（表单服务 FormMessageFieldHelper 认的也是这两种） */
    private const MEMBER = ['member_picker', 'member_multi'];

    /**
     * 并单开了「跟随来源」时，子表里能跟着更新的列（表单服务 overlay 的 DocgenRecordWriter::ROW_TYPES 是同一份名单）。
     * 图片、附件、地址这些不在里面：改一行的几列走的是内部入口，只收它查得动的几种值。
     */
    public const FOLLOWABLE = [
        'input_text', 'textarea', 'number', 'select', 'radio', 'date_time',
        'member_picker', 'member_multi', 'department_picker', 'department_multi',
    ];

    /** 能填固定值的目标类型 */
    private const CONST_TARGETS = ['input_text', 'textarea', 'select', 'radio', 'number', 'currency', 'percent'];

    public function __construct(
        private readonly CompanyClient $company,
        private readonly FormsClient $forms,
        private readonly FixedTargets $fixed,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     * @return array{attributes: array<string, mixed>, errors: list<string>, warnings: list<string>}
     */
    public function validate(array $input, int $adminUserId, ?DgRule $existing = null): array
    {
        $errors = [];
        $warnings = [];

        $name = trim((string) ($input['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 60) {
            $errors[] = '规则名称必填，不超过 60 个字';
        }

        $ids = [];
        foreach (['source_system_id', 'source_column_id', 'target_system_id', 'target_column_id'] as $k) {
            $ids[$k] = (int) ($input[$k] ?? 0);
        }
        // 来源、目标栏目定了就不能改（已有的关系是按它们记的）；要换就新建一条规则
        if ($existing !== null) {
            foreach ($ids as $k => $v) {
                if ($v !== (int) $existing->{$k}) {
                    $errors[] = '规则保存后不能更换来源表单或目标表单，请新建一条规则';
                    break;
                }
            }
        }
        if (! RuleConfig::generates(is_array($input['config'] ?? null) ? $input['config'] : [])) {
            return $this->notifyOnly($name, $ids, $input['config'], $adminUserId, $errors);
        }
        if (min($ids) <= 0) {
            $errors[] = '请选择来源表单和目标表单';

            return $this->result([], $errors, $warnings);
        }
        if ($ids['source_column_id'] === $ids['target_column_id']) {
            $errors[] = '来源表单和目标表单不能是同一张';
        }

        $srcDef = $this->company->publishedDefinitionId($adminUserId, $ids['source_system_id'], $ids['source_column_id']);
        $dstDef = $this->company->publishedDefinitionId($adminUserId, $ids['target_system_id'], $ids['target_column_id']);
        if ($srcDef === null) {
            $errors[] = '来源表单还没有发布，或者你没有它的设计权限';
        }
        if ($dstDef === null) {
            $errors[] = '目标表单还没有发布，或者你没有它的设计权限';
        }
        if ($errors !== []) {
            return $this->result([], $errors, $warnings);
        }

        $srcSchema = $this->forms->fieldSchema($adminUserId, $ids['source_system_id'], (int) $srcDef);
        $dstSchema = $this->forms->fieldSchema($adminUserId, $ids['target_system_id'], (int) $dstDef);
        if ($srcSchema === null || $dstSchema === null) {
            $errors[] = '读不到表单定义，请稍后再试';

            return $this->result([], $errors, $warnings);
        }
        $src = new FieldCatalog($srcSchema);
        $dst = new FieldCatalog($dstSchema);

        $splitMode = (string) ($input['split_mode'] ?? '');
        $subformId = null;
        $group = $splitMode === DgRule::SPLIT_GROUP;
        if (! in_array($splitMode, [DgRule::SPLIT_RECORD, DgRule::SPLIT_ROW, DgRule::SPLIT_GROUP], true)) {
            $errors[] = '请选择生成方式：一条记录生成一张、子表的一行生成一张，或几条记录合成一张';
        } elseif ($existing !== null && ($existing->split_mode === DgRule::SPLIT_GROUP) !== $group) {
            // 关系是按生成方式记的（并单的关系一条来源一条、带着同一次合并的记号），换了就对不上
            $errors[] = '规则保存后不能在「几条记录合成一张」和别的生成方式之间改，请新建一条规则';
        } elseif ($splitMode === DgRule::SPLIT_ROW) {
            $subformId = trim((string) ($input['source_subform_id'] ?? ''));
            if ($subformId === '' || ! $src->isSubform($subformId)) {
                $errors[] = '按行生成时要选来源表单里的一张子表';
                $subformId = null;
            }
        }

        $config = is_array($input['config'] ?? null) ? $input['config'] : [];
        // 按规则表匹配、子表整表带过去：先查，字段对应那边要知道哪些目标字段已经由匹配来填
        [$lookups, $lookupErrors] = $this->lookups($config['lookups'] ?? null, $src, $dst, $splitMode, $subformId, $adminUserId);
        [$subforms, $subformErrors] = $this->subforms($config['subforms'] ?? null, $src, $dst);
        // 并单：几条来源单据合成一张，一条占目标子表的一行
        $merge = null;
        $mergeErrors = [];
        $mergeWarnings = [];
        if ($group) {
            [$merge, $mergeErrors, $mergeWarnings] = $this->merge($config['merge'] ?? null, $ids, $src, $dst);
            if ($lookups !== [] || $lookupErrors !== [] || $subforms !== [] || $subformErrors !== []) {
                $mergeErrors[] = '「几条记录合成一张」的规则不能再配「按规则表匹配」和「子表整表带过去」';
            }
        } elseif (isset($config['merge']) && $config['merge'] !== null && $config['merge'] !== []) {
            $mergeErrors[] = '只有「几条记录合成一张」的规则才能配合并的设置';
        }
        // 「已经由匹配来填」按提交上来的算：匹配那一项自己有错时，不要再多报一句「必填字段还没有配来源」把真正的原因盖住
        [$mappings, $mapErrors, $mapWarnings] = $this->mappings(
            $config['mappings'] ?? null, $src, $dst, $splitMode, $subformId,
            array_merge(self::lookupTargets($config['lookups'] ?? null), self::aggregateTargets($config['merge'] ?? null)),
            ($config['submit_mode'] ?? 'submit') === 'draft',
        );
        // 固定的人、固定的部门：去平台核实是本企业的、在职的；名称一起存下来给页面回显
        foreach ($mappings as $i => $m) {
            if (FixedTargets::handles($m['source']['kind'])) {
                $was = collect(is_array($config['mappings'] ?? null) ? $config['mappings'] : [])->first(static fn ($r): bool => is_array($r) && trim((string) ($r['target'] ?? '')) === $m['target']);
                $found = $this->fixed->resolve($m['source'] + ['names' => $was['source']['names'] ?? []], $dst->get($m['target']), $adminUserId);
                if ($found['problem'] !== null) {
                    $mapErrors[] = $found['problem'];
                }
                $mappings[$i]['source']['names'] = $found['names'];
            }
        }
        $errors = array_merge($errors, $lookupErrors, $subformErrors, $mergeErrors, $mapErrors);
        $warnings = array_merge($warnings, $mapWarnings, $mergeWarnings);

        // 什么时候生成：手工（列表上点「生成单据」）、自动（来源单据的审批流程结束时），可以都开
        $manual = (bool) ($config['manual']['enabled'] ?? true);
        $auto = (bool) ($config['auto']['enabled'] ?? false);
        $autoOn = (string) ($config['auto']['on'] ?? RuleConfig::ON_APPROVED);
        if (! in_array($autoOn, [RuleConfig::ON_APPROVED, RuleConfig::ON_REJECTED, RuleConfig::ON_SUBMITTED], true)) {
            $errors[] = '「什么时候自动生成」只能选流程通过时、流程被拒绝时，或表单提交后';
            $autoOn = RuleConfig::ON_APPROVED;
        }
        if (! $manual && ! $auto) {
            $errors[] = '「手工生成」和「自动生成」至少要开一个';
        }
        if ($auto) {
            $errors = array_merge($errors, $this->triggerProblem($adminUserId, $ids['source_system_id'], $ids['source_column_id'], $autoOn));
        }

        $actorMode = (string) ($config['actor']['mode'] ?? 'trigger');
        $actorUser = (int) ($config['actor']['user_id'] ?? 0);
        if (! in_array($actorMode, ['trigger', 'source_creator', 'member', 'field'], true)) {
            $errors[] = '「以谁的名义生成」取值不对';
            $actorMode = 'trigger';
        }
        if ($actorMode === 'member') {
            if ($actorUser <= 0 || ! $this->company->isMember($actorUser)) {
                $errors[] = '「以谁的名义生成」指定的成员不是本企业的成员';
            }
        } else {
            $actorUser = 0;
        }
        if ($auto && $actorMode === 'trigger') {
            $errors[] = '开了自动生成时，「以谁的名义生成」不能选「点生成的人」（自动生成时没有这个人），请改选来源单据的创建人、指定成员，或来源单据里的成员字段';
        }
        if ($group) {
            // 合并是人勾了几条记录才做的：没有「一张来源单据的流程结束」这个时机；几条来源各有各的创建人
            if ($auto || ! $manual) {
                $errors[] = '「几条记录合成一张」只能手工生成（在列表上勾选记录），不能开自动生成';
            }
            if (! in_array($actorMode, ['trigger', 'member'], true)) {
                $errors[] = '「几条记录合成一张」时，「以谁的名义生成」只能选「点生成的人」或指定成员';
            }
            if (is_array($config['require'] ?? null) && $config['require'] !== []) {
                $errors[] = '「几条记录合成一张」的规则不能配「必须有值的字段」（可以用生成条件把不该进来的记录挡在外面）';
            }
            if ($merge !== null && $merge['follow']['enabled']) {
                // 跟随来源是在单据建好以后改它子表里的行：流程表单提交以后归审批流程管（谁能改、改哪几项由节点定），程序不去改
                $targetType = $this->company->visibleColumns($adminUserId, $ids['target_system_id'])[$ids['target_column_id']]['node_type'] ?? '';
                if ($targetType === 'flow_form') {
                    $errors[] = '「跟随来源」只能用在目标是普通表单的规则上：流程表单提交以后由审批流程管，程序不去改它的行';
                }
            }
        }

        // 生成条件、必须有值的字段、「以谁的名义」取的成员字段：都对着来源表单的主表查
        $extras = $this->extras($config, $src);
        $errors = array_merge($errors, $extras['errors']);

        // 回写：目标单据生成出来 / 流程结束时，把结果写到上游单据的只读字段上
        [$writebacks, $writebackErrors] = $this->writebacks($config['writebacks'] ?? null, $ids, $src, $dst, $adminUserId);
        $errors = array_merge($errors, $writebackErrors);

        // 发通知：只和「表单提交后」一起用
        [$notify, $notifyErrors] = $this->notify($config, $src, true);
        $errors = array_merge($errors, $notifyErrors);

        $limit = (int) config('docgen.max_items_limit');
        $maxItems = (int) ($config['max_items'] ?? config('docgen.max_items_default'));
        if ($maxItems < 1 || $maxItems > $limit) {
            $errors[] = "一次最多生成的张数要在 1 到 {$limit} 之间";
        }

        $submitMode = (string) ($config['submit_mode'] ?? 'submit');
        if (! in_array($submitMode, ['submit', 'draft'], true)) {
            $errors[] = '生成后的状态只能是「提交」或「草稿」';
        }

        // 手工生成时要求操作人对目标栏目可新建（可选，缺省关）。和「目标栏目只能由规则生成」不能同开：
        // 锁着的栏目对所有人都是「不能新建」，两个都开等于谁都生成不了
        $lockTarget = (bool) ($config['lock_target'] ?? false);
        $requireTargetCreate = (bool) ($config['require_target_create'] ?? false);
        if ($lockTarget && $requireTargetCreate) {
            $errors[] = '「目标表单只能由规则生成」和「要求操作人有目标表单的新建权限」不能同时打开';
        }

        return $this->result([
            'name' => $name,
            'source_system_id' => $ids['source_system_id'],
            'source_column_id' => $ids['source_column_id'],
            'source_definition_id' => (int) $srcDef,
            'target_system_id' => $ids['target_system_id'],
            'target_column_id' => $ids['target_column_id'],
            'target_definition_id' => (int) $dstDef,
            'split_mode' => $splitMode,
            'source_subform_id' => $subformId,
            'config' => [
                'mappings' => $mappings,
                'lookups' => $lookups,
                'subforms' => $subforms,
                'manual' => ['enabled' => $manual],
                'auto' => ['enabled' => $auto, 'on' => $autoOn],
                'conditions' => $extras['conditions'],
                'require' => $extras['require'],
                'actor' => ['mode' => $actorMode, 'user_id' => $actorUser, 'field' => $extras['actor_field']],
                'submit_mode' => $submitMode,
                'max_items' => $maxItems,
                'lock_target' => $lockTarget,
                'require_target_create' => $requireTargetCreate,
                'writebacks' => $writebacks,
            ] + ($group ? ['merge' => $merge] : [])
                // 只有「表单提交后」的规则才带这两项，审批触发和手工的规则存的内容和以前一样
                + ($auto && $autoOn === RuleConfig::ON_SUBMITTED ? ['generate' => ['enabled' => true], 'notify' => $notify] : []),
        ], $errors, $warnings);
    }

    /**
     * 触发时机和来源表单的类型对不对得上：流程表单靠审批结束触发，普通表单靠提交触发。
     *
     * @return list<string>
     */
    private function triggerProblem(int $adminUserId, int $systemId, int $columnId, string $on): array
    {
        $nodeType = $this->company->visibleColumns($adminUserId, $systemId)[$columnId]['node_type'] ?? '';
        if ($on === RuleConfig::ON_SUBMITTED) {
            return $nodeType === 'form' ? [] : ['「表单提交后」只能用在普通表单上；流程表单请选流程通过时或流程被拒绝时'];
        }

        return $nodeType === 'flow_form' ? [] : ['这个时机是在审批流程结束时触发的，来源表单要是流程表单；普通表单请选「表单提交后」或手工生成'];
    }

    /**
     * 只发通知、不生成单据的规则：没有目标表单（目标的几个号都是 0）。
     *
     * @param  array<string, int>  $ids
     * @param  array<string, mixed>  $config
     * @param  list<string>  $errors
     * @return array{attributes: array<string, mixed>, errors: list<string>, warnings: list<string>}
     */
    private function notifyOnly(string $name, array $ids, array $config, int $adminUserId, array $errors): array
    {
        if ($ids['source_system_id'] <= 0 || $ids['source_column_id'] <= 0) {
            return $this->result([], [...$errors, '请选择来源表单'], []);
        }
        if ($ids['target_system_id'] !== 0 || $ids['target_column_id'] !== 0) {
            $errors[] = '只发通知的规则没有目标表单；要生成单据请打开「生成单据」';
        }
        if (! RuleConfig::onSubmit($config)) {
            $errors[] = '只发通知的规则要选「表单提交后」触发';
        }
        $def = $this->company->publishedDefinitionId($adminUserId, $ids['source_system_id'], $ids['source_column_id']);
        if ($def === null) {
            return $this->result([], [...$errors, '来源表单还没有发布，或者你没有它的设计权限'], []);
        }
        $schema = $this->forms->fieldSchema($adminUserId, $ids['source_system_id'], $def);
        if ($schema === null) {
            return $this->result([], [...$errors, '读不到表单定义，请稍后再试'], []);
        }
        $src = new FieldCatalog($schema);
        $extras = $this->extras(['conditions' => $config['conditions'] ?? null], $src);
        [$notify, $notifyErrors] = $this->notify($config, $src, false);
        if (! $notify['enabled']) {
            $notifyErrors[] = '「生成单据」和「发通知」至少要开一个';
        }

        return $this->result([
            'name' => $name,
            'source_system_id' => $ids['source_system_id'], 'source_column_id' => $ids['source_column_id'], 'source_definition_id' => $def,
            'target_system_id' => 0, 'target_column_id' => 0, 'target_definition_id' => 0,
            'split_mode' => DgRule::SPLIT_RECORD,
            'source_subform_id' => null,
            'config' => [
                'mappings' => [], 'manual' => ['enabled' => false],
                'auto' => ['enabled' => true, 'on' => RuleConfig::ON_SUBMITTED],
                'conditions' => $extras['conditions'], 'require' => [], 'lock_target' => false, 'writebacks' => [],
                'generate' => ['enabled' => false], 'notify' => $notify,
            ],
        ], array_merge($errors, $this->triggerProblem($adminUserId, $ids['source_system_id'], $ids['source_column_id'], RuleConfig::ON_SUBMITTED), $extras['errors'], $notifyErrors), []);
    }

    /**
     * 发通知的设置。保存规则时查；表单重新发布以后执行前也查（Planner）。$checkUsers = false 时不去问指定的人还在不在（发的时候会自动略过）。
     *
     * @param  array<string, mixed>  $config
     * @return array{0: array<string, mixed>, 1: list<string>}  [整理过的设置, 错误]
     */
    public function notify(array $config, FieldCatalog $src, bool $generates, bool $checkUsers = true): array
    {
        $notify = RuleConfig::notify($config);
        if (! $notify['enabled']) {
            return [$notify, []];
        }
        $errors = [];
        if (! RuleConfig::onSubmit($config)) {
            $errors[] = '「发通知」要和「表单提交后」一起用';
        }
        if ($notify['title'] === '' || mb_strlen($notify['title']) > 50) {
            $errors[] = '通知标题必填，不超过 50 个字';
        }
        if ($notify['content'] === '' || mb_strlen($notify['content']) > 500) {
            $errors[] = '通知内容必填，不超过 500 个字';
        }
        foreach (RuleNotifier::placeholders($notify['title'].$notify['content']) as $id) {
            if (! $src->isRootData($id)) {
                $errors[] = '通知里引用了一个不在来源表单主表里的字段';
            }
        }
        $to = $notify['to'];
        if ($to['users'] === [] && $to['roles'] === [] && $to['depts'] === [] && ! $to['submitter'] && $to['fields'] === []) {
            $errors[] = '请选择通知发给谁';
        }
        if (count($to['users']) > 100 || count($to['depts']) > 20 || count($to['fields']) > 10) {
            $errors[] = '收件人选得太多：指定的人最多 100 个、部门最多 20 个、成员字段最多 10 个';
        } elseif ($checkUsers) {
            foreach ($to['users'] as $userId) {
                if (! $this->company->isMember($userId)) {
                    $errors[] = '通知指定的人里有一个不是本企业的成员';
                    break;
                }
            }
        }
        foreach ($to['fields'] as $id) {
            if (! $src->isRootData($id) || ! in_array($src->get($id)['type'] ?? '', self::MEMBER, true)) {
                $errors[] = '通知选的成员字段不在来源表单的主表里，或者不是成员字段';
            }
        }
        if ($notify['link'] === 'target' && ! $generates) {
            $errors[] = '不生成单据时，通知只能打开提交的那张单';
        }

        return [$notify, array_values(array_unique($errors))];
    }

    /**
     * 并单里由汇总数来填的目标主表字段 id（它们不能再配来源，也不算漏配）。
     *
     * @return list<string>
     */
    public static function aggregateTargets(mixed $merge): array
    {
        $out = [];
        foreach (is_array($merge['aggregates'] ?? null) ? $merge['aggregates'] : [] as $a) {
            if (is_array($a) && is_string($a['target'] ?? null) && $a['target'] !== '') {
                $out[] = $a['target'];
            }
        }

        return array_values(array_unique($out));
    }

    /**
     * 并单的设置（结构见 RuleConfig）。保存规则时查；表单重新发布以后生成前、跟随来源前也查。
     *
     * 「来源标识列」必须是目标子表里指向这条规则来源栏目的「选择数据」列（单选）：
     * 生成时往里放来源单据的记录号，以后靠它认「这一行是哪条来源单据的」——
     * 子表的行没有固定编号（页面整表保存是先删后插），但这一列的值跟着行走，页面保存过照样认得出。
     *
     * @param  array{source_system_id: int, source_column_id: int, target_system_id: int, target_column_id: int}  $ids
     * @return array{0: array<string, mixed>|null, 1: list<string>, 2: list<string>}  [整理过的设置, 错误, 提醒]
     */
    public function merge(mixed $raw, array $ids, FieldCatalog $src, FieldCatalog $dst): array
    {
        if (! is_array($raw)) {
            return [null, ['「几条记录合成一张」要选目标表单里的一张子表，和它里面的来源标识列'], []];
        }
        $errors = [];
        $warnings = [];
        $subformId = trim((string) ($raw['subform'] ?? ''));
        $subform = $dst->get($subformId);
        if ($subform === null || ! $dst->isSubform($subformId)) {
            return [null, ['「几条记录合成一张」要选目标表单里的一张子表（一条来源记录占它的一行）'], []];
        }
        $keyId = trim((string) ($raw['key'] ?? ''));
        $key = $dst->get($keyId);
        $pick = $dst->pick($keyId);
        if ($key === null || ! $dst->isColumnOf($subformId, $keyId) || $pick === null) {
            $errors[] = "来源标识列要选子表「{$subform['label']}」里的一个「选择数据」列";
        } elseif ($pick['system_id'] !== $ids['source_system_id'] || $pick['column_id'] !== $ids['source_column_id']) {
            $errors[] = "来源标识列「{$key['label']}」选的数据不是这条规则的来源表单；请在表单设计器里让它指向来源表单";
        } elseif ($pick['multiple']) {
            $errors[] = "来源标识列「{$key['label']}」是多选的，一行要只对应一条来源记录；请在表单设计器里改成单选";
        } elseif (self::displayFields($pick, $src) === []) {
            $warnings[] = "来源标识列「{$key['label']}」没有设显示字段（或者设的字段不在来源表单的主表里），生成出来的这一格会是空白的";
        }

        $follow = (bool) ($raw['follow']['enabled'] ?? false);
        $seqId = trim((string) ($raw['seq'] ?? ''));
        if ($seqId !== '') {
            $seq = $dst->get($seqId);
            if ($seq === null || $seqId === $keyId || ! $dst->isWritableColumn($subformId, $seqId)
                || ! (in_array($seq['type'], self::NUMERIC, true) || $seq['type'] === 'input_text')) {
                $errors[] = "序号列要选子表「{$subform['label']}」里的一个数字列或单行文本列";
                $seqId = '';
            }
        }

        $columns = [];
        $filled = [$keyId => true] + ($seqId !== '' ? [$seqId => true] : []);
        foreach (is_array($raw['columns'] ?? null) ? array_slice(array_values($raw['columns']), 0, 100) : [] as $c) {
            $toId = trim((string) (is_array($c) ? ($c['target'] ?? '') : ''));
            $to = $dst->get($toId);
            if ($to === null || ! $dst->isWritableColumn($subformId, $toId) || $to['type'] === 'select_data') {
                $errors[] = "子表「{$subform['label']}」里有一列不在这张子表里，或者不能由程序填写";

                continue;
            }
            if (isset($filled[$toId])) {
                $errors[] = $toId === $keyId || $toId === $seqId
                    ? "子表「{$subform['label']}」的「{$to['label']}」是来源标识列 / 序号列，不用再配来源"
                    : "子表「{$subform['label']}」的「{$to['label']}」这一列配了两次";

                continue;
            }
            $source = is_array($c['source'] ?? null) ? $c['source'] : [];
            $kind = (string) ($source['kind'] ?? '');
            if ($kind === 'root') {
                $fromId = trim((string) ($source['field'] ?? ''));
                $from = $src->get($fromId);
                if ($from === null || ! $src->isRootData($fromId)) {
                    $errors[] = "子表里「{$to['label']}」这一列的来源不在来源表单的主表里";

                    continue;
                }
                if (! $this->compatible($from['type'], $to['type'])) {
                    $errors[] = "「{$from['label']}」（来源）和子表里的「{$to['label']}」的字段类型对不上";

                    continue;
                }
                if (in_array($to['type'], self::CHOICE, true) && $to['options'] !== []
                    && $from['options'] !== [] && array_diff($from['options'], $to['options']) !== []) {
                    $warnings[] = "「{$from['label']}」有的选项在子表的「{$to['label']}」里没有；遇到这种值，那一次合并在预览里会标出来、不能生成";
                }
                $entry = ['target' => $toId, 'source' => ['kind' => 'root', 'field' => $fromId]];
            } elseif ($kind === 'const') {
                $value = $source['value'] ?? null;
                if (! in_array($to['type'], self::CONST_TARGETS, true) || ! is_scalar($value) || is_bool($value)
                    || trim((string) $value) === '' || mb_strlen((string) $value) > 500) {
                    $errors[] = "子表里「{$to['label']}」这一列的固定值不对（只有文本、选项、数字列能填固定值，不能为空）";

                    continue;
                }
                $numeric = in_array($to['type'], self::NUMERIC, true);
                if (($numeric && ! is_numeric($value))
                    || (in_array($to['type'], self::CHOICE, true) && $to['options'] !== [] && ! in_array((string) $value, $to['options'], true))) {
                    $errors[] = "子表里「{$to['label']}」这一列的固定值填不进去（不是数字，或者不在选项里）";

                    continue;
                }
                $entry = ['target' => $toId, 'source' => ['kind' => 'const', 'value' => $numeric ? $value + 0 : (string) $value]];
            } else {
                $errors[] = "子表里「{$to['label']}」这一列没有选来源";

                continue;
            }
            if ($follow && ! in_array($to['type'], self::FOLLOWABLE, true)) {
                $errors[] = "子表里「{$to['label']}」这种列不能跟着来源更新（图片、附件等）；去掉这一列，或者关掉「跟随来源」";

                continue;
            }
            $filled[$toId] = true;
            $columns[] = $entry;
        }
        if ($columns === []) {
            $errors[] = "子表「{$subform['label']}」至少要配一列的来源";
        }
        $missing = [];
        foreach ($dst->columnsOf($subformId) as $col) {
            if ($col['required'] && $dst->isWritableColumn($subformId, $col['id']) && ! isset($filled[$col['id']])) {
                $missing[] = $col['label'];
            }
        }
        if ($missing !== []) {
            $errors[] = "目标子表「{$subform['label']}」的必填列还没有配来源：".implode('、', $missing);
        }

        $order = null;
        if (is_array($raw['order'] ?? null) && trim((string) ($raw['order']['field'] ?? '')) !== '') {
            $orderId = trim((string) $raw['order']['field']);
            $by = $src->get($orderId);
            if ($by === null || ! $src->isRootData($orderId) || ! in_array($by['type'], self::SCALAR, true)) {
                $errors[] = '「行的先后」要选来源表单主表里的一个文本、数字、日期或流水号字段';
            } else {
                $order = ['field' => $orderId, 'dir' => ($raw['order']['dir'] ?? '') === 'desc' ? 'desc' : 'asc'];
            }
        }

        [$aggregates, $aggregateErrors] = $this->aggregates($raw['aggregates'] ?? null, $subformId, $dst);
        [$stop, $stopErrors] = $this->conditionList($raw['follow']['stop'] ?? null, $dst, '停止条件', '目标表单');
        $errors = array_merge($errors, $aggregateErrors, $stopErrors);

        return [[
            'subform' => $subformId,
            'key' => $keyId,
            'columns' => $columns,
            'seq' => $seqId !== '' ? $seqId : null,
            'order' => $order,
            'aggregates' => $aggregates,
            'repeat' => (bool) ($raw['repeat'] ?? false),
            'follow' => ['enabled' => $follow, 'stop' => $stop],
        ], array_values(array_unique($errors)), array_values(array_unique($warnings))];
    }

    /**
     * 「选择数据」列挑了一条来源记录以后，格子里显示来源主表的哪几个字段：[显示名 => 来源字段]。
     *
     * @param  array{display: list<string>, display_ids: list<string>}  $pick
     * @return array<string, array<string, mixed>>
     */
    public static function displayFields(array $pick, FieldCatalog $src): array
    {
        $out = [];
        foreach ($pick['display'] as $i => $label) {
            $field = $src->get((string) ($pick['display_ids'][$i] ?? ''));
            if ($field === null) {
                // 老的设置只有显示名：按名称在来源主表里找
                foreach ($src->rootFields() as $candidate) {
                    if ($candidate['label'] === $label) {
                        $field = $candidate;
                        break;
                    }
                }
            }
            if ($label !== '' && $field !== null && $src->isRootData($field['id'])) {
                $out[$label] = $field;
            }
        }

        return $out;
    }

    /**
     * 并单的汇总数：目标主表字段 ← 目标子表各行算出来的一个数（或最早 / 最晚的日期）。
     *
     * @return array{0: list<array<string, mixed>>, 1: list<string>}
     */
    private function aggregates(mixed $raw, string $subformId, FieldCatalog $dst): array
    {
        $raw = is_array($raw) ? array_values(array_filter($raw, 'is_array')) : [];
        if (count($raw) > RuleConfig::MAX_AGGREGATES) {
            return [[], ['汇总数太多（最多 '.RuleConfig::MAX_AGGREGATES.' 个）']];
        }
        $out = [];
        $errors = [];
        $seen = [];
        foreach ($raw as $a) {
            $targetId = trim((string) ($a['target'] ?? ''));
            $target = $dst->get($targetId);
            $kind = (string) ($a['kind'] ?? '');
            if ($target === null || ! $dst->isWritableRoot($targetId)) {
                $errors[] = '汇总数里有一个目标字段不在目标表单的主表里';

                continue;
            }
            if (isset($seen[$targetId])) {
                $errors[] = "汇总数「{$target['label']}」配了两次";

                continue;
            }
            $seen[$targetId] = true;
            if (! in_array($kind, RuleConfig::AGGREGATES, true)) {
                $errors[] = "汇总数「{$target['label']}」没有选怎么算";

                continue;
            }
            $numeric = in_array($target['type'], self::NUMERIC, true);
            $columnId = null;
            $where = [];
            if (in_array($kind, ['sum', 'min', 'max'], true)) {
                $columnId = trim((string) ($a['column'] ?? ''));
                $column = $dst->get($columnId);
                if ($column === null || ! $dst->isColumnOf($subformId, $columnId)) {
                    $errors[] = "汇总数「{$target['label']}」要选子表里的一列来算";

                    continue;
                }
                $columnNumeric = in_array($column['type'], self::NUMERIC, true);
                $fits = $kind === 'sum'
                    ? $columnNumeric && $numeric
                    : ($columnNumeric && $numeric) || ($column['type'] === 'date_time' && $target['type'] === 'date_time');
                if (! $fits) {
                    $errors[] = $kind === 'sum'
                        ? "汇总数「{$target['label']}」求合计：子表的那一列和它自己都要是数字字段"
                        : "汇总数「{$target['label']}」取最小 / 最大：子表的那一列和它要同是数字字段，或者同是日期字段";

                    continue;
                }
            } else {
                if (! $numeric) {
                    $errors[] = "汇总数「{$target['label']}」不是数字字段，不能填个数、百分比";

                    continue;
                }
                $bad = false;
                foreach (is_array($a['where'] ?? null) ? array_slice(array_values($a['where']), 0, 5) : [] as $w) {
                    if (! is_array($w) || ! is_scalar($w['column'] ?? '') || ! is_scalar($w['op'] ?? '')) {
                        $bad = true;
                        break;
                    }
                    $colId = trim((string) ($w['column'] ?? ''));
                    $col = $dst->get($colId);
                    $op = (string) (is_array($w) ? ($w['op'] ?? '') : '');
                    $value = is_array($w) && is_scalar($w['value'] ?? null) && ! is_bool($w['value']) ? trim((string) $w['value']) : '';
                    $ordered = in_array($op, RuleConfig::ORDERED_OPS, true);
                    if ($col === null || ! $dst->isColumnOf($subformId, $colId) || ! in_array($op, RuleConfig::OPS, true)
                        || ($ordered && ! in_array($col['type'], self::NUMERIC, true))
                        || (($op === 'eq' || $op === 'ne' || $ordered) && (! in_array($col['type'], self::COMPARABLE, true) || $value === '' || mb_strlen($value) > 200))
                        || ($ordered && ! is_numeric($value))) {
                        $bad = true;
                        break;
                    }
                    $where[] = ['column' => $colId, 'op' => $op, 'value' => in_array($op, ['empty', 'not_empty'], true) ? '' : $value];
                }
                if ($bad) {
                    $errors[] = "汇总数「{$target['label']}」的条件不对：要选子表里的一列、怎么比、和什么比";

                    continue;
                }
                if ($kind !== 'count' && $where === []) {
                    $errors[] = "汇总数「{$target['label']}」按条件数行，要至少配一个条件";

                    continue;
                }
                if ($kind === 'count') {
                    $where = [];
                }
            }
            // 只读的汇总字段以后跟着重算（走回写的入口），要是回写入口收的那几种；不是只读的只在生成时算一次
            if ($dst->isLocked($targetId) && ($problem = $dst->writebackProblem($targetId)) !== null) {
                $errors[] = "汇总数「{$target['label']}」{$problem}";

                continue;
            }
            $out[] = [
                'target' => $targetId, 'kind' => $kind, 'column' => $columnId, 'where' => $where,
                // 没写小数位：百分比留 1 位，合计留 2 位（金额不能悄悄凑成整数），别的不留
                'scale' => max(0, min(4, (int) ($a['scale'] ?? ($kind === 'percent' ? 1 : ($kind === 'sum' ? 2 : 0))))),
            ];
        }

        return [$out, array_values(array_unique($errors))];
    }

    /**
     * 字段对应：目标字段 ← 来源主表字段 / 来源子表这一行的列 / 固定值 / 当前时间 / 固定的人和部门（这里只查写法，核实在 validate 和生成时做）。
     *
     * @param  list<string>  $covered  已经由「按规则表匹配」来填的目标字段 id：不能再配来源，也不算漏配
     * @return array{0: list<array<string, mixed>>, 1: list<string>, 2: list<string>}
     */
    public function mappings(mixed $raw, FieldCatalog $src, FieldCatalog $dst, string $splitMode, ?string $subformId, array $covered = [], bool $draft = false): array
    {
        $errors = [];
        $warnings = [];
        $out = [];
        // 并单：主表不对应哪一条来源单据，只能填固定值、生成时的时间（别的由汇总数来填）；可以一个都不配
        $group = $splitMode === DgRule::SPLIT_GROUP;
        if (! is_array($raw) || $raw === []) {
            if (! $group) {
                return [[], ['至少要配一个字段对应'], []];
            }
            $raw = [];
        }
        if (count($raw) > 200) {
            return [[], ['字段对应太多（最多 200 个）'], []];
        }
        $seen = [];
        foreach ($raw as $m) {
            if (! is_array($m)) {
                continue;
            }
            $targetId = trim((string) ($m['target'] ?? ''));
            $target = $dst->get($targetId);
            if ($target === null || ! $dst->isWritableRoot($targetId)) {
                $errors[] = '字段对应里有一个目标字段不在目标表单的主表里，或者不能由程序填写（如流水号）';

                continue;
            }
            if (isset($seen[$targetId])) {
                $errors[] = "目标字段「{$target['label']}」配了两次";

                continue;
            }
            if (in_array($targetId, $covered, true)) {
                $errors[] = "目标字段「{$target['label']}」已经由".($group ? '汇总数' : '「按规则表匹配」').'来填，不能再配来源';

                continue;
            }
            $seen[$targetId] = true;

            $source = is_array($m['source'] ?? null) ? $m['source'] : [];
            $kind = (string) ($source['kind'] ?? '');
            if ($group && ! in_array($kind, ['const', 'now'], true)) {
                // 几条来源单据合成一张：主表上没有「哪一条来源」可言
                $errors[] = "「{$target['label']}」：几条记录合成一张时，主表的字段只能填固定值、生成时的时间，或者由汇总数来填";

                continue;
            }
            if ($kind === 'root' || $kind === 'row') {
                $fieldId = trim((string) ($source['field'] ?? ''));
                $field = $src->get($fieldId);
                $inPlace = $field !== null && ($kind === 'root'
                    ? $field['parent'] === null && ! $src->isSubform($fieldId)
                    : $splitMode === DgRule::SPLIT_ROW && $subformId !== null && $field['parent'] === $subformId);
                if (! $inPlace) {
                    $errors[] = "「{$target['label']}」的来源字段不在来源表单".($kind === 'row' ? '所选的子表里' : '的主表里');

                    continue;
                }
                if (! $this->compatible($field['type'], $target['type'])) {
                    $errors[] = "「{$field['label']}」（来源）和「{$target['label']}」（目标）的字段类型对不上";

                    continue;
                }
                if ($target['max_length'] !== null && ($field['max_length'] === null || $field['max_length'] > $target['max_length'])) {
                    $warnings[] = "「{$target['label']}」最多 {$target['max_length']} 个字，来源「{$field['label']}」可能更长；超长的那一张会在预览里标出来、不能生成";
                }
                if (in_array($target['type'], self::CHOICE, true) && $target['options'] !== []
                    && $field['options'] !== [] && array_diff($field['options'], $target['options']) !== []) {
                    $warnings[] = "「{$field['label']}」有的选项在目标字段「{$target['label']}」里没有；遇到这种值的那一张会在预览里标出来、不能生成";
                }
                $out[] = ['target' => $targetId, 'source' => ['kind' => $kind, 'field' => $fieldId]];
            } elseif ($kind === 'const') {
                $value = $source['value'] ?? null;
                if (! in_array($target['type'], self::CONST_TARGETS, true)) {
                    $errors[] = "「{$target['label']}」这种字段不能填固定值";

                    continue;
                }
                if (! is_scalar($value) || trim((string) $value) === '' || mb_strlen((string) $value) > 500) {
                    $errors[] = "「{$target['label']}」的固定值不能为空，不超过 500 个字";

                    continue;
                }
                $value = is_bool($value) ? ($value ? '1' : '0') : $value;
                $numeric = in_array($target['type'], self::NUMERIC, true);
                if ($numeric && ! is_numeric($value)) {
                    $errors[] = "「{$target['label']}」是数字字段，固定值要填数字";

                    continue;
                }
                if (in_array($target['type'], self::CHOICE, true) && $target['options'] !== [] && ! in_array((string) $value, $target['options'], true)) {
                    $errors[] = "「{$target['label']}」的固定值不在它的选项里";

                    continue;
                }
                if ($target['max_length'] !== null && mb_strlen((string) $value) > $target['max_length']) {
                    $errors[] = "「{$target['label']}」的固定值超过了 {$target['max_length']} 个字";

                    continue;
                }
                $out[] = ['target' => $targetId, 'source' => ['kind' => 'const', 'value' => $numeric ? $value + 0 : (string) $value]];
            } elseif ($kind === 'now') {
                if ($target['type'] !== 'date_time') {
                    $errors[] = "「{$target['label']}」不是日期时间字段，不能填「生成时的时间」";

                    continue;
                }
                $add = [];
                foreach (['add_days' => [3650, '天'], 'add_months' => [120, '个月']] as $key => [$max, $unit]) {
                    $n = $source[$key] ?? 0;
                    if ((! is_int($n) && ! (is_string($n) && preg_match('/^-?\d{1,5}$/', $n))) || abs((int) $n) > $max) {
                        $errors[] = "「{$target['label']}」生成时的时间往后加的{$unit}数，要填 -{$max} 到 {$max} 之间的整数";

                        continue 2;
                    }
                    $add += (int) $n !== 0 ? [$key => (int) $n] : [];
                }
                $out[] = ['target' => $targetId, 'source' => ['kind' => 'now'] + $add];
            } elseif (FixedTargets::handles($kind)) {
                [$clean, $problem] = FixedTargets::shape($source, $target);
                if ($clean === null) {
                    $errors[] = (string) $problem;

                    continue;
                }
                $out[] = ['target' => $targetId, 'source' => $clean];
            } elseif ($kind === 'days') {
                // 两个日期差几天（to − from，只看日期不看时分）：比如「整改完成日期」比「整改期限」晚了几天
                $fromId = trim((string) ($source['from'] ?? ''));
                $toId = trim((string) ($source['to'] ?? ''));
                $from = $src->get($fromId);
                $to = $src->get($toId);
                if (! in_array($target['type'], self::NUMERIC, true)) {
                    $errors[] = "「{$target['label']}」不是数字字段，不能填「两个日期差几天」";

                    continue;
                }
                if ($from === null || $to === null || ! $src->isRootData($fromId) || ! $src->isRootData($toId)
                    || $from['type'] !== 'date_time' || $to['type'] !== 'date_time') {
                    $errors[] = "「{$target['label']}」要在来源表单的主表里选两个日期字段";

                    continue;
                }
                $out[] = ['target' => $targetId, 'source' => ['kind' => 'days', 'from' => $fromId, 'to' => $toId]];
            } elseif ($kind === 'finisher') {
                // 来源单据的流程最后是谁办的：从来源表单的一个成员字段（名单）里认出实际办理的那个人
                $amongId = trim((string) ($source['among'] ?? ''));
                $among = $src->get($amongId);
                if (! in_array($target['type'], self::MEMBER, true)) {
                    $errors[] = "「{$target['label']}」不是成员字段，不能填「实际办理人」";

                    continue;
                }
                if ($among === null || ! $src->isRootData($amongId) || ! in_array($among['type'], self::MEMBER, true)) {
                    $errors[] = "「{$target['label']}」填「实际办理人」，要在来源表单的主表里选办理人名单所在的成员字段";

                    continue;
                }
                $out[] = ['target' => $targetId, 'source' => ['kind' => 'finisher', 'among' => $amongId]];
            } elseif ($kind === 'member_dept') {
                // 目标单据里某个成员字段最后填的是谁，就填他的主部门（那个人可能是带过来的、认出来的实际办理人，生成时才知道）
                $ofId = trim((string) ($source['of'] ?? ''));
                $of = $dst->get($ofId);
                if (! in_array($target['type'], ['department_picker', 'department_multi'], true)) {
                    $errors[] = "「{$target['label']}」不是部门字段，不能填「成员所在的部门」";

                    continue;
                }
                if ($of === null || $ofId === $targetId || ! $dst->isRootData($ofId) || ! in_array($of['type'], self::MEMBER, true)) {
                    $errors[] = "「{$target['label']}」填「成员所在的部门」，要在目标表单的主表里选一个成员字段";

                    continue;
                }
                $out[] = ['target' => $targetId, 'source' => ['kind' => 'member_dept', 'of' => $ofId]];
            } else {
                $errors[] = "「{$target['label']}」没有选来源";
            }
        }

        // 表单服务不查必填：规则漏了必填字段，建出来的单据就缺这一项
        $missing = [];
        foreach ($dst->rootFields() as $f) {
            if ($f['required'] && $dst->isWritableRoot($f['id']) && ! isset($seen[$f['id']]) && ! in_array($f['id'], $covered, true)) {
                $missing[] = $f['label'];
            }
        }
        if ($missing !== [] && $draft && $splitMode !== DgRule::SPLIT_GROUP) {
            // 生成的是草稿：表单服务存草稿不查必填，页面和手机上「提交」时会查（PC validateRowDialogBeforeSubmit、移动端 validateForm），
            // 空着的必填项由收到草稿的人补齐才提交得了。直接提交的规则照旧要每个必填项都有来源
            $warnings[] = '生成的是草稿，这几个必填字段没有配来源，草稿里会空着，由收到草稿的人补齐后才能提交：'.implode('、', $missing);
        } elseif ($missing !== []) {
            $errors[] = '目标表单的必填字段还没有配来源：'.implode('、', $missing);
        }

        return [$out, array_values(array_unique($errors)), array_values(array_unique($warnings))];
    }

    /**
     * 子表整表带过去：目标表单的一张子表 ← 来源表单的一张子表，列对列。
     * 保存规则时查；表单重新发布以后生成前也查（Planner）。
     *
     * @return array{0: list<array{target: string, source: string, columns: list<array{target: string, source: string}>}>, 1: list<string>}
     */
    public function subforms(mixed $raw, FieldCatalog $src, FieldCatalog $dst): array
    {
        $raw = is_array($raw) ? array_values($raw) : [];
        if (count($raw) > 5) {
            return [[], ['整表带过去的子表太多（最多 5 张）']];
        }
        $out = [];
        $errors = [];
        $seen = [];
        foreach ($raw as $s) {
            if (! is_array($s)) {
                continue;
            }
            $targetId = trim((string) ($s['target'] ?? ''));
            $sourceId = trim((string) ($s['source'] ?? ''));
            $target = $dst->get($targetId);
            $source = $src->get($sourceId);
            if ($target === null || ! $dst->isSubform($targetId) || $source === null || ! $src->isSubform($sourceId)) {
                $errors[] = '子表整表带过去：要在来源表单和目标表单里各选一张子表';

                continue;
            }
            if (isset($seen[$targetId])) {
                $errors[] = "目标子表「{$target['label']}」配了两次";

                continue;
            }
            $seen[$targetId] = true;
            $columns = [];
            $filled = [];
            foreach (is_array($s['columns'] ?? null) ? array_slice(array_values($s['columns']), 0, 100) : [] as $c) {
                $toId = trim((string) (is_array($c) ? ($c['target'] ?? '') : ''));
                $fromId = trim((string) (is_array($c) ? ($c['source'] ?? '') : ''));
                $to = $dst->get($toId);
                $from = $src->get($fromId);
                if ($to === null || ! $dst->isWritableColumn($targetId, $toId)) {
                    $errors[] = "子表「{$target['label']}」里有一列不在这张子表里，或者不能由程序填写";

                    continue;
                }
                if ($from === null || ! $src->isColumnOf($sourceId, $fromId)) {
                    $errors[] = "子表「{$target['label']}」的「{$to['label']}」这一列，来源不在来源子表「{$source['label']}」里";

                    continue;
                }
                if (isset($filled[$toId])) {
                    $errors[] = "子表「{$target['label']}」的「{$to['label']}」这一列配了两次";

                    continue;
                }
                if (! $this->compatible($from['type'], $to['type'])) {
                    $errors[] = "子表里「{$from['label']}」（来源）和「{$to['label']}」（目标）的字段类型对不上";

                    continue;
                }
                $filled[$toId] = true;
                $columns[] = ['target' => $toId, 'source' => $fromId];
            }
            if ($columns === []) {
                $errors[] = "子表「{$target['label']}」至少要配一列";

                continue;
            }
            $missing = [];
            foreach ($dst->columnsOf($targetId) as $col) {
                if ($col['required'] && $dst->isWritableColumn($targetId, $col['id']) && ! isset($filled[$col['id']])) {
                    $missing[] = $col['label'];
                }
            }
            if ($missing !== []) {
                $errors[] = "目标子表「{$target['label']}」的必填列还没有配来源：".implode('、', $missing);
            }
            $out[] = ['target' => $targetId, 'source' => $sourceId, 'columns' => $columns];
        }

        return [$out, array_values(array_unique($errors))];
    }

    /**
     * 按规则表匹配：在本企业的另一张表单（规则表，一条记录一条规则）里找对得上来源单据的那一条，
     * 把它的字段填进目标字段。怎么比、怎么取见 LookupResolver。
     *
     * 规则表必须是配规则的人有设计权限、已发布的表单：生成时读它不按某个人的数据范围，
     * 没有这一条，谁都能配一条规则把别人表里的内容带出来。
     * 保存规则时查；每次生成前也查一遍（Planner::prepare），规则表改了字段就停下来等管理员重新保存。
     *
     * @return array{0: list<array<string, mixed>>, 1: list<string>, 2: list<array{name: string, definition_id: int, catalog: FieldCatalog}>}
     *                                                                                                                                         [整理过的设置, 错误, 每张规则表的名称、定义号、字段]
     */
    public function lookups(mixed $raw, FieldCatalog $src, FieldCatalog $dst, string $splitMode, ?string $subformId, int $adminUserId): array
    {
        $raw = is_array($raw) ? array_values($raw) : [];
        if (count($raw) > 5) {
            return [[], ['按规则表匹配太多（最多 5 项）'], []];
        }
        $out = [];
        $errors = [];
        $tables = [];
        $taken = [];
        foreach ($raw as $l) {
            if (! is_array($l)) {
                continue;
            }
            $systemId = (int) ($l['system_id'] ?? 0);
            $columnId = (int) ($l['column_id'] ?? 0);
            $definitionId = $systemId > 0 && $columnId > 0 ? $this->company->publishedDefinitionId($adminUserId, $systemId, $columnId) : null;
            if ($definitionId === null) {
                $errors[] = '按规则表匹配：选的规则表还没有发布，或者配置规则的人没有它的设计权限';

                continue;
            }
            $schema = $this->forms->fieldSchema($adminUserId, $systemId, $definitionId);
            if ($schema === null) {
                $errors[] = '按规则表匹配：读不到规则表的表单定义，请稍后再试';

                continue;
            }
            $table = new FieldCatalog($schema);
            $name = (string) ($this->company->visibleColumns($adminUserId, $systemId)[$columnId]['name'] ?? '');
            $name = $name !== '' ? $name : '规则表';
            $before = count($errors);

            // 条件
            $where = [];
            $conds = is_array($l['where'] ?? null) ? array_values($l['where']) : [];
            if (count($conds) > 10) {
                $errors[] = "按「{$name}」匹配的条件太多（最多 10 个）";
                $conds = [];
            }
            foreach ($conds as $w) {
                $fieldId = trim((string) (is_array($w) ? ($w['field'] ?? '') : ''));
                $field = $table->get($fieldId);
                $family = $field !== null && $table->isRootData($fieldId) ? $this->family($field['type']) : '';
                if ($family === '') {
                    $errors[] = "按「{$name}」匹配：条件里有一个字段不在规则表的主表里，或者这种字段不能用来比";

                    continue;
                }
                $source = is_array($w['source'] ?? null) ? $w['source'] : [];
                $kind = (string) ($source['kind'] ?? '');
                $blank = ($w['blank'] ?? 'none') === 'any' ? 'any' : 'none';
                if ($kind === 'const') {
                    $value = $source['value'] ?? null;
                    $value = is_scalar($value) && ! is_bool($value) ? trim((string) $value) : '';
                    if ($family !== 'text' || $value === '' || mb_strlen($value) > 200) {
                        $errors[] = "按「{$name}」匹配：「{$field['label']}」要比的固定值不对（只有文字、选项、数字能比固定值，不超过 200 个字）";

                        continue;
                    }
                    $where[] = ['field' => $fieldId, 'source' => ['kind' => 'const', 'value' => $value], 'blank' => $blank];

                    continue;
                }
                $fromId = trim((string) ($source['field'] ?? ''));
                $from = $src->get($fromId);
                $sub = trim((string) ($source['subform'] ?? ''));
                $inPlace = $from !== null && match ($kind) {
                    'root' => $src->isRootData($fromId),
                    'row' => $splitMode === DgRule::SPLIT_ROW && $subformId !== null && $src->isColumnOf($subformId, $fromId),
                    'rows' => $src->isColumnOf($sub, $fromId),
                    default => false,
                };
                if (! $inPlace) {
                    $errors[] = "按「{$name}」匹配：和「{$field['label']}」比的来源字段不在来源表单里该在的位置";

                    continue;
                }
                if ($this->family($from['type']) !== $family) {
                    $errors[] = "按「{$name}」匹配：「{$field['label']}」（规则表）和「{$from['label']}」（来源单据）不是一类字段，比不了";

                    continue;
                }
                $where[] = ['field' => $fieldId, 'source' => ['kind' => $kind, 'field' => $fromId] + ($kind === 'rows' ? ['subform' => $sub] : []), 'blank' => $blank];
            }

            // 排序
            $orderId = trim((string) ($l['order']['field'] ?? ''));
            $order = ['field' => null, 'dir' => ($l['order']['dir'] ?? 'desc') === 'asc' ? 'asc' : 'desc'];
            if ($orderId !== '') {
                $orderField = $table->get($orderId);
                if ($orderField === null || ! $table->isRootData($orderId) || ! in_array($orderField['type'], self::NUMERIC, true)) {
                    $errors[] = "按「{$name}」匹配：排先后用的字段要是规则表主表里的数字字段";
                } else {
                    $order['field'] = $orderId;
                }
            }

            // 取哪些字段、填到哪
            $takes = [];
            $rawTakes = is_array($l['takes'] ?? null) ? array_values($l['takes']) : [];
            if ($rawTakes === [] || count($rawTakes) > 20) {
                $errors[] = "按「{$name}」匹配：要选对上以后取哪个字段、填到目标表单的哪个字段（1 到 20 个）";
                $rawTakes = [];
            }
            foreach ($rawTakes as $t) {
                $targetId = trim((string) (is_array($t) ? ($t['target'] ?? '') : ''));
                $fieldId = trim((string) (is_array($t) ? ($t['field'] ?? '') : ''));
                $target = $dst->get($targetId);
                $field = $table->get($fieldId);
                if ($target === null || ! $dst->isWritableRoot($targetId)) {
                    $errors[] = "按「{$name}」匹配：有一个要填的目标字段不在目标表单的主表里，或者不能由程序填写";

                    continue;
                }
                if (isset($taken[$targetId])) {
                    $errors[] = "目标字段「{$target['label']}」由「按规则表匹配」填了两次";

                    continue;
                }
                if ($field === null || ! $table->isRootData($fieldId) || ! $this->compatible($field['type'], $target['type'])) {
                    $errors[] = "按「{$name}」匹配：填「{$target['label']}」要取规则表主表里同一类的字段";

                    continue;
                }
                [$fallback, $fallbackError] = $this->fallback(is_array($t['fallback'] ?? null) ? $t['fallback'] : null, $target, $adminUserId);
                if ($fallbackError !== null) {
                    $errors[] = $fallbackError;

                    continue;
                }
                // 来源单据上已经填了就用填的（比如分派时指定了整改责任人），没填才按规则表匹配
                $prefer = null;
                if (is_array($t['prefer'] ?? null) && $t['prefer'] !== []) {
                    $preferKind = (string) ($t['prefer']['kind'] ?? '');
                    $preferId = trim((string) ($t['prefer']['field'] ?? ''));
                    $preferField = $src->get($preferId);
                    $inPlace = $preferField !== null && match ($preferKind) {
                        'root' => $src->isRootData($preferId),
                        'row' => $splitMode === DgRule::SPLIT_ROW && $subformId !== null && $src->isColumnOf($subformId, $preferId),
                        default => false,
                    };
                    if (! $inPlace || ! $this->compatible($preferField['type'], $target['type'])) {
                        $errors[] = "按「{$name}」匹配：「{$target['label']}」优先取的来源字段不在来源表单里该在的位置，或者和它不是一类字段";

                        continue;
                    }
                    $prefer = ['kind' => $preferKind, 'field' => $preferId];
                }
                // 取来的数再乘上来源单据的一个数（每超一天扣几分 × 超了几天）
                $times = null;
                if (is_array($t['times'] ?? null) && $t['times'] !== []) {
                    $timesKind = (string) ($t['times']['kind'] ?? '');
                    $timesId = trim((string) ($t['times']['field'] ?? ''));
                    $timesField = $src->get($timesId);
                    $inPlace = $timesField !== null && match ($timesKind) {
                        'root' => $src->isRootData($timesId),
                        'row' => $splitMode === DgRule::SPLIT_ROW && $subformId !== null && $src->isColumnOf($subformId, $timesId),
                        default => false,
                    };
                    if (! $inPlace || ! in_array($timesField['type'], self::NUMERIC, true)
                        || ! in_array($target['type'], self::NUMERIC, true) || ! in_array($field['type'], self::NUMERIC, true)) {
                        $errors[] = "按「{$name}」匹配：「{$target['label']}」要乘的数得是来源表单里的数字字段，取的和填的也都得是数字字段";

                        continue;
                    }
                    $times = ['kind' => $timesKind, 'field' => $timesId];
                }
                $taken[$targetId] = true;
                $takes[] = ['target' => $targetId, 'field' => $fieldId, 'fallback' => $fallback]
                    + ($prefer !== null ? ['prefer' => $prefer] : [])
                    + ($times !== null ? ['times' => $times] : []);
            }

            if (count($errors) === $before) {
                // miss = skip：规则表里一条都对不上时，这一张不生成，也不算出错（规则表说了算：停用一条规则就不再生成）
                $out[] = ['system_id' => $systemId, 'column_id' => $columnId, 'where' => $where, 'order' => $order, 'takes' => $takes]
                    + (($l['miss'] ?? '') === 'skip' ? ['miss' => 'skip'] : []);
                $tables[] = ['name' => $name, 'definition_id' => $definitionId, 'catalog' => $table];
            }
        }

        return [$out, array_values(array_unique($errors)), $tables];
    }

    /**
     * 没对上规则时的兜底值。成员字段：指定本企业的成员（组织成员号）；文字、选项、数字：固定值。
     *
     * @param  array<string, mixed>|null  $raw
     * @return array{0: array<string, mixed>|null, 1: string|null}  [整理过的兜底, 错误]
     */
    private function fallback(?array $raw, array $target, int $adminUserId): array
    {
        if ($raw === null || $raw === []) {
            return [null, null];
        }
        if (in_array($target['type'], self::MEMBER, true)) {
            $ids = array_values(array_unique(array_filter(array_map('intval', is_array($raw['members'] ?? null) ? $raw['members'] : []), static fn (int $id): bool => $id > 0)));
            $max = $target['type'] === 'member_picker' ? 1 : 20;
            if ($ids === [] || count($ids) > $max) {
                return [null, "「{$target['label']}」的兜底成员要选 1 到 {$max} 个"];
            }
            foreach ($ids as $id) {
                if ($this->company->orgMember($adminUserId, $id) === null) {
                    return [null, "「{$target['label']}」的兜底成员里有人不是本企业的成员"];
                }
            }

            return [['members' => $ids], null];
        }
        if (in_array($target['type'], self::CONST_TARGETS, true)) {
            $value = $raw['value'] ?? null;
            if (! is_scalar($value) || is_bool($value) || trim((string) $value) === '' || mb_strlen((string) $value) > 500) {
                return [null, "「{$target['label']}」的兜底值不能为空，不超过 500 个字"];
            }
            $numeric = in_array($target['type'], self::NUMERIC, true);
            if ($numeric && ! is_numeric($value)) {
                return [null, "「{$target['label']}」是数字字段，兜底值要填数字"];
            }
            if (in_array($target['type'], self::CHOICE, true) && $target['options'] !== [] && ! in_array((string) $value, $target['options'], true)) {
                return [null, "「{$target['label']}」的兜底值不在它的选项里"];
            }
            if ($target['max_length'] !== null && mb_strlen((string) $value) > $target['max_length']) {
                return [null, "「{$target['label']}」的兜底值超过了 {$target['max_length']} 个字"];
            }

            return [['value' => $numeric ? $value + 0 : (string) $value], null];
        }

        return [null, "「{$target['label']}」这种字段不能设兜底"];
    }

    /** 匹配时能互相比的字段归成三类：文字（含选项、数字）、成员、部门。别的（日期、图片……）不能比。 */
    private function family(string $type): string
    {
        return match (true) {
            in_array($type, self::MEMBER, true) => 'member',
            in_array($type, ['department_picker', 'department_multi'], true) => 'dept',
            in_array($type, self::COMPARABLE, true), in_array($type, ['multi_select', 'checkbox'], true) => 'text',
            default => '',
        };
    }

    /**
     * 「按规则表匹配」负责填的目标字段 id。
     *
     * @param  mixed  $lookups  规则里存的 config.lookups
     * @return list<string>
     */
    public static function lookupTargets(mixed $lookups): array
    {
        $out = [];
        foreach (is_array($lookups) ? $lookups : [] as $l) {
            foreach (is_array($l['takes'] ?? null) ? $l['takes'] : [] as $t) {
                if (is_array($t) && is_string($t['target'] ?? null) && $t['target'] !== '') {
                    $out[] = $t['target'];
                }
            }
        }

        return array_values(array_unique($out));
    }

    /**
     * 生成条件、必须有值的字段、「以谁的名义」取的成员字段。保存规则时查；表单重新发布以后生成前也查（Planner）。
     *
     * @param  array<string, mixed>  $config
     * @return array{conditions: list<array{field: string, op: string, value: string}>, require: list<string>, actor_field: string|null, errors: list<string>}
     */
    public function extras(array $config, FieldCatalog $src): array
    {
        [$conditions, $errors] = $this->conditionList($config['conditions'] ?? null, $src, '生成条件', '来源表单');

        $require = [];
        $raw = is_array($config['require'] ?? null) ? array_values($config['require']) : [];
        if (count($raw) > 20) {
            $errors[] = '「必须有值的字段」太多（最多 20 个）';
            $raw = [];
        }
        foreach ($raw as $id) {
            $id = is_string($id) || is_int($id) ? trim((string) $id) : '';
            if ($id === '' || ! $src->isRootData($id)) {
                $errors[] = '「必须有值的字段」里有一个不在来源表单的主表里';

                continue;
            }
            $require[$id] = $id;
        }

        $actorField = null;
        if (($config['actor']['mode'] ?? '') === 'field') {
            $id = trim((string) ($config['actor']['field'] ?? ''));
            $field = $src->get($id);
            if ($field === null || ! $src->isRootData($id) || ! in_array($field['type'], self::MEMBER, true)) {
                $errors[] = '「以谁的名义生成」选了「来源单据里的成员字段」，要在来源表单的主表里选一个成员字段';
            } else {
                $actorField = $id;
            }
        }

        return [
            'conditions' => $conditions,
            'require' => array_values($require),
            'actor_field' => $actorField,
            'errors' => array_values(array_unique($errors)),
        ];
    }

    /**
     * 一组条件（生成条件、回写条件是同一套）：对着一张表单的主表查。
     *
     * @param  string  $what  报错时怎么称呼这组条件：「生成条件」「回写条件」
     * @param  string  $where  这些字段该在哪张表单里：「来源表单」「目标表单」
     * @return array{0: list<array{field: string, op: string, value: string}>, 1: list<string>}  [整理过的条件, 错误]
     */
    private function conditionList(mixed $raw, FieldCatalog $catalog, string $what, string $where): array
    {
        $errors = [];
        $conditions = [];
        $raw = is_array($raw) ? array_values($raw) : [];
        if (count($raw) > 10) {
            $errors[] = "{$what}太多（最多 10 个）";
            $raw = [];
        }
        foreach ($raw as $c) {
            if (! is_array($c)) {
                continue;
            }
            if (! is_scalar($c['field'] ?? '') || ! is_scalar($c['op'] ?? '')) {
                $errors[] = "{$what}填得不对：字段和怎么比都要是一段文字";

                continue;
            }
            $fieldId = trim((string) ($c['field'] ?? ''));
            $op = (string) ($c['op'] ?? '');
            $field = $catalog->get($fieldId);
            if ($field === null || ! $catalog->isRootData($fieldId)) {
                $errors[] = "{$what}里有一个字段不在{$where}的主表里";

                continue;
            }
            if (! in_array($op, RuleConfig::OPS, true)) {
                $errors[] = "{$what}「{$field['label']}」没有选怎么比";

                continue;
            }
            $value = '';
            $ordered = in_array($op, RuleConfig::ORDERED_OPS, true);
            if ($ordered && ! in_array($field['type'], self::NUMERIC, true)) {
                $errors[] = "「{$field['label']}」不是数字字段，不能比大小";

                continue;
            }
            if ($op === 'eq' || $op === 'ne' || $ordered) {
                if (! in_array($field['type'], self::COMPARABLE, true)) {
                    $errors[] = "「{$field['label']}」这种字段只能判断「为空 / 不为空」";

                    continue;
                }
                $given = $c['value'] ?? null;
                $value = is_scalar($given) && ! is_bool($given) ? trim((string) $given) : '';
                if ($value === '' || mb_strlen($value) > 200) {
                    $errors[] = "{$what}「{$field['label']}」要填比较的值，不超过 200 个字";

                    continue;
                }
                if (in_array($field['type'], self::NUMERIC, true) && ! is_numeric($value)) {
                    $errors[] = "「{$field['label']}」是数字字段，{$what}里比较的值要填数字";

                    continue;
                }
                if (in_array($field['type'], self::CHOICE, true) && $field['options'] !== [] && ! in_array($value, $field['options'], true)) {
                    $errors[] = "{$what}里「{$field['label']}」没有「".mb_substr($value, 0, 20).'」这个选项';

                    continue;
                }
            }
            $conditions[] = ['field' => $fieldId, 'op' => $op, 'value' => $value];
        }

        return [$conditions, $errors];
    }

    /**
     * 回写：目标单据生成出来 / 流程通过 / 被拒绝时，把一个结果写到上游单据主表的只读字段上（结构见 RuleConfig）。
     * 保存规则时查；执行时（WritebackRunner）按当时的表单定义把字段再核一遍。
     *
     * 被写的表单必须是配规则的人有设计权限、已发布的（口径和「按规则表匹配」一样）：
     * 没有这一条，谁都能配一条规则去改别人表里的内容。
     * 被写的字段必须是主表的只读字段（FieldCatalog::writebackProblem）。
     *
     * @param  array{source_system_id: int, source_column_id: int, target_system_id: int, target_column_id: int}  $ids
     * @return array{0: list<array<string, mixed>>, 1: list<string>}  [整理过的设置, 错误]
     */
    public function writebacks(mixed $raw, array $ids, FieldCatalog $src, FieldCatalog $dst, int $adminUserId): array
    {
        $raw = is_array($raw) ? array_values(array_filter($raw, 'is_array')) : [];
        if (count($raw) > RuleConfig::MAX_WRITEBACKS) {
            return [[], ['回写太多（最多 '.RuleConfig::MAX_WRITEBACKS.' 条）']];
        }
        $out = [];
        $errors = [];

        // 标识：给了、写法对、不重复就留着（记账是按它认的，改了以前的记录就对不上了）；没给的补一个没用过的
        $keys = [];
        foreach ($raw as $i => $w) {
            $key = is_string($w['key'] ?? null) ? $w['key'] : '';
            $keys[$i] = preg_match('/^[a-z0-9_]{1,16}$/', $key) === 1 && ! in_array($key, $keys, true) ? $key : '';
        }
        foreach ($keys as $i => $key) {
            for ($n = 1; $key === ''; $n++) {
                if (! in_array('w'.$n, $keys, true)) {
                    $key = $keys[$i] = 'w'.$n;
                }
            }
        }

        $targetIsFlow = null;
        foreach ($raw as $i => $w) {
            $no = '第 '.($i + 1).' 条回写';
            $before = count($errors);

            $on = (string) ($w['on'] ?? '');
            if (! in_array($on, RuleConfig::WRITEBACK_EVENTS, true)) {
                $errors[] = "{$no}：时机只能选目标单据生成出来时、流程通过时、流程被拒绝时";

                continue;
            }
            if ($on !== RuleConfig::ON_GENERATED) {
                $targetIsFlow ??= ($this->company->visibleColumns($adminUserId, $ids['target_system_id'])[$ids['target_column_id']]['node_type'] ?? '') === 'flow_form';
                if (! $targetIsFlow) {
                    $errors[] = "{$no}：目标表单不是流程表单，没有「流程通过 / 被拒绝」这个时机，请改成「生成出来时」";
                }
            }

            // 写到哪
            $to = is_array($w['to'] ?? null) ? $w['to'] : [];
            if (($to['kind'] ?? 'source') === 'ancestor') {
                $upSystem = (int) ($to['system_id'] ?? 0);
                $upColumn = (int) ($to['column_id'] ?? 0);
                $to = ['kind' => 'ancestor', 'system_id' => $upSystem, 'column_id' => $upColumn, 'reach' => ($to['reach'] ?? '') === 'all' ? 'all' : 'nearest'];
            } elseif (($to['kind'] ?? 'source') === 'source') {
                $upSystem = $ids['source_system_id'];
                $upColumn = $ids['source_column_id'];
                $to = ['kind' => 'source'];
            } else {
                $errors[] = "{$no}：写到哪只能选来源单据，或者往上找某个栏目的单据";

                continue;
            }
            if ($upSystem === $ids['source_system_id'] && $upColumn === $ids['source_column_id']) {
                $up = $src;
            } else {
                $definitionId = $upSystem > 0 && $upColumn > 0 ? $this->company->publishedDefinitionId($adminUserId, $upSystem, $upColumn) : null;
                $schema = $definitionId === null ? null : $this->forms->fieldSchema($adminUserId, $upSystem, $definitionId);
                if ($schema === null) {
                    $errors[] = "{$no}：要写的表单还没有发布，或者配置规则的人没有它的设计权限";

                    continue;
                }
                $up = new FieldCatalog($schema);
            }

            [$conditions, $conditionErrors] = $this->conditionList($w['conditions'] ?? null, $dst, '回写条件', '目标表单');
            $errors = array_merge($errors, $conditionErrors);

            // 写什么
            $sets = [];
            $rawSets = is_array($w['sets'] ?? null) ? array_values(array_filter($w['sets'], 'is_array')) : [];
            if ($rawSets === [] || count($rawSets) > 20) {
                $errors[] = "{$no}：要选写哪个字段、写成什么（1 到 20 个）";
                $rawSets = [];
            }
            $seen = [];
            foreach ($rawSets as $s) {
                $fieldId = trim((string) ($s['field'] ?? ''));
                $field = $up->get($fieldId);
                if ($field === null) {
                    $errors[] = "{$no}：有一个要写的字段不在被写的表单里";

                    continue;
                }
                if (($problem = $up->writebackProblem($fieldId)) !== null) {
                    $errors[] = "{$no}：「{$field['label']}」{$problem}";

                    continue;
                }
                if (isset($seen[$fieldId])) {
                    $errors[] = "{$no}：「{$field['label']}」写了两次";

                    continue;
                }
                $seen[$fieldId] = true;
                [$value, $valueError] = $this->writebackValue(is_array($s['value'] ?? null) ? $s['value'] : [], $field, $dst, $to, $on);
                if ($valueError !== null) {
                    $errors[] = "{$no}：{$valueError}";

                    continue;
                }
                $sets[] = ['field' => $fieldId, 'value' => $value];
            }

            if (count($errors) === $before) {
                $out[] = ['key' => $keys[$i], 'on' => $on, 'to' => $to, 'conditions' => $conditions, 'sets' => $sets];
            }
        }

        return [$out, array_values(array_unique($errors))];
    }

    /**
     * 回写里「写成什么」：固定值 / 目标单据的字段 / 事件发生的时间 / 个数。
     *
     * @param  array<string, mixed>  $value
     * @param  array<string, mixed>  $field  被写的字段
     * @param  array<string, mixed>  $to  整理过的「写到哪」
     * @return array{0: array<string, mixed>|null, 1: string|null}  [整理过的值, 错误]
     */
    private function writebackValue(array $value, array $field, FieldCatalog $dst, array $to, string $on): array
    {
        $label = $field['label'];
        switch ((string) ($value['kind'] ?? '')) {
            case 'const':
                $given = $value['value'] ?? null;
                if ($field['type'] === 'date_time') {
                    return [null, "「{$label}」是日期字段，不能填固定值；请填「事件发生的时间」或者取目标单据的日期字段"];
                }
                if (! is_scalar($given) || is_bool($given) || trim((string) $given) === '' || mb_strlen((string) $given) > 500) {
                    return [null, "「{$label}」的固定值不能为空，不超过 500 个字"];
                }
                $numeric = in_array($field['type'], self::NUMERIC, true);
                if ($numeric && ! is_numeric($given)) {
                    return [null, "「{$label}」是数字字段，固定值要填数字"];
                }
                if (in_array($field['type'], self::CHOICE, true) && $field['options'] !== [] && ! in_array((string) $given, $field['options'], true)) {
                    return [null, "「{$label}」没有「".mb_substr((string) $given, 0, 20).'」这个选项'];
                }
                if ($field['max_length'] !== null && mb_strlen((string) $given) > $field['max_length']) {
                    return [null, "「{$label}」的固定值超过了 {$field['max_length']} 个字"];
                }

                return [['kind' => 'const', 'value' => $numeric ? $given + 0 : (string) $given], null];

            case 'target':
                $fromId = trim((string) ($value['field'] ?? ''));
                $from = $dst->get($fromId);
                if ($from === null || ! $dst->isRootData($fromId)) {
                    return [null, "「{$label}」要取的字段不在目标表单的主表里"];
                }
                if (! $this->compatible($from['type'], $field['type'])) {
                    return [null, "「{$from['label']}」（目标单据）和「{$label}」（被写的字段）的字段类型对不上"];
                }
                $or = ($value['or'] ?? '') === 'now';
                if ($or && $field['type'] !== 'date_time') {
                    return [null, "「{$label}」不是日期字段，不能用「空着时填事件发生的时间」"];
                }

                return [['kind' => 'target', 'field' => $fromId] + ($or ? ['or' => 'now'] : []), null];

            case 'now':
                if ($field['type'] !== 'date_time') {
                    return [null, "「{$label}」不是日期字段，不能填「事件发生的时间」"];
                }

                return [['kind' => 'now'], null];

            case 'count':
                $of = (string) ($value['of'] ?? RuleConfig::ON_GENERATED);
                if ($field['type'] !== 'number') {
                    return [null, "「{$label}」不是数字字段，不能填个数"];
                }
                if ($to['kind'] !== 'source') {
                    return [null, "「{$label}」填个数时只能写到来源单据上（数的是这张来源单据生成出来的单据）"];
                }
                if ($of !== RuleConfig::ON_GENERATED && $of !== $on) {
                    return [null, "「{$label}」填个数时，只能数生成出来的张数，或者和这条回写的时机一样（通过的 / 被拒绝的张数）"];
                }

                return [['kind' => 'count', 'of' => $of], null];
        }

        return [null, "「{$label}」没有选写成什么"];
    }

    public function compatible(string $sourceType, string $targetType): bool
    {
        if (in_array($targetType, self::TEXT, true)) {
            return in_array($sourceType, self::SCALAR, true);
        }
        if (in_array($targetType, self::CHOICE, true)) {
            return in_array($sourceType, self::CHOICE, true) || $sourceType === 'input_text';
        }
        if (in_array($targetType, self::NUMERIC, true)) {
            return in_array($sourceType, self::NUMERIC, true);
        }
        // 单选的成员 / 部门可以填进多选的（一个人就是只有一个人的名单）；反过来不行
        if ($targetType === 'member_multi') {
            return in_array($sourceType, self::MEMBER, true);
        }
        if ($targetType === 'department_multi') {
            return in_array($sourceType, ['department_picker', 'department_multi'], true);
        }

        return $sourceType !== '' && $sourceType === $targetType;
    }

    /**
     * 启用前（以及启用着的规则改过以后）查：加上这条规则，「来源栏目 → 目标栏目」会不会绕成一个停不下来的圈
     * （甲生成乙、乙又生成甲）。
     *
     * 带条件的回头路是允许的：圈上只要有一条规则「有条件才生成」（配了生成条件，或只在流程被拒绝时自动生成，
     * 见 RuleConfig::guarded），这个圈就不是无条件转下去的，比如「整改 → 检查，检查不通过 → 整改」。
     * 所以这里只在「无条件的规则」之间找圈；真转起来还有自动生成的层数上限兜底（docgen.auto_max_depth）。
     *
     * @param  array<string, mixed>|null  $config  这条规则的 config
     * @param  iterable<DgRule>  $enabledRules  本企业已启用的其它规则（要带 config）
     */
    public function makesCycle(int $sourceColumnId, int $targetColumnId, ?array $config, iterable $enabledRules): bool
    {
        if (RuleConfig::guarded($config)) {
            return false;
        }
        $edges = [];
        foreach ($enabledRules as $rule) {
            if (RuleConfig::guarded($rule->config)) {
                continue;
            }
            $edges[(int) $rule->source_column_id][] = (int) $rule->target_column_id;
        }
        $edges[$sourceColumnId][] = $targetColumnId;
        // 从目标出发能不能走回来源
        $stack = [$targetColumnId];
        $visited = [];
        while ($stack !== []) {
            $node = array_pop($stack);
            if ($node === $sourceColumnId) {
                return true;
            }
            if (isset($visited[$node])) {
                continue;
            }
            $visited[$node] = true;
            foreach ($edges[$node] ?? [] as $next) {
                $stack[] = $next;
            }
        }

        return false;
    }

    /**
     * 保存、启用时提醒：这条规则和别的启用规则会不会互相触发（带条件的回头路是允许的，但条件写松了就会一直生成）。
     * 只在圈上有「表单提交后」的规则时提醒：审批触发的回头路中间有人把关。
     * rows = 其中有按明细行拆分的，启用前要管理员再确认一次。
     *
     * @param  array{name: string, source_column_id: int, target_column_id: int, split_mode: string, config: array<string, mixed>}  $mine
     * @param  iterable<DgRule>  $enabledRules  本企业已启用的其它规则
     * @return array{message: string, rows: bool}|null
     */
    public function loop(array $mine, iterable $enabledRules): ?array
    {
        if ($mine['target_column_id'] <= 0) {
            return null;
        }
        $out = [];
        foreach ($enabledRules as $rule) {
            if ((int) $rule->target_column_id > 0) {
                $out[(int) $rule->source_column_id][] = $rule;
            }
        }
        // 从目标出发走回来源，记下一路经过的规则
        $paths = [[$mine['target_column_id'], []]];
        $visited = [];
        $loop = null;
        while ($paths !== []) {
            [$node, $via] = array_shift($paths);
            if ($node === $mine['source_column_id']) {
                $loop = $via;
                break;
            }
            if (isset($visited[$node])) {
                continue;
            }
            $visited[$node] = true;
            foreach ($out[$node] ?? [] as $rule) {
                $paths[] = [(int) $rule->target_column_id, [...$via, $rule]];
            }
        }
        if ($loop === null) {
            return null;
        }
        $submit = RuleConfig::onSubmit($mine['config']);
        $rows = $mine['split_mode'] === DgRule::SPLIT_ROW;
        $names = [];
        foreach ($loop as $rule) {
            $submit = $submit || RuleConfig::onSubmit($rule->config);
            $rows = $rows || $rule->split_mode === DgRule::SPLIT_ROW;
            $names[] = '「'.$rule->name.'」';
        }
        if (! $submit) {
            return null;
        }

        return ['rows' => $rows, 'message' => ($names === [] ? '这条规则生成的单据又会触发它自己' : '这条规则和'.implode('、', array_slice($names, 0, 5)).'会互相触发').'：只要条件一直满足，就会接着生成。'
            .($rows ? '其中有按明细行一行生成一张的，数量会成倍增加。' : '')
            .'系统最多连续执行 '.(int) config('docgen.submit_max_depth').' 层，同一张最初的单子最多生成 '.(int) config('docgen.submit_root_max_docs').' 张（手工批量或审批后生成的一批，合计最多 '.(int) config('docgen.submit_batch_root_max_docs').' 张），到了就停；请确认生成条件一定会停下来，启用前先试运行'];
    }

    /** @return array{attributes: array<string, mixed>, errors: list<string>, warnings: list<string>} */
    private function result(array $attributes, array $errors, array $warnings): array
    {
        return ['attributes' => $attributes, 'errors' => array_values(array_unique($errors)), 'warnings' => array_values(array_unique($warnings))];
    }
}
