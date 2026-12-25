<?php

namespace App\Extensions\Build;

use App\Billing\ChargeScope;
use App\Billing\ToolPointsEstimate;
use App\Billing\UsageContext;
use App\Extensions\ExtException;
use App\Extensions\ExtName;
use App\Extensions\Fingerprint;
use App\Extensions\PersonalData;
use App\Extensions\Publisher;
use App\Extensions\ToolTrial;
use App\Extensions\TrialGate;
use App\Models\AiTool;
use App\Models\AiToolRun;
use App\Tools\Access\ExternalAiConsent;
use App\Tools\Definition\ParamSpec;
use App\Tools\Definition\ToolDefinition;
use App\Tools\Definition\ToolDefinitionException;
use App\Tools\Generation\ToolDrafter;
use App\Tools\Runtime\RunContext;
use App\Tools\Runtime\ToolException;
use App\Tools\Runtime\ToolRunner;
use App\Tools\Templates\TemplateRegistry;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * 说话生成扩展的主流程（契约 product/76 第 4 节）。
 *
 * 每一步都是：占住会话 → 干活（可能调模型，不在数据库事务里）→ 一次存好 → 放开。
 * 干活和存库都在 ChargeScope 里：任何一处没成，这一步记的账全部冲回。
 */
class BuildService
{
    /** 一步最多占多久；进程断了到点自动放开 */
    private const BUSY_SECONDS = 90;

    private const MAX_TURNS = 200;

    public const NOT_CHARGED = '这次没做成，没有扣点';

    public function __construct(
        private readonly BuildPlanner $planner,
        private readonly CertFields $certs,
        private readonly CertPicker $picker,
        private readonly ToolDrafter $drafter,
        private readonly ToolRunner $runner,
        private readonly TrialGate $gate,
        private readonly Publisher $publisher,
        private readonly ExternalAiConsent $consent,
        private readonly UsageContext $usage,
        private readonly TemplateRegistry $templates,
    ) {}

    public function find(int $companyId, int $userId, int $id): BuildSession
    {
        $s = BuildSession::query()->where('company_id', $companyId)->where('user_id', $userId)->whereKey($id)->first();

        return $s ?? throw ToolException::notFound('没有找到这个对话');
    }

    // ---------- 建会话 ----------

    /** @param  array{origin: string, studio_session_id: int|null, target: array<string, mixed>|null, template_key: string, client_token: string}  $data */
    public function open(int $companyId, int $userId, array $data): BuildSession
    {
        $template = $data['template_key'];
        if ($template !== '' && ! $this->certs->available($template) && ! $this->planner->plainTemplate($template)) {
            throw ExtException::invalid('这个模板现在不能在对话里用，请到'.ExtName::center().'里从模板新建');
        }
        // 同一个人同一个编号只建一个；别的企业、别的人用了同样的编号互不相干
        $lock = Cache::lock('ext:open:'.$companyId.':'.$userId.':'.sha1($data['client_token']), 10);
        if (! $lock->get()) {
            throw ExtException::busy();
        }
        try {
            return $this->opened($companyId, $userId, $data['client_token']) ?? BuildSession::query()->create([
                'company_id' => $companyId, 'user_id' => $userId,
                'studio_session_id' => $data['studio_session_id'], 'status' => BuildSession::ACTIVE, 'stage' => 'ask', 'title' => '', 'rev' => 1,
            ] + self::blank($data))->refresh();
        } finally {
            $lock->release();
        }
    }

    /** 刚建好的会话记着什么 @return array<string, mixed> */
    public static function blank(array $open): array
    {
        return [
            'origin' => $open['origin'], 'target' => $open['target'], 'pending_asks' => [], 'asks_used' => 0,
            'meta' => ['create_token' => $open['client_token']] + ($open['template_key'] !== '' ? ['template' => $open['template_key'], 'tpl_only' => true] : []),
        ];
    }

    public function opened(int $companyId, int $userId, string $token): ?BuildSession
    {
        return BuildSession::query()->where('company_id', $companyId)->where('user_id', $userId)->where('meta->create_token', $token)->first();
    }

    // ---------- 说一句 / 点选项 ----------

