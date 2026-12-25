<?php

namespace App\Market\Http;

use App\Docgen\Rules\LockSync;
use App\Docgen\Rules\RuleConfig;
use App\Docgen\Rules\RuleValidator;
use App\Http\Controllers\RulesController;
use App\Market\MarketReply;
use App\Market\RulePortability;
use App\Models\DgFollow;
use App\Models\DgJob;
use App\Models\DgLink;
use App\Docgen\Rules\RuleQuota;
use App\Models\DgRule;
use App\Models\DgTrigger;
use App\Models\DgWriteback;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * installer 用的规则导出 / 导入 / 启用 / 停用 / 还原 / 删除，以及网关用的「rule → 系统」解析（jdy2-market: MG）。
 * 企业号只来自 RequireMarketToken 设进 CompanyContext 的可信头；DgRule 的全局作用域保证只碰这家企业的规则，
 * 别的企业的规则号在这里一律当「没有」（列进 missing，不报错，也不透露存在与否）。
 */
class MarketRulesController
{
    private const MAX_IDS = 200;

    public function __construct(
        private readonly LockSync $locks,
        private readonly RuleValidator $validator,
    ) {}

    /** GET rules?ids=1,2 或 ?system_id=4（来源或目标在这个系统里的全部规则） */
    public function export(Request $request): JsonResponse
    {
        $ids = $this->ids($request->query('ids'));
        $systemId = (int) $request->query('system_id', 0);
        if ($ids === [] && $systemId <= 0) {
            return $this->invalid(['ids' => ['ids 或 system_id 至少给一个']]);
        }
        $query = DgRule::query()->orderBy('id');
        if ($ids !== []) {
            $query->whereIn('id', $ids);
        }
        if ($systemId > 0) {
            $query->where(fn ($q) => $q->where('source_system_id', $systemId)->orWhere('target_system_id', $systemId));
        }
        // 只发通知的规则没有目标表单，应用包装不下：不导出（按号点名要的会列进 missing）
        $query->where('target_system_id', '>', 0);
        $rules = $query->limit(500)->get();
        $found = $rules->pluck('id')->map(fn ($id) => (int) $id)->all();
        if ($request->boolean('raw')) {
            // 原始模式（kit DocgenPort::listRules）：真实 system/column/definition 号、config 原样（成员号不换占位），可移植化由 kit 做
            return MarketReply::ok([
                'rules' => $rules->map(fn (DgRule $r): array => RulePortability::raw($r))->values()->all(),
                'missing' => array_values(array_diff($ids, $found)),
            ]);
        }
        $port = new RulePortability;
        $out = $rules->map(fn (DgRule $r): array => $port->export($r))->values()->all();

        return MarketReply::ok([
            'rules' => $out,
            'placeholders' => $port->placeholders(),
            'missing' => array_values(array_diff($ids, $found)),
        ]);
    }

    /** GET rules/quota：商店自检用，数字和拦截都出自 RuleQuota */
    public function quota(Request $request, RuleQuota $quota): JsonResponse
    {
        return MarketReply::ok($quota->state((int) $request->attributes->get('company_id')));
    }

    /**
     * POST rules/import {rules:[{key, name, source_*, target_*, split_mode, source_subform_id, config}], bindings:{role:x: 用户号}, idempotency_key}
     * → {map:{key: 新规则号}}。导入的规则一律是草稿（停用），要用 rules/enable 校验后启用。
     * 带 idempotency_key 时同一个键重复导入回同一个 map（记号存在规则 config._market 里，同一把企业锁里查）。
     */
    public function import(Request $request): JsonResponse
    {
        $items = $request->input('rules');
        $bindings = $request->input('bindings', []);
        $idem = trim((string) $request->input('idempotency_key', ''));
        $raw = $request->boolean('raw');
        if (! is_array($items) || $items === [] || count($items) > self::MAX_IDS || ! array_is_list($items)) {
            return $this->invalid(['rules' => ['rules 必须是 1～'.self::MAX_IDS.' 条的数组']]);
        }
        if (! is_array($bindings)) {
            return $this->invalid(['bindings' => ['bindings 必须是对象']]);
        }
        if (strlen($idem) > 128) {
            return $this->invalid(['idempotency_key' => ['不超过 128 个字符']]);
        }

        $prepared = [];
        $errors = [];
        $missing = [];
        foreach ($items as $i => $item) {
            $key = is_array($item) ? trim((string) ($item['key'] ?? '')) : '';
            if ($key === '' || strlen($key) > 128) {
                $errors["rules.$i.key"] = ['key 必填，不超过 128 个字符'];

                continue;
            }
            if (isset($prepared[$key])) {
                $errors["rules.$i.key"] = ['key 重复'];

                continue;
            }
            $p = RulePortability::prepareImport($item, $bindings, $raw);
            if ($p['errors'] !== []) {
                $errors["rules.$i"] = $p['errors'];
            }
            $missing = array_merge($missing, $p['missing']);
            $prepared[$key] = $p['attributes'];
        }
        if ($missing !== []) {
            $errors['bindings'] = ['缺少成员占位的绑定：'.implode('、', array_values(array_unique($missing)))];
        }
        if ($errors !== []) {
            return $this->invalid($errors, ['missing_bindings' => array_values(array_unique($missing))]);
        }

        $done = $this->persist($request, $prepared, $idem);
        if ($done instanceof JsonResponse) {
            return $done;
        }

        return MarketReply::ok($done, $done['duplicate'] ? 200 : 201);
    }

