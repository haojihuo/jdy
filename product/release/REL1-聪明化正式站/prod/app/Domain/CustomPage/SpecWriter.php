<?php

namespace App\Domain\CustomPage;

use App\Domain\CapabilityFit\BlueprintDigest;
use App\Domain\CapabilityFit\CapabilityFitRecord;
use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Blueprint\BlueprintRepository;
use App\Domain\Generation\Contract\ValidationIssue;
use App\Domain\Generation\Contract\ValidationResult;
use App\Domain\Generation\GenerationRunner;
use App\Domain\Generation\Prompt\PromptAugment;
use App\Domain\Generation\Stage;
use App\Domain\Generation\Turn\TurnContext;
use App\Models\AiGenSession;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 为判为 custom_page 的需求点写文字需求书（契约 17 · A8）。
 *
 * 一个页面一次模型调用。结构化的需求书存 spec（前端卡片展示、人工改），
 * 渲染成一段给页面 AI 的正文存 spec_text（发布时原样交给 page-service）。
 */
class SpecWriter
{
    /** 交给页面 AI 的正文上限（page-service 一句话上限 4000 字，留点余量） */
    public const MAX_SPEC_TEXT = 3800;

    public function __construct(
        private readonly GenerationRunner $runner,
        private readonly BlueprintRepository $blueprints,
    ) {}

    /**
     * 把这个会话里还没写需求书的都写上。单个失败不影响别的，也不往外抛。
     *
     * @return int 写成了几份
     */
    public function writePending(AiGenSession $session): int
    {
        $pending = CustomPage::query()->where('session_id', $session->id)->where('status', CustomPage::SPEC_PENDING)->orderBy('id')->get();
        if ($pending->isEmpty()) {
            return 0;
        }
        TurnContext::status('custom_page_spec', '为 '.$pending->count().' 个自定义页面写需求书');
        $ok = 0;
        foreach ($pending as $page) {
            try {
                $this->write($session, $page);
                $ok++;
            } catch (Throwable $e) {
                Log::warning('ai.custom_page.spec_failed', ['session_id' => $session->id, 'page' => $page->id, 'error' => mb_substr($e->getMessage(), 0, 300)]);
                $page->update(['error' => '需求书没写成：'.mb_substr($e->getMessage(), 0, 400)]);
            }
        }
        TurnContext::statusDone('custom_page_spec', "需求书写好 {$ok} 份");

        return $ok;
    }

    /** @throws Throwable */
    public function write(AiGenSession $session, CustomPage $page): CustomPage
    {
        $blueprint = $this->blueprints->latest($session);
        $item = self::fitItem((int) $session->id, $page->point_key);

        $system = SpecPrompt::system();
        $extra = PromptAugment::extra($session, 'custom_page');
        if ($extra !== '') {
            $system .= "\n\n".$extra;
        }

        $outcome = $this->runner->run(
            $session,
            Stage::Artifacts,
            $system,
            PromptAugment::withData(PromptAugment::data($session, 'custom_page'), SpecPrompt::user(
                (string) $session->intent_text,
                (string) ($item['point'] ?? $page->name),
                (string) ($item['reason'] ?? ''),
                $page->name,
                BlueprintDigest::text($blueprint),
            )),
            fn (array $json): array => self::interpret($json, $blueprint),
            ['temperature' => 0.3, 'max_tokens' => 4096, 'max_repair_rounds' => 1, 'scope' => 'spec_'.$page->point_key, 'scope_label' => '需求书·'.$page->name],
        );

        $spec = $outcome['value'];
        $page->update([
            'spec' => $spec,
            'spec_text' => self::render($spec, $page->name),
            'status' => CustomPage::SPEC_READY,
            'error' => null,
        ]);

        return $page->refresh();
    }