    /**
     * @param  array{text: string, answers: array<string, string>, target: array<string, mixed>|null, images: list<string>}  $in
     * @param  bool  $free  闸门已经判定这一句不调模型、没有冻结点数
     */
    public function say(BuildSession $s, array $in, int $rev, string $token, bool $free = false): BuildSession
    {
        $user = null;

        return $this->perform($s, $rev, $token, function (BuildSession $s) use ($in, $free, &$user): array {
            [$in, $plan] = $this->plan($s, $in);
            // 先记下客户这句：AI 没看懂、没做成时，对话里也要有它
            $user = $this->userTurn($s, $in);
            $tool = $this->tool($s);
            if ($plan['model']) {
                if ($free) {
                    throw ExtException::busy(); // 闸门看的时候还不用花钱，现在变了：让页面重来一次
                }
                $this->usage->tag(UsageContext::SCENE_TOOL, 'ext_build', (int) $s->id);
            }
            $out = match ($plan['do']) {
                'refuse' => ['turn' => ['refuse', Intent::REFUSALS[$plan['reason']], ['reason' => $plan['reason']]]],
                'say' => self::talk($plan['text']),
                'ask' => $this->doAsk($s, $plan['asks']),
                'restart' => $this->doRestart($s, $tool, $plan['asks']),
                'target' => self::talk('好的，记下了。') + ['set' => ['pending_asks' => []]],
                'rename' => $this->doRename($s, $tool, $plan['name']),
                'use' => $this->doUse($s, $plan['tool_id']),
                'cert' => $this->doCert($s, $tool, $plan),
                'template' => $this->doTemplate($s, $tool, $plan['template']),
                'draft' => $this->doDraft($s, $tool, $plan),
                'cert_edit' => $this->doCertEdit($s, $tool, $plan),
                'pick' => $this->doPick($s, $tool, $plan),
                'refine' => $this->doRefine($s, $tool, $plan['instruction']),
            };
            $out['set'] = ($out['set'] ?? []) + ['meta' => $plan['meta']];
            if ($in['target'] !== null) {
                $out['set']['target'] = $in['target'];
            }
            $out['user'] = $user;

            return $out;
        }, null, static function () use (&$user): ?array {
            return $user;
        });
    }

    /**
     * 这一句下一步做什么。不改任何东西，PlanGate 也用它。
     *
     * @return array{0: array<string, mixed>, 1: array<string, mixed>} [收拾过的输入, 下一步]
     */
    public function plan(BuildSession $s, array $in): array
    {
        $in['answers'] = $this->answers($s, $in);

        return [$in, $this->planner->plan($s, $this->tool($s), $in)];
    }

    /**
     * 只认正在问的那几个。答的不在选项里，就按最稳的来：另做、先不挂、用证照识别。
     *
     * @return array<string, string>
     */
    private function answers(BuildSession $s, array $in): array
    {
        $out = [];
        foreach ((array) $s->pending_asks as $ask) {
            $key = (string) $ask['key'];
            $value = (string) ($in['answers'][$key] ?? '');
            if ($value === '') {
                continue;
            }
            $known = in_array($value, array_column((array) $ask['options'], 'value'), true) || ! empty($ask['allow_text']) || ($key === 'target' && $in['target'] !== null);
            $out[$key] = $known ? $value : ['target' => 'none', 'method' => 'platform_ocr', 'reuse' => 'new'][$key];
        }

        return $out;
    }

    public function done(BuildSession $s, string $token): bool
    {
        return $s->exists && BuildTurn::query()->where('session_id', $s->id)->where('client_token', $token)->exists();
    }

    /** @return array{text: string, payload: array<string, mixed>|null}|null */
    private function userTurn(BuildSession $s, array $in): ?array
    {
        $form = '填到「'.($in['target']['form_name'] ?? '').'」';
        $said = [];
        foreach ((array) $s->pending_asks as $ask) {
            $v = $in['answers'][$ask['key']] ?? null;
            if ($v !== null) {
                $said[] = collect((array) $ask['options'])->firstWhere('value', $v)['label'] ?? ($ask['key'] === 'target' ? $form : $v);
            }
        }
        if ($said === [] && $in['target'] !== null && $in['text'] === '') {
            $said[] = $form;
        }
        $text = trim($in['text']."\n".implode('；', $said));
        $payload = array_filter(['answers' => $in['answers'], 'sample_images' => $in['images']]);

        return $text === '' && $payload === [] ? null : ['text' => $text !== '' ? $text : '（照片）', 'payload' => $payload ?: null];
    }

    // ---------- 每一种下一步 ----------

    /** @return array{turn: array{0: string, 1: string, 2: null}} */
    private static function talk(string $text): array
    {
        return ['turn' => ['text', $text, null]];
    }