    /**
     * POST rules/create {rule:{name, 来源和目标的六个真实号, split_mode, source_subform_id, config}, idempotency_key?}
     * → 201 {id}。kit DocgenPort::createRule 用：收 kit 已经映射成目标企业真实号的原始规则（actor.user_id 是真实成员号），
     * 不要 bindings。和 import 一样建成草稿（停用），装好后 kit 调 setEnabled(id, true) 走 rules/set-enabled。
     */
    public function create(Request $request): JsonResponse
    {
        $rule = $request->input('rule');
        $idem = trim((string) $request->input('idempotency_key', ''));
        if (! is_array($rule) || array_is_list($rule)) {
            return $this->invalid(['rule' => ['rule 必须是对象']]);
        }
        if (strlen($idem) > 128) {
            return $this->invalid(['idempotency_key' => ['不超过 128 个字符']]);
        }
        $p = RulePortability::prepareImport($rule, [], true);
        if ($p['errors'] !== []) {
            return $this->invalid(['rule' => $p['errors']]);
        }
        $done = $this->persist($request, ['rule' => $p['attributes']], $idem);
        if ($done instanceof JsonResponse) {
            return $done;
        }

        return MarketReply::ok(['id' => (int) $done['map']['rule'], 'duplicate' => $done['duplicate']], $done['duplicate'] ? 200 : 201);
    }

    /**
     * 写库（import / create 共用）：同一家企业排队、幂等、条数上限，建成草稿。
     *
     * @param  array<string, array<string, mixed>>  $prepared  包内键 => 规则属性
     * @return JsonResponse|array{map: array<string, int>, duplicate: bool}
     */
    private function persist(Request $request, array $prepared, string $idem): JsonResponse|array
    {
        $companyId = (int) $request->attributes->get('company_id');
        $userId = (int) $request->attributes->get('user_id');
        $idemHash = $idem === '' ? '' : hash('sha256', $idem);

        // 同一家企业的导入排队做：两次重试同时进来时，第二次要看得到第一次写下的记号
        $lock = Cache::lock('docgen:market:import:'.$companyId, 30);
        try {
            $lock->block(10);
        } catch (Throwable) {
            return MarketReply::fail('INSTALL_IN_PROGRESS', '这家企业的规则正在导入，请稍后再试', 409, ['task_id' => null]);
        }
        try {
            if ($idemHash !== '') {
                $map = $this->importedWith($companyId, $idemHash);
                if ($map !== []) {
                    return ['map' => $map, 'duplicate' => true];
                }
            }
            $limit = (int) config('docgen.max_rules_per_company');
            $used = DgRule::query()->count();
            if ($used + count($prepared) > $limit) {
                return MarketReply::fail('STATE_CONFLICT', '规则数量会超过上限', 409, ['state' => 'rule_limit', 'allowed' => [], 'limit' => $limit, 'used' => $used]);
            }
            if ($deny = app(RuleQuota::class)->denyPlanLimit($companyId, count($prepared))) {
                return $deny;   // 套餐条数放不下：402
            }
            $map = DB::transaction(function () use ($prepared, $idemHash, $userId): array {
                $map = [];
                foreach ($prepared as $key => $attrs) {
                    $attrs['config'][RulePortability::MARKER] = ['pkg_key' => (string) $key, 'idem' => $idemHash, 'imported_at' => now()->toDateTimeString()];
                    $rule = DgRule::query()->create($attrs + [
                        'status' => DgRule::STATUS_DRAFT, 'version' => 1, 'created_by' => $userId, 'updated_by' => $userId,
                    ]);
                    $map[(string) $key] = (int) $rule->id;
                }

                return $map;
            });
            if ($idemHash !== '') {
                Cache::forever($this->idemKey($companyId, $idemHash), $map);
            }
        } finally {
            $lock->release();
        }
        Log::info('docgen.market.import', ['company_id' => $companyId, 'count' => count($map), 'service' => $request->attributes->get('service_name')]);

        return ['map' => $map, 'duplicate' => false];
    }

