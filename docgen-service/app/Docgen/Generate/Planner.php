<?php

namespace App\Docgen\Generate;

use App\Docgen\Merge\MergeBuilder;
use App\Docgen\Merge\MergeLinks;
use App\Docgen\Platform\CompanyClient;
use App\Docgen\Platform\FormAccess;
use App\Docgen\Platform\FormsClient;
use App\Docgen\Platform\PlatformUnavailable;
use App\Docgen\Rules\FieldCatalog;
use App\Docgen\Rules\FixedTargets;
use App\Docgen\Rules\RuleConfig;
use App\Docgen\Rules\RuleValidator;
use App\Models\DgJobItem;
use App\Models\DgLink;
use App\Models\DgRule;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Throwable;

/**
 * 算「这次能生成哪些单据」。预览和真正开始生成走的是同一段：开始生成时服务端重新算一遍，
 * 不用浏览器传回来的任何值（浏览器只说选了哪几张）。
 *
 * 一张单据的身份 = 规则 + 来源记录 + 那一行的内容摘要 + 内容相同的行里第几个（+ 作废过几次）。
 * 有没有生成过，看 dg_links 里这个身份有没有生效的关系。
 */
class Planner
{
    public const NEW = 'new';              // 可以生成

    public const DONE = 'done';            // 已经生成过

    public const RUNNING = 'running';      // 另一个任务正在生成

    public const UNCERTAIN = 'uncertain';  // 上一次中途中断，要先确认

    public const INVALID = 'invalid';      // 有问题，不能生成

    private const UNREADABLE = '读不到表单定义，请稍后再试';

    // planAuto 的结论
    public const GO = 'go';                // 有要生成的，items 里就是

    public const SKIP = 'skip';            // 不用生成（不算出错）

    public const FAIL = 'fail';            // 没法生成，要人看

    public const LATER = 'later';          // 暂时问不到平台，过一会儿再试

    public function __construct(
        private readonly CompanyClient $company,
        private readonly FormsClient $forms,
        private readonly RuleValidator $validator,
        private readonly ValueMapper $mapper,
        private readonly RecordChecks $checks,
        private readonly LookupResolver $lookup,
        private readonly SubformCopier $copier,
        private readonly MergeBuilder $merger,
        private readonly FixedTargets $fixed,
    ) {}

    /**
     * 手工生成：某个人勾了几条来源记录。
     *
     * @param  list<string>  $recordIds
     * @return array{ok: bool, status: int, message: string, records: list<array<string, mixed>>, items: list<array<string, mixed>>}
     */
    public function plan(DgRule $rule, array $recordIds, int $userId): array
    {
        try {
            return $this->company->strictly(fn (): array => $this->doPlan($rule, $recordIds, $userId));
        } catch (PlatformUnavailable|ConnectionException) {
            return $this->fail(503, PlatformUnavailable::MESSAGE.'，请稍后再试');
        }
    }

    private function doPlan(DgRule $rule, array $recordIds, int $userId): array
    {
        if ($rule->status !== DgRule::STATUS_ENABLED || ! RuleConfig::manualEnabled($rule->config)) {
            return $this->fail(409, '这条生成规则没有启用');
        }
        if (($shut = app(\App\Docgen\Platform\ShutSystems::class)->why((int) $rule->updated_by, [(int) $rule->source_system_id => '来源', (int) $rule->target_system_id => '目标'])) !== null) { // jdy2-close: manual
            return $this->fail(409, $shut['message']);
        }
        if (($frozen = \App\Release\CompanyFrozen::why((int) $rule->company_id)) !== null) { // jdy2-freeze: manual
            return $this->fail(409, $frozen);
        }
        $recordIds = array_values(array_unique(array_filter($recordIds, fn ($id) => is_string($id) && $this->forms->isRecordId($id))));
        if ($recordIds === []) {
            return $this->fail(422, '请先选择要生成的记录');
        }
        if (count($recordIds) > (int) config('docgen.max_source_records')) {
            return $this->fail(422, '一次最多选 '.(int) config('docgen.max_source_records').' 条记录');
        }

        $access = $this->company->effectiveAccess($userId, (int) $rule->source_system_id, (int) $rule->source_column_id);
        if (! $access->canRead) {
            return $this->fail(403, '你没有查看来源表单数据的权限');
        }
        // 规则要求了才查（审计 Z-163）：操作人对目标栏目要有新建权限。预览、开始生成都走这里（单张重试不重新算，沿用当时已经放行的那次生成）。
        if (RuleConfig::requireTargetCreate($rule->config)
            && ! $this->company->effectiveAccess($userId, (int) $rule->target_system_id, (int) $rule->target_column_id)->canCreate) {
            return $this->fail(403, '这条规则要求有目标表单的新建权限，你没有');
        }

        $ctx = $this->prepare($rule);
        if (isset($ctx['error'])) {
            return $this->fail($ctx['status'], $ctx['error']);
        }
        if ($ctx['merge'] !== null) {
            // 并单：勾的几条合成一张
            return $this->planGroup($rule, $ctx, $recordIds, $userId, $access);
        }

        $members = [$userId => true];
        $records = [];
        $items = [];
        foreach ($recordIds as $recordId) {
            $detail = $this->forms->detail($userId, (int) $rule->source_system_id, (int) $rule->source_definition_id, $recordId, $access);
            if ($detail === null) {
                $records[] = ['record_id' => $recordId, 'title' => '', 'status' => 'missing', 'note' => '这条记录不存在、已删除，或者你没有权限查看', 'orphans' => 0];

                continue;
            }
            try {
                [$record, $recordItems] = $this->planRecord($rule, $ctx, $recordId, $detail, $userId, $members);
            } catch (PlatformUnavailable) {
                return $this->fail(503, PlatformUnavailable::MESSAGE.'，请稍后再试');
            }
            $records[] = $record;
            $items = array_merge($items, $recordItems);
        }

        $this->markUnfinished($items);

        return ['ok' => true, 'status' => 200, 'message' => '', 'records' => $records, 'items' => $items];
    }

    /**
     * 自动生成：一张来源单据的审批流程结束了，按这条规则该不该生成、生成哪几张。
     *
     * 和手工生成算的是同一套（planRecord），不同的只有两处：
     *   - 没有「正在操作的人」：读来源单据不按某个人的数据范围（FormAccess::system），
     *     生成人只能是来源单据的创建人、规则指定的成员，或来源单据里某个成员字段选的人；
     *   - 一张来源单据要么该生成的都排上，要么一张都不排（有一张有问题就整个记成「没成」，改好以后重试）。
     *
     * @param  \DateTimeInterface|null  $at  「生成时的时间」按哪一刻算：提交触发的传提交的时间，不传就是现在
     * @return array{outcome: string, message: string, title: string, items: list<array<string, mixed>>, already: bool, changed: int}
     *                                                                                                                  changed：生成过单据、后来又改了内容或删掉的行有几行
     *                                                                                                                  already：不用生成是因为这张来源单据都已经生成过（自动化重试时接着去发通知）
     */
    public function planAuto(DgRule $rule, string $recordId, ?int $finisherUserId = null, ?\DateTimeInterface $at = null): array
    {
        try {
            return $this->company->strictly(fn (): array => $this->doPlanAuto($rule, $recordId, $finisherUserId, $at));
        } catch (PlatformUnavailable|ConnectionException) {
            return ['outcome' => self::LATER, 'message' => PlatformUnavailable::MESSAGE.'，稍后再试', 'title' => '', 'items' => [], 'already' => false, 'changed' => 0];
        }
    }