    /** @param  list<array<string, mixed>>  $asks */
    private function doAsk(BuildSession $s, array $asks): array
    {
        $lead = $asks[0]['key'] === 'reuse' ? '先看看有没有现成的：' : (count($asks) > 1 ? '还要您定两件事：' : '还要您定一件事：');

        return ['turn' => ['ask', $lead, ['asks' => $asks]], 'set' => ['pending_asks' => $asks, 'asks_used' => $s->asks_used + 1]];
    }

    /** @param  list<array<string, mixed>>  $asks */
    private function doRestart(BuildSession $s, ?AiTool $tool, array $asks): array
    {
        return [
            'turn' => ['ask', '好，重新来。'.($tool !== null ? '刚才那个草稿还在列表里。' : ''), ['asks' => $asks]],
            'set' => ['tool_id' => null, 'stage' => 'ask', 'pending_asks' => $asks, 'asks_used' => 1, 'last_run_id' => null, 'title' => ''],
        ];
    }

    private function doRename(BuildSession $s, ?AiTool $tool, string $name): array
    {
        return [
            'turn' => ['card', "名字改成「{$name}」了。", ['changes' => []]],
            'set' => ['title' => $name, 'pending_asks' => []],
            'save' => static function () use ($tool, $name, $s): void {
                AiTool::query()->whereKey($tool?->id)->update(['name' => $name, 'updated_by' => (int) $s->user_id]);
            },
        ];
    }

    /** 用现成的：不再建，直接到「挂上」 */
    private function doUse(BuildSession $s, int $toolId): array
    {
        $meta = $s->metaArray();
        $template = $meta['template'] ?? $this->certs->mentioned((string) ($meta['brief'] ?? ''))[0] ?? '';
        $hit = collect($this->planner->existing((int) $s->company_id, (int) $s->user_id, $template))->firstWhere('id', $toolId);
        if ($hit === null) {
            throw ExtException::invalid('这一个现在用不了了，请重新选');
        }

        return [
            'turn' => ['published', "就用现成的「{$hit['name']}」，可以直接挂到表单上。", ['tool_id' => $toolId, 'version' => null, 'reused' => true]],
            'set' => ['tool_id' => $toolId, 'status' => BuildSession::PUBLISHED, 'stage' => 'published', 'pending_asks' => [], 'title' => mb_substr($hit['name'], 0, 64)],
        ];
    }

    private function doCert(BuildSession $s, ?AiTool $tool, array $plan): array
    {
        $template = $plan['template'];
        $def = $this->certs->definition($template, $plan['keys'], $plan['without']);
        if ($def['outputs'] === []) {
            return self::talk('至少要留一项。'.CertFields::label($template).'能认的有：'.implode('、', CertFields::options($template)).'。');
        }
        $notes = $plan['unsupported'] !== [] ? [BuildPlanner::cannotGive($template, $plan['unsupported'])] : [];
        if ($plan['also'] !== []) {
            $notes[] = '一个'.ExtName::item().'只认一种，先做了'.CertFields::label($template).'，'.implode('、', $plan['also']).'请另外做一个。';
        }

        return $this->saved($s, $tool, $def, (array) $this->templates->get($template), $template, $notes);
    }

    private function doTemplate(BuildSession $s, ?AiTool $tool, string $template): array
    {
        $t = (array) $this->templates->get($template);

        return $this->saved($s, $tool, (array) $t['definition'], $t, $template);
    }

    private function doDraft(BuildSession $s, ?AiTool $tool, array $plan): array
    {
        $images = array_values((array) $plan['images']);
        $this->assertDraftAllowed($s, $images !== []);
        $labels = array_slice(array_values(array_filter(array_column((array) ($s->target['fields'] ?? []), 'label'))), 0, 40);
        $out = $this->drafter->draft($plan['brief'], $images, $labels === [] ? [] : ['outputs_hint' => '表单里已经有这些项，意思一样的请用同样的名字：'.implode('、', $labels)]);
        $notes = $plan['cert_off'] ? ['平台的证照识别现在没有开通，先用平台 AI 来认。'] : [];
        $done = $this->saved($s, $tool, $out['definition'], $out['tool'], null, $notes);
        $done['meta']['images'] = []; // 看过了，不再留

        return $done;
    }

