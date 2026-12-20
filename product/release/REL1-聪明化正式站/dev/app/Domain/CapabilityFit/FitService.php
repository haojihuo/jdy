<?php

namespace App\Domain\CapabilityFit;

use App\Domain\CustomPage\CustomPage;
use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Blueprint\BlueprintRepository;
use App\Domain\Generation\Contract\ValidationIssue;
use App\Domain\Generation\Contract\ValidationResult;
use App\Domain\Generation\GenerationRunner;
use App\Domain\Generation\Prompt\PromptAugment;
use App\Domain\Generation\Stage;
use App\Domain\Generation\Turn\TurnContext;
use App\Domain\Rules\RuleService;
use App\Domain\Rules\RuleTypes;
use App\Models\AiGenSession;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

/**
 * 能力匹配（契约 17 · A8）：对每个需求点判断用 表单 / 流程表单 / 仪表盘 / 聚合页 / 打印 / 数据工厂 能否满足，
 * 出匹配表；判为 custom_page 的需求点各建一行 ai_custom_pages（等需求书）。
 *
 * 跑在流水线预检之前（PipelineService::runPrecheck）：那时字段、审批、看板都已生成，判断有实物可依，
 * 需求书的数据来源也能引用到真实的表单 / 字段逻辑键。用户在工作台里可以改判（override）或重跑（run）。
 *
 * 模型调用走 GenerationRunner（和其他阶段一样记账、直播、回灌修正）；AG1 把 GenerationRunner 切到 ModelGateway 后自动跟着走。
 */
class FitService
{
    public const MAX_ITEMS = 40;

    public function __construct(
        private readonly GenerationRunner $runner,
        private readonly BlueprintRepository $blueprints,
        private readonly RuleService $rules,
    ) {}

    /** 能力匹配开没开（config ai_generation.capability_fit，缺省开） */
    public static function enabled(): bool
    {
        return (bool) config('ai_generation.capability_fit', true);
    }

    public function current(AiGenSession $session): ?CapabilityFitRecord
    {
        return CapabilityFitRecord::query()->where('company_id', $session->company_id)->where('session_id', $session->id)->first();
    }

    /**
     * 跑一次能力匹配（覆盖上一次）。失败抛出，调用方（流水线）自己决定吞不吞。
     *
     * @throws Throwable
     */
    public function run(AiGenSession $session): CapabilityFitRecord
    {
        $blueprint = $this->blueprints->latest($session);
        $record = CapabilityFitRecord::query()->firstOrCreate(
            ['session_id' => $session->id],
            ['company_id' => (int) $session->company_id, 'status' => CapabilityFitRecord::PENDING, 'items' => []],
        );

        if ($blueprint->formColumns() === []) {
            $record->update(['status' => CapabilityFitRecord::DONE, 'items' => [], 'summary' => '还没有表单，跳过能力匹配。', 'error' => null]);

            return $record;
        }

        TurnContext::status('fit', '能力匹配：逐条核对需求用哪种标准能力满足');

        $customRules = array_values(array_filter(
            $this->rules->effective((int) $session->company_id),
            static fn (array $r): bool => $r['type'] === RuleTypes::CUSTOM_PAGE && RuleTypes::checkable($r),
        ));
        $columnKeys = array_flip(array_map(static fn (array $c): string => (string) ($c['key'] ?? ''), $blueprint->columns()));
        $groupKeys = array_flip(array_map(static fn (array $c): string => (string) ($c['key'] ?? ''), array_filter($blueprint->columns(), static fn (array $c): bool => ($c['node_type'] ?? '') === 'group')));
        $tries = 0;

        $system = FitPrompt::system();
        $extra = PromptAugment::extra($session, 'fit');
        if ($extra !== '') {
            $system .= "\n\n".$extra;
        }

        try {
            $outcome = $this->runner->run(
                $session,
                Stage::Artifacts,
                $system,
                PromptAugment::withData(PromptAugment::data($session, 'fit'), FitPrompt::user((string) $session->intent_text, BlueprintDigest::answers($blueprint), BlueprintDigest::text($blueprint))),
                function (array $json) use ($columnKeys, $groupKeys, $customRules, &$tries): array {
                    return self::interpret($json, $columnKeys, $groupKeys, $customRules, $tries);
                },
                ['temperature' => 0.2, 'max_tokens' => 6144, 'max_repair_rounds' => 1, 'scope' => 'fit', 'scope_label' => '能力匹配'],
            );
        } catch (Throwable $e) {
            $record->update(['status' => CapabilityFitRecord::FAILED, 'error' => mb_substr($e->getMessage(), 0, 500), 'runs' => $record->runs + 1]);
            TurnContext::statusDone('fit', '能力匹配没做成，不影响使用，可以稍后在右侧小工具里重新核对');

            throw $e;
        }

        $items = $outcome['value']['items'];
        DB::transaction(function () use ($record, $items, $outcome, $session): void {
            $record->update([
                'status' => CapabilityFitRecord::DONE,
                'items' => $items,
                'summary' => $outcome['value']['summary'],
                'error' => null,
                'runs' => $record->runs + 1,
            ]);
            $this->syncPages($session, $items);
        });

        $custom = count(array_filter($items, static fn (array $i): bool => $i['solution'] === CapabilityCatalog::CUSTOM_PAGE));
        TurnContext::statusDone('fit', '能力匹配完成：'.count($items).' 个需求点'.($custom > 0 ? "，{$custom} 个需要自定义页面" : '，全部用标准能力满足'));

        return $record->refresh();
    }