    /**
     * POST rules/set-enabled {id, enabled}（kit DocgenPort::setEnabled）。这是「管理员意义上的」启用 / 停用，
     * 和 suspend / resume（授权到期的精确还原）分开：
     *  - true：走 RulesController::enable（整套校验，要 X-User-Id）；
     *  - false：走 RulesController::disable（和管理员点停用一样），并清掉市场停用记号——明确停用以后，到期还原不会再把它打开。
     * 返回 {id, status}；校验不过回 422（code 照 docgen 的 DOCGEN_RULE_INVALID / DOCGEN_RULE_CYCLE），不存在 404。
     */
    public function setEnabled(Request $request, RulesController $rules): JsonResponse
    {
        $id = (int) $request->input('id', 0);
        $enabled = $request->input('enabled');
        if ($id <= 0 || ! is_bool($enabled)) {
            return $this->invalid(['id' => ['id 必填'], 'enabled' => ['必须是 true / false']]);
        }
        $userId = (int) $request->attributes->get('user_id');
        if ($enabled && $userId <= 0) {
            return $this->invalid(['X-User-Id' => ['启用要校验表单权限，必须带操作人']]);
        }
        $rule = DgRule::query()->find($id);
        if ($rule === null) {
            return $this->notFound();
        }
        $marker = $rule->config[RulePortability::MARKER] ?? null;
        $sub = Request::create('/', 'POST');
        $sub->attributes->add(['company_id' => $request->attributes->get('company_id'), 'user_id' => $userId, 'is_admin' => true, 'level' => 'super_admin']);
        $resp = $enabled ? $rules->enable($sub, $id) : $rules->disable($sub, $id);
        $body = $resp->getData(true);
        if ($resp->getStatusCode() !== 200) {
            return MarketReply::fail((string) ($body['code'] ?? 'HTTP_'.$resp->getStatusCode()), (string) ($body['message'] ?? ''), $resp->getStatusCode(), ['errors' => $body['errors'] ?? []]);
        }
        $rule = DgRule::query()->find($id);
        $config = is_array($rule->config) ? $rule->config : [];
        unset($config[RulePortability::SUSPEND_MARKER]);
        if (is_array($marker) && ! isset($config[RulePortability::MARKER])) {
            $config[RulePortability::MARKER] = $marker;   // RuleValidator 重建 config 时会丢掉市场记号，补回去
        }
        $rule->config = $config;
        $rule->save();

        return MarketReply::ok(['id' => $id, 'status' => (string) $rule->status, 'warnings' => $body['warnings'] ?? []]);
    }

    /**
     * POST rules/enable {ids:[...]}：导入以后的「启用」。走浏览器接口同一段代码（RulesController::enable：
     * 整套 RuleValidator、成环检查、自动生成 / 回写起算、锁同步），以 X-User-Id 的身份查表单——所以必须带真实操作人
     * （装应用的管理员），他要有来源、目标表单的设计权限。逐条返回成败，不因一条失败回滚别的。
     */
    public function enable(Request $request, RulesController $rules): JsonResponse
    {
        $ids = $this->ids($request->input('ids'));
        if ($ids === []) {
            return $this->invalid(['ids' => ['ids 必填']]);
        }
        $userId = (int) $request->attributes->get('user_id');
        if ($userId <= 0) {
            return $this->invalid(['X-User-Id' => ['启用要校验表单权限，必须带操作人']]);
        }
        $sub = Request::create('/', 'POST');
        $sub->attributes->add(['company_id' => $request->attributes->get('company_id'), 'user_id' => $userId, 'is_admin' => true, 'level' => 'super_admin']);
        $enabled = [];
        $failed = [];
        foreach ($ids as $id) {
            $marker = DgRule::query()->find($id)?->config[RulePortability::MARKER] ?? null;
            $resp = $rules->enable($sub, $id);
            $body = $resp->getData(true);
            if ($resp->getStatusCode() === 200) {
                // RuleValidator 会按认得的键重建 config，市场导入记号（包内键、幂等键）要补回去：
                // 以后重试导入、卸载时认「这条是市场装的」都靠它
                $rule = DgRule::query()->find($id);
                if (is_array($marker) && $rule !== null && ! isset($rule->config[RulePortability::MARKER])) {
                    $rule->config = ($rule->config ?? []) + [RulePortability::MARKER => $marker];
                    $rule->save();
                }
                $enabled[] = ['id' => $id, 'warnings' => $body['warnings'] ?? []];
            } else {
                $failed[] = ['id' => $id, 'code' => (string) ($body['code'] ?? 'HTTP_'.$resp->getStatusCode()), 'message' => (string) ($body['message'] ?? ''), 'errors' => $body['errors'] ?? []];
            }
        }

        return MarketReply::ok(['enabled' => $enabled, 'failed' => $failed]);
    }