    /**
     * @return array{value: array|null, validation: ValidationResult}
     */
    public static function interpret(array $json, Blueprint $blueprint): array
    {
        $validation = new ValidationResult;
        $forms = [];
        foreach ($blueprint->formColumns() as $c) {
            $codes = [];
            foreach ($blueprint->fields((string) $c['key']) as $f) {
                if (($f['parentId'] ?? null) === null && (string) ($f['code'] ?? '') !== '') {
                    $codes[(string) $f['code']] = (string) ($f['label'] ?? $f['code']);
                }
            }
            $forms[(string) $c['key']] = ['name' => (string) ($c['name'] ?? $c['key']), 'fields' => $codes];
        }
        $flowNames = array_flip(array_map(static fn (array $f): string => (string) ($f['name'] ?? ''), $blueprint->dataFlows()));

        $sources = [];
        foreach ((array) ($json['data_sources'] ?? []) as $i => $src) {
            if (! is_array($src)) {
                continue;
            }
            $usage = mb_substr(trim((string) ($src['usage'] ?? '')), 0, 200);
            $filters = mb_substr(trim((string) ($src['filters'] ?? '')), 0, 200);
            $formKey = (string) ($src['form_key'] ?? '');
            if ($formKey !== '') {
                if (! isset($forms[$formKey])) {
                    $validation->add(ValidationIssue::error('spec.form_unknown', "data_sources[{$i}] 的表单 {$formKey} 不在这个系统里。", "data_sources.{$i}", '只能引用「已生成的系统」里列出的表单 key。'));

                    continue;
                }
                $fields = [];
                foreach ((array) ($src['fields'] ?? []) as $code) {
                    if (is_string($code) && isset($forms[$formKey]['fields'][$code])) {
                        $fields[] = ['code' => $code, 'label' => $forms[$formKey]['fields'][$code]];
                    }
                }
                $sources[] = ['form_key' => $formKey, 'form_name' => $forms[$formKey]['name'], 'fields' => $fields, 'usage' => $usage, 'filters' => $filters];

                continue;
            }
            $flow = trim((string) ($src['data_flow'] ?? ''));
            if ($flow !== '' && isset($flowNames[$flow])) {
                $sources[] = ['data_flow' => $flow, 'usage' => $usage, 'filters' => $filters];
            }
        }
        if ($sources === []) {
            $validation->add(ValidationIssue::error('spec.sources_missing', '需求书没有一个有效的数据来源。', 'data_sources', '至少引用一张已生成的表单（form_key + 字段 code）。'));
        }
        $lines = static fn (mixed $v, int $max = 12): array => array_values(array_filter(array_map(static fn ($s): string => mb_substr(trim(is_scalar($s) ? (string) $s : ''), 0, 300), array_slice((array) $v, 0, $max)), static fn (string $s): bool => $s !== ''));
        $layout = $lines($json['layout'] ?? []);
        if ($layout === []) {
            $validation->add(ValidationIssue::error('spec.layout_missing', '需求书没有写布局。', 'layout', '按从上到下的区块写清楚页面放什么。'));
        }

        return [
            'value' => $validation->passed() ? [
                'title' => mb_substr(trim((string) ($json['title'] ?? '')), 0, 30),
                'goal' => mb_substr(trim((string) ($json['goal'] ?? '')), 0, 500),
                'audience' => mb_substr(trim((string) ($json['audience'] ?? '')), 0, 300),
                'data_sources' => $sources,
                'layout' => $layout,
                'interactions' => $lines($json['interactions'] ?? []),
                'permissions' => mb_substr(trim((string) ($json['permissions'] ?? '')), 0, 300),
                'acceptance' => $lines($json['acceptance'] ?? []),
            ] : null,
            'validation' => $validation,
        ];
    }

    /** 结构化需求书 → 给页面 AI 的一段正文 */
    public static function render(array $spec, string $fallbackName): string
    {
        $title = trim((string) ($spec['title'] ?? '')) ?: $fallbackName;
        $out = [
            '【按需求书自动生成页面】这份需求书来自 AI 生成系统，没有人在线回答问题：拿不准的地方按需求书和常识自己定，把做的假设写进交付说明。方案不用等确认。',
            '页面：'.$title,
        ];
        foreach (['goal' => '目标', 'audience' => '使用者'] as $k => $label) {
            if (trim((string) ($spec[$k] ?? '')) !== '') {
                $out[] = $label.'：'.trim((string) $spec[$k]);
            }
        }
        $out[] = '数据来源（都在本系统里，用 list_sources 按名称找到对应的表单 / 数据流）：';
        foreach ((array) ($spec['data_sources'] ?? []) as $src) {
            if (isset($src['form_key'])) {
                $fields = implode('、', array_map(static fn (array $f): string => $f['label'].'('.$f['code'].')', (array) ($src['fields'] ?? [])));
                $line = '- 表单《'.$src['form_name'].'》'.($fields !== '' ? '，字段：'.$fields : '');
            } else {
                $line = '- 数据流「'.$src['data_flow'].'」';
            }
            if (($src['usage'] ?? '') !== '') {
                $line .= '；用途：'.$src['usage'];
            }
            if (($src['filters'] ?? '') !== '' && $src['filters'] !== '无') {
                $line .= '；筛选：'.$src['filters'];
            }
            $out[] = $line;
        }
        foreach (['layout' => '布局（从上到下）', 'interactions' => '交互', 'acceptance' => '验收要点'] as $k => $label) {
            $items = (array) ($spec[$k] ?? []);
            if ($items !== []) {
                $out[] = $label.'：';
                foreach ($items as $line) {
                    $out[] = '- '.$line;
                }
            }
        }
        if (trim((string) ($spec['permissions'] ?? '')) !== '') {
            $out[] = '权限：'.trim((string) $spec['permissions']);
        }
        $out[] = '约束：页面只读（不新增、修改、删除数据）；不读子表列。';
        $text = implode("\n", $out);

        return mb_strlen($text) > self::MAX_SPEC_TEXT ? mb_substr($text, 0, self::MAX_SPEC_TEXT - 20)."\n……（需求书过长已截断）" : $text;
    }

    /** 没写成需求书时的兜底正文：至少把需求点和理由交过去 */
    public static function fallback(CustomPage $page, ?array $item): string
    {
        return self::render([
            'title' => $page->name,
            'goal' => (string) ($item['point'] ?? $page->name),
            'layout' => [(string) ($item['reason'] ?? '按需求点自行设计布局')],
            'data_sources' => [],
        ], $page->name);
    }

    /** @return array<string, mixed>|null */
    public static function fitItem(int $sessionId, string $pointKey): ?array
    {
        $record = CapabilityFitRecord::query()->where('session_id', $sessionId)->first();
        foreach ((array) ($record?->items ?? []) as $item) {
            if (($item['point_key'] ?? '') === $pointKey) {
                return $item;
            }
        }

        return null;
    }
}
