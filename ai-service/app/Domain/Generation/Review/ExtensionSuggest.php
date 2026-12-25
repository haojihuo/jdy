<?php

namespace App\Domain\Generation\Review;

use App\Domain\CubeBuild\BoundSession;
use App\Domain\Generation\Artifacts\DataFlowCatalog;
use App\Domain\Generation\Artifacts\PatternCatalog;
use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Blueprint\BlueprintRepository;
use App\Domain\Generation\Modify\BlueprintPatcher;
use App\Domain\Generation\SessionPhase;
use App\Domain\Generation\SessionService;
use App\Domain\Generation\StudioCaps;
use App\Models\AiGenSession;
use App\Tools\Access\ExternalAiConsent;
use App\Tools\Binding\ToolAutoBinder;
use App\Tools\Definition\ToolDefinition;
use App\Tools\Runtime\ToolException;
use App\Tools\Runtime\ToolPrice;
use App\Tools\Runtime\ToolRunner;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 搭完系统后「可以加的扩展」（契约 product/76 第 6 节）：先问再加。
 *
 * 建议按最新蓝图现算，不写进蓝图。用户点「加上」才挂：企业已有同样扩展的直接挂，存成新的一版；
 * 还没有的只告诉页面「先试一次」，不建、不挂。点过「不用」或加过又撤回的，这套系统不再问。
 */
class ExtensionSuggest
{
    private const MAX = 3;

    private const KEEP = 200;

    public function __construct(
        private readonly SessionService $sessions,
        private readonly BlueprintRepository $blueprints,
        private readonly BlueprintEdit $edit,
        private readonly ToolAutoBinder $binder,
        private readonly StudioCaps $caps,
        private readonly ExternalAiConsent $consent,
        private readonly ToolRunner $runner,
    ) {}

    /** 给会话接口用：没有建议、还没生成好、算不出来都返回 null，不影响别的 */
    public static function forClient(AiGenSession $session): ?array
    {
        if (! (bool) config('extensions.enabled', false)) {
            return null;
        }
        try {
            return app(self::class)->of($session);
        } catch (Throwable $e) {
            Log::warning('ai.ext_suggest.failed', ['session_id' => $session->id, 'error' => \App\Tools\Runtime\ErrorText::log($e, 200)]);

            return null;
        }
    }

    /** @return array{items: list<array<string, mixed>>, total: int}|null */
    public function of(AiGenSession $session): ?array
    {
        if (! self::ready($session)) {
            return null;
        }
        $off = $this->settled($session);
        $bp = Blueprint::fromArray($session->latestBlueprint()?->blueprint_json);
        $live = array_values(array_filter($this->candidates($bp), static fn (array $c): bool => ! $c['has_tool'] && ! isset($off[$c['key']])));
        if ($live === [] || ! $this->canBuild($session)) {
            return null;
        }
        $items = [];
        foreach ($live as $c) {
            $item = $this->present($session, $bp, $c);
            if ($item !== null) {
                $items[] = $item;
            }
        }

        return $items === [] ? null : ['items' => array_slice($items, 0, self::MAX), 'total' => count($items)];
    }

    /**
     * 「加上」。$toolId = 刚试过、发布好的那个（电脑上从对话框回来时带）。
     *
     * @return array{added?: bool, next?: string, template_key?: string}
     *
     * @throws ToolException
     */
    public function accept(AiGenSession $session, string $key, ?int $toolId, int $userId, ?string $role): array
    {
        self::assertOn();
        if (! $this->caps->aiTools((int) $session->company_id, $userId, $role)['can_create']) {
            throw ToolException::forbidden('没有权限，请联系企业管理员');
        }
        // 连点两下、两个窗口一起点：只办一次
        $lock = Cache::lock('ext-suggest:'.$session->id, 60);
        if (! $lock->get()) {
            throw new ToolException('上一步还没做完，请稍等', 'EXT_BUSY', 409, true);
        }
        try {
            return $this->add($session->refresh(), $key, $toolId, $userId);
        } finally {
            $lock->release();
        }
    }

    /** @throws ToolException */
    public function dismiss(AiGenSession $session, string $key): void
    {
        self::assertOn();
        $this->remember($session, 'ext_dismissed', $key);
    }

    private static function assertOn(): void
    {
        if (! (bool) config('extensions.enabled', false)) {
            throw new ToolException('这个功能还没有开放', 'EXT_DISABLED', 404);
        }
    }

