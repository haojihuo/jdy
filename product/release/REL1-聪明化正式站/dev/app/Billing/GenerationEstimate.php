<?php

namespace App\Billing;

use App\Domain\Expert\ExpertTeam;
use App\Domain\Expert\KnowledgePack;
use App\Domain\Expert\OutlinePhase;
use App\Domain\Generation\Artifacts\GenericDataFlows;
use App\Domain\Generation\Artifacts\PageBuilder;
use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Stages\ArtifactsService;
use App\Models\AiGenSession;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 目录确认之前的预计点数：从「确认生成」到自检完大约要花多少，本月剩的够不够。
 *
 * 只是提示，不拦人：真正的拦截在 PlanGate。额度问不到就当不知道，目录照常给。
 */
final class GenerationEstimate
{
    public function __construct(private readonly QuotaService $quota) {}

    /**
     * 没有表单、或者字段已经生成过了回 null —— 这时候再报预计点数没有意义。
     *
     * @return array{points: int, remaining: float|null, enough: bool}|null
     */
    public function for(int $companyId, Blueprint $blueprint): ?array
    {
        $forms = count($blueprint->formColumns());

        if ($forms === 0 || $blueprint->forms() !== []) {
            return null;
        }

        $points = $this->pointsFor($forms);
        $remaining = $this->remaining($companyId);

        return ['points' => $points, 'remaining' => $remaining, 'enough' => $remaining === null || $remaining >= $points];
    }

    /** 从确认目录到自检完，这么多张表单大约多少点 */
    public function pointsFor(int $forms): int
    {
        if ($forms <= 0) {
            return 0;
        }

        // F4（HK4 N8）：每张表单之外还有一笔和张数关系不大的固定开销（看板 / 驾驶舱设计、报表、打印模板），
        // 原来只按张数乘，17 张估 102 点、实际 148.76 点（偏低 46%）。加上起步点数：17 张约 152 点
        return (int) ceil(max(0.0, (float) config('ai_generation.estimate.points_base', 50))
            + $forms * max(0.0, (float) config('ai_generation.estimate.points_per_form', 6)));
    }

    /** 大约几分钟（按半分钟取整） */
    public static function minutesFor(int $forms): float
    {
        $base = max(0.0, (float) config('ai_generation.estimate.minutes_base', 1));
        $speed = max(1.0, (float) config('ai_generation.estimate.forms_per_minute', 15));

        return round(($base + max(0, $forms) / $speed) * 2) / 2;
    }

    /**
     * 生成后会有几个页面：表单 + 总驾驶舱 + 业务域看板 + 统计页（每条报表一个）。
     * 按蓝本报表能挂上哪几张表单预估，不调模型；没有专家资料时按通用报表的条数估。
     *
     * @param  Blueprint|array<int, array{name?: string, module?: string, key?: string}>  $forms  目录，或打算建的表单
     * @return array{forms: int, flows: int, dashboards: int, aggregates: int, pages: int}
     */
    public static function pagesFor(Blueprint|array $forms, KnowledgePack $pack): array
    {
        $forms = $forms instanceof Blueprint ? $forms->formColumns() : $forms;
        $count = count($forms);
        $names = array_flip(array_map(static fn (array $f): string => (string) ($f['name'] ?? ''), $forms));
        $keys = array_flip(array_map(static fn (array $f): string => (string) ($f['key'] ?? ''), $forms));
        $moduleOf = [];

        foreach ($forms as $form) {
            $moduleOf[(string) ($form['name'] ?? '')] = (string) ($form['module'] ?? '');
        }

        $modules = [];
        $flows = 0;

        foreach ($pack->dataFlows() as $flow) {
            $source = (string) ($flow['source']['form_key'] ?? '');
            $name = (string) ($pack->form($source)['name'] ?? $flow['source']['form_name'] ?? '');

            if (isset($keys[$source]) || ($name !== '' && isset($names[$name]))) {
                $flows++;
                $modules[$moduleOf[$name] ?? $source] = true;
            }
        }

        if ($pack->isEmpty() && $count > 0) {
            // 通用模式：有分类下拉的单据各推一条，大多数表单都有
            $flows = min(GenericDataFlows::limitFor($count), (int) ceil($count * 0.6));
            $modules = array_flip(array_slice(array_values(array_unique(array_filter(array_column($forms, 'module')))), 0, $flows));
        }

        $flows = min($flows, ArtifactsService::dataFlowLimit($count));
        $aggregates = min($flows, PageBuilder::MAX_AGGREGATE_PAGES);
        $domains = count($modules) >= 2 ? min(count($modules), PageBuilder::MAX_DOMAIN_DASHBOARDS, $flows) : 0;
        $dashboards = $flows > 0 ? 1 + $domains : 0;

        return ['forms' => $count, 'flows' => $flows, 'dashboards' => $dashboards, 'aggregates' => $aggregates, 'pages' => $count + $dashboards + $aggregates];
    }