    private function doCertEdit(BuildSession $s, ?AiTool $tool, array $plan): array
    {
        $def = $this->certs->edit($plan['template'], (array) $tool?->draft, $plan['add'], $plan['remove'], $plan['only'] ?? false);
        if ($def['outputs'] === []) {
            return self::talk('至少要留一项，没有改动。');
        }

        return $this->saved($s, $tool, $def, null, null, ($plan['unsupported'] ?? []) !== [] ? [BuildPlanner::cannotGive($plan['template'], $plan['unsupported'])] : []);
    }

    private function doPick(BuildSession $s, ?AiTool $tool, array $plan): array
    {
        $this->assertDraftAllowed($s, false);
        $have = array_column((array) ($tool?->draft['outputs'] ?? []), 'key');
        $edit = $this->picker->pick($plan['template'], $have, $plan['instruction']);
        if (array_diff([...$have, ...$edit['add']], $edit['remove']) === []) {
            throw new NothingDone('至少要留一项，没有改动。');
        }

        return $this->doCertEdit($s, $tool, $edit + ['template' => $plan['template']]);
    }

    private function doRefine(BuildSession $s, ?AiTool $tool, string $instruction): array
    {
        $this->assertDraftAllowed($s, false);
        $before = (array) $tool?->draft;
        $out = $this->drafter->refine($before, ['name' => $tool?->name, 'description' => $tool?->description], $instruction);
        if (Fingerprint::settled($before) === Fingerprint::settled($out['definition'])) {
            throw new NothingDone('没看明白要改哪里，内容没有变。请说具体一点，比如「加上出厂日期」「把等级改成高、中、低三档」。');
        }

        return $this->saved($s, $tool, $out['definition'], null, null);
    }

    private function assertDraftAllowed(BuildSession $s, bool $photo): void
    {
        try {
            $this->consent->assertDraftAllowed((int) $s->company_id, $photo, (string) config($photo ? 'tools.vision.provider' : 'tools.vision.main_provider', ''));
        } catch (ToolException $e) {
            throw ExtException::consent(ToolCard::missing($e), $photo);
        }
    }

    /**
     * 存下新的内容，出说明卡。$info 有值 = 换成新的一种（名字、图标跟着换）；没有 = 在原来的上面改。
     *
     * @param  array<string, mixed>  $def
     * @param  array<string, mixed>|null  $info
     * @param  list<string>  $notes
     */
    private function saved(BuildSession $s, ?AiTool $tool, array $def, ?array $info, ?string $template, array $notes = []): array
    {
        $def['dynamic_outputs'] = false;
        $def['personal_data'] = ! empty($def['personal_data']) || PersonalData::in($def);
        try {
            $clean = ToolDefinition::fromArray($def);
            $errors = $clean->outputs === [] || $clean->inputs === [] ? ['没有输入或者输出'] : [];
        } catch (ToolDefinitionException $e) {
            $errors = $e->errors;
        }
        if ($errors !== []) {
            throw new ToolException('AI 给的结果不能用，请换个说法再试', 'TOOL_DRAFT_INVALID', 422, true);
        }
        $new = (array) json_decode((string) json_encode($clean->toArray(), JSON_UNESCAPED_UNICODE), true);
        [$changes, $added] = $tool === null ? [[], []] : self::diff((array) $tool->draft, $new);
        $fresh = $tool === null || $info !== null;
        $name = $info !== null ? mb_substr(trim((string) ($info['name'] ?? '')) ?: '新'.ExtName::item(), 0, 64) : (string) $tool?->name;
        $sample = $clean->hasImageInput() ? '照片' : '文字';
        $text = $fresh
            ? '做好了：'.($sample === '照片' ? '拍照片' : '填进文字').'，整理出 '.count($clean->outputs).' 项。'
            : '改好了：'.implode('，', $changes).'。';
        $text .= implode('', $notes).($fresh ? '先拿一'.($sample === '照片' ? '张' : '段').$sample.'试一次，都对了再发布。' : '内容变了，要再试一次。');

        $attrs = ['draft' => $new, 'updated_by' => (int) $s->user_id];
        if ($info !== null) {
            $attrs += [
                'name' => $name, 'description' => mb_substr((string) ($info['description'] ?? ''), 0, 500),
                'icon' => (string) ($info['icon'] ?? 'MagicStick'),
                'category' => in_array($info['category'] ?? '', AiTool::CATEGORIES, true) ? $info['category'] : 'custom',
                'source_key' => $template,
            ];
        }

        return [
            'turn' => ['card', $text, ['changes' => $changes]],
            'set' => ['stage' => 'card', 'title' => $name, 'pending_asks' => []],
            'meta' => ['card' => ['changes' => $changes, 'added' => $added], 'failed_trial' => null],
            'save' => function () use ($s, $tool, $attrs, $template): int {
                if ($tool === null) {
                    return (int) AiTool::query()->create($attrs + [
                        'company_id' => (int) $s->company_id, 'key' => self::uniqueKey((int) $s->company_id, $template),
                        'visibility' => AiTool::VISIBILITY_COMPANY, 'status' => AiTool::STATUS_DRAFT, 'version' => 0,
                        'source' => AiTool::SOURCE_AI, 'created_by' => (int) $s->user_id,
                    ])->id;
                }
                $row = AiTool::query()->where('company_id', $s->company_id)->whereKey($tool->id)->lockForUpdate()->first();
                // 在搭建页里也改了同一个：不盖掉别人刚存的
                if ($row === null || $row->draft != $tool->draft) {
                    throw ExtException::revConflict();
                }
                $row->fill($attrs)->save();

                return (int) $row->id;
            },
        ];
    }