    /**
     * POST rules/suspend {ids:[...]} → {suspended:[{id, prev_state}], missing:[...]}
     * 启用着的停掉（同时清掉自动生成 / 回写的起算时刻：停用期间结束的流程不补，和管理员手工停用一样），
     * 并在 config._market_suspend 记下「是市场停的、原来是 enabled」；草稿 / 已停用的原样不动，prev_state 照实回。
     * 重复停用：已经是市场停的，回第一次记下的 prev_state（installer 丢了上次的回包也不会把 enabled 记成 disabled）。
     */
    public function suspend(Request $request): JsonResponse
    {
        $ids = $this->ids($request->input('ids'));
        if ($ids === []) {
            return $this->invalid(['ids' => ['ids 必填']]);
        }
        $out = [];
        $changed = false;
        $rules = DgRule::query()->whereIn('id', $ids)->get()->keyBy('id');
        foreach ($ids as $id) {
            $rule = $rules->get($id);
            if ($rule === null) {
                continue;
            }
            $config = is_array($rule->config) ? $rule->config : [];
            $marker = $config[RulePortability::SUSPEND_MARKER] ?? null;
            if ($rule->status === DgRule::STATUS_DISABLED && is_array($marker)) {
                $out[] = ['id' => $id, 'prev_state' => (string) ($marker['prev_state'] ?? DgRule::STATUS_ENABLED)];

                continue;
            }
            $prev = (string) $rule->status;
            if ($prev === DgRule::STATUS_ENABLED) {
                $config[RulePortability::SUSPEND_MARKER] = ['prev_state' => $prev, 'at' => now()->toDateTimeString()];
                $rule->fill(['status' => DgRule::STATUS_DISABLED, 'auto_since' => null, 'writeback_since' => null, 'config' => $config])->save();
                $changed = true;
            }
            $out[] = ['id' => $id, 'prev_state' => $prev];
        }

        return MarketReply::ok(['suspended' => $out, 'missing' => array_values(array_diff($ids, $rules->keys()->map(fn ($k) => (int) $k)->all())), 'locks_synced' => $changed ? $this->locks->push() : true]);
    }