    /**
     * 用户改判一个需求点。改成 custom_page 会建一行等需求书；从 custom_page 改走会删掉还没落到平台上的那一行。
     *
     * @throws InvalidArgumentException
     */
    public function override(AiGenSession $session, string $pointKey, string $solution, ?string $reason, ?string $pageName = null): CapabilityFitRecord
    {
        if (! in_array($solution, CapabilityCatalog::ALL, true)) {
            throw new InvalidArgumentException('不认识的方案：'.$solution);
        }
        $record = $this->current($session);
        if ($record === null) {
            throw new InvalidArgumentException('还没有能力匹配表，先跑一次能力匹配。');
        }

        // 改成自定义页面时与模型产出同一套上限（XA · RA P2-3）：单会话 CustomPage::MAX_PER_SESSION、生成规则里的「禁止 / 限量自定义页面」。
        // 现读规则（不用进程里记着的那份：规则刚改过也要按新的判）
        $this->rules->forget((int) $session->company_id);
        $customRules = array_values(array_filter(
            $this->rules->effective((int) $session->company_id),
            static fn (array $r): bool => $r['type'] === RuleTypes::CUSTOM_PAGE && RuleTypes::checkable($r),
        ));

        return DB::transaction(function () use ($record, $session, $pointKey, $solution, $reason, $pageName, $customRules): CapabilityFitRecord {
            $record = CapabilityFitRecord::query()->whereKey($record->id)->lockForUpdate()->first() ?? $record;
            $items = (array) $record->items;
            $found = false;
            foreach ($items as $i => $item) {
                if (($item['point_key'] ?? '') !== $pointKey) {
                    continue;
                }
                $found = true;
                $page = CustomPage::query()->where('session_id', $session->id)->where('point_key', $pointKey)->first();
                if ($item['solution'] === CapabilityCatalog::CUSTOM_PAGE && $solution !== CapabilityCatalog::CUSTOM_PAGE && $page !== null && $page->materialized()) {
                    throw new InvalidArgumentException('这个自定义页面已经建到系统里了，先在系统的栏目配置里删掉它，再改判。');
                }
                $items[$i]['original_solution'] ??= $item['solution'];
                $items[$i]['solution'] = $solution;
                $items[$i]['overridden'] = $solution !== $items[$i]['original_solution'];
                $items[$i]['override_reason'] = $reason !== null ? mb_substr(trim($reason), 0, 200) : null;
                if ($solution === CapabilityCatalog::CUSTOM_PAGE) {
                    $name = trim((string) ($pageName ?? ($item['page']['name'] ?? ''))) ?: mb_substr((string) $item['point'], 0, 12);
                    $items[$i]['page'] = ['name' => mb_substr($name, 0, 30), 'parent_key' => $item['page']['parent_key'] ?? null];
                }
            }
            if (! $found) {
                throw new InvalidArgumentException('匹配表里没有这个需求点。');
            }
            if ($solution === CapabilityCatalog::CUSTOM_PAGE) {
                $before = count(array_filter((array) $record->items, static fn ($i): bool => is_array($i) && ($i['solution'] ?? '') === CapabilityCatalog::CUSTOM_PAGE));
                $after = count(array_filter($items, static fn ($i): bool => is_array($i) && ($i['solution'] ?? '') === CapabilityCatalog::CUSTOM_PAGE));
                [$limit, $ruleTitle] = self::customPageLimit($customRules);
                // 只拦「变多了而且超了」：规则后加、原来已经超的不强行改回，但不能再加
                if ($after > $before && $after > $limit) {
                    throw new InvalidArgumentException($limit === 0
                        ? '生成规则'.($ruleTitle !== null ? "「{$ruleTitle}」" : '').'不允许使用自定义页面。'
                        : "自定义页面最多 {$limit} 个".($ruleTitle !== null ? "（生成规则「{$ruleTitle}」）" : '').'，已经到上限了；先把别的需求点改回标准能力再改判。');
                }
            }
            $record->update(['items' => array_values($items)]);
            $this->syncPages($session, array_values($items));

            return $record->refresh();
        });
    }

