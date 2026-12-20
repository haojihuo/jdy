<?php

namespace App\Domain\Generation\Artifacts\Dashboard;

use App\Domain\Generation\Artifacts\PageBuilder;
use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\SessionService;
use App\Domain\Generation\Turn\TurnContext;
use App\Infrastructure\Llm\ModelGateway;
use App\Models\AiGenSession;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

/**
 * 建系统时由模型设计驾驶舱和业务看板（W1）。
 *
 * 跑在产物阶段末尾：报表、规则底稿（PageBuilder）都已经出来了。全部看板一次调用（成本：一套 60 张表单的系统
 * 输入约一万 token、输出五六千），模型给每块看板定主题、组件、维度度量、时间粒度和先后宽高；
 * 每个组件都过 WidgetSpec 校验，认不出的丢掉；一块看板剩下的数据组件不到 MIN_WIDGETS 个、模型失败、超预算、
 * 关掉（config ai_generation.dashboard_designer=false，单元测试默认关）时，这块看板保留规则底稿。
 *
 * 设计过的看板打上 __designed=ai：之后重新展开（改字段、加报表）不会被底稿冲掉，见 PageBuilder::keepDesigned。
 */
final class DashboardDesigner
{
    /** 一块看板至少要有几个能取数的组件才用模型的设计 */
    public const MIN_WIDGETS = 3;

    /** 一块看板最多几个组件 */
    public const MAX_WIDGETS = 14;

    /** 一块看板最多给模型几张候选单据 */
    private const FORMS_PER_BOARD = 5;

    /** 总览驾驶舱最多几张候选单据 */
    private const FORMS_OVERVIEW = 8;

    /** 每张单据列几个字段 */
    private const FIELDS_PER_FORM = 18;

    public function __construct(
        private readonly ModelGateway $client,
        private readonly SessionService $sessions,
    ) {}

    public static function enabled(): bool
    {
        return (bool) config('ai_generation.dashboard_designer', ! app()->runningUnitTests());
    }

    /**
     * 把还没设计过的看板交给模型重新设计；任何失败都原样返回。
     */
    public function design(AiGenSession $session, Blueprint $blueprint): Blueprint
    {
        if (! self::enabled()) {
            return $blueprint;
        }

        $boards = array_values(array_filter($blueprint->dashboards(), static fn (array $b): bool => empty($b['__designed'])));

        if ($boards === []) {
            return $blueprint;
        }

        TurnContext::status('dashboard_design', '正在按业务设计驾驶舱和看板的图表、配色');

        try {
            $this->sessions->assertWithinBudget($session);
            [$boardSpecs, $forms] = $this->context($blueprint, $boards);
            $prompt = new DashboardDesignPrompt;

            $result = $this->client->chatJson([
                ['role' => 'system', 'content' => $prompt->system()],
                ['role' => 'user', 'content' => $prompt->user($blueprint->appName(), (string) $blueprint->domain(), $boardSpecs, $forms)],
            ], $prompt->options() + ['model' => $this->client->defaultModel()]);

            $this->sessions->addUsage($session, $result->usage, $result->model);
            $applied = self::apply($blueprint, $result->json());
        } catch (Throwable $e) {
            Log::warning('dashboard design fell back to rules', ['session' => $session->id, 'error' => $e->getMessage()]);
            TurnContext::statusDone('dashboard_design', '看板按规则生成');

            return $blueprint;
        }

        TurnContext::statusDone('dashboard_design', '看板设计好了（'.$applied['designed'].' 块）');

        return $applied['blueprint'];
    }