    private static function uniqueKey(int $companyId, ?string $template): string
    {
        $base = $template ?? 'tool_'.Str::lower(Str::random(6));
        $key = $base;
        for ($i = 2; AiTool::query()->where('company_id', $companyId)->where('key', $key)->exists(); $i++) {
            $key = $base.'_'.$i;
        }

        return $key;
    }

    /**
     * 改了什么，说人话。
     *
     * @return array{0: list<string>, 1: list<string>} [一句句的变化, 新加的输出项]
     */
    private static function diff(array $before, array $after): array
    {
        $changes = $added = [];
        foreach (['inputs' => '要填的', 'outputs' => ''] as $side => $noun) {
            $old = array_column((array) ($before[$side] ?? []), null, 'key');
            $new = array_column((array) ($after[$side] ?? []), null, 'key');
            foreach (array_diff_key($new, $old) as $k => $p) {
                $changes[] = "新增{$noun}「{$p['label']}」";
                if ($side === 'outputs') {
                    $added[] = (string) $k;
                }
            }
            foreach (array_diff_key($old, $new) as $p) {
                $changes[] = "去掉{$noun}「{$p['label']}」";
            }
            foreach (array_intersect_key($new, $old) as $k => $p) {
                if ($p['label'] !== $old[$k]['label']) {
                    $changes[] = "「{$old[$k]['label']}」改名为「{$p['label']}」";
                } elseif ($p != $old[$k]) {
                    $changes[] = "「{$p['label']}」的要求有调整";
                }
            }
        }

        return [$changes !== [] ? $changes : ['调整了识别要求'], $added];
    }

    // ---------- 试一次、确认、发布 ----------

    /** @param  array<string, mixed>  $inputs */
    public function trial(BuildSession $s, array $inputs, int $rev, string $token): BuildSession
    {
        $photos = self::photos($inputs);

        return $this->perform($s, $rev, $token, function (BuildSession $s) use ($inputs, $photos): array {
            $tool = $this->tool($s) ?? throw ExtException::invalid('还没有说明卡，先说说要认什么');
            $def = self::definition($tool);
            if (! in_array($def->logic->mode, ['prompt', 'ocr'], true)) {
                throw ExtException::invalid('这一个要到搭建页里试');
            }
            try {
                $this->consent->assertAllowed((int) $s->company_id, $def, $this->runner->providersFor($def, $inputs));
            } catch (ToolException $e) {
                throw ExtException::consent(ToolCard::missing($e), $def->hasImageInput());
            }
            $ctx = new RunContext((int) $s->company_id, (int) $s->user_id, AiToolRun::KIND_TEST, ['trigger' => 'test'] + TrialGate::context($tool, false));
            $before = $this->usage->spent();
            $result = $this->runner->run($tool, 0, $def, $inputs, $ctx);
            $keys = array_map(static fn (ParamSpec $p): string => $p->key, $def->inputs);
            $photos = array_intersect_key($photos, array_flip($keys));

            return [
                'turn' => ['trial', '试好了，请对照'.($def->hasImageInput() ? '照片' : '原文').'看看对不对。', ['run_id' => $result->runId, 'status' => 'succeeded', 'inputs' => $photos]],
                'set' => ['stage' => 'tested', 'last_run_id' => $result->runId],
                'meta' => ['failed_trial' => null],
                'points' => $this->trialCharge($def, $photos, $result->points, $this->usage->spent() - $before),
            ];
        }, static function (ToolException $e) use ($photos): array {
            $why = ['inputs' => $photos, 'code' => $e->errorCode, 'message' => self::plain($e), 'reason' => $e->extra['reason'] ?? null, 'at' => now()->toDateTimeString()];

            return ['turn' => ['trial', $why['message'], ['run_id' => null, 'status' => 'failed'] + $why], 'meta' => ['failed_trial' => $why], 'set' => ['stage' => 'card', 'last_run_id' => null]];
        });
    }