    private function doPlanAuto(DgRule $rule, string $recordId, ?int $finisherUserId, ?\DateTimeInterface $at): array
    {
        $out = static fn (string $outcome, string $message, string $title = '', array $items = [], bool $already = false, int $changed = 0): array => [
            'outcome' => $outcome, 'message' => $message, 'title' => $title, 'items' => $items, 'already' => $already, 'changed' => $changed,
        ];
        if ($rule->status !== DgRule::STATUS_ENABLED || ! RuleConfig::autoEnabled($rule->config)) {
            return $out(self::SKIP, '规则已经停用，或者关掉了自动生成，没有生成');
        }
        if (! $this->forms->isRecordId($recordId)) {
            return $out(self::FAIL, '来源单据的编号不对');
        }
        $ctx = $this->prepare($rule, $at);
        if (isset($ctx['error'])) {
            return $out($ctx['status'] === 503 ? self::LATER : self::FAIL, $ctx['error']);
        }
        try {
            $detail = $this->forms->detail(
                (int) $rule->updated_by, (int) $rule->source_system_id, (int) $rule->source_definition_id, $recordId, FormAccess::system(),
            );
        } catch (Throwable) {
            return $out(self::LATER, '表单服务暂时不可用');
        }
        if ($detail === null) {
            return $out(self::FAIL, '来源单据已经不存在（被删除了），没有生成');
        }

        $members = [];
        [$record, $items] = $this->planRecord($rule, $ctx, $recordId, $detail, null, $members, $finisherUserId);
        $title = (string) $record['title'];
        if (in_array($record['status'], ['unmet', 'empty'], true)) {
            return $out(self::SKIP, (string) $record['note'], $title);
        }
        if ($record['status'] !== 'ok') {
            return $out(self::FAIL, (string) $record['note'], $title);
        }

        $this->markUnfinished($items);
        $by = static fn (string $status): array => array_values(array_filter($items, static fn (array $i): bool => $i['status'] === $status));
        $invalid = $by(self::INVALID);
        if ($invalid !== []) {
            $first = (string) ($invalid[0]['problems'][0] ?? '有内容对不上');
            $where = $invalid[0]['row_no'] !== null ? '第 '.$invalid[0]['row_no'].' 行：' : '';
            $more = count($invalid) > 1 ? '（另外还有 '.(count($invalid) - 1).' 张也有问题）' : '';

            return $out(self::FAIL, $where.$first.$more.'，这张来源单据没有生成', $title);
        }
        if ($by(self::UNCERTAIN) !== []) {
            return $out(self::FAIL, '有一张单据上一次生成中途中断，是否已经建出来不确定；请到目标表单里确认后再重试', $title);
        }
        $new = $by(self::NEW);
        if ($new === []) {
            return $out(self::SKIP, $by(self::RUNNING) !== [] ? '已经有任务在生成这张来源单据' : '这张来源单据已经生成过', $title, [], $by(self::RUNNING) === []);
        }
        $maxItems = (int) ($rule->config['max_items'] ?? config('docgen.max_items_default'));
        if (count($new) > $maxItems) {
            return $out(self::FAIL, '要生成 '.count($new)." 张，超过了这条规则一次最多 {$maxItems} 张的上限，没有生成", $title);
        }

        return $out(self::GO, '', $title, $new, false, (int) $record['orphans']);
    }

    /**
     * 自动化发通知用：来源单的内容（系统身份读）和字段清单。只发通知的规则在这里判断条件。
     *
     * @return array{outcome: string, message: string, title: string, src?: FieldCatalog, detail?: array<string, mixed>}
     */
    public function forNotify(DgRule $rule, string $recordId): array
    {
        try {
            return $this->company->strictly(fn (): array => $this->doForNotify($rule, $recordId));
        } catch (PlatformUnavailable|ConnectionException) {
            return ['outcome' => self::LATER, 'message' => PlatformUnavailable::MESSAGE.'，稍后再试', 'title' => ''];
        }
    }

    private function doForNotify(DgRule $rule, string $recordId): array
    {
        $out = static fn (string $outcome, string $message, string $title = '', array $more = []): array => ['outcome' => $outcome, 'message' => $message, 'title' => $title] + $more;
        $stale = $this->refreshDefinitions($rule);
        if ($stale !== null) {
            return $out($stale === self::UNREADABLE ? self::LATER : self::FAIL, $stale);
        }
        $schema = $this->forms->fieldSchema((int) $rule->updated_by, (int) $rule->source_system_id, (int) $rule->source_definition_id);
        if ($schema === null) {
            return $out(self::LATER, self::UNREADABLE);
        }
        $src = new FieldCatalog($schema);
        try {
            $detail = $this->forms->detail((int) $rule->updated_by, (int) $rule->source_system_id, (int) $rule->source_definition_id, $recordId, FormAccess::system());
        } catch (Throwable) {
            return $out(self::LATER, '表单服务暂时不可用');
        }
        if ($detail === null) {
            return $out(self::FAIL, '来源单据已经不存在（被删除了），没有发通知');
        }
        $title = $src->recordTitle($detail['root_values']);
        if (! RuleConfig::generates($rule->config) && ! $this->checks->conditionsMet(RuleConfig::conditions($rule->config), $src, $detail['root_values'])) {
            return $out(self::SKIP, '不满足这条规则的条件，没有发通知', $title);
        }

        return $out(self::GO, '', $title, ['src' => $src, 'detail' => $detail]);
    }

