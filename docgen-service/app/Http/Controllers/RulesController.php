<?php

namespace App\Http\Controllers;

use App\Docgen\Auto\Automation;
use App\Docgen\Auto\GapLog;
use App\Docgen\Auto\PlanGate;
use App\Docgen\Platform\BuildGate;
use App\Docgen\Platform\CompanyClient;
use App\Docgen\Platform\FormsClient;
use App\Docgen\Platform\PlatformUnavailable;
use App\Docgen\Rules\FieldCatalog;
use App\Docgen\Rules\LockSync;
use App\Docgen\Rules\RuleConfig;
use App\Docgen\Rules\RuleQuota;
use App\Market\RulePortability;
use App\Docgen\Rules\RuleValidator;
use App\Models\DgFollow;
use App\Models\DgRule;
use App\Models\DgTrigger;
use App\Models\DgWriteback;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 生成规则。配规则只有企业管理员（super_admin / admin）能做，而且要有来源、目标两张表单的设计权限
 * （RuleValidator 用他的身份去问栏目的发布信息，没有设计权限问不到）。
 * 普通成员只能通过 available() 知道「这个栏目有哪些能点的生成按钮」。
 */
class RulesController extends Controller
{
    public function __construct(
        private readonly CompanyClient $company,
        private readonly FormsClient $forms,
        private readonly RuleValidator $validator,
        private readonly LockSync $locks,
        private readonly RuleQuota $quota,
        private readonly PlanGate $plan,
        private readonly BuildGate $gate,
    ) {}

    /** 某个栏目上能用的生成规则（列表页的「生成」按钮用）。只给名称和生成方式，不给配置。 */
    public function available(Request $request): JsonResponse
    {
        $systemId = (int) $request->query('system_id', 0);
        $columnId = (int) $request->query('column_id', 0);
        $userId = (int) $request->attributes->get('user_id');
        if ($systemId <= 0 || $columnId <= 0 || ! $this->company->effectiveAccess($userId, $systemId, $columnId)->canRead) {
            return response()->json(['items' => []]);
        }
        $names = [];
        $items = DgRule::query()
            ->where('source_system_id', $systemId)->where('source_column_id', $columnId)
            ->where('status', DgRule::STATUS_ENABLED)->orderBy('id')->get()
            ->filter(fn (DgRule $r): bool => (bool) ($r->config['manual']['enabled'] ?? true))
            ->map(function (DgRule $r) use ($userId, &$names): array {
                $names[$r->target_system_id] ??= $this->company->visibleColumns($userId, (int) $r->target_system_id);

                return [
                    'id' => (int) $r->id,
                    'name' => (string) $r->name,
                    'split_mode' => (string) $r->split_mode,
                    // 目标栏目的名称只在这个人本来就看得到那个栏目时给
                    'target_name' => $names[$r->target_system_id][(int) $r->target_column_id]['name'] ?? '',
                    'max_items' => (int) ($r->config['max_items'] ?? config('docgen.max_items_default')),
                ];
            })->values();

        return response()->json(['items' => $items]);
    }