    /** 点数模式按价目表折算，和真实扣点同一套规则；平时就是账本上的数 @param  array<string, list<string>>  $photos */
    private function trialCharge(ToolDefinition $def, array $photos, float $ledger, float $spent): float
    {
        if (! ToolPointsEstimate::enabled()) {
            return $ledger;
        }
        $ocr = $def->logic->mode === 'ocr';

        return (float) app(ToolPointsEstimate::class)->compose(! $ocr, ToolPointsEstimate::charsFromLegacy($spent), $ocr ? 0 : array_sum(array_map('count', $photos)), $ocr ? 1 : 0, 0)['points'];
    }

    /** 输入里的照片地址；文字类的不留 @return array<string, list<string>> */
    private static function photos(array $inputs): array
    {
        $out = [];
        foreach ($inputs as $k => $v) {
            $flat = is_array($v) ? \Illuminate\Support\Arr::flatten($v) : [$v];
            $urls = array_filter($flat, static fn (mixed $x): bool => is_string($x) && mb_strlen($x) <= 2048 && preg_match('#^(https?://|/)\S+$#', $x) === 1);
            if ($urls !== []) {
                $out[(string) $k] = array_values(array_unique($urls));
            }
        }

        return $out;
    }

    /** @param  list<string>  $wrongKeys */
    public function confirm(BuildSession $s, int $runId, bool $ok, array $wrongKeys, int $rev): BuildSession
    {
        if ($ok && ToolTrial::query()->whereNull('revoked_at')->where('run_id', $runId)->where('tool_id', (int) $s->tool_id)->where('company_id', $s->company_id)->exists()) {
            return $s; // 重复点「都对」
        }

        return $this->perform($s, $rev, null, function (BuildSession $s) use ($runId, $ok, $wrongKeys): array {
            $tool = $this->tool($s);
            if ($tool === null || $runId !== (int) $s->last_run_id) {
                throw ExtException::trialInvalid();
            }
            if ($ok) {
                return self::talk('好的，可以发布了。') + [
                    'user' => ['text' => '都对', 'payload' => ['run_id' => $runId, 'ok' => true]],
                    'save' => function () use ($s, $tool, $runId): void {
                        $this->gate->confirm((int) $s->company_id, (int) $tool->id, $runId, (int) $s->user_id);
                    },
                ];
            }
            $wrong = array_intersect_key(array_column((array) ($tool->draft['outputs'] ?? []), 'label', 'key'), array_flip($wrongKeys));

            return self::talk('知道了。可以换一张清楚、摆正的照片再试；还不对就说说怎么改，比如不要这一项，或者换一种识别方式。') + [
                'user' => ['text' => '有不对的'.($wrong !== [] ? '：'.implode('、', $wrong) : ''), 'payload' => ['run_id' => $runId, 'ok' => false, 'wrong_keys' => array_keys($wrong)]],
                'save' => function () use ($s, $tool, $runId): void {
                    $this->gate->reject((int) $s->company_id, (int) $tool->id, $runId);
                },
            ];
        });
    }

    public function publish(BuildSession $s, int $rev, string $token): BuildSession
    {
        return $this->perform($s, $rev, $token, function (BuildSession $s): array {
            $tool = $this->tool($s) ?? throw ExtException::trialRequired();
            \App\Market\MarketToolPolicy::assertModuleOpen($tool, (int) $s->company_id);

            return [
                'turn' => ['published', '已经发布。', ['tool_id' => (int) $tool->id, 'version' => (int) $tool->version + 1, 'reused' => false]],
                'set' => ['status' => BuildSession::PUBLISHED, 'stage' => 'published', 'pending_asks' => []],
                // 核对试跑、出新版、改会话在同一个事务里：要么都成，要么都不成
                'save' => function () use ($s, $tool): void {
                    $this->publisher->publish((int) $s->company_id, (int) $tool->id, (int) $s->user_id, '说话生成');
                },
            ];
        });
    }

