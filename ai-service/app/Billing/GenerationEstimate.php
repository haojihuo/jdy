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
    public function for(int $companyId, Blueprint $blueprint, ?AiGenSession $session = null): ?array
    {
        $forms = count($blueprint->formColumns());

        if ($forms === 0 || $blueprint->forms() !== []) {
            return null;
        }

        $points = $this->pointsFor($forms, $session);
        $remaining = $this->remaining($companyId);

        return ['points' => $points, 'remaining' => $remaining, 'enough' => $remaining === null || $remaining >= $points] + self::modeKey();
    }

    /**
     * 从确认目录到自检完，这么多张表单大约多少点。
     *
     * 复测 F5 · G3：有行业专家和没专家（通用模式）差得多 —— 专家包的看板、报表、打印模板设计是一笔大的固定开销，
     * 字段也多；通用模式字段走快模型、报表少。实测（账本）：
     *   专家：17 张 148.76 / 133，18 张约 133，40 张约 240 → 60 + 4.4×张数（17 张 135，18 张 140，40 张 236）
     *   通用：8 张 50.07（8 次字段约 27 点，其余 4 次约 23 点）→ 20 + 3.8×张数（8 张 51）
     * 复测 F6 · G3：60 的底数对小系统太高（4 张估 78、实扣 31.62，−59%）。按 HK4–HK7 四次流水线实扣重新拟合：
     *   专家 4 张 31.62（HK7 会话 68）、17 张 148.76（HK4 会话 64）、18 张 133.07（HK5 会话 65）；通用 8 张 50.07（HK6 会话 67）
     *   专家 → 8 + 7.0×张数：4 张 36（+14%）、17 张 127（−15%）、18 张 134（+1%）；12-15 的 40 张约 240 → 288（+20%，老流水线，仅参考）
     *   通用 → 20 + 3.8×张数不变：8 张 51（+1%）
     * 复测 F10：通用 20 + 3.8 在 F9 以后偏低（会话 76 估 58、实扣 77.84，+34%）——F9 起流水线多了能力匹配、需求书、
     * 生成规则这几次调用，每张字段也更长。按 HK4–HK10 七次流水线实扣（账本按 ref 分段，全是 scene=generate）重新拟合：
     *   通用（5 次）：4 张 36.06（会话 70）、8 张 50.07（会话 67，F9 前）、8 张 59.30（会话 74）、9 张 65.16（会话 72）、10 张 77.84（会话 76）
     *   → 12 + 6.0×张数：36（−0%）、60（+20%）、60（+1%）、66（+1%）、72（−8%）
     *   专家（3 次）：8 + 7.0×张数不变：+14% / −15% / +1%
     * 按会话类型（专家 / 通用）分开有用：同张数专家每张多约 1 点（看板 / 打印模板设计）。按行业：通用的药品 / 物业 / 物业 / 汽修
     * 都在 ±10% 内，只有设备点检（会话 67）+20%——它是 F9 前的流水线（没有能力匹配、需求书那几次调用），不是行业差别；
     * 每个行业只有 1–2 次，不单独分。
     * 不传会话时按专家口径（偏保守）。
     */
    public function pointsFor(int $forms, ?AiGenSession $session = null): int
    {
        if ($forms <= 0) {
            return 0;
        }

        // FXQ：统一点数模式下，搭系统按价目表「每张表单 N 点、起步 M 点」开工冻结（PointsGate::begin），
        // 预计也按同一张价目表报，确认卡说的就是开工时要冻结的数，不再用 token 口径的估算
        if (PointsGate::enabled()) {
            try {
                return app(PointsGate::class)->buildPoints($forms);
            } catch (Throwable $e) {
                Log::warning('ai.estimate.points_price_failed', ['error' => mb_substr($e->getMessage(), 0, 200)]);
            }
        }

        $generic = $session !== null && self::isGeneric($session);
        $base = $generic ? config('ai_generation.estimate.generic_points_base', 12) : config('ai_generation.estimate.points_base', 60);
        $per = $generic ? config('ai_generation.estimate.generic_points_per_form', 6.0) : config('ai_generation.estimate.points_per_form', 4.4);

        return (int) ceil(max(0.0, (float) $base) + $forms * max(0.0, (float) $per));
    }

    /** 没挂行业专家（通用模式）：和 ModifyService::catalogs 同一个判断 */
    public static function isGeneric(AiGenSession $session): bool
    {
        try {
            return $session->knowledgePack()->isEmpty() || ($session->isStudio() && ExpertTeam::lead($session) === null);
        } catch (Throwable) {
            return false;
        }
    }

    /** points = 统一点数（剩余是「现在可用」，含买的点）；quota = 老的月度算力点额度 */
    public static function mode(): string
    {
        return PointsGate::enabled() ? 'points' : 'quota';
    }

    /** 点数模式才多带 mode = points（前端据此把「本月还剩」说成「现在可用」）；老口径返回形状不变 @return array<string, string> */
    private static function modeKey(): array
    {
        return PointsGate::enabled() ? ['mode' => 'points'] : [];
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
            $points = $this->pointsFor($pages['forms'], $session);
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
        ] + self::modeKey();
    }

    /** 不限额、开了余额续用、没开判额、问不到，都是 null */
    public function remaining(int $companyId): ?float
    {
        // FXQ：统一点数模式下老的「算力点」只记不限（billing 把 ai_points 当成本账），剩余要问点数钱包，
        // 和费用中心「点数」页、开工冻结（billing /points/hold）同一个数；不限 / 问不到 = null
        if (PointsGate::enabled()) {
            return app(PointsGate::class)->available($companyId);
        }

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