    /**
     * POST rules/resume {items:[{id, prev_state}]}（也接受 {ids:[...]}，这时按 config 里记下的 prev_state）
     * 只恢复「市场停的、原来是 enabled」的：prev_state 不是 enabled 的、没有市场停用记号的（管理员后来手工动过）一律不动。
     * 恢复时自动生成 / 回写从现在起算；成环的不恢复，报在 skipped 里。重复调用：已经启用着的算成功。
     */
    public function resume(Request $request): JsonResponse
    {
        $items = $request->input('items');
        if (! is_array($items)) {
            $items = array_map(fn (int $id): array => ['id' => $id], $this->ids($request->input('ids')));
        }
        $wanted = [];
        foreach ($items as $it) {
            $id = is_array($it) ? (int) ($it['id'] ?? 0) : 0;
            if ($id > 0 && count($wanted) < self::MAX_IDS) {
                $wanted[$id] = is_array($it) && array_key_exists('prev_state', $it) ? (string) $it['prev_state'] : null;
            }
        }
        if ($wanted === []) {
            return $this->invalid(['items' => ['items 必填：[{id, prev_state}]']]);
        }
        $resumed = [];
        $skipped = [];
        $changed = false;
        $rules = DgRule::query()->whereIn('id', array_keys($wanted))->get()->keyBy('id');
        foreach ($wanted as $id => $prev) {
            $rule = $rules->get($id);
            if ($rule === null) {
                $skipped[] = ['id' => $id, 'reason' => 'missing'];

                continue;
            }
            $config = is_array($rule->config) ? $rule->config : [];
            $marker = $config[RulePortability::SUSPEND_MARKER] ?? null;
            $prev ??= is_array($marker) ? (string) ($marker['prev_state'] ?? '') : '';
            if ($prev !== DgRule::STATUS_ENABLED) {
                $skipped[] = ['id' => $id, 'reason' => 'prev_not_enabled'];

                continue;
            }
            if ($rule->status === DgRule::STATUS_ENABLED) {
                $resumed[] = $id;

                continue;
            }
            if ($rule->status !== DgRule::STATUS_DISABLED || ! is_array($marker)) {
                $skipped[] = ['id' => $id, 'reason' => 'not_suspended_by_market'];

                continue;
            }
            unset($config[RulePortability::SUSPEND_MARKER]);
            $others = DgRule::query()->where('status', DgRule::STATUS_ENABLED)->where('id', '!=', $rule->id)
                ->get(['id', 'source_column_id', 'target_column_id', 'config']);
            if ($this->validator->makesCycle((int) $rule->source_column_id, (int) $rule->target_column_id, $config, $others)) {
                $skipped[] = ['id' => $id, 'reason' => 'DOCGEN_RULE_CYCLE'];

                continue;
            }
            $rule->fill([
                'status' => DgRule::STATUS_ENABLED,
                'config' => $config,
                'auto_since' => RuleConfig::autoEnabled($config) ? now() : null,
                'writeback_since' => RuleConfig::flowWritebacks($config) !== [] ? now() : null,
            ])->save();
            $changed = true;
            $resumed[] = $id;
        }

        return MarketReply::ok(['resumed' => $resumed, 'skipped' => $skipped, 'locks_synced' => $changed ? $this->locks->push() : true]);
    }

    /**
     * POST rules/delete {ids:[...]}（卸载、回滚用）：只删给定的号，和管理员删规则一样是软删，已有的单据关系照样查得到。
     * 已经删了 / 不是本企业的：列进 missing，不报错（重复调用安全）。
     */
    public function delete(Request $request): JsonResponse
    {
        $ids = $this->ids($request->input('ids'));
        if ($ids === []) {
            return $this->invalid(['ids' => ['ids 必填']]);
        }
        $userId = (int) $request->attributes->get('user_id');
        $deleted = [];
        $locking = false;
        foreach (DgRule::query()->whereIn('id', $ids)->get() as $rule) {
            $locking = $locking || ($rule->status === DgRule::STATUS_ENABLED && (bool) ($rule->config['lock_target'] ?? false));
            $rule->fill(['status' => DgRule::STATUS_DISABLED, 'auto_since' => null, 'writeback_since' => null, 'updated_by' => $userId])->save();
            $rule->delete();
            $deleted[] = (int) $rule->id;
        }

        return MarketReply::ok(['deleted' => $deleted, 'missing' => array_values(array_diff($ids, $deleted)), 'locks_synced' => $locking ? $this->locks->push() : true]);
    }

    /** GET rules/{id}/system：网关运行时闸门用，只读。删掉的规则也解析（已有的单据关系、重试还会引用它）。 */
    public function system(int $id): JsonResponse
    {
        return $this->resolved('rule', $id);
    }

    /**
     * GET resolve?kind=rule|job|trigger|writeback|follow|link|run_token&id=
     * docgen 对外写接口里只带对象号、不带系统号的那些，靠这里反查（见报告里的表）。
     * run_token：先找已经建出来的任务，没有再找预览凭证（凭证按「企业 + 用户」存，所以要带 X-User-Id）。
     */
    public function resolve(Request $request): JsonResponse
    {
        $kind = (string) $request->query('kind', '');
        if ($kind === 'run_token') {
            $token = (string) $request->query('id', '');
            if (! preg_match('/^[A-Za-z0-9]{48}$/', $token)) {
                return $this->invalid(['id' => ['run_token 是 48 位字母数字']]);
            }
            $job = DgJob::query()->where('run_token', $token)->first();
            if ($job !== null) {
                return $this->resolved('job', (int) $job->id);
            }
            $ticket = Cache::get('docgen:run:'.(int) $request->attributes->get('company_id').':'.(int) $request->attributes->get('user_id').':'.$token);

            return is_array($ticket) ? $this->resolved('rule', (int) ($ticket['rule_id'] ?? 0)) : $this->notFound();
        }
        $id = (int) $request->query('id', 0);
        if (! in_array($kind, ['rule', 'job', 'trigger', 'writeback', 'follow', 'link'], true) || $id <= 0) {
            return $this->invalid(['kind' => ['kind 只能是 rule / job / trigger / writeback / follow / link / run_token，id 必填']]);
        }

        return $this->resolved($kind, $id);
    }