    /**
     * 匹配表里判为 custom_page 的需求点 ↔ ai_custom_pages 的行：多的建（等需求书），少的删（已经落到平台上的留着）。
     *
     * @param  list<array<string, mixed>>  $items
     */
    private function syncPages(AiGenSession $session, array $items): void
    {
        $wanted = [];
        foreach ($items as $item) {
            if ($item['solution'] === CapabilityCatalog::CUSTOM_PAGE) {
                $wanted[$item['point_key']] = $item;
            }
        }

        foreach (CustomPage::query()->where('session_id', $session->id)->get() as $page) {
            if (! isset($wanted[$page->point_key]) && ! $page->materialized()) {
                $page->delete();
            }
        }

        foreach ($wanted as $key => $item) {
            $page = CustomPage::query()->firstOrNew(['session_id' => $session->id, 'point_key' => $key]);
            if (! $page->exists) {
                $page->fill([
                    'company_id' => (int) $session->company_id,
                    'status' => CustomPage::SPEC_PENDING,
                    'attempts' => 0,
                ]);
            }
            if (! $page->materialized()) {
                $page->name = mb_substr((string) ($item['page']['name'] ?? $item['point']), 0, 100);
                $page->parent_key = ($item['page']['parent_key'] ?? null) ?: null;
            }
            $page->save();
        }
    }

    /**
     * 自定义页面个数上限：单会话上限与生成规则（disallow = 0、max_pages）里最严的那个。人工改判与模型产出共用。
     *
     * @param  list<array<string, mixed>>  $customRules
     * @return array{0: int, 1: ?string}  [上限, 起作用的规则标题（是单会话上限时为 null）]
     */
    public static function customPageLimit(array $customRules): array
    {
        $limit = CustomPage::MAX_PER_SESSION;
        $title = null;
        foreach ($customRules as $rule) {
            $cap = ! empty($rule['params']['disallow']) ? 0 : (int) ($rule['params']['max_pages'] ?? PHP_INT_MAX);
            if ($cap < $limit) {
                $limit = max(0, $cap);
                // 平台规则的内容不给企业看，只说上限、不报规则名
                $title = ($rule['scope'] ?? '') === 'platform' ? null : (string) ($rule['title'] ?? '');
            }
        }

        return [$limit, $title];
    }