    private function add(AiGenSession $session, string $key, ?int $toolId, int $userId): array
    {
        $gone = static fn (): ToolException => new ToolException('表单已经改过，这条建议不适用了', 'EXT_SUGGEST_GONE', 409);
        if (! self::ready($session)) {
            throw $gone();
        }
        $bp = $this->blueprints->latest($session);
        $c = array_column($this->candidates($bp), null, 'key')[$key] ?? null;
        if ($c === null) {
            throw $gone();
        }
        $entry = $toolId !== null ? $this->binder->entryById((int) $session->company_id, $toolId) : $this->binder->published((int) $session->company_id, $c['template']);
        if ($c['has_tool']) {
            // 同一个扩展已经挂上了（重复点、网断了再点）：当成加好了，不再挂一遍
            if ($entry !== null && in_array($entry['id'], $c['tool_ids'], true)) {
                return ['added' => true];
            }
            throw $gone();
        }
        if ($toolId !== null && $entry === null) {
            throw new ToolException('这个扩展还没有发布，或者已经停用，请先发布', 'TOOL_NOT_AVAILABLE', 409);
        }
        $template = $this->binder->template($c['template']);
        $def = $entry['definition'] ?? ($template === null ? null : ToolDefinition::fromArray($template['definition']));
        if ($def === null) {
            throw $gone();
        }
        $missing = $this->missingConsent((int) $session->company_id, $def);
        if ($missing !== []) {
            throw new ToolException('要先由企业超级管理员同意把照片发给识别服务', 'EXT_CONSENT_REQUIRED', 409, false, ['missing' => $missing]);
        }
        if ($entry === null) {
            return ['next' => 'trial', 'template_key' => $c['template']];
        }

        $this->edit->assertIdle($session);
        $plan = $this->plan($bp->fields($c['form']), $entry['definition'], $c['host']['id']);
        $out = (new BlueprintPatcher(app(PatternCatalog::class), new DataFlowCatalog, [$entry['id'] => $entry]))->apply($bp, [[
            'op' => 'bind_ai_tool', 'formKey' => $c['form'], 'toolId' => $entry['id'],
            'hostFieldId' => $c['host']['id'] !== '' ? $c['host']['id'] : null, 'hostLabel' => $c['host']['label'],
            'outputs' => $plan['outputs'], 'trigger' => 'auto_on_upload',
        ]]);
        if (! $out['validation']->passed() || $out['applied'] < 1) {
            Log::info('ai.ext_suggest.rejected', ['session_id' => $session->id, 'form' => $c['form'], 'template' => $c['template']]);
            throw $gone();
        }

        $published = $session->phaseOrDerived()->isPublished();
        $saved = $this->edit->save($session, $out['blueprint'], $userId);
        $this->remember($session, 'ext_added', $key);

        $say = '加上了「'.$entry['name'].'」：'.'「'.$c['name'].'」里'.($c['host']['id'] === '' ? '新加了照片项「'.$c['host']['label'].'」，' : '')
            .'上传照片后自动识别，填写'.implode('、', $plan['fills']).'。识别结果要人核对后才写进去。不想要可以撤回。'
            .($plan['blocked'] === [] ? '' : "\n这几项本来就会自动填，没有动它们：".implode('、', $plan['blocked']).'。')
            .($published ? "\n\n正在用的系统还没变，点「同步到系统」才会生效。" : '');
        $this->sessions->recordMessage($session, $session->stage, 'system', $say)
            ->update(['blueprint_id' => $saved->id, 'payload_json' => ['card' => 'ext_added']]);

        return ['added' => true];
    }

    // ---------- 算建议 ----------

    /** 和「检查建议」同一个条件：工作台建的、已经生成好的 */
    private static function ready(AiGenSession $session): bool
    {
        return $session->isStudio()
            && in_array($session->phaseOrDerived(), [SessionPhase::Ready, SessionPhase::Published], true)
            && ! BoundSession::bound((int) $session->company_id, (int) $session->id);
    }

    private function canBuild(AiGenSession $session): bool
    {
        $cid = (int) $session->company_id;
        $uid = (int) ($session->user_id ?? 0);
        $k = "ext-suggest:can:{$cid}:{$uid}";
        if (Cache::get($k) === 1) {
            return true;
        }
        $ok = (bool) $this->caps->aiTools($cid, $uid)['can_create'];
        if ($ok) {
            Cache::put($k, 1, 60);
        }

        return $ok;
    }

    /**
     * 每张表按名字对规则，对上了就是一条候选。
     *
     * @return list<array{key: string, form: string, name: string, template: string, host: array{id: string, label: string}, has_tool: bool, tool_ids: list<int>}>
     */
    private function candidates(Blueprint $bp): array
    {
        $out = [];
        foreach ($bp->formColumns() as $column) {
            $form = (string) ($column['key'] ?? '');
            $name = trim((string) ($column['name'] ?? ''));
            $fields = $form === '' ? [] : $bp->fields($form);
            $rule = $fields === [] ? null : $this->binder->matchRule($name);
            if ($rule === null) {
                continue;
            }
            $ids = [];
            foreach ($fields as $f) {
                foreach (self::bindings($f) as $b) {
                    $ids[] = (int) ($b['toolId'] ?? 0);
                }
            }
            $top = array_values(array_filter($fields, static fn (array $f): bool => ($f['parentId'] ?? null) === null));
            $out[] = [
                'key' => 'ext:'.substr(sha1($form.'|'.$rule['template']), 0, 12),
                'form' => $form, 'name' => $name, 'template' => $rule['template'],
                'host' => $this->binder->hostField($top, $rule['field_types']),
                'has_tool' => $ids !== [], 'tool_ids' => $ids,
            ];
        }

        return $out;
    }