    /**
     * 试运行：拿一张真实的单子看「会生成哪些、会不会通知」。只算不写；来源单按操作人自己的数据权限读，看不到的不能试。
     * 调用方要把它包在一个会回滚的事务里（表单重新发布过时，算之前会顺手更新规则里记的定义号）。
     *
     * @return array{outcome: string, message: string, title: string, items: list<array<string, mixed>>, src?: FieldCatalog, detail?: array<string, mixed>}|null  null = 这张单不存在或他看不到
     */
    public function dryRun(DgRule $rule, string $recordId, int $userId): ?array
    {
        $access = $this->company->effectiveAccess($userId, (int) $rule->source_system_id, (int) $rule->source_column_id);
        $detail = $this->forms->detail($userId, (int) $rule->source_system_id, (int) $rule->source_definition_id, $recordId, $access);
        if ($detail === null) {
            return null;
        }
        if (! RuleConfig::generates($rule->config)) {
            if (($detail['status'] ?? '') === 'draft') {
                return ['outcome' => self::FAIL, 'message' => '草稿还没有提交，不会触发', 'title' => '', 'items' => []];
            }

            return $this->forNotify($rule, $recordId) + ['items' => []];
        }
        // 草稿、停用的规则也能试：只在内存里当成启用
        $rule->status = DgRule::STATUS_ENABLED;
        $ctx = $this->prepare($rule);
        if (isset($ctx['error'])) {
            return ['outcome' => self::FAIL, 'message' => $ctx['error'], 'title' => '', 'items' => []];
        }
        $members = [];
        try {
            [$record, $items] = $this->planRecord($rule, $ctx, $recordId, $detail, null, $members);
        } catch (PlatformUnavailable) {
            return ['outcome' => self::FAIL, 'message' => PlatformUnavailable::MESSAGE.'，请稍后再试', 'title' => '', 'items' => []];
        }
        $this->markUnfinished($items);
        $out = ['title' => (string) $record['title'], 'items' => $items, 'src' => $ctx['src'], 'detail' => $detail];
        if ($record['status'] !== 'ok') {
            return ['outcome' => in_array($record['status'], ['unmet', 'empty'], true) ? self::SKIP : self::FAIL, 'message' => (string) $record['note']] + $out;
        }
        $count = array_count_values(array_column($items, 'status'));
        $max = (int) ($rule->config['max_items'] ?? config('docgen.max_items_default'));
        [$outcome, $message] = match (true) {
            ($count[self::INVALID] ?? 0) > 0 => [self::FAIL, '有 '.$count[self::INVALID].' 张的内容对不上，整张来源单都不会生成'],
            ($count[self::UNCERTAIN] ?? 0) > 0 => [self::FAIL, '有一张上一次生成中途中断，要先确认'],
            ($count[self::NEW] ?? 0) === 0 => [self::SKIP, '这张来源单据已经生成过，不会再生成'],
            $count[self::NEW] > $max => [self::FAIL, "要生成 {$count[self::NEW]} 张，超过了这条规则一次最多 {$max} 张的上限"],
            default => [self::GO, ''],
        };

        return ['outcome' => $outcome, 'message' => $message] + $out;
    }

    /**
     * 生成前的准备：表单重新发布过就先对一遍规则，再取来源、目标两张表单的字段。
     *
     * @return array{src: FieldCatalog, dst: FieldCatalog, by_row: bool, mappings: list<array<string, mixed>>, now: CarbonImmutable}|array{error: string, status: int}
     */
    private function prepare(DgRule $rule, ?\DateTimeInterface $at = null): array
    {
        $stale = $this->refreshDefinitions($rule);
        if ($stale !== null) {
            return ['error' => $stale, 'status' => $stale === self::UNREADABLE ? 503 : 409];
        }
        $srcSchema = $this->forms->fieldSchema((int) $rule->updated_by, (int) $rule->source_system_id, (int) $rule->source_definition_id);
        $dstSchema = $this->forms->fieldSchema((int) $rule->updated_by, (int) $rule->target_system_id, (int) $rule->target_definition_id);
        if ($srcSchema === null || $dstSchema === null) {
            return ['error' => self::UNREADABLE, 'status' => 503];
        }
        $src = new FieldCatalog($srcSchema);
        $byRow = $rule->split_mode === DgRule::SPLIT_ROW;
        if ($byRow && ! $src->isSubform((string) $rule->source_subform_id)) {
            return ['error' => '来源表单改过了，规则里选的子表已经不在，请管理员重新保存规则', 'status' => 409];
        }

        $dst = new FieldCatalog($dstSchema);
        $tables = $this->prepareLookups($rule, $src, $dst);
        if (isset($tables['error'])) {
            return $tables;
        }
        $merge = null;
        if ($rule->split_mode === DgRule::SPLIT_GROUP) {
            $merge = RuleConfig::merge($rule->config);
            // 目标子表、来源标识列要还在（别的列到算的时候再看）
            if ($merge === null || ! $dst->isSubform($merge['subform']) || ! $dst->isColumnOf($merge['subform'], $merge['key']) || $dst->pick($merge['key']) === null) {
                return ['error' => '目标表单改过了，规则里合并用的子表或来源标识列已经不在，请管理员重新保存规则', 'status' => 409];
            }
        }

        return [
            'src' => $src,
            'dst' => $dst,
            'by_row' => $byRow,
            'mappings' => is_array($rule->config['mappings'] ?? null) ? $rule->config['mappings'] : [],
            'subforms' => is_array($rule->config['subforms'] ?? null) ? $rule->config['subforms'] : [],
            'tables' => $tables,
            'covered' => array_merge(RuleValidator::lookupTargets($rule->config['lookups'] ?? null), RuleValidator::aggregateTargets($rule->config['merge'] ?? null)),
            'merge' => $merge,
            'fixed' => $this->fixedTargets($rule, $dst),
            'now' => $at !== null ? CarbonImmutable::instance($at)->setTimezone('Asia/Shanghai') : CarbonImmutable::now('Asia/Shanghai'),
            // 生成草稿（submit_mode = draft）：必填项可以空着，由收到草稿的人补齐后提交；并单不放宽
            'draft' => ($rule->config['submit_mode'] ?? 'submit') === 'draft' && $rule->split_mode !== DgRule::SPLIT_GROUP,
        ];
    }

    /**
     * 字段取值里固定的人、固定的部门：每次生成都现查一遍（一趟查一次）。有人离职了、部门没了，这一趟都不生成，原因写明。
     *
     * @return array{given: array<string, mixed>, problems: list<string>}
     */
    private function fixedTargets(DgRule $rule, FieldCatalog $dst): array
    {
        $out = ['given' => [], 'problems' => []];
        foreach (is_array($rule->config['mappings'] ?? null) ? $rule->config['mappings'] : [] as $m) {
            $target = $dst->get((string) ($m['target'] ?? ''));
            if ($target === null || ! FixedTargets::handles((string) ($m['source']['kind'] ?? ''))) {
                continue;
            }
            $found = $this->fixed->resolve($m['source'], $target, (int) $rule->updated_by);
            if ($found['problem'] !== null) {
                $out['problems'][] = $found['problem'];
            } else {
                $out['given'][$target['id']] = $found['value'];
            }
        }

        return $out;
    }