    /**
     * @param  array<string, int>  $columnKeys
     * @param  array<string, int>  $groupKeys
     * @param  list<array<string, mixed>>  $customRules
     * @return array{value: array|null, validation: ValidationResult}
     */
    public static function interpret(array $json, array $columnKeys, array $groupKeys, array $customRules, int &$tries): array
    {
        $validation = new ValidationResult;
        $raw = is_array($json['items'] ?? null) ? array_values($json['items']) : [];
        if ($raw === []) {
            return ['value' => null, 'validation' => $validation->add(ValidationIssue::error('fit.items_missing', 'items 不能为空。', 'items', '至少列出客户需求里的主要需求点。'))];
        }

        $items = [];
        $seen = [];
        foreach (array_slice($raw, 0, self::MAX_ITEMS) as $n => $item) {
            if (! is_array($item)) {
                continue;
            }
            $point = mb_substr(trim((string) ($item['point'] ?? '')), 0, 200);
            $solution = strtolower(trim((string) ($item['solution'] ?? '')));
            if ($point === '') {
                continue;
            }
            if (! in_array($solution, CapabilityCatalog::ALL, true)) {
                $validation->add(ValidationIssue::error('fit.solution_invalid', "需求点「{$point}」的 solution「{$solution}」不在清单里。", "items.{$n}.solution", 'solution 只能从 form / flow_form / dashboard / aggregate / print / data_factory / builtin / custom_page / unsupported 里选。'));

                continue;
            }
            $key = preg_replace('/[^a-z0-9_]/', '', strtolower((string) ($item['point_key'] ?? ''))) ?: 'p'.($n + 1);
            while (isset($seen[$key])) {
                $key .= '_'.($n + 1);
            }
            $seen[$key] = true;
            $targets = array_values(array_filter(array_map('strval', (array) ($item['targets'] ?? [])), static fn (string $t): bool => isset($columnKeys[$t])));
            $out = [
                'point_key' => mb_substr($key, 0, 60),
                'point' => $point,
                'solution' => $solution,
                'targets' => $targets,
                'reason' => mb_substr(trim((string) ($item['reason'] ?? '')), 0, 300),
                'confidence' => max(0.0, min(1.0, is_numeric($item['confidence'] ?? null) ? (float) $item['confidence'] : 0.6)),
            ];
            if ($solution === CapabilityCatalog::CUSTOM_PAGE) {
                $name = mb_substr(trim((string) ($item['page']['name'] ?? '')), 0, 30) ?: mb_substr($point, 0, 12);
                $parent = (string) ($item['page']['parent_key'] ?? '');
                $out['page'] = ['name' => $name, 'parent_key' => isset($groupKeys[$parent]) ? $parent : null];
            }
            $items[] = $out;
        }

        if ($items === []) {
            return ['value' => null, 'validation' => $validation->add(ValidationIssue::error('fit.items_missing', '没有一个合格的需求点。', 'items'))];
        }

        // 生成规则里的「自定义页面使用约束」：第一次超了回灌，第二次照规则截断（多出来的改判为 unsupported 并写明）
        $custom = array_keys(array_filter($items, static fn (array $i): bool => $i['solution'] === CapabilityCatalog::CUSTOM_PAGE));
        [$limit, $ruleTitle] = self::customPageLimit($customRules);
        if (count($custom) > $limit) {
            $tries++;
            if ($tries === 1) {
                $validation->add(ValidationIssue::error(
                    'fit.too_many_custom_pages',
                    '自定义页面有 '.count($custom)." 个，超过上限 {$limit} 个".($ruleTitle !== null ? "（生成规则「{$ruleTitle}」）" : '').'。',
                    'items',
                    '把能用标准能力基本满足的改回标准能力，确实做不到的改成 unsupported 并写替代做法。',
                ));
            } else {
                usort($custom, static fn (int $a, int $b): int => $items[$b]['confidence'] <=> $items[$a]['confidence']);
                foreach (array_slice($custom, $limit) as $idx) {
                    $items[$idx]['solution'] = CapabilityCatalog::UNSUPPORTED;
                    $items[$idx]['reason'] = mb_substr('超出自定义页面上限，暂不做页面。'.$items[$idx]['reason'], 0, 300);
                    unset($items[$idx]['page']);
                }
                $validation->add(ValidationIssue::warning('fit.custom_pages_truncated', "自定义页面超过上限 {$limit} 个，多出的已改判。", 'items'));
            }
        }

        return [
            'value' => [
                'items' => array_values($items),
                'summary' => mb_substr(trim((string) ($json['summary'] ?? '')), 0, 500),
            ],
            'validation' => $validation,
        ];
    }

    /**
     * 给前端的匹配表。
     *
     * @return array<string, mixed>
     */
    public function view(AiGenSession $session): array
    {
        $record = $this->current($session);
        $pages = CustomPage::query()->where('session_id', $session->id)->orderBy('id')->get()->keyBy('point_key');
        $items = [];
        foreach ((array) ($record?->items ?? []) as $item) {
            $page = $pages[$item['point_key']] ?? null;
            $items[] = $item + [
                'solution_label' => CapabilityCatalog::label((string) $item['solution']),
                'custom_page' => $page?->present(),
            ];
        }

        return [
            'enabled' => self::enabled(),
            'status' => $record?->status,
            'summary' => $record?->summary,
            'error' => $record?->error,
            'runs' => (int) ($record?->runs ?? 0),
            'items' => $items,
            'solutions' => array_map(static fn (string $k): array => ['value' => $k, 'label' => CapabilityCatalog::label($k)], CapabilityCatalog::ALL),
            'counts' => self::counts($items),
        ];
    }

    /** @param list<array<string, mixed>> $items */
    private static function counts(array $items): array
    {
        $counts = ['total' => count($items), 'standard' => 0, 'custom_page' => 0, 'unsupported' => 0];
        foreach ($items as $i) {
            $s = (string) $i['solution'];
            if ($s === CapabilityCatalog::CUSTOM_PAGE) {
                $counts['custom_page']++;
            } elseif ($s === CapabilityCatalog::UNSUPPORTED) {
                $counts['unsupported']++;
            } else {
                $counts['standard']++;
            }
        }

        return $counts;
    }

    /** 给只有蓝图的地方用（测试） */
    public static function digest(Blueprint $blueprint): string
    {
        return BlueprintDigest::text($blueprint);
    }
}