    /** @return array<string, mixed>|null 识别服务没配好、模板下架、识别出来的项要现场定的都不提 */
    private function present(AiGenSession $session, Blueprint $bp, array $c): ?array
    {
        $entry = $this->binder->published((int) $session->company_id, $c['template']);
        $template = $this->binder->template($c['template']);
        if ($template === null && $entry === null) {
            return null;
        }
        $def = $entry['definition'] ?? ToolDefinition::fromArray($template['definition']);
        if ($def->dynamicOutputs || ! $def->hasImageInput()) {
            return null;
        }
        $plan = $this->plan($bp->fields($c['form']), $def, $c['host']['id']);
        if ($plan['outputs'] === []) {
            return null;
        }

        return [
            'key' => $c['key'], 'form' => $c['form'], 'form_name' => $c['name'], 'template' => $c['template'],
            'tool_id' => $entry['id'] ?? null,
            'name' => $entry['name'] ?? (string) $template['name'],
            'fills' => $plan['fills'],
            'new_photo' => $c['host']['id'] === '',
            'price' => ToolPrice::of($def),
            'personal_data' => $def->personalData,
            'consent_ok' => $this->missingConsent((int) $session->company_id, $def) === [],
        ];
    }

    /**
     * 识别出来的每一项填到哪：同名同类的填进去，没有的新建。
     * 那一项本来就会自动算、不让人改、或者已经由别的扩展填的，不去动它。
     *
     * @param  list<array<string, mixed>>  $fields
     * @return array{outputs: list<array<string, mixed>>, fills: list<string>, blocked: list<string>}
     */
    private function plan(array $fields, ToolDefinition $def, string $hostId): array
    {
        $written = [];
        foreach ($fields as $f) {
            foreach (self::bindings($f) as $b) {
                foreach ((array) ($b['outputs'] ?? []) as $o) {
                    $written[(string) ($o['targetFieldId'] ?? '')] = true;
                }
            }
        }
        $byLabel = [];
        foreach ($fields as $f) {
            if (($f['parentId'] ?? null) === null && (string) ($f['id'] ?? '') !== $hostId) {
                $byLabel[self::fold((string) ($f['label'] ?? ''))][] = $f;
            }
        }
        $out = ['outputs' => [], 'fills' => [], 'blocked' => []];
        foreach ($def->outputs as $p) {
            $taken = false;
            foreach ($byLabel[self::fold($p->label)] ?? [] as $f) {
                $taken = $taken || isset($written[(string) ($f['id'] ?? '')]) || self::automatic($f);
            }
            if ($taken) {
                $out['blocked'][] = $p->label;

                continue;
            }
            $out['outputs'][] = ['paramKey' => $p->key, 'targetFieldId' => null];
            $out['fills'][] = $p->label;
        }

        return $out;
    }

    /** 这一项的值本来就由系统给：公式、默认值、只读 */
    private static function automatic(array $f): bool
    {
        $s = is_array($f['specialSettings'] ?? null) ? $f['specialSettings'] : [];

        return ($f['readonly'] ?? false) === true
            || ($s['defaultMode'] ?? '') === 'formula'
            || trim((string) (is_scalar($s['defaultFormulaText'] ?? null) ? $s['defaultFormulaText'] : '')) !== '';
    }

    /** @return list<array<string, mixed>> */
    private static function bindings(array $f): array
    {
        $b = is_array($f['specialSettings'] ?? null) ? ($f['specialSettings']['aiBindings'] ?? null) : null;

        return is_array($b) ? array_values(array_filter($b, 'is_array')) : [];
    }

    private static function fold(string $s): string
    {
        return mb_strtolower((string) preg_replace('/[\s\p{P}]+/u', '', $s));
    }

    /** @return list<array{key: string, label: string}> 还缺哪几项同意 */
    private function missingConsent(int $companyId, ToolDefinition $def): array
    {
        try {
            $this->consent->assertAllowed($companyId, $def, $this->runner->providersFor($def, []));

            return [];
        } catch (ToolException $e) {
            return array_map(static fn ($k): array => ['key' => (string) $k, 'label' => ExternalAiConsent::LABELS[$k] ?? (string) $k], (array) ($e->extra['missing'] ?? ['allow_external_ai']));
        }
    }

    // ---------- 记住 ----------

    /** @return array<string, true> 点过「不用」的、加过的，都不再问 */
    private function settled(AiGenSession $session): array
    {
        $r = (array) ($session->review_json ?? []);

        return array_fill_keys(array_map('strval', [...(array) ($r['ext_dismissed'] ?? []), ...(array) ($r['ext_added'] ?? [])]), true);
    }

    private function remember(AiGenSession $session, string $where, string $key): void
    {
        DB::transaction(static function () use ($session, $where, $key): void {
            $row = AiGenSession::query()->whereKey($session->id)->lockForUpdate()->first();
            $r = (array) ($row?->review_json ?? []);
            $row?->update(['review_json' => [$where => array_slice(array_values(array_unique([...(array) ($r[$where] ?? []), $key])), -self::KEEP)] + $r]);
        });
        $session->refresh();
    }
}