    public function index(Request $request): JsonResponse
    {
        if ($deny = $this->denyUnlessAdmin($request)) {
            return $deny;
        }
        $query = DgRule::query()->orderByDesc('id');
        foreach (['source_system_id', 'source_column_id', 'target_system_id', 'target_column_id'] as $key) {
            if ((int) $request->query($key, 0) > 0) {
                $query->where($key, (int) $request->query($key));
            }
        }

        $rules = $query->limit(500)->get();
        // 「表单提交后」的规则只给有来源表单设计权限的人看
        $can = [];
        $rules = $rules->filter(function (DgRule $r) use ($request, &$can): bool {
            return ! RuleConfig::onSubmit($r->config)
                || ($can[$r->source_system_id.':'.$r->source_column_id] ??= $this->canDesign($request, $r));
        })->values();
        // 每条规则有几条「没成」的自动生成（列表上提醒管理员去看）：一次查出来
        $failed = DgTrigger::query()->whereIn('rule_id', $rules->pluck('id')->all())
            ->where('status', DgTrigger::STATUS_FAILED)
            ->selectRaw('rule_id, COUNT(*) AS n')->groupBy('rule_id')->pluck('n', 'rule_id')->all();
        // 没成的回写也一样
        $unwritten = DgWriteback::query()->whereIn('rule_id', $rules->pluck('id')->all())
            ->where('status', DgWriteback::STATUS_FAILED)
            ->selectRaw('rule_id, COUNT(*) AS n')->groupBy('rule_id')->pluck('n', 'rule_id')->all();

        // 没成的跟随更新（并单的规则才有）
        $unfollowed = DgFollow::query()->whereIn('rule_id', $rules->pluck('id')->all())
            ->where('status', DgFollow::STATUS_FAILED)
            ->selectRaw('rule_id, COUNT(*) AS n')->groupBy('rule_id')->pluck('n', 'rule_id')->all();

        return response()->json(['items' => $rules->map(
            fn (DgRule $r): array => $this->present($r, $request, (int) ($failed[$r->id] ?? 0), (int) ($unwritten[$r->id] ?? 0), (int) ($unfollowed[$r->id] ?? 0)),
        )->values()]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        if ($deny = $this->denyUnlessAdmin($request)) {
            return $deny;
        }
        $rule = DgRule::query()->find($id);

        return $rule === null ? $this->notFound() : ($this->denyUnlessDesigner($request, $rule) ?? response()->json(['rule' => $this->present($rule, $request)]));
    }

    /** 还能不能新建规则、已用几条、上限几条 */
    public function quota(Request $request): JsonResponse
    {
        return $this->denyUnlessAdmin($request) ?? response()->json($this->quota->state((int) $request->attributes->get('company_id')));
    }

    public function store(Request $request): JsonResponse
    {
        if ($deny = $this->denyUnlessAdmin($request)) {
            return $deny;
        }
        if ($off = $this->automationOff($request, $request->input('config')) ?? $this->gate->deny($request, BuildGate::ofRule($this->input($request)), '新建生成规则')) {
            return $off;
        }

        return $this->quota->create((int) $request->attributes->get('company_id'), fn (): JsonResponse => $this->whenReachable(fn (): JsonResponse => $this->storeRule($request)));
    }

    private function storeRule(Request $request): JsonResponse
    {
        $userId = (int) $request->attributes->get('user_id');
        $checked = $this->validator->validate($this->input($request), $userId);
        if ($checked['errors'] !== []) {
            return $this->invalid($checked);
        }
        $rule = DgRule::query()->create($checked['attributes'] + [
            'status' => DgRule::STATUS_DRAFT, 'version' => 1, 'created_by' => $userId, 'updated_by' => $userId,
        ]);

        return response()->json(['rule' => $this->present($rule, $request), 'warnings' => array_merge($checked['warnings'], $this->loops($rule))], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        return $this->whenReachable(fn (): JsonResponse => $this->updateRule($request, $id));
    }

    private function updateRule(Request $request, int $id): JsonResponse
    {
        if ($deny = $this->denyUnlessAdmin($request)) {
            return $deny;
        }
        $rule = DgRule::query()->find($id);
        if ($rule === null) {
            return $this->notFound();
        }
        if ($deny = $this->denyUnlessDesigner($request, $rule)
            ?? $this->gate->deny($request, array_merge(BuildGate::ofRule($rule), BuildGate::ofRule($this->input($request))), '修改这条生成规则')
            ?? $this->automationOff($request, $request->input('config'))) {
            return $deny;
        }
        // 两个人同时改：后保存的那个带着旧版本号，拒绝，免得悄悄盖掉别人的修改
        $base = (int) $request->input('version', 0);
        if ($base > 0 && $base !== (int) $rule->version) {
            return response()->json(['code' => 'DOCGEN_RULE_CHANGED', 'message' => '这条规则在你打开以后被保存过（也可能是你上一次保存其实已经成功了），请返回列表重新打开，核对后再改'], 409);
        }
        $userId = (int) $request->attributes->get('user_id');
        $checked = $this->validator->validate($this->input($request), $userId, $rule);
        if ($checked['errors'] !== []) {
            return $this->invalid($checked);
        }
        $changes = ['version' => (int) $rule->version + 1, 'updated_by' => $userId];
        if ($rule->status === DgRule::STATUS_ENABLED) {
            // 启用着的规则改掉了生成条件，可能让原来允许的回头路变成停不下来的圈
            if ($cycle = $this->cycle($rule, $checked['attributes']['config']) ?? $this->confirmChain($request, $rule, $checked['attributes'])) {
                return $cycle;
            }
            $changes['auto_since'] = $this->autoSince($rule, $checked['attributes']['config']);
            $changes['writeback_since'] = $this->writebackSince($rule, $checked['attributes']['config']);
        }
        $wasLocking = $this->locking($rule);
        $checked['attributes']['config'] = self::keepOrigin($rule, $checked['attributes']['config']);
        $rule->fill($checked['attributes'] + $changes)->save();
        $warnings = array_merge($checked['warnings'], $this->loops($rule));
        if ($rule->status === DgRule::STATUS_ENABLED) {
            $warnings = array_merge($warnings, $this->syncLocks($wasLocking || $this->locking($rule)));
        }

        return response()->json(['rule' => $this->present($rule, $request), 'warnings' => $warnings]);
    }

    public function enable(Request $request, int $id): JsonResponse
    {
        return $this->whenReachable(fn (): JsonResponse => $this->enableRule($request, $id));
    }

    private function enableRule(Request $request, int $id): JsonResponse
    {
        if ($deny = $this->denyUnlessAdmin($request)) {
            return $deny;
        }
        $rule = DgRule::query()->find($id);
        if ($rule === null) {
            return $this->notFound();
        }
        if ($deny = $this->denyUnlessDesigner($request, $rule) ?? $this->gate->deny($request, BuildGate::ofRule($rule), '启用这条生成规则') ?? $this->automationOff($request, $rule->config)) {
            return $deny;
        }
        $userId = (int) $request->attributes->get('user_id');
        // 启用前整个再查一遍：存成草稿以后表单可能又改了
        $checked = $this->validator->validate($rule->only([
            'name', 'source_system_id', 'source_column_id', 'target_system_id', 'target_column_id',
            'split_mode', 'source_subform_id', 'config',
        ]), $userId, $rule);
        if ($checked['errors'] !== []) {
            return $this->invalid($checked);
        }
        if ($cycle = $this->cycle($rule, $checked['attributes']['config']) ?? $this->confirmChain($request, $rule, $checked['attributes'])) {
            return $cycle;
        }
        $checked['attributes']['config'] = self::keepOrigin($rule, $checked['attributes']['config']);
        $rule->fill($checked['attributes'] + [
            'status' => DgRule::STATUS_ENABLED,
            'updated_by' => $userId,
            // 自动生成从现在起算：启用之前就结束的流程不补。已经启用着的再点一次启用，不重新起算
            'auto_since' => $rule->status === DgRule::STATUS_ENABLED
                ? $this->autoSince($rule, $checked['attributes']['config'])
                : (RuleConfig::autoEnabled($checked['attributes']['config']) ? now() : null),
            // 「流程通过 / 被拒绝时」的回写同样从现在起算
            'writeback_since' => $rule->status === DgRule::STATUS_ENABLED
                ? $this->writebackSince($rule, $checked['attributes']['config'])
                : (RuleConfig::flowWritebacks($checked['attributes']['config']) !== [] ? now() : null),
        ])->save();
        $warnings = array_merge($checked['warnings'], $this->loops($rule), $this->syncLocks($this->locking($rule)));

        return response()->json(['rule' => $this->present($rule, $request), 'warnings' => $warnings]);
    }

    public function disable(Request $request, int $id): JsonResponse
    {
        if ($deny = $this->denyUnlessAdmin($request)) {
            return $deny;
        }
        $rule = DgRule::query()->find($id);
        if ($rule === null) {
            return $this->notFound();
        }
        if ($deny = $this->denyUnlessDesigner($request, $rule) ?? $this->gate->deny($request, BuildGate::ofRule($rule), '停用这条生成规则')) {
            return $deny;
        }
        // 停用期间结束的流程不触发、不回写，重新启用以后也不补（auto_since、writeback_since 到时候重新起算）
        $rule->fill(['status' => DgRule::STATUS_DISABLED, 'auto_since' => null, 'writeback_since' => null, 'updated_by' => (int) $request->attributes->get('user_id')])->save();

        return response()->json(['rule' => $this->present($rule, $request), 'warnings' => $this->syncLocks($this->locking($rule))]);
    }

    /** 删规则不删已有的关系：上查下查照样看得到，只是不能再用这条规则生成 */
    public function destroy(Request $request, int $id): JsonResponse
    {
        if ($deny = $this->denyUnlessAdmin($request)) {
            return $deny;
        }
        $rule = DgRule::query()->find($id);
        if ($rule === null) {
            return $this->notFound();
        }
        if ($deny = $this->denyUnlessDesigner($request, $rule) ?? $this->gate->deny($request, BuildGate::ofRule($rule), '删除这条生成规则')) {
            return $deny;
        }
        $rule->fill(['status' => DgRule::STATUS_DISABLED, 'auto_since' => null, 'writeback_since' => null, 'updated_by' => (int) $request->attributes->get('user_id')])->save();
        $rule->delete();

        return response()->json(['ok' => true, 'warnings' => $this->syncLocks($this->locking($rule))]);
    }

    /** 保存、启用要问平台很多事：问不到就如实说「连不上」，不能说成没有权限、没有发布 */
    private function whenReachable(callable $do): JsonResponse
    {
        try {
            return $this->company->strictly($do);
        } catch (PlatformUnavailable) {
            return response()->json(['code' => 'DOCGEN_UNAVAILABLE', 'message' => PlatformUnavailable::MESSAGE.'，没有保存，请稍后再试'], 503);
        } catch (\ErrorException $e) {
            // 该填一段文字的地方传来了一串东西：是请求填得不对，不是系统坏了
            if (! str_starts_with($e->getMessage(), 'Array to string conversion')) {
                throw $e;
            }

            return response()->json(['code' => 'DOCGEN_RULE_INVALID', 'message' => '规则填得不对：有一项的格式不对，没有保存', 'errors' => ['规则填得不对：有一项的格式不对'], 'warnings' => []], 422);
        }
    }

    /** @return list<string>  会和别的启用规则互相触发时的提醒 */
    private function loops(DgRule $rule): array
    {
        $loop = $this->loop($rule, (string) $rule->split_mode, $rule->config ?? []);

        return $loop === null ? [] : [$loop['message']];
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array{message: string, rows: bool}|null
     */
    private function loop(DgRule $rule, string $splitMode, array $config): ?array
    {
        return $this->validator->loop([
            'name' => (string) $rule->name, 'source_column_id' => (int) $rule->source_column_id, 'target_column_id' => (int) $rule->target_column_id,
            'split_mode' => $splitMode, 'config' => $config,
        ], DgRule::query()->where('status', DgRule::STATUS_ENABLED)->where('id', '!=', $rule->id)->get(['id', 'name', 'source_column_id', 'target_column_id', 'split_mode', 'config']));
    }

    /**
     * 互相触发、其中又有按明细行一行一张的：数量会成倍滚，启用前要管理员再确认一次（confirm_chain）。
     * 启用着的规则本来就是这样的（上次启用时确认过），改别的地方不再问。
     *
     * @param  array<string, mixed>  $next  要存的样子
     */
    private function confirmChain(Request $request, DgRule $rule, array $next): ?JsonResponse
    {
        $loop = $this->loop($rule, (string) $next['split_mode'], $next['config']);
        if ($loop === null || ! $loop['rows'] || $request->boolean('confirm_chain')
            || ($rule->status === DgRule::STATUS_ENABLED && ($this->loop($rule, (string) $rule->split_mode, $rule->config ?? [])['rows'] ?? false))) {
            return null;
        }

        return response()->json(['code' => 'DOCGEN_CONFIRM_CHAIN', 'message' => $loop['message'].'。确认要这样启用吗？'], 422);
    }

    private function locking(DgRule $rule): bool
    {
        return (bool) ($rule->config['lock_target'] ?? false);
    }

    /**
     * 这条规则（按新的 config）和本企业别的启用规则会不会绕成停不下来的圈。会的话返回要回给浏览器的 422。
     *
     * @param  array<string, mixed>  $config
     */
    private function cycle(DgRule $rule, array $config): ?JsonResponse
    {
        $others = DgRule::query()->where('status', DgRule::STATUS_ENABLED)->where('id', '!=', $rule->id)
            ->get(['id', 'source_column_id', 'target_column_id', 'config']);
        if (! $this->validator->makesCycle((int) $rule->source_column_id, (int) $rule->target_column_id, $config, $others)) {
            return null;
        }

        return response()->json([
            'code' => 'DOCGEN_RULE_CYCLE',
            'message' => '这样几条规则会绕成一圈（甲生成乙、乙又生成甲），停不下来。如果是有意的回头路（比如检查不通过退回整改），请给这条规则加上生成条件，或者把它设成「流程被拒绝时」自动生成。「表单提交后」的规则加了条件后，最多也只连续执行 '.(int) config('docgen.submit_max_depth').' 层',
        ], 422);
    }

    /**
     * 启用着的规则保存以后，自动生成从什么时候起算：
     * 没开自动生成 → 空；刚打开、或者改了触发时机 → 现在（之前结束的流程不补）；别的改动 → 不变。
     *
     * @param  array<string, mixed>  $config  新的 config
     */
    private function autoSince(DgRule $rule, array $config): ?\DateTimeInterface
    {
        if (! RuleConfig::autoEnabled($config)) {
            return null;
        }
        $unchanged = $rule->auto_since !== null
            && RuleConfig::autoEnabled($rule->config)
            && RuleConfig::autoOn($rule->config) === RuleConfig::autoOn($config);

        return $unchanged ? $rule->auto_since : now();
    }

    /**
     * 启用着的规则保存以后，「流程通过 / 被拒绝时」的回写从什么时候起算：
     * 没有这类回写 → 空；刚加上、或者这类回写的清单变了（多了一条、换了时机）→ 现在（之前结束的流程不补）；别的改动 → 不变。
     * 「生成出来时」的回写不看这个时间：它是建单成功那一步直接登记的。
     *
     * @param  array<string, mixed>  $config  新的 config
     */
    private function writebackSince(DgRule $rule, array $config): ?\DateTimeInterface
    {
        $wanted = RuleConfig::flowWritebacks($config);
        if ($wanted === []) {
            return null;
        }

        return $rule->writeback_since !== null && RuleConfig::flowWritebacks($rule->config) === $wanted ? $rule->writeback_since : now();
    }

    /**
     * 规则启用、停用、删除、改过以后，把「哪些栏目只能由规则生成」同步给平台。
     * 没同步成功、这条规则又牵涉到锁的时候给一句提醒；worker 下一次起来会补（LockSync::reconcileIfDue）。
     *
     * @return list<string>
     */
    private function syncLocks(bool $relevant): array
    {
        if ($this->locks->push() || ! $relevant) {
            return [];
        }

        return ['「只能由规则生成」的设置暂时没有同步到平台，一两分钟内会自动重试；在这之前目标表单能不能手工新建还是原来的样子'];
    }

    /** 配规则时用：某个栏目当前发布的表单有哪些字段 */
    public function fields(Request $request): JsonResponse
    {
        if ($deny = $this->denyUnlessAdmin($request)) {
            return $deny;
        }
        $systemId = (int) $request->query('system_id', 0);
        $columnId = (int) $request->query('column_id', 0);
        $definitionId = $this->company->publishedDefinitionId((int) $request->attributes->get('user_id'), $systemId, $columnId);
        if ($definitionId === null) {
            return response()->json(['code' => 'DOCGEN_NOT_PUBLISHED', 'message' => '这张表单还没有发布，或者你没有它的设计权限'], 422);
        }
        $schema = $this->forms->fieldSchema((int) $request->attributes->get('user_id'), $systemId, $definitionId);
        if ($schema === null) {
            return response()->json(['code' => 'DOCGEN_UNAVAILABLE', 'message' => '读不到表单定义，请稍后再试'], 503);
        }

        return response()->json(['definition_id' => $definitionId] + (new FieldCatalog($schema))->toArray());
    }

    /** 配规则时用：这个系统里能当目标的栏目（表单、流程表单） */
    public function columns(Request $request): JsonResponse
    {
        if ($deny = $this->denyUnlessAdmin($request)) {
            return $deny;
        }
        $items = [];
        foreach ($this->company->visibleColumns((int) $request->attributes->get('user_id'), (int) $request->query('system_id', 0)) as $id => $col) {
            if (in_array($col['node_type'], ['form', 'flow_form'], true)) {
                $items[] = ['id' => $id, 'name' => $col['name'], 'node_type' => $col['node_type']];
            }
        }

        return response()->json(['items' => $items]);
    }

    /** @return array<string, mixed> */
    private function input(Request $request): array
    {
        // 只取认识的键；企业号、状态、版本、定义号都不从请求里拿
        return $request->only([
            'name', 'source_system_id', 'source_column_id', 'target_system_id', 'target_column_id',
            'split_mode', 'source_subform_id', 'config',
        ]);
    }

    /**
     * @param  int|null  $autoFailed  这条规则有几条「没成」的自动生成；不给就现查
     * @param  int|null  $writebackFailed  这条规则有几条「没成」的回写；不给就现查
     * @return array<string, mixed>
     */
    private function present(DgRule $rule, Request $request, ?int $autoFailed = null, ?int $writebackFailed = null, ?int $followFailed = null): array
    {
        $autoFailed ??= DgTrigger::query()->where('rule_id', $rule->id)->where('status', DgTrigger::STATUS_FAILED)->count();
        $writebackFailed ??= DgWriteback::query()->where('rule_id', $rule->id)->where('status', DgWriteback::STATUS_FAILED)->count();
        $followFailed ??= DgFollow::query()->where('rule_id', $rule->id)->where('status', DgFollow::STATUS_FAILED)->count();
        $userId = (int) $request->attributes->get('user_id');
        $src = $this->company->visibleColumns($userId, (int) $rule->source_system_id);
        $dst = $this->company->visibleColumns($userId, (int) $rule->target_system_id);
        // 加自动生成之前存的规则没有这几项：补成默认的样子，前端不用到处判断
        $config = ($rule->config ?? []) + ['auto' => ['enabled' => false, 'on' => RuleConfig::ON_APPROVED], 'conditions' => [], 'require' => [], 'writebacks' => []];
        $config['manual'] = ['enabled' => RuleConfig::manualEnabled($rule->config)];
        $config['generate'] = ['enabled' => RuleConfig::generates($rule->config)];
        $config['notify'] = RuleConfig::notify($rule->config);
        $config['actor'] = ($config['actor'] ?? []) + ['mode' => 'trigger', 'user_id' => 0, 'field' => null];

        return [
            'id' => (int) $rule->id,
            'name' => (string) $rule->name,
            'status' => (string) $rule->status,
            'version' => (int) $rule->version,
            'source_system_id' => (int) $rule->source_system_id,
            'source_column_id' => (int) $rule->source_column_id,
            'source_name' => $src[(int) $rule->source_column_id]['name'] ?? '',
            'target_system_id' => (int) $rule->target_system_id,
            'target_column_id' => (int) $rule->target_column_id,
            'target_name' => $dst[(int) $rule->target_column_id]['name'] ?? '',
            'split_mode' => (string) $rule->split_mode,
            'source_subform_id' => $rule->source_subform_id,
            'config' => $config,
            'auto_since' => $rule->auto_since?->format('Y-m-d H:i:s'),
            'auto_failed' => $autoFailed,
            'trigger_kind' => RuleConfig::onSubmit($rule->config) ? 'submitted' : (RuleConfig::autoEnabled($rule->config) ? 'flow' : 'manual'),
            'notices' => RuleConfig::onSubmit($rule->config) ? AutomationController::NOTICES : [],
            // 「提交后」的规则显示启用、其实没在执行时（关着、暂停、关过一段时间），这里写明；null = 正常
            'auto_notice' => RuleConfig::onSubmit($rule->config) && $rule->status === DgRule::STATUS_ENABLED ? $this->autoNotice($rule, $request) : null,
            'writeback_since' => $rule->writeback_since?->format('Y-m-d H:i:s'),
            'writeback_failed' => $writebackFailed,
            // 并单的规则：开没开「跟随来源」、有几条没成的跟随更新
            'follow_enabled' => (bool) (RuleConfig::merge($rule->config)['follow']['enabled'] ?? false),
            'follow_failed' => $followFailed,
            'updated_at' => $rule->updated_at?->format('Y-m-d H:i:s'),
        ];
    }

    private function autoNotice(DgRule $rule, Request $request): ?string
    {
        if ($this->plan->paused((int) $rule->company_id, $rule)) {
            return '套餐已到期，暂不执行';
        }
        // 一次请求里（规则列表）只查一遍
        if (! $request->attributes->has('auto_state')) {
            $request->attributes->set('auto_state', GapLog::state((int) $rule->company_id));
        }
        $state = $request->attributes->get('auto_state');
        if ($state['message'] !== '') {
            return $state['message'];
        }
        $gap = $state['gap'];

        return $gap !== null && $rule->auto_since !== null && ($gap['to'] === null || $rule->auto_since->format('Y-m-d H:i') < $gap['to']) ? $gap['message'] : null;
    }

    /** 商店应用自带的规则改过以后还是它自带的：记号不能丢，卸载、重装、算条数都靠它 */
    private static function keepOrigin(DgRule $rule, array $config): array
    {
        $marker = $rule->config[RulePortability::MARKER] ?? null;

        return is_array($marker) ? $config + [RulePortability::MARKER => $marker] : $config;
    }

    private function canDesign(Request $request, DgRule $rule): bool
    {
        return $this->company->canDesign((int) $request->attributes->get('user_id'), (int) $rule->source_system_id, (int) $rule->source_column_id);
    }

    /** 「表单提交后」的规则：看、改、启停、删都要有来源表单的设计权限（别的规则照旧） */
    private function denyUnlessDesigner(Request $request, DgRule $rule): ?JsonResponse
    {
        return ! RuleConfig::onSubmit($rule->config) || $this->canDesign($request, $rule) ? null : AutomationController::noDesign();
    }

    private function automationOff(Request $request, mixed $config): ?JsonResponse
    {
        $config = is_array($config) ? $config : [];
        $wants = RuleConfig::onSubmit($config) || RuleConfig::notify($config)['enabled'] || ! RuleConfig::generates($config);

        return ! $wants || Automation::enabledFor((int) $request->attributes->get('company_id')) ? null : AutomationController::off();
    }

    private function denyUnlessAdmin(Request $request): ?JsonResponse
    {
        return $request->attributes->get('is_admin') === true
            ? null
            : response()->json(['code' => 'DOCGEN_ADMIN_ONLY', 'message' => '只有企业管理员可以配置生成规则'], 403);
    }

    private function notFound(): JsonResponse
    {
        return response()->json(['code' => 'DOCGEN_RULE_NOT_FOUND', 'message' => '规则不存在'], 404);
    }

    /** @param  array{errors: list<string>, warnings: list<string>}  $checked */
    private function invalid(array $checked): JsonResponse
    {
        return response()->json([
            'code' => 'DOCGEN_RULE_INVALID',
            'message' => $checked['errors'][0],
            'errors' => $checked['errors'],
            'warnings' => $checked['warnings'],
        ], 422);
    }
}