    private function resolved(string $kind, int $id): JsonResponse
    {
        $ruleId = match ($kind) {
            'rule' => $id,
            'job' => DgJob::query()->whereKey($id)->value('rule_id'),
            'trigger' => DgTrigger::query()->whereKey($id)->value('rule_id'),
            'writeback' => DgWriteback::query()->whereKey($id)->value('rule_id'),
            'follow' => DgFollow::query()->whereKey($id)->value('rule_id'),
            'link' => DgLink::query()->whereKey($id)->value('rule_id'),
        };
        if ($kind === 'job' && $ruleId !== null) {
            // 任务按快照执行：以快照里的系统为准（规则后来删了也解析得出）
            $snap = DgJob::query()->whereKey($id)->value('rule_snapshot');
            $snap = is_string($snap) ? json_decode($snap, true) : $snap;
            if (is_array($snap) && (int) ($snap['source_system_id'] ?? 0) > 0) {
                return MarketReply::ok(['kind' => $kind, 'id' => $id, 'rule_id' => (int) $ruleId,
                    'source_system_id' => (int) $snap['source_system_id'], 'target_system_id' => (int) ($snap['target_system_id'] ?? 0)]);
            }
        }
        $rule = $ruleId === null ? null : DgRule::query()->withTrashed()->find((int) $ruleId);
        if ($rule === null) {
            return $this->notFound();
        }

        return MarketReply::ok(['kind' => $kind, 'id' => $id, 'rule_id' => (int) $rule->id,
            'source_system_id' => (int) $rule->source_system_id, 'target_system_id' => (int) $rule->target_system_id]);
    }

    /**
     * 同一个幂等键以前导入出来的 map。两处记账：缓存（永久）和规则 config 里的 _market 记号——
     * 缓存被清了还有记号；记号被管理员改规则时冲掉了还有缓存。规则已经被删掉（卸载 / 回滚）的不算，按新导入处理。
     *
     * @return array<string, int> 包内键 => 规则号
     */
    private function importedWith(int $companyId, string $idemHash): array
    {
        $cached = Cache::get($this->idemKey($companyId, $idemHash));
        if (is_array($cached) && $cached !== []) {
            $ids = array_values(array_map('intval', $cached));
            if (DgRule::query()->whereIn('id', $ids)->count() === count(array_unique($ids))) {
                return array_map('intval', $cached);
            }
        }
        $map = [];
        foreach (DgRule::query()->get(['id', 'config']) as $rule) {
            $m = $rule->config[RulePortability::MARKER] ?? null;
            if (is_array($m) && ($m['idem'] ?? '') === $idemHash && is_string($m['pkg_key'] ?? null)) {
                $map[$m['pkg_key']] = (int) $rule->id;
            }
        }

        return $map;
    }

    private function idemKey(int $companyId, string $idemHash): string
    {
        return 'docgen:market:import:'.$companyId.':'.$idemHash;
    }

    /** @return list<int> */
    private function ids(mixed $raw): array
    {
        if (is_string($raw)) {
            $raw = explode(',', $raw);
        }
        if (! is_array($raw)) {
            return [];
        }
        $out = [];
        foreach ($raw as $v) {
            if (is_int($v) || (is_string($v) && ctype_digit(trim($v)))) {
                $v = (int) $v;
                if ($v > 0) {
                    $out[$v] = $v;
                }
            }
        }

        return array_slice(array_values($out), 0, self::MAX_IDS);
    }

    /** @param  array<string, list<string>>  $errors */
    private function invalid(array $errors, array $extra = []): JsonResponse
    {
        return MarketReply::fail('VALIDATION_FAILED', '请求参数不完整或格式不对：'.implode('、', array_keys($errors)), 422, ['errors' => $errors] + $extra);
    }

    private function notFound(): JsonResponse
    {
        return MarketReply::fail('NOT_FOUND', '对象不存在', 404);
    }
}