    /**
     * 并单：勾的几条来源记录合成一张目标单据，一条占目标子表的一行。
     *
     * 给人看的「每条记录的情况」里：读不到的、草稿、不满足生成条件的、已经并进过别的单据而规则又不许再并的，
     * 都不进这一张（各有各的说明）；剩下的合成一张。合出来的这一张的身份 = 规则 + 这几条记录（+ 作废过几次），
     * 所以同样的几条再点一次不会多出一张。
     *
     * @param  array<string, mixed>  $ctx  prepare() 的结果
     * @param  list<string>  $recordIds
     * @return array{ok: bool, status: int, message: string, records: list<array<string, mixed>>, items: list<array<string, mixed>>}
     */
    private function planGroup(DgRule $rule, array $ctx, array $recordIds, int $userId, FormAccess $access): array
    {
        /** @var FieldCatalog $src */
        $src = $ctx['src'];
        /** @var FieldCatalog $dst */
        $dst = $ctx['dst'];
        $merge = $ctx['merge'];
        $subform = $dst->get($merge['subform']);
        $keyField = $dst->get($merge['key']);
        $pick = $dst->pick($merge['key']);
        $seqField = $merge['seq'] !== null ? $dst->get($merge['seq']) : null;

        $standing = MergeLinks::standing((int) $rule->id, $recordIds);
        $records = [];
        $usable = [];
        foreach ($recordIds as $recordId) {
            $out = static fn (string $title, string $status, string $note): array => [
                'record_id' => $recordId, 'title' => $title, 'status' => $status, 'note' => $note, 'orphans' => 0,
            ];
            $detail = $this->forms->detail($userId, (int) $rule->source_system_id, (int) $rule->source_definition_id, $recordId, $access);
            if ($detail === null) {
                $records[] = $out('', 'missing', '这条记录不存在、已删除，或者你没有权限查看');

                continue;
            }
            if ((string) ($detail['status'] ?? '') === 'draft') {
                $records[] = $out('', 'draft', '草稿不能生成，请先提交');

                continue;
            }
            $rootValues = is_array($detail['root_values'] ?? null) ? $detail['root_values'] : [];
            $title = $src->recordTitle($rootValues);
            if (! $this->checks->conditionsMet(RuleConfig::conditions($rule->config), $src, $rootValues)) {
                $records[] = $out($title, 'unmet', '不满足这条规则的生成条件，不进这一张');

                continue;
            }
            $state = $standing[$recordId] ?? ['active' => 0, 'pending' => false];
            if ($state['pending']) {
                $records[] = $out($title, 'taken', '正在被合并进另一张单据，等那一次结束以后再看');

                continue;
            }
            if ($state['active'] > 0 && ! $merge['repeat']) {
                $records[] = $out($title, 'taken', '已经并进过单据（在这条记录的「关联单据」里能看到），这条规则不允许同一条记录进第二张');

                continue;
            }
            $cells = $this->merger->cells($merge, $src, $dst, $rootValues);
            $problems = $cells['problems'];
            if ($cells['missing'] !== []) {
                $problems[] = '子表的必填列「'.implode('」「', $cells['missing']).'」在这条记录里是空的';
            }
            $records[] = $out($title, 'ok', $state['active'] > 0 ? "已经进过 {$state['active']} 张单据，这次会再进一张" : '');
            $usable[] = ['id' => $recordId, 'title' => $title, 'root' => $rootValues, 'cells' => $cells['values'], 'problems' => $problems];
        }
        if ($usable === []) {
            return ['ok' => true, 'status' => 200, 'message' => '', 'records' => $records, 'items' => []];
        }

        // 行的先后：规则配了就按来源的那个字段排，没配按勾选的顺序
        if ($merge['order'] !== null && ($by = $src->get($merge['order']['field'])) !== null) {
            $sign = $merge['order']['dir'] === 'desc' ? -1 : 1;
            usort($usable, function (array $a, array $b) use ($by, $sign): int {
                $x = $this->mapper->read($a['root'], $by);
                $y = $this->mapper->read($b['root'], $by);
                $x = is_scalar($x) ? $x : '';
                $y = is_scalar($y) ? $y : '';

                return $sign * (is_numeric($x) && is_numeric($y) ? (float) $x <=> (float) $y : strcmp((string) $x, (string) $y));
            });
        }

        $rows = [];
        $preview = [];
        $problems = [];
        foreach ($usable as $i => $u) {
            $row = [$keyField['code'] => $this->merger->keyCell($pick, $src, $u['root'], $u['id'], (int) $rule->source_definition_id)];
            if ($seqField !== null) {
                $row[$seqField['code']] = $seqField['type'] === 'input_text' ? (string) ($i + 1) : $i + 1;
            }
            foreach ($u['cells'] as $code => $value) {
                if ($value !== null) {
                    $row[$code] = $value;
                }
            }
            $rows[] = $row;
            foreach ($u['problems'] as $problem) {
                $problems[] = ($u['title'] !== '' ? "「{$u['title']}」：" : '第 '.($i + 1).' 条：').$problem;
            }
            $texts = [];
            foreach ($merge['columns'] as $c) {
                $col = $dst->get((string) $c['target']);
                if ($col !== null && count($texts) < 8) {
                    $texts[] = ['label' => $col['label'], 'text' => $this->merger->text($u['cells'][$col['code']] ?? null)];
                }
            }
            $preview[] = ['record_id' => $u['id'], 'title' => $u['title'], 'cells' => $texts];
        }

        // 主表：规则里配的固定值、生成时的时间 + 汇总数
        $built = $this->mapper->map($ctx['mappings'], $src, $dst, [], null, $ctx['now'], $ctx['covered'], [], $ctx['draft'] ?? false);
        $problems = array_merge($problems, $built['problems']);
        $values = $built['values'];
        $late = [];     // 只读的汇总字段：建单时服务端不收只读字段的值，建成以后走回写的入口写
        $totals = [];
        foreach ($this->merger->totals($merge, $dst, $rows) as $t) {
            if ($t['problem'] !== null) {
                $problems[] = $t['problem'];

                continue;
            }
            $totals[] = ['label' => $t['label'], 'text' => $this->merger->text($t['value'])];
            $field = $dst->get($t['target']);
            if ($t['value'] === null) {
                if ($field['required'] && ! $t['locked']) {
                    $problems[] = "目标表单的必填字段「{$t['label']}」算不出来（子表里那一列都是空的）";
                }

                continue;
            }
            if ($t['locked']) {
                $late[$t['code']] = $t['value'];
            } else {
                $values[$t['code']] = $t['value'];
            }
        }

        $members = [$userId => true];
        [$actor, $actorProblem] = $this->resolveActor($rule, $src, [], [], $userId, $members);
        if ($actorProblem !== null) {
            $problems[] = $actorProblem;
        }
        $problems = array_values(array_unique($problems));

        $ids = array_column($usable, 'id');
        $key = MergeLinks::groupKey((int) $rule->id, $ids);
        $done = MergeLinks::doneRecord($key) !== null;
        $status = $done ? self::DONE : ($problems !== [] ? self::INVALID : self::NEW);
        $names = array_values(array_filter(array_column($usable, 'title'), static fn (string $t): bool => $t !== ''));
        $item = [
            'key' => $key,
            'record_id' => $ids[0],
            'record_title' => count($ids).' 条记录'.($names !== [] ? '：'.implode('、', array_slice($names, 0, 3)).(count($names) > 3 ? ' 等' : '') : ''),
            'row_no' => null,
            'row_hash' => '-',
            'row_occ' => 0,
            'status' => $status,
            'problems' => $status === self::INVALID ? $problems : [],
            'summary' => array_slice(array_merge([['label' => $subform['label'], 'text' => count($rows).' 行']], $built['summary']), 0, 4),
            'values' => $values,
            'subform_values' => [$subform['id'] => $rows],
            'actor_user_id' => $actor,
            'attempt' => 1,
            // 并单才有的：这一张里有哪几条来源、建成以后要补写的只读汇总数、给预览看的行和汇总数
            'merge' => [
                'sources' => array_map(static fn (array $u): array => ['record_id' => $u['id'], 'title' => $u['title']], $usable),
                'late_values' => $late,
                'subform' => $subform['label'],
                'rows' => $preview,
                'totals' => $totals,
                'repeat' => $merge['repeat'],
            ],
        ];
        $items = [$item];
        $this->markUnfinished($items);

        return ['ok' => true, 'status' => 200, 'message' => '', 'records' => $records, 'items' => $items];
    }