    /**
     * 目录确认卡上的三档（product/45 S6）：精简 / 标准 / 完整各建几张、几个页面、约多少点、几分钟。
     * 当前这一档按真实目录算，另外两档按蓝本规则现算（不调模型）。客户说死了张数、或已经生成过字段时是 null。
     *
     * @return array{current: string, chosen: string|null, reason: string, options: list<array<string, mixed>>}|null
     */
    public function tiers(AiGenSession $session, Blueprint $blueprint): ?array
    {
        $scale = $blueprint->get('outline_scale');

        if (! $session->isStudio() || ! is_array($scale) || ! in_array($scale['size'] ?? '', OutlinePhase::SIZES, true)
            || $blueprint->formColumns() === [] || $blueprint->forms() !== []) {
            return null;
        }

        $pack = ExpertTeam::pack($session, $blueprint);
        $remaining = $this->remaining((int) $session->company_id);
        $options = [];

        foreach (OutlinePhase::SIZES as $size) {
            $forms = $size === $scale['size'] ? $blueprint->formColumns() : OutlinePhase::plan($session, $blueprint, $pack, null, $size)->planned();
            $pages = self::pagesFor($forms, $pack);
            $points = $this->pointsFor($pages['forms']);
            $options[] = [
                'size' => $size,
                'label' => ['lite' => '精简', 'standard' => '标准', 'full' => '完整'][$size],
                'forms' => $pages['forms'],
                'pages' => $pages['pages'],
                'dashboards' => $pages['dashboards'],
                'aggregates' => $pages['aggregates'],
                'points' => $points,
                'minutes' => self::minutesFor($pages['forms']),
                'enough' => $remaining === null || $remaining >= $points,
            ];
        }

        return [
            'current' => (string) $scale['size'],
            'chosen' => $scale['chosen'] ?? null,
            'reason' => (string) ($scale['reason'] ?? ''),
            'remaining' => $remaining,
            'options' => $options,
        ];
    }

    /** 不限额、开了余额续用、没开判额、问不到，都是 null */
    public function remaining(int $companyId): ?float
    {
        $unknown = 'ai_estimate:unknown:'.$companyId;

        // 额度服务刚刚没问到：一分钟内不再等它，别让打开目录跟着卡
        if (Cache::get($unknown) !== null) {
            return null;
        }

        try {
            $summary = $this->quota->summary($companyId);
        } catch (Throwable $e) {
            Log::warning('ai.estimate.quota_failed', ['company_id' => $companyId, 'error' => mb_substr($e->getMessage(), 0, 300)]);

            return null;
        }

        if (($summary['plan_available'] ?? true) === false) {
            Cache::put($unknown, 1, 60);
        }

        return $summary['enforced'] && $summary['remaining'] >= 0 ? (float) $summary['remaining'] : null;
    }
}