    /** 页面挂好表单后记一笔 @param  array{system_id: string, column_id: string, field_id: string}  $where */
    public function bound(BuildSession $s, array $where): BuildSession
    {
        return DB::transaction(function () use ($s, $where): BuildSession {
            $row = BuildSession::query()->whereKey($s->id)->lockForUpdate()->firstOrFail();
            if ($row->status !== BuildSession::PUBLISHED) {
                throw ExtException::invalid('还没有发布，不能挂到表单');
            }
            $meta = $row->metaArray();
            if (in_array($where, (array) ($meta['bound'] ?? []))) {
                return $row;
            }
            $meta['bound'] = array_slice([...(array) ($meta['bound'] ?? []), $where], -20);
            $row->fill(['meta' => $meta, 'rev' => $row->rev + 1])->save();
            $this->addTurn($row, 'assistant', 'text', '已经挂到表单上了。', ['bound' => $where]);

            return $row;
        });
    }

    public function close(BuildSession $s): BuildSession
    {
        BuildSession::query()->whereKey($s->id)->where('status', BuildSession::ACTIVE)
            ->update(['status' => BuildSession::CLOSED, 'busy_until' => null, 'rev' => DB::raw('rev + 1')]);

        return $s->refresh();
    }

    // ---------- 占住、存好、放开 ----------

    /**
     * @param  Closure(BuildSession): array<string, mixed>  $work
     * @param  (Closure(ToolException): array<string, mixed>)|null  $failed  没成也要在对话里留一句的（试跑）
     */
    private function perform(BuildSession $s, int $rev, ?string $token, Closure $work, ?Closure $failed = null, ?Closure $user = null): BuildSession
    {
        if ($token !== null && $this->done($s, $token)) {
            return $s->refresh(); // 同一个操作重发：第一次已经做好了
        }
        $until = $this->acquire($s, $rev);
        $spent = $this->usage->spent();
        $said = null;
        try {
            ChargeScope::guard(function () use ($s, $work, $token, $until, $spent): void {
                $out = $work($s);
                $this->store($s, $out + ['points' => $this->charged($this->usage->spent() - $spent)], $token, $until);
            });
        } catch (NothingDone $e) {
            // AI 回了话但没改成：账已经冲回，在对话里说一句就行，不算出错
            $said = \App\Tools\Runtime\ErrorText::show($e).self::NOT_CHARGED.'。';
        } catch (ToolException $e) {
            if ($failed !== null && ! $e instanceof ExtException) {
                $this->quietly(fn () => $this->store($s, $failed($e) + ['error' => $e], null, $until));
            }
            $this->release($s, $until, $e);

            throw $e;
        } catch (Throwable $e) {
            $this->release($s, $until, null);

            throw $e;
        }
        if ($said !== null) {
            $this->store($s, self::talk($said) + ['user' => $user === null ? null : $user()], $token, $until);
        }

        return $s->refresh();
    }

    private function acquire(BuildSession $s, int $rev): string
    {
        $until = now()->addSeconds(self::BUSY_SECONDS)->toDateTimeString();
        $got = BuildSession::query()->whereKey($s->id)->where('status', BuildSession::ACTIVE)->where('rev', $rev)
            ->where(static fn ($q) => $q->whereNull('busy_until')->orWhere('busy_until', '<=', now()->toDateTimeString()))
            ->update(['busy_until' => $until]);
        $s->refresh();
        if ($got !== 1) {
            throw match (true) {
                $s->status !== BuildSession::ACTIVE => ExtException::closed(),
                $s->rev !== $rev => ExtException::revConflict(),
                default => ExtException::busy(),
            };
        }
        if (BuildTurn::query()->where('session_id', $s->id)->count() >= self::MAX_TURNS) {
            $this->release($s, $until, null);

            throw ExtException::closed();
        }

        return $until;
    }