    /**
     * 按规则表匹配的准备：每张规则表现在的字段、已提交的记录、兜底值。一次生成只读一遍。
     * 规则表的字段每次都对着规则再查一遍（它可能在规则保存以后改过）；读的时候用配规则的管理员的身份。
     *
     * @return list<array{lookup: array<string, mixed>, name: string, catalog: FieldCatalog, records: list<array<string, mixed>>, fallbacks: array<string, mixed>}>|array{error: string, status: int}
     */
    private function prepareLookups(DgRule $rule, FieldCatalog $src, FieldCatalog $dst): array
    {
        $raw = is_array($rule->config['lookups'] ?? null) ? $rule->config['lookups'] : [];
        if ($raw === []) {
            return [];
        }
        $admin = (int) $rule->updated_by;
        [$lookups, $errors, $metas] = $this->validator->lookups(
            $raw, $src, $dst, (string) $rule->split_mode, $rule->source_subform_id !== null ? (string) $rule->source_subform_id : null, $admin,
        );
        if ($errors !== [] || count($lookups) !== count($raw)) {
            return ['error' => '「按规则表匹配」的设置现在对不上了（'.($errors[0] ?? '规则表有变化').'）；请管理员打开规则重新保存', 'status' => 409];
        }
        $max = (int) config('docgen.lookup_max_records');
        $out = [];
        foreach ($lookups as $i => $lookup) {
            try {
                $records = $this->forms->listRecords($admin, (int) $lookup['system_id'], (int) $metas[$i]['definition_id'], $max);
            } catch (Throwable) {
                return ['error' => self::UNREADABLE, 'status' => 503];
            }
            $fallbacks = [];
            foreach ($lookup['takes'] as $take) {
                $fallback = $take['fallback'] ?? null;
                if (isset($fallback['members'])) {
                    $people = [];
                    foreach ($fallback['members'] as $id) {
                        $member = $this->company->orgMember($admin, (int) $id);
                        if ($member !== null) {
                            // 和平台成员选择器存的样子一样：{id: 组织成员号, name: 姓名}
                            $people[] = ['id' => (string) $member['id'], 'name' => $member['name']];
                        }
                    }
                    $single = ($dst->get((string) $take['target'])['type'] ?? '') === 'member_picker';
                    $fallbacks[$take['target']] = $people === [] ? null : ($single ? $people[0] : $people);
                } elseif (isset($fallback['value'])) {
                    $fallbacks[$take['target']] = $fallback['value'];
                }
            }
            // records 是 null：这张表很大，等知道来源单据的值以后按条件去找（candidatesFor）
            $out[] = ['lookup' => $lookup, 'name' => $metas[$i]['name'], 'catalog' => $metas[$i]['catalog'], 'records' => $records, 'fallbacks' => $fallbacks, 'definition_id' => (int) $metas[$i]['definition_id']];
        }

        return $out;
    }

    /**
     * 规则表很大：这条来源记录的每一张候选单据，各按自己的条件到库里找。一次问完，找到的合在一起，
     * 每一张再由 LookupResolver 从里面挑（和小表是同一段代码）。合在一起太多，就分开问。
     *
     * @param  array<string, mixed>  $t  prepareLookups() 的一项
     * @param  list<list<array{code: string, id: string, given: list<string>, blank_any: bool}>|null>  $queries  按候选单据排；null = 字段对不上了，不用找
     * @return list<array{records: list<array<string, mixed>>, problem: string|null}>
     */
    private function candidatesFor(array $t, array $queries): array
    {
        $max = (int) config('docgen.lookup_max_records');
        $out = array_fill(0, count($queries), ['records' => [], 'problem' => null]);
        // 条件一样的只问一次；来源那边是空的、又不许「空着算任意」的，一条都不会对上，不用问
        $ask = [];
        foreach ($queries as $i => $q) {
            if ($q !== null && ! array_filter($q, static fn (array $c): bool => $c['given'] === [] && ! $c['blank_any'])) {
                $ask[sha1(serialize($q))]['q'] = $q;
                $ask[sha1(serialize($q))]['at'][] = $i;
            }
        }
        $run = function (array $group) use (&$run, &$out, $t, $max): void {
            $r = $this->forms->lookupCandidates((int) $t['lookup']['system_id'], $t['definition_id'], array_column($group, 'q'), $max);
            if ($r['state'] === 'too_many' && count($group) > 1) {
                foreach (array_chunk($group, (int) ceil(count($group) / 2)) as $half) {
                    $run($half);
                }

                return;
            }
            $problem = match ($r['state']) {
                'ok' => null,
                'too_many' => "「{$t['name']}」里符合这些条件的记录超过 {$max} 条，没法判断用哪一条；请管理员在规则里把条件设得更细",
                'too_big' => "「{$t['name']}」里的记录超过 ".(int) config('docgen.lookup_scan_max').' 条，不能用来匹配；请管理员清理后再试',
                default => "「{$t['name']}」里的记录超过 {$max} 条，不能用来匹配；请管理员清理后再试",
            };
            foreach ($group as $g) {
                foreach ($g['at'] as $i) {
                    $out[$i] = ['records' => $r['items'], 'problem' => $problem];
                }
            }
        };
        foreach (array_chunk(array_values($ask), 100) as $group) {
            $run($group);
        }

        return $out;
    }