    /**
     * 模型的设计落到蓝图上（纯函数，测试直接调）。
     *
     * @param  array<string, mixed>  $json
     * @return array{blueprint: Blueprint, designed: int, dropped: list<string>}
     */
    public static function apply(Blueprint $blueprint, array $json): array
    {
        $designs = [];

        foreach (is_array($json['boards'] ?? null) ? $json['boards'] : [] as $design) {
            if (is_array($design) && (string) ($design['key'] ?? '') !== '') {
                $designs[(string) $design['key']] = $design;
            }
        }

        $dashboards = $blueprint->dashboards();
        $dropped = [];
        $designed = 0;
        $themes = [];

        foreach ($dashboards as $i => $board) {
            $key = (string) ($board['__columnKey'] ?? '');
            $design = $designs[$key] ?? null;

            if ($design === null || ! empty($board['__designed'])) {
                continue;
            }

            $widgets = [];
            $n = 0;

            foreach (array_slice(is_array($design['widgets'] ?? null) ? $design['widgets'] : [], 0, self::MAX_WIDGETS) as $raw) {
                if (! is_array($raw)) {
                    continue;
                }

                try {
                    $widgets[] = WidgetSpec::normalize($blueprint, $raw, 'w'.(++$n));
                } catch (InvalidArgumentException $e) {
                    $dropped[] = $key.'：'.$e->getMessage();
                }
            }

            $theme = DashboardThemes::resolveTheme((string) ($design['theme'] ?? '')) ?? (string) ($board['theme'] ?? DashboardThemes::CLEAN);
            $dataWidgets = array_filter($widgets, static fn (array $w): bool => ! in_array($w['kind'], ['text', 'filter'], true));

            if (count($dataWidgets) < self::MIN_WIDGETS) {
                // 设计不成形：保留底稿，只换模型挑的主题
                $dashboards[$i]['theme'] = $theme;
                $themes[$i] = $theme;

                continue;
            }

            $dashboards[$i] = array_replace($board, [
                'theme' => $theme,
                'widgets' => DashboardLayout::pack($widgets),
                '__designed' => 'ai',
            ]);

            if (! DashboardThemes::allowsWidgetScheme($theme)) {
                unset($dashboards[$i]['color_scheme']);
            }

            $themes[$i] = $theme;
            $designed++;
        }

        // 模型把每块都设成同一个主题：除第一块外按轮换表换掉，同一套系统里的看板一眼能分清
        if (count($themes) >= 3 && count(array_unique($themes)) === 1) {
            $nth = 0;

            foreach (array_keys($themes) as $i) {
                if ($nth++ === 0) {
                    continue;
                }

                $dashboards[$i]['theme'] = DashboardThemes::ROTATION[$nth % count(DashboardThemes::ROTATION)];
            }
        }

        $notes = $blueprint->get('artifact_notes', []);
        $notes = is_array($notes) ? $notes : [];

        if ($dropped !== []) {
            $notes[] = [
                'level' => 'info',
                'code' => 'dashboard.design_dropped',
                'message' => '看板设计里有 '.count($dropped).' 个组件取数对不上，已经去掉：'.mb_substr(implode('；', array_slice($dropped, 0, 3)), 0, 300),
                'path' => null,
                'hint' => null,
            ];
        }

        return [
            'blueprint' => $blueprint->with('dashboards', array_values($dashboards))->with('artifact_notes', $notes),
            'designed' => $designed,
            'dropped' => $dropped,
        ];
    }