    /** @param  array<string, mixed>  $out */
    private function store(BuildSession $s, array $out, ?string $token, string $until): void
    {
        DB::transaction(function () use ($s, $out, $token, $until): void {
            $row = BuildSession::query()->whereKey($s->id)->lockForUpdate()->firstOrFail();
            if ($row->status !== BuildSession::ACTIVE) {
                throw ExtException::closed();
            }
            // 占的时间过了、已经被别的窗口接手：这次的结果作废，账由外层冲回
            if ($row->rev !== $s->rev || $row->busy_until?->toDateTimeString() !== $until) {
                throw ExtException::revConflict();
            }
            $set = $out['set'] ?? [];
            $toolId = isset($out['save']) ? ($out['save'])() : null;
            if (is_int($toolId)) {
                $set['tool_id'] = $toolId;
            }
            $meta = ($out['meta'] ?? []) + ($set['meta'] ?? $row->metaArray());
            unset($meta['last_error']);
            if (($out['error'] ?? null) instanceof ToolException) {
                $meta['last_error'] = ['code' => $out['error']->errorCode, 'message' => self::plain($out['error'])];
            }
            if (isset($out['user'])) {
                $this->addTurn($row, 'user', 'text', $out['user']['text'], $out['user']['payload']);
                if ($row->title === '' && ! isset($set['title'])) {
                    $set['title'] = mb_substr(explode("\n", $out['user']['text'])[0], 0, 30);
                }
            }
            [$kind, $text, $payload] = $out['turn'];
            $points = round((float) ($out['points'] ?? 0), 4);
            if ($kind === 'card') {
                $payload = ['tool_id' => $set['tool_id'] ?? $row->tool_id] + (array) $payload;
            }
            $this->addTurn($row, 'assistant', $kind, $text, $payload, $points, $token);
            $row->fill(['meta' => $meta, 'rev' => $row->rev + 1, 'busy_until' => null, 'points' => (float) $row->points + $points] + $set)->save();
        });
    }

    private function addTurn(BuildSession $s, string $role, string $kind, string $text, ?array $payload, float $points = 0, ?string $token = null): void
    {
        BuildTurn::query()->create([
            'session_id' => $s->id, 'seq' => 1 + (int) BuildTurn::query()->where('session_id', $s->id)->max('seq'),
            'role' => $role, 'kind' => $kind, 'text' => $text, 'payload' => $payload, 'points' => $points, 'client_token' => $token,
        ]);
    }

    private function release(BuildSession $s, string $until, ?ToolException $why): void
    {
        $this->quietly(static function () use ($s, $until, $why): void {
            $row = BuildSession::query()->whereKey($s->id)->where('busy_until', $until)->first();
            if ($row === null) {
                return;
            }
            $row->busy_until = null;
            if ($why !== null) {
                $row->meta = ['last_error' => ['code' => $why->errorCode, 'message' => self::plain($why)]] + $row->metaArray();
            }
            $row->save();
        });
    }

    private function quietly(Closure $do): void
    {
        try {
            $do();
        } catch (Throwable $e) {
            Log::warning('ext.build.cleanup_failed', ['error' => $e::class]);
        }
    }

    /** 这一步真正扣了多少：点数模式按价目表折算，和结算同一个算法 */
    private function charged(float $spent): float
    {
        return $spent > 0 && ToolPointsEstimate::enabled()
            ? (float) app(ToolPointsEstimate::class)->cost('ai_ask', 1, ToolPointsEstimate::charsFromLegacy($spent))
            : max(0.0, $spent);
    }

    /** 给人看的出错说明：去掉技术字样，写明没扣点 */
    public static function plain(ToolException $e): string
    {
        if (str_starts_with($e->errorCode, 'EXT_')) {
            return \App\Tools\Runtime\ErrorText::show($e);
        }
        $text = match (true) {
            $e->errorCode === 'TOOL_DRAFT_INVALID' => 'AI 给的结果不能用，请换个说法再试',
            default => \App\Tools\Runtime\ErrorText::show($e, '', \App\Tools\Runtime\ErrorText::AI),
        };

        return str_contains($text, '没有扣点') ? $text : \App\Support\Text::rtrim($text, '。.').'。'.self::NOT_CHARGED.'。';
    }

    public function tool(BuildSession $s): ?AiTool
    {
        return $s->tool_id === null ? null : AiTool::query()->where('company_id', $s->company_id)->whereKey($s->tool_id)->first();
    }

    public static function definition(AiTool $tool): ToolDefinition
    {
        try {
            return ToolDefinition::fromArray((array) $tool->draft);
        } catch (ToolDefinitionException $e) {
            throw new ToolException($e->errors[0], 'TOOL_DEFINITION_INVALID', 422, false, ['errors' => $e->errors]);
        }
    }
}