    /**
     * 一条来源记录按规则能生成哪几张。手工和自动都走这里。
     *
     * @param  array<string, mixed>  $ctx  prepare() 的结果
     * @param  array<string, mixed>  $detail  来源记录的详情
     * @param  int|null  $userId  点「生成」的人；自动生成时没有，是 null
     * @param  array<int, bool>  $members  这一趟里查过的「是不是本企业成员」
     * @return array{0: array<string, mixed>, 1: list<array<string, mixed>>}  [给人看的这条记录的情况, 候选单据]
     */
    private function planRecord(DgRule $rule, array $ctx, string $recordId, array $detail, ?int $userId, array &$members, ?int $finisherUserId = null): array
    {
        /** @var FieldCatalog $src */
        $src = $ctx['src'];
        if ((string) ($detail['status'] ?? '') === 'draft') {
            return [['record_id' => $recordId, 'title' => '', 'status' => 'draft', 'note' => '草稿不能生成，请先提交', 'orphans' => 0], []];
        }
        $rootValues = is_array($detail['root_values'] ?? null) ? $detail['root_values'] : [];
        $title = $src->recordTitle($rootValues);

        // 生成条件：不满足就整条不生成（不算出错）
        if (! $this->checks->conditionsMet(RuleConfig::conditions($rule->config), $src, $rootValues)) {
            return [['record_id' => $recordId, 'title' => $title, 'status' => 'unmet', 'note' => '不满足这条规则的生成条件，不生成', 'orphans' => 0], []];
        }

        $subformValues = is_array($detail['subform_values'] ?? null) ? $detail['subform_values'] : [];

        // 候选：整条记录一张，或者子表里每个非空行一张
        $candidates = [];
        if ($ctx['by_row']) {
            $seen = [];
            $rows = $this->mapper->rowsOf($subformValues, $src, (string) $rule->source_subform_id);
            foreach ($rows as $index => $row) {
                if ($this->mapper->rowIsEmpty($row)) {
                    continue;
                }
                $hash = $this->mapper->rowHash($row);
                $occ = $seen[$hash] ?? 0;
                $seen[$hash] = $occ + 1;
                $candidates[] = ['row' => $row, 'row_no' => $index + 1, 'hash' => $hash, 'occ' => $occ];
            }
        } else {
            $candidates[] = ['row' => null, 'row_no' => null, 'hash' => '-', 'occ' => 0];
        }

        // 这条记录在这条规则下已有的关系
        $active = [];
        $voided = [];
        $links = DgLink::query()->where('rule_id', $rule->id)->where('src_record_id', $recordId)
            ->get(['id', 'src_row_hash', 'src_row_occ', 'status', 'dst_record_id']);
        foreach ($links as $link) {
            $identity = ($link->src_row_hash ?? '-').'|'.(int) $link->src_row_occ;
            if ($link->status === DgLink::STATUS_ACTIVE) {
                $active[$identity] = (string) $link->dst_record_id;
            } else {
                $voided[$identity] = ($voided[$identity] ?? 0) + 1;
            }
        }

        // 整条记录共用的问题：必须有值的字段空着、不知道以谁的名义生成
        $shared = [];
        $empty = $this->checks->emptyRequired(RuleConfig::required($rule->config), $src, $rootValues);
        if ($empty !== []) {
            $shared[] = '「'.implode('」「', $empty).'」没有填，按规则不生成';
        }
        [$actor, $actorProblem] = $this->resolveActor($rule, $src, $detail, $rootValues, $userId, $members);
        if ($actorProblem !== null) {
            $shared[] = $actorProblem;
        }
        $shared = array_merge($shared, $ctx['fixed']['problems']);

        // 整表带过去的子表：每一张生成的单据带的都是同一份，算一遍就够
        $copied = $candidates === [] || $ctx['subforms'] === []
            ? ['values' => [], 'problems' => []]
            : $this->copier->copy($ctx['subforms'], $src, $ctx['dst'], $subformValues, (int) config('docgen.subform_max_rows'));

        // 「实际办理人」：要问平台才认得出来，整条记录算一遍
        $given = $this->finishers($rule, $ctx, $rootValues, $finisherUserId) + $ctx['fixed']['given'];

        $items = [];
        $matched = [];
        $depts = [];   // 这条记录里问过的「组织成员号 => 主部门」，只在这一条记录里用（不跨企业留着）
        // 很大的规则表：先按这条记录的值把可能对得上的找回来
        $big = [];
        foreach ($ctx['tables'] as $k => $t) {
            if ($t['records'] === null) {
                $big[$k] = $this->candidatesFor($t, array_map(function (array $c) use ($t, $src, $rootValues, $subformValues): ?array {
                    $conditions = $this->lookup->conditions($t['lookup'], $t['catalog'], $src, $rootValues, $c['row'], $subformValues);

                    return $conditions === null ? null : array_map(static fn (array $x): array => [
                        'code' => (string) $x['field']['code'], 'id' => (string) $x['field']['id'], 'given' => $x['given'], 'blank_any' => $x['blank_any'],
                    ], $conditions);
                }, $candidates));
            }
        }
        foreach ($candidates as $n => $c) {
            $identity = $c['hash'].'|'.$c['occ'];
            $matched[$identity] = true;
            $linkKey = sha1($rule->id.'|'.$recordId.'|'.$c['hash'].'|'.$c['occ']).':g'.($voided[$identity] ?? 0);
            $built = $this->mapper->map($ctx['mappings'], $src, $ctx['dst'], $rootValues, $c['row'], $ctx['now'], $ctx['covered'], $given, $ctx['draft'] ?? false);
            $problems = array_merge($shared, $built['problems'], $copied['problems']);
            // 按规则表匹配取来的值（按行生成时每一行各自去对）
            foreach ($ctx['tables'] as $k => $t) {
                if (($big[$k][$n]['problem'] ?? null) !== null) {
                    $problems[] = $big[$k][$n]['problem'];

                    continue;
                }
                $found = $this->lookup->resolve(
                    $t['lookup'], $t['name'], $t['catalog'], $t['records'] ?? $big[$k][$n]['records'], $t['fallbacks'], $src, $ctx['dst'], $rootValues, $c['row'], $subformValues,
                );
                if ($found['skip'] ?? false) {
                    // 规则表里一条都对不上、规则又写了「对不上就不生成」：这一张不要
                    continue 2;
                }
                $built['values'] = array_merge($built['values'], $found['values']);
                $problems = array_merge($problems, $found['problems']);
                if ($found['summary'] !== null && count($built['summary']) < 5) {
                    $built['summary'][] = $found['summary'];
                }
            }
            // 「成员所在的部门」：别的字段都算完了，才知道那个成员字段里是谁
            [$deptValues, $deptProblems, $deptNotes] = $this->memberDepts($rule, $ctx, $built['values'], $depts);
            $built['values'] = array_merge($built['values'], $deptValues);
            $problems = array_merge($problems, $deptProblems);
            $problems = array_values(array_unique($problems));
            if ($built['values'] === [] && $copied['values'] === [] && $problems === []) {
                $problems[] = '按字段对应算出来没有任何内容';
            }
            $status = isset($active[$identity]) ? self::DONE : ($problems !== [] ? self::INVALID : self::NEW);
            $items[] = [
                'key' => $linkKey,
                'record_id' => $recordId,
                'record_title' => $title,
                'row_no' => $c['row_no'],
                'row_hash' => $c['hash'],
                'row_occ' => $c['occ'],
                'status' => $status,
                'problems' => $status === self::INVALID ? $problems : [],
                'summary' => $built['summary'],
                'values' => $built['values'],
                'subform_values' => $copied['values'],
                'actor_user_id' => $actor,
                'attempt' => 1,
            ] + ($deptNotes !== [] && $status === self::NEW ? ['notes' => $deptNotes] : []);
        }

        if ($candidates !== [] && $items === []) {
            return [['record_id' => $recordId, 'title' => $title, 'status' => 'unmet', 'note' => '规则表里没有对得上这张单据的规则，不生成', 'orphans' => 0], []];
        }

        return [[
            'record_id' => $recordId,
            'title' => $title,
            'status' => $candidates === [] ? 'empty' : 'ok',
            'note' => $candidates === [] ? '子表里没有可生成的行' : '',
            // 以前生成过、但那一行后来改了或删了的单据数（第一期按行内容认行，行改了就认不出来）
            'orphans' => count(array_diff_key($active, $matched)),
        ], $items];
    }