    /**
     * 每块看板的候选单据，和这些单据的字段清单。
     *
     * @param  list<array<string, mixed>>  $boards
     * @return array{0: list<array{key: string, name: string, role: string, forms: list<string>, current: string}>, 1: array<string, string>}
     */
    private function context(Blueprint $blueprint, array $boards): array
    {
        $byKey = $blueprint->columnsByKey();
        $flowsByForm = [];

        foreach ($blueprint->dataFlows() as $flow) {
            $flowsByForm[(string) ($flow['__columnKey'] ?? '')][] = (string) ($flow['name'] ?? '');
        }

        $specs = [];
        $forms = [];

        foreach ($boards as $board) {
            $key = (string) ($board['__columnKey'] ?? '');
            $isOverview = $key === PageBuilder::DASHBOARD_KEY;
            $candidates = [];
            $parents = [];

            foreach (is_array($board['widgets'] ?? null) ? $board['widgets'] : [] as $widget) {
                $formKey = is_array($widget) ? (string) ($widget['column_key'] ?? '') : '';

                if ($formKey !== '' && $blueprint->isFormColumn($formKey)) {
                    $candidates[$formKey] = true;
                    $parents[(string) ($byKey[$formKey]['parent_key'] ?? '')] = true;
                }
            }

            // 业务域看板：同一分组里有报表的单据也给它（「特殊作业看板不能只有动火」）
            if (! $isOverview) {
                foreach ($blueprint->formColumns() as $column) {
                    $formKey = (string) $column['key'];

                    if (isset($parents[(string) ($column['parent_key'] ?? '')]) && isset($flowsByForm[$formKey])) {
                        $candidates[$formKey] = true;
                    }
                }
            }

            $candidates = array_slice(array_keys($candidates), 0, $isOverview ? self::FORMS_OVERVIEW : self::FORMS_PER_BOARD);

            foreach ($candidates as $formKey) {
                $forms[$formKey] ??= $this->formText($blueprint, $formKey, $flowsByForm[$formKey] ?? []);
            }

            $specs[] = [
                'key' => $key,
                'name' => (string) ($board['name'] ?? $key),
                'role' => $isOverview ? '总览驾驶舱，老板天天看' : '业务看板，部门负责人看',
                'forms' => $candidates,
                'current' => self::outline($board),
            ];
        }

        return [$specs, $forms];
    }

    private function formText(Blueprint $blueprint, string $formKey, array $flows): string
    {
        $fields = WidgetSpec::fieldsOf($blueprint, $formKey);
        // 能当维度、度量、时间的排前面，长文本、编号排后面
        usort($fields, static fn (array $a, array $b): int => self::rank($a) <=> self::rank($b));
        $options = [];

        foreach ($blueprint->fields($formKey) as $field) {
            $list = $field['specialSettings']['options'] ?? $field['options'] ?? null;

            if (is_array($list) && $list !== []) {
                $options[(string) ($field['code'] ?? '')] = array_slice(array_values(array_filter(array_map(
                    static fn ($o): string => is_array($o) ? (string) ($o['label'] ?? '') : (string) $o,
                    $list,
                ))), 0, 6);
            }
        }

        $items = [];

        foreach (array_slice($fields, 0, self::FIELDS_PER_FORM) as $field) {
            $item = $field['code'].'「'.$field['label'].'」'.WidgetSpec::typeWord($field['type']);

            if (isset($options[$field['code']]) && $options[$field['code']] !== []) {
                $item .= '['.implode('/', $options[$field['code']]).']';
            }

            $items[] = $item;
        }

        return '「'.($blueprint->findColumn($formKey)['name'] ?? $formKey).'」'
            .($flows !== [] ? '（报表：'.implode('、', array_slice($flows, 0, 3)).'）' : '')
            .'：'.implode('、', $items);
    }

    private static function rank(array $field): int
    {
        $type = $field['type'];

        return match (true) {
            WidgetSpec::isNumber($type) => 0,
            WidgetSpec::isDate($type) => 1,
            in_array($type, ['select', 'radio', 'department_picker', 'member_picker'], true) => 2,
            in_array($type, ['checkbox', 'multi_select', 'department_multi', 'member_multi', 'select_data'], true) => 3,
            in_array($type, ['textarea'], true) => 6,
            default => 4,
        };
    }

    /** 底稿一句话：现在摆了什么 */
    private static function outline(array $board): string
    {
        $parts = [];

        foreach (is_array($board['widgets'] ?? null) ? $board['widgets'] : [] as $widget) {
            if (is_array($widget)) {
                $parts[] = DashboardThemes::kindLabel((string) ($widget['kind'] ?? ''), $widget['variant'] ?? null).'「'.($widget['title'] ?? '').'」';
            }
        }

        return implode('、', array_slice($parts, 0, 12));
    }
}
