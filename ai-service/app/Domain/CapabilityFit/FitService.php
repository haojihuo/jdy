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

        // 复测 F8 · G4：匹配表只能写蓝本里真有的（「手写签名」「工程主管审批节点」「推送提醒」都没配却写成能满足）——对不上的照实标「这次还没做」
        $items = self::reconcile($outcome['value']['items'], $blueprint, \App\Domain\Generation\Followthrough\SaidParse::intent((string) $session->intent_text, $blueprint));
        $marked = count(array_filter($items, static fn (array $i): bool => ($i['pending'] ?? false) === true));
        // 复测 F10 · G4：状态行、能力匹配摘要、回复末尾三处数目取同一份去重后的「未完成清单」
        try {
            $unmetLines = \App\Domain\Generation\Followthrough\Followthrough::unmet(\App\Domain\Generation\Followthrough\SaidParse::intent((string) $session->intent_text, $blueprint), $blueprint);
            $short = count(\App\Domain\Generation\Followthrough\Followthrough::combined($unmetLines, self::pendingLinesFrom($items, $unmetLines)));
        } catch (Throwable) {
            $short = $marked;
        }
        if ($marked > 0 || $short > 0) {
            // 模型写的摘要（「13 个用平台标准能力满足」）按核对后的结果补一句
            $outcome['value']['summary'] = mb_substr(trim((string) $outcome['value']['summary']).'（核对蓝本：这次还有 '.max($short, $marked).' 项没配上'.($marked > 0 ? '，已在表里标「这次还没做」' : '').'，见回复末尾。）', 0, 500);
        }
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
        // 复测 F7 · G4：「全部用标准能力满足」只在这次真的都配上了时说；有没配上的（「偏差关闭后自动生成 CAPA」），照实说还差几项
        // 复测 F8 · G4：有自定义页面时也要说还差几项没配好（以前 match 先命中自定义页面就不提了）
        // 复测 F10 · G4：数目就是上面那份去重后的清单，和摘要、回复末尾一样
        $short = max($short, $marked);
        TurnContext::statusDone('fit', '能力匹配完成：'.count($items).' 个需求点'
            .($custom > 0 ? "，{$custom} 个需要自定义页面" : '')
            .($short > 0 ? "，{$short} 项这次还没配好（见回复末尾）" : ($custom > 0 ? '' : '，全部用标准能力满足')));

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
            // 复测 F14（HK14 · N2）：「X 怎样了自动生成 Y」是平台自带的单据生成规则，不用做自定义页面（以前写了一份需求书）
            if ($solution === CapabilityCatalog::CUSTOM_PAGE && self::docRulePoint($point)) {
                $solution = CapabilityCatalog::BUILTIN;
                $item['reason'] = '单据生成规则是平台自带的：一张单做完（审批通过，或在列表上勾选后点「生成」）生成下一张，能按条件、带上前一张的内容，不用做自定义页面。';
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

    public const PENDING_MARK = '（这次还没做）';

    /**
     * 复测 F21（HK21 · S1）：模型复述的需求点核不过时，拿客户原话（含答卡）再核一次：
     * 原话里说到同一个人的审批要求——以原话的核对结果为准（原话核得过就不算没做到）；
     * 原话里没说到这个人——金额门槛认不准是复述的措辞问题，不判；确实缺人 / 只在一档的照旧判。
     *
     * @param  array<string, mixed>  $wish
     * @param  array<string, mixed>  $c
     */
    public static function customerAgrees(Blueprint $blueprint, array $wish, array $c, string $intent): bool
    {
        $related = [];
        foreach (\App\Domain\Generation\Followthrough\ApprovalWish::wishes($intent) as $w) {
            foreach ((array) $w['roles'] as $r) {
                foreach ((array) $wish['roles'] as $mine) {
                    if ((string) $r !== '' && (string) $mine !== '' && (str_contains((string) $r, (string) $mine) || str_contains((string) $mine, (string) $r))) {
                        $related[] = $w;
                        continue 3;
                    }
                }
            }
        }
        if ($related === []) {
            return ($c['tier_unsure'] ?? false) !== true;
        }
        foreach ($related as $w) {
            $rc = \App\Domain\Generation\Followthrough\ApprovalWish::check($blueprint, $w, [], false, true);
            if ($rc['status'] === 'unmet' || ($rc['tier_unsure'] ?? false) === true || ($rc['tier_partial'] ?? false) === true) {
                return true;
            }
        }

        return false;
    }

    /** 复测 F14（HK14 · N2）：需求点就是一条单据生成规则（没夹着推送、打电话、识别这类平台做不到的） */
    public static function docRulePoint(string $point): bool
    {
        return \App\Domain\Requirements\RequirementParser::ruleIntent(str_replace(['，', ','], '', $point))
            && preg_match('/推送|短信|电话|微信|邮件|摄像|识别|扫码|定位|地图|大屏|拖拽|日历视图|甘特/u', $point) !== 1;
    }

    /**
     * 拿蓝本对一遍：说能用标准能力满足、但蓝本里其实没配上的，在需求点前标「（这次还没做）」、理由写清楚还差什么。
     * 只核对能从蓝本看出来的几类：手写签名 / 签字、审批要某个角色、提醒推送、超时预警、按某维度统计。
     *
     * @param  list<array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    public static function reconcile(array $items, Blueprint $blueprint, string $intent = ''): array
    {
        $flows = array_values($blueprint->approvalFlows());
        $reports = json_encode([array_map(static fn ($f): string => is_array($f) ? (string) ($f['name'] ?? '') : '', $blueprint->dataFlows()),
            array_map(static fn (array $c): string => (string) ($c['name'] ?? ''), array_filter($blueprint->columns(), static fn (array $c): bool => in_array($c['node_type'] ?? '', ['aggregate', 'dashboard'], true)))], JSON_UNESCAPED_UNICODE) ?: '';

        foreach ($items as &$item) {
            $point = (string) $item['point'];
            if (str_starts_with($point, self::PENDING_MARK) || in_array($item['solution'], [CapabilityCatalog::CUSTOM_PAGE, CapabilityCatalog::UNSUPPORTED], true)) {
                continue;
            }
            $missing = null;
            // 模型常把「含手写签名」「含工程主管审批节点」「靠消息推送提醒」写在理由里，需求点和理由一起核对
            $said = $point.' '.(string) $item['reason'];

            // 复测 F15（HK15 · S-B1）：✓ 要锚定到这次真建了的单据 / 审批——
            //  ① 需求点说的单据是目录这次没建的（表数限制放进了「可以继续加」）→ 没做到；
            //  ② 判成「流程表单（审批）」的，指向的单据里要真有一条审批流程；
            //  ③ 指向的单据一张都不在这次的系统里 → 没做到
            if ($missing === null && ($gone = \App\Domain\Generation\Followthrough\Followthrough::trimmedForms($blueprint, $point, false)) !== []) {
                $missing = '「'.$gone[0]['name'].'」这次没建（'.(($gone[0]['why'] ?? '') === 'removed' ? '目录里去掉了' : '目录限了表数，放进了「可以继续加」').'）';
            }
            if ($missing === null && $item['solution'] === CapabilityCatalog::FLOW_FORM) {
                $flowKeys = array_map(static fn ($f): string => is_array($f) ? (string) ($f['__columnKey'] ?? '') : '', $flows);
                // 复测 F17（HK17 · G-A1 / B-G1）：「指向的单据上没有审批流程」以前在 targets 为空 / 不是单据时也会说，审批明明有——
                // 只有 targets 认得出是哪几张单据、而它们确实都没有审批时才说；认不出的交给下面的审批要求核对
                $formKeys = array_map(static fn (array $c): string => (string) ($c['key'] ?? ''), $blueprint->formColumns());
                $known = array_values(array_intersect(array_map('strval', (array) ($item['targets'] ?? [])), $formKeys));
                if ($flows === []) {
                    $missing = '这套系统里还没有审批流程';
                } elseif ($known !== [] && array_intersect($known, $flowKeys) === []) {
                    $missing = '「'.implode('」「', array_map(static fn (string $k): string => (string) ($blueprint->findColumn($k)['name'] ?? $k), $known)).'」上没有审批流程';
                }
            }
            if ($missing === null && (array) ($item['targets'] ?? []) !== []) {
                $keys = array_map(static fn (array $c): string => (string) ($c['key'] ?? ''), $blueprint->columns());
                if (array_intersect(array_map('strval', (array) $item['targets']), $keys) === []) {
                    $missing = '对应的单据这次没建';
                }
            }

            // 复测 F11 自测（会话 79）：「工单打印出来给车主签字后归档」是纸上签字，不是系统里的签名，不能判没做到
            // 复测 F13（HK13 阻塞⑤）：「作业票打印签发与现场签收留档」——打印出来现场签收是纸上签，平台的做法就是打印模板；理由里写「打印…供现场签字」也一样
            // 复测 F13（HK13 会话 83）：「每月盘点一次…差异只记录不调账」——客户没说签字，是模型理由里写了「签字确认」，被判缺签名。
            // 签名只按客户的话（需求点）核，理由里的不算（原则：维度、要求只从客户的话取）
            // 复测 F16（HK16 · B-G3）：「护士长签字就行」是审批，按审批核，不当手写签名
            if (preg_match('/手写签名|签名|签字/u', $point) === 1 && ! \App\Domain\Generation\Followthrough\ApprovalWish::approvalSign($point) && ! self::paperSignature($point) && ! self::paperSignature($said) && ! self::signed($blueprint, $flows, self::signer($point))) {
                $who = self::signer($point);
                $missing = $who !== null ? '审批节点和表单里都还没有「'.$who.'」的签字' : '审批节点和表单里都还没有「手写签名」/ 签字';
            }
            // 复测 F10 · 轻微：「形成库存结存」——没有库存台账 / 库存报表就不算满足
            if ($missing === null && preg_match('/库存|结存/u', $point) === 1 && ! self::hasName($blueprint, '/库存|结存/u')) {
                $missing = '这次没有做库存台账（库存结存）';
            }
            if ($missing === null && preg_match('/审批|审核|签批|批准|把关|确认|批|(?:'.\App\Domain\Generation\Followthrough\ApprovalWish::VERB.')/u', $said) === 1) {
                // 复测 F11 · 阻塞②：角色按通用职务后缀认、金额档位也核（「超过3000元要门店店长审批」实际是 5000/1000 部门负责人 + 总经理，不能判满足）。
                // 先认需求点本身（客户的话），认不出再连理由一起认；只有确定没做到才标「这次还没做」
                // 复测 F13 · 核对层加固：审批要求只从客户的话（需求点）取，模型理由里写的角色不拿来判 ✗
                foreach (\App\Domain\Generation\Followthrough\ApprovalWish::wishes($point) as $wish) {
                    $c = \App\Domain\Generation\Followthrough\ApprovalWish::check($blueprint, $wish, [], false, true);
                    // 复测 F17（HK17 · G-A1）：金额门槛没认准的，匹配表也不能判「满足」
                    // 复测 F18（原则 P1）：审批人只在其中一档、这句又没说金额（tier_partial）也不能判满足
                    if ($c['status'] === 'unmet' || ($c['tier_unsure'] ?? false) === true || ($c['tier_partial'] ?? false) === true) {
                        // 复测 F21（HK21 · S1）：需求点是模型写的复述（「未达一千元配送主管批」），不能单拿它判没做到——
                        // 客户原话（含答卡）里说到同一个人的要求核得过，就以客户原话为准
                        if ($intent !== '' && ! self::customerAgrees($blueprint, $wish, $c, $intent)) {
                            continue;
                        }
                        $missing = $c['why'];
                        break;
                    }
                }
            }
            if ($missing === null && preg_match('/消息推送|推送/u', $said) === 1) {
                // 生成不会替客户配消息推送；蓝本里已有对应的预警报表时照实改成「用预警报表看」
                $head = preg_quote(mb_substr((string) preg_replace('/^[^\x{4e00}-\x{9fa5}]+/u', '', $point), 0, 2), '/');
                if ($head !== '' && preg_match('/"([^"]*'.$head.'[^"]{0,12}(?:预警|到期|超时|超期|逾期|临期)[^"]*)"/u', $reports, $hit) === 1) {
                    $item['solution'] = CapabilityCatalog::DATA_FACTORY;
                    $item['reason'] = mb_substr('已做预警报表「'.$hit[1].'」，在看板上看；平台消息推送这次没有替您配，要推送请在平台「消息推送」里自己设。', 0, 300);

                    continue;
                }
                // 复测 F13 · 核对层加固：只是模型理由里写了「靠推送」、客户自己没说要推送 / 提醒的，不判「这次还没做」
                if (preg_match('/推送|提醒|通知|预警|催办/u', $point) === 1) {
                    $missing = '这次没有替您配消息推送（推送要在平台「消息推送」里自己设），也没有对应的预警报表';
                }
            }
            if ($missing === null && preg_match('/提醒|预警|催办/u', $point) === 1) {
                $head = preg_quote(mb_substr((string) preg_replace('/^[^\x{4e00}-\x{9fa5}]+/u', '', $point), 0, 2), '/');
                // 复测 F12（会话 82）：名字前两个字对不上、但有同一件事的预警报表（「压力容器定期检验」↔「特种设备检验到期预警」）不判没做
                if ($head === '' || (preg_match('/'.$head.'[^"]{0,12}(?:预警|到期|超时|超期|逾期|临期)|(?:预警|到期|超时|超期|逾期|临期)[^"]{0,12}'.$head.'/u', $reports) !== 1
                    && ! \App\Domain\Generation\Followthrough\Followthrough::warnedIn((string) preg_replace('/(?:到期|定期|提醒|预警|催办|快到期|要提醒).*$/u', '', $point) ?: $point, $reports))) {
                    $missing = '这次没有做对应的预警报表';
                }
            }
            if ($missing === null) {
                // 复测 F12（HK12 阻塞③）：统计维度只从需求点（客户的话）拆，不从模型写的理由拆——
                // 理由「…按条件标色，满足统计查看」被拆出维度「条件标色」「满足」，冤枉了已经建好的按仓库类型 / 出库类型统计
                foreach (\App\Domain\Generation\Followthrough\Followthrough::statWishes($point) as [, $dims]) {
                    $absent = array_values(array_filter($dims, static fn (string $d): bool => ! \App\Domain\Generation\Followthrough\Followthrough::groupedBy($blueprint, $d)));
                    if ($absent !== []) {
                        $missing = '报表和看板里还没有按「'.implode('」「', $absent).'」分的统计';
                        break;
                    }
                }
            }

            if ($missing !== null) {
                $item['orig_reason'] ??= (string) $item['reason'];
                $item['point'] = mb_substr(self::PENDING_MARK.$point, 0, 200);
                $item['reason'] = mb_substr('能用'.CapabilityCatalog::label((string) $item['solution']).'做，但'.$missing.'。补上要再跟我说一句。', 0, 300);
                $item['targets'] = [];
                $item['pending'] = true;
                $item['missing'] = $missing;
            }
        }
        unset($item);

        // 复测 F11 · 原则③：客户原话里点了角色 / 金额档位的审批要求，蓝本里确定没做到的——匹配表里说到它的那一条不能判「满足」
        foreach (\App\Domain\Generation\Followthrough\ApprovalWish::wishes($intent) as $wish) {
            $c = \App\Domain\Generation\Followthrough\ApprovalWish::check($blueprint, $wish, [], false, true);
            if ($c['status'] !== 'unmet' && ($c['tier_unsure'] ?? false) !== true && ($c['tier_partial'] ?? false) !== true) {
                continue;
            }
            $keys = array_values(array_filter([...$wish['roles'], ($wish['number'] ?? null) !== null ? \App\Domain\Generation\Followthrough\ApprovalWish::fmt((float) $wish['number']) : '']));
            foreach ($items as &$item) {
                $said = (string) $item['point'].' '.(string) $item['reason'];
                if (($item['pending'] ?? false) === true || in_array($item['solution'], [CapabilityCatalog::CUSTOM_PAGE, CapabilityCatalog::UNSUPPORTED], true)) {
                    continue;
                }
                if (array_filter($keys, static fn (string $k): bool => $k !== '' && str_contains($said, $k)) === []) {
                    continue;
                }
                $item['orig_reason'] ??= (string) $item['reason'];
                $item['point'] = mb_substr(self::PENDING_MARK.(string) $item['point'], 0, 200);
                $item['reason'] = mb_substr('能用'.CapabilityCatalog::label((string) $item['solution']).'做，但'.$c['why'].'。补上要再跟我说一句。', 0, 300);
                $item['targets'] = [];
                $item['pending'] = true;
                $item['missing'] = $c['why'];
            }
            unset($item);
        }

        return $items;
    }

    /**
     * 复测 F11：匹配表是建系统时算的，之后改过系统（加了预警报表、改了审批）就旧了。
     * 拿现在的蓝本重核一遍：先把「这次还没做」的标记撤掉、理由换回原来的，再走 reconcile。
     *
     * @param  list<array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    public static function recheck(array $items, Blueprint $blueprint, string $intent = ''): array
    {
        foreach ($items as &$item) {
            if (! is_array($item) || ($item['pending'] ?? false) !== true) {
                continue;
            }
            if (str_starts_with((string) $item['point'], self::PENDING_MARK)) {
                $item['point'] = mb_substr((string) $item['point'], mb_strlen(self::PENDING_MARK));
            }
            if (isset($item['orig_reason'])) {
                $item['reason'] = (string) $item['orig_reason'];
            }
            unset($item['pending'], $item['missing']);
        }
        unset($item);

        return self::reconcile(array_values(array_filter($items, 'is_array')), $blueprint, $intent);
    }

    /**
     * 匹配表里标了「这次还没做」、生成回复的「还没做到」里又没说到的，一条一句话（两边对得上）。
     *
     * @param  list<string>  $unmet  Followthrough::unmet 已经列出的
     * @return list<string>
     */
    public function pendingLines(AiGenSession $session, array $unmet, bool $grounded = true): array
    {
        $items = (array) ($this->current($session)?->items ?? []);
        $source = (string) $session->intent_text;
        // 复测 F11（会话 78 #106 后）：匹配表是建系统时的，之后加了预警报表、改了审批人，再拿老结论列「还没做到」就是冤枉
        try {
            $latest = $this->blueprints->latest($session);
            $items = self::recheck($items, $latest, \App\Domain\Generation\Followthrough\SaidParse::intent((string) $session->intent_text, $latest));
            $source .= "\n".implode("\n", \App\Domain\Generation\Followthrough\Followthrough::adopted($latest));
        } catch (Throwable) {
        }
        // 复测 F20（HK20 · G-1）：能力匹配时模型自己补的需求点（「证书到期预警」客户没说过）不能当成「您提过或选过」：
        // 按和客户原话 / 卡上答案对得上的程度分开，$grounded = false 时只给补的那几条
        $items = array_values(array_filter($items, static fn ($item): bool => is_array($item) && self::groundedIn((string) ($item['point'] ?? ''), $source) === $grounded));

        return self::pendingLinesFrom($items, $unmet);
    }

    /** 复测 F20（HK20 · G-1）：这个需求点是不是客户说过 / 选过的（需求点里一半以上的两字词在原话或卡上答案里出现过） */
    public static function groundedIn(string $point, string $source): bool
    {
        $point = (string) preg_replace('/^'.preg_quote(self::PENDING_MARK, '/').'/u', '', $point);
        $chars = mb_str_split((string) preg_replace('/[^\x{4e00}-\x{9fa5}]/u', '', $point));
        $grams = [];
        for ($i = 0; $i + 1 < count($chars); $i++) {
            $grams[$chars[$i].$chars[$i + 1]] = true;
        }
        if (count($grams) < 2) {
            return true;
        }
        $hit = count(array_filter(array_keys($grams), static fn (string $g): bool => str_contains($source, $g)));

        return $hit / count($grams) >= 0.5;
    }

    /** @return list<string> */
    public static function pendingLinesFrom(array $items, array $unmet): array
    {
        $said = implode("\n", $unmet);
        $out = [];
        foreach ($items as $item) {
            if (($item['pending'] ?? false) !== true) {
                continue;
            }
            $missing = (string) ($item['missing'] ?? '');
            preg_match_all('/「([^」]+)」/u', $missing, $m);
            if ($m[1] !== [] && array_filter($m[1], static fn (string $t): bool => ! str_contains($said, $t)) === []) {
                continue;
            }
            $out[] = '「'.mb_substr(mb_substr((string) $item['point'], mb_strlen(self::PENDING_MARK)), 0, 30).'」：'.$missing.'。';
        }

        return $out;
    }

    /**
     * 审批节点开了手写签名，或者表单里有签名 / 签字项。
     * 复测 F10 · 轻微：点了是谁签（「质检员签字」）就要对得上这个人——「车主签字」那一项不能顶「质检员签字」。
     */
    private static function signed(Blueprint $blueprint, array $flows, ?string $who = null): bool
    {
        $stem = $who === null ? null : mb_substr($who, 0, 2);
        foreach ($flows as $flow) {
            foreach ($flow['flow']['nodes'] ?? [] as $node) {
                if (($node['signature']['enabled'] ?? false) === true
                    && ($stem === null || str_contains((string) ($node['name'] ?? '').(string) ($node['approver']['memberFieldLabel'] ?? ''), $stem))) {
                    return true;
                }
            }
        }
        foreach ($blueprint->formColumns() as $c) {
            foreach ($blueprint->fields((string) $c['key']) as $f) {
                $label = (string) ($f['label'] ?? '');
                if (preg_match('/签名|签字/u', $label) === 1 && in_array((string) ($f['type'] ?? ''), ['image_upload', 'signature', 'attachment'], true)
                    && ($stem === null || str_contains($label, $stem))) {
                    return true;
                }
            }
        }

        return false;
    }

    /** 「派工单完工后由质检员签字确认」→ 质检员；没点人返回 null（车主 / 客户签字照样认人） */
    /** 打印出来 / 纸上签字（车主、客户在打印件上签），平台里不需要签名项 */
    public static function paperSignature(string $text): bool
    {
        foreach (preg_split('/[。；;！!\n]+/u', $text) ?: [] as $sentence) {
            if (preg_match('/签字|签名|签收|签发|签认|签章|盖章/u', $sentence) === 1 && preg_match('/打印|纸质|纸上|打出来|打单|签收联|回执/u', $sentence) === 1) {
                return true;
            }
        }

        return false;
    }

    private static function signer(string $point): ?string
    {
        if (preg_match('/([\x{4e00}-\x{9fa5}]{2,5}?)(?:要|需|需要|来|亲自|现场)?(?:手写)?(?:签字|签名)/u', $point, $m) !== 1) {
            return null;
        }
        $who = (string) preg_replace('/^.*(?:由|让|请|经|要|需|后|并|和|的|给|交给|出来)/u', '', $m[1]);

        return mb_strlen($who) >= 2 && preg_match('/(员|长|主管|经理|主任|师|车主|客户|业主|负责人|人)$/u', $who) === 1 ? $who : null;
    }

    private static function hasName(Blueprint $blueprint, string $pattern): bool
    {
        foreach ($blueprint->columns() as $c) {
            if (preg_match($pattern, (string) ($c['name'] ?? '')) === 1) {
                return true;
            }
        }
        foreach ($blueprint->dataFlows() as $f) {
            if (is_array($f) && preg_match($pattern, (string) ($f['name'] ?? '')) === 1) {
                return true;
            }
        }

        return false;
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
        $stored = (array) ($record?->items ?? []);
        // 复测 F11：表是建系统时算的；给客户看时拿现在的蓝本重核一遍「这次还没做」，改好了的不再挂着，没做到的不显示「满足」
        try {
            if ($stored !== [] && ($record?->status ?? null) === CapabilityFitRecord::DONE) {
                $latest = $this->blueprints->latest($session);
                $stored = self::recheck($stored, $latest, \App\Domain\Generation\Followthrough\SaidParse::intent((string) $session->intent_text, $latest));
            }
        } catch (Throwable) {
        }
        foreach ($stored as $item) {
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
        $counts = ['total' => count($items), 'standard' => 0, 'custom_page' => 0, 'unsupported' => 0, 'pending' => 0];
        foreach ($items as $i) {
            $s = (string) $i['solution'];
            if (($i['pending'] ?? false) === true) {
                $counts['pending']++;
            } elseif ($s === CapabilityCatalog::CUSTOM_PAGE) {
                $counts['custom_page']++;
            } elseif ($s === CapabilityCatalog::UNSUPPORTED) {
                $counts['unsupported']++;
            } else {
                $counts['standard']++;
            }
        }

        if ($counts['pending'] === 0) {
            unset($counts['pending']);
        }

        return $counts;
    }

    /** 给只有蓝图的地方用（测试） */
    public static function digest(Blueprint $blueprint): string
    {
        return BlueprintDigest::text($blueprint);
    }
}