    /**
     * 「实际办理人」：来源单据的流程最后是谁办的。从规则指的那个成员字段（办理人名单）里认——
     *   - 名单里只有一个人：就是他（转交、兜底到别人手上的不另算，名单写的是谁就是谁）；
     *   - 不止一个人：拿审批服务回的「最后办理的平台用户」逐个对，对上的那个；对不上（或手工生成、没有这个信息）就是空。
     * 值照成员字段存的样子（{id: 组织成员号, name}）原样取，不自己造。
     *
     * @param  array<string, mixed>  $ctx
     * @param  array<string, mixed>  $rootValues
     * @return array<string, mixed>  [目标字段 id => 值]
     */
    private function finishers(DgRule $rule, array $ctx, array $rootValues, ?int $finisherUserId): array
    {
        $given = [];
        foreach ($ctx['mappings'] as $m) {
            if (($m['source']['kind'] ?? '') !== 'finisher') {
                continue;
            }
            $target = $ctx['dst']->get((string) ($m['target'] ?? ''));
            $among = $ctx['src']->get((string) ($m['source']['among'] ?? ''));
            if ($target === null || $among === null) {
                continue;
            }
            $raw = $this->mapper->read($rootValues, $among);
            $people = is_array($raw) && array_is_list($raw) ? array_values(array_filter($raw, 'is_array')) : (is_array($raw) && $raw !== [] ? [$raw] : []);
            $hit = null;
            if (count($people) === 1) {
                $hit = $people[0];
            } elseif ($finisherUserId !== null && $finisherUserId > 0) {
                foreach ($people as $person) {
                    $orgId = (int) ($person['id'] ?? 0);
                    if ($orgId > 0 && $this->company->memberUserId((int) $rule->updated_by, $orgId) === $finisherUserId) {
                        $hit = $person;
                        break;
                    }
                }
            }
            if ($hit !== null) {
                $given[$target['id']] = $target['type'] === 'member_multi' ? [$hit] : $hit;
            }
        }

        return $given;
    }

    /**
     * 「成员所在的部门」：目标单据里某个成员字段填的是谁，就取他的主部门。
     * 那个成员字段里没有人、不止一个人、或者问不到他的部门：这一项空着。必填的：直接提交算问题，不生成；
     * 生成草稿和别的必填项一样可以先空着，由收到草稿的人补，写一句哪一项没填、为什么。
     * 问的是本企业的组织表（以保存规则的管理员的身份），别的企业的成员号问不到。
     *
     * @param  array<string, mixed>  $ctx
     * @param  array<string, mixed>  $values  已经算好的目标主表值（按字段 code）
     * @param  array<int, array{id: string, name: string}|null>  $depts  这条记录里问过的
     * @return array{0: array<string, mixed>, 1: list<string>, 2: list<string>}  [按 code 的值, 问题, 草稿里要人补的说明]
     */
    private function memberDepts(DgRule $rule, array $ctx, array $values, array &$depts): array
    {
        $out = [];
        $problems = [];
        $notes = [];
        foreach ($ctx['mappings'] as $m) {
            if (($m['source']['kind'] ?? '') !== 'member_dept') {
                continue;
            }
            $target = $ctx['dst']->get((string) ($m['target'] ?? ''));
            $of = $ctx['dst']->get((string) ($m['source']['of'] ?? ''));
            if ($target === null || $of === null) {
                $problems[] = '目标表单改过了，「成员所在的部门」的设置已经对不上，请管理员重新保存规则';

                continue;
            }
            $raw = $values[$of['code']] ?? null;
            $people = is_array($raw) && array_is_list($raw) ? array_values(array_filter($raw, 'is_array')) : (is_array($raw) && $raw !== [] ? [$raw] : []);
            $orgId = count($people) === 1 ? (int) ($people[0]['id'] ?? 0) : 0;
            $dept = null;
            if ($orgId > 0) {
                if (! array_key_exists($orgId, $depts)) {
                    $member = $this->company->orgMember((int) $rule->updated_by, $orgId);
                    $depts[$orgId] = $member !== null && $member['dept_id'] > 0 && $member['dept_name'] !== ''
                        ? ['id' => (string) $member['dept_id'], 'name' => $member['dept_name']]
                        : null;
                }
                $dept = $depts[$orgId];
            }
            if ($dept !== null) {
                $out[$target['code']] = $target['type'] === 'department_multi' ? [$dept] : $dept;
            } elseif ($target['required'] && ($ctx['draft'] ?? false)) {
                $notes[] = "「{$target['label']}」没有自动填：".($people === [] ? "「{$of['label']}」还没有人" : (count($people) > 1 ? "「{$of['label']}」不止一个人" : "查不到「{$of['label']}」的人在哪个部门")).'，请补上再提交';
            } elseif ($target['required']) {
                $problems[] = "目标表单的必填字段「{$target['label']}」没有内容可填（不知道「{$of['label']}」里的人在哪个部门）";
            }
        }

        return [$out, $problems, $notes];
    }

    /**
     * 以谁的名义生成。返回 [平台用户号, 问题]；有问题时用户号是 0。
     * 不管哪种取法，最后都要核对这个人是本企业的成员（防止把单据建到别的企业的人名下）。
     *
     * @param  array<string, mixed>  $detail
     * @param  array<string, mixed>  $rootValues
     * @param  array<int, bool>  $members
     * @return array{0: int, 1: string|null}
     */
    private function resolveActor(DgRule $rule, FieldCatalog $src, array $detail, array $rootValues, ?int $userId, array &$members): array
    {
        $mode = (string) ($rule->config['actor']['mode'] ?? 'trigger');
        $gone = '已经不是本企业的成员，不能以他的名义生成';
        $actor = 0;
        if ($mode === 'source_creator') {
            $actor = (int) ($detail['created_by'] ?? 0);
            $problem = '来源记录的创建人'.$gone;
        } elseif ($mode === 'member') {
            $actor = (int) ($rule->config['actor']['user_id'] ?? 0);
            $problem = '规则指定的生成人已经不是本企业的成员';
        } elseif ($mode === 'field') {
            $field = $src->get((string) ($rule->config['actor']['field'] ?? ''));
            if ($field === null) {
                return [0, '规则里「以谁的名义生成」选的成员字段已经不在来源表单里，请管理员重新保存规则'];
            }
            $refs = $this->checks->memberRefs($this->mapper->read($rootValues, $field));
            if ($refs === []) {
                return [0, "「{$field['label']}」没有填，不知道以谁的名义生成"];
            }
            if (count($refs) > 1) {
                return [0, "「{$field['label']}」选了不止一个人，不知道以谁的名义生成"];
            }
            [$kind, $id] = $refs[0];
            // 成员字段里存的是组织成员号，要换成平台用户号；只有明写了 user_id 的才直接认
            $actor = $kind === 'platform' ? $id : (int) $this->company->memberUserId((int) $rule->updated_by, $id);
            $problem = "「{$field['label']}」选的人".$gone;
        } else {
            if ($userId === null) {
                return [0, '规则的「以谁的名义生成」是「点生成的人」，自动生成时没有这个人；请管理员改规则'];
            }
            $actor = $userId;
            $problem = '你'.$gone;
        }
        if ($actor <= 0) {
            return [0, $problem];
        }
        $members[$actor] ??= $this->company->isMember($actor);

        return $members[$actor] ? [$actor, null] : [0, $problem];
    }

    /**
     * 别的任务里还没做完的同一张单据：标成「正在生成」或「待确认」；顺带把以前试过几轮带上。
     *
     * @param  list<array<string, mixed>>  $items
     */
    public function markUnfinished(array &$items): void
    {
        $keys = array_values(array_unique(array_column($items, 'key')));
        if ($keys === []) {
            return;
        }
        $state = [];
        $attempts = [];
        DgJobItem::query()->whereIn('link_key', $keys)->orderBy('id')
            ->get(['link_key', 'status', 'attempt'])
            ->each(function (DgJobItem $item) use (&$state, &$attempts): void {
                $attempts[$item->link_key] = max($attempts[$item->link_key] ?? 1, (int) $item->attempt);
                if ($item->status === DgJobItem::STATUS_UNCERTAIN) {
                    $state[$item->link_key] = self::UNCERTAIN;
                } elseif (in_array($item->status, [DgJobItem::STATUS_PENDING, DgJobItem::STATUS_RUNNING], true)
                    && ($state[$item->link_key] ?? '') !== self::UNCERTAIN) {
                    $state[$item->link_key] = self::RUNNING;
                }
            });
        foreach ($items as &$item) {
            $item['attempt'] = $attempts[$item['key']] ?? 1;
            if ($item['status'] === self::NEW && isset($state[$item['key']])) {
                $item['status'] = $state[$item['key']];
            }
        }
        unset($item);
    }

    /**
     * 来源、目标表单重新发布过（定义号变了）就对着新定义把字段对应再查一遍：
     * 还对得上就悄悄跟上新的定义号，对不上返回一句给用户看的话。
     */
    private function refreshDefinitions(DgRule $rule): ?string
    {
        $admin = (int) $rule->updated_by;
        $srcDef = $this->company->publishedDefinitionId($admin, (int) $rule->source_system_id, (int) $rule->source_column_id);
        if (! RuleConfig::generates($rule->config)) {
            return $this->refreshSource($rule, $srcDef);
        }
        $dstDef = $this->company->publishedDefinitionId($admin, (int) $rule->target_system_id, (int) $rule->target_column_id);
        if ($srcDef === null || $dstDef === null) {
            // 问不到（配规则的人没了设计权限、栏目撤销发布或删了）：不带着旧定义硬跑
            return $this->whyUnpublished($rule);
        }
        if ($srcDef === (int) $rule->source_definition_id && $dstDef === (int) $rule->target_definition_id) {
            return null;
        }
        $srcSchema = $this->forms->fieldSchema($admin, (int) $rule->source_system_id, $srcDef);
        $dstSchema = $this->forms->fieldSchema($admin, (int) $rule->target_system_id, $dstDef);
        if ($srcSchema === null || $dstSchema === null) {
            return self::UNREADABLE;
        }
        $src = new FieldCatalog($srcSchema);
        $dst = new FieldCatalog($dstSchema);
        [, $errors] = $this->validator->mappings(
            $rule->config['mappings'] ?? null, $src, $dst,
            (string) $rule->split_mode, $rule->source_subform_id !== null ? (string) $rule->source_subform_id : null,
            array_merge(RuleValidator::lookupTargets($rule->config['lookups'] ?? null), RuleValidator::aggregateTargets($rule->config['merge'] ?? null)),
            ($rule->config['submit_mode'] ?? 'submit') === 'draft',
        );
        if ($rule->split_mode === DgRule::SPLIT_GROUP) {
            // 并单的子表、来源标识列、各列、汇总数、停止条件也要还对得上
            $errors = array_merge($errors, $this->validator->merge($rule->config['merge'] ?? null, [
                'source_system_id' => (int) $rule->source_system_id, 'source_column_id' => (int) $rule->source_column_id,
                'target_system_id' => (int) $rule->target_system_id, 'target_column_id' => (int) $rule->target_column_id,
            ], $src, $dst)[1]);
        }
        // 整表带过去的子表也要还对得上（按规则表匹配的那部分每次生成前都查，见 prepareLookups）
        $errors = array_merge($errors, $this->validator->subforms($rule->config['subforms'] ?? null, $src, $dst)[1]);
        // 生成条件、必须有值的字段、「以谁的名义」取的成员字段也要还在
        $errors = array_merge($errors, $this->validator->extras($rule->config ?? [], $src)['errors']);
        // 通知里引用的字段、当收件人的成员字段也一样
        $errors = array_merge($errors, $this->validator->notify($rule->config ?? [], $src, true, false)[1]);
        if ($rule->split_mode === DgRule::SPLIT_ROW && ! $src->isSubform((string) $rule->source_subform_id)) {
            $errors[] = '规则里选的子表已经不在来源表单里';
        }
        if ($errors !== []) {
            return '表单重新发布后，生成规则有地方对不上了（'.$errors[0].'）；请管理员打开规则重新保存';
        }
        // 只跟定义号，规则内容和版本不变
        $rule->forceFill(['source_definition_id' => $srcDef, 'target_definition_id' => $dstDef])->saveQuietly();

        return null;
    }

    /**
     * 按配规则的管理员的身份问不到表单的发布版本时，说清是人走了、没权限了，还是表单没发布，以及怎么接手。
     * 规则按最后保存它的人的身份读表单，所以换个在职的管理员点一次「保存」就接过来了。
     */
    private function whyUnpublished(DgRule $rule): string
    {
        $owner = (int) $rule->updated_by;
        $name = $this->company->memberName($owner) ?: (string) $rule->owner_name;
        $who = '配置这条规则的管理员'.($name !== '' ? "「{$name}」" : '');
        $take = '。请现在的管理员接手：打开这条规则点「保存」，再到执行记录里点「全部重试」';
        $status = $this->company->memberStatus($owner);
        if ($status !== 'active') {
            return $who.($status === 'frozen' ? '已经离职（账号被冻结）' : '已经离职，不在本企业了').'，规则读不到表单'.$take;
        }
        $sides = [[(int) $rule->source_system_id, (int) $rule->source_column_id, '来源表单']];
        if (RuleConfig::generates($rule->config)) {
            $sides[] = [(int) $rule->target_system_id, (int) $rule->target_column_id, '目标表单'];
        }
        foreach ($sides as [$system, $column, $what]) {
            if (! $this->company->canDesign($owner, $system, $column)) {
                return "{$who}已经没有{$what}的设计权限{$take}";
            }
        }

        return (count($sides) > 1 ? '来源表单或目标表单' : '来源表单').'现在没有发布（或者被删除了）；请发布表单，再到执行记录里重试';
    }

    /** 只发通知的规则：没有目标表单，只对来源表单 */
    private function refreshSource(DgRule $rule, ?int $srcDef): ?string
    {
        if ($srcDef === null) {
            return $this->whyUnpublished($rule);
        }
        if ($srcDef === (int) $rule->source_definition_id) {
            return null;
        }
        $schema = $this->forms->fieldSchema((int) $rule->updated_by, (int) $rule->source_system_id, $srcDef);
        if ($schema === null) {
            return self::UNREADABLE;
        }
        $src = new FieldCatalog($schema);
        $errors = array_merge($this->validator->extras(['conditions' => $rule->config['conditions'] ?? null], $src)['errors'], $this->validator->notify($rule->config ?? [], $src, false, false)[1]);
        if ($errors !== []) {
            return '表单重新发布后，规则有地方对不上了（'.$errors[0].'）；请管理员打开规则重新保存';
        }
        $rule->forceFill(['source_definition_id' => $srcDef])->saveQuietly();

        return null;
    }

    /** @return array{ok: bool, status: int, message: string, records: list<array<string, mixed>>, items: list<array<string, mixed>>} */
    private function fail(int $status, string $message): array
    {
        return ['ok' => false, 'status' => $status, 'message' => $message, 'records' => [], 'items' => []];
    }
}
