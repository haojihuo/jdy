<?php

namespace App\SiteAi\Draft;

use App\SiteAi\Billing\PointsLedger;
use App\SiteAi\Catalog\SectionCatalog;
use App\SiteAi\Llm\LlmFailure;
use App\SiteAi\Llm\ModelClient;
use App\SiteAi\Reference\ReferenceAnalyzer;
use App\SiteAi\Reference\ReferenceRejected;
use App\SiteAi\Validation\SiteConfigValidator;
use App\SiteLibrary\HeroAutofill;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * AI 起稿（契约 S4 / 27 §5）：一次大调用出「整站内容 + 3 套方案（主题、首页排版）」→ 拼成 3 份完整站点配置
 * → 本地修正 → H7 校验器 → 有错把错误交回模型修一次 → 还有错的方案换成行业默认组合 + 模板文案（这一步保证一定合法）。
 * 至少一套是 AI 出的才扣 30 点（成功后扣）；全部退回默认组合 = 不扣。
 */
class DraftService
{
    public function __construct(
        private readonly ModelClient $llm,
        private readonly Prompt $prompt,
        private readonly IndustryLibrary $industries,
        private readonly SectionCatalog $catalog,
        private readonly AutoFixer $fixer,
        private readonly SiteConfigValidator $validator,
        private readonly ReferenceAnalyzer $reference,
        private readonly PointsLedger $points,
        private readonly DraftStore $store,
    ) {}

    /**
     * 跑完一次起稿，结果写进 $state（同时存缓存）。不抛异常：出什么错都落到「退回行业默认组合」。
     *
     * @param  array<string, mixed>  $input  DraftInput::normalize() 的结果
     * @param  array<string, mixed>  $state  DraftStore::create() 的结果
     * @return array<string, mixed> 最终状态
     */
    public function run(array $input, array $state, ?string $lockOwner = null): array
    {
        $companyId = (int) $state['company_id'];
        $userId = (int) $state['user_id'];
        $warnings = [];
        $hold = null;
        $settled = false;
        try {
            // 0. 统一点数：开工前冻结（余额不够就不开工）；老模式下不在这里预检（控制器受理时已经查过）
            try {
                $hold = $this->points->begin($companyId, $userId, 'draft', false);
            } catch (\App\SiteAi\Billing\QuotaDenied $e) {
                $state['status'] = 'failed';
                $state['error'] = $e->getMessage();
                $state['error_code'] = 'QUOTA_EXCEEDED';
                $state['quota'] = $e->data;
                $state['charged_points'] = 0.0;
                $this->store->put($state);
                $settled = true;

                return $state;
            }

            // 1. 参考网站（只要结构）
            $ref = null;
            if (($input['reference_url'] ?? '') !== '') {
                $this->store->step($state, 'reference', 'run');
                try {
                    $ref = $this->reference->analyze((string) $input['reference_url']);
                    $this->store->step($state, 'reference', 'done', null, '栏目 '.count($ref['columns']).' 个，首页区块 '.count($ref['sections']).' 个');
                } catch (ReferenceRejected $e) {
                    $warnings[] = '参考网站没用上：'.$e->getMessage();
                    $this->store->step($state, 'reference', 'skip', null, $e->getMessage());
                }
            }
            $fixer = $this->fixer->withAssets(array_map(fn ($a) => (string) $a['url'], (array) ($input['assets'] ?? [])));

            // 2. 行业默认组合（模型的起点，也是退路）
            $fallback = [];
            for ($i = 0; $i < 3; $i++) {
                $fallback[$i] = $this->safe($fixer, $this->industries->build($input, $i + max(0, (int) $input['round'] - 1), $ref['sections'] ?? null));
            }

            // 3. 模型
            $plans = null;
            $model = null;
            $this->store->step($state, 'generate', 'run');
            if (! $this->llm->available()) {
                $warnings[] = 'AI 模型暂时不可用，先给你行业默认方案。';
                $this->store->step($state, 'generate', 'fail', null, '模型不可用');
            } else {
                [$plans, $model, $fixed] = $this->generate($input, $ref, $fallback[0], $fixer, $state);
                if ($fixed) {
                    $warnings[] = '第一次生成的结果有不合规的地方，已自动修正。';
                }
            }

            // 4. 合并：AI 的方案不合法 → 换成默认组合
            $this->store->step($state, 'validate', 'run');
            $out = [];
            $ai = 0;
            for ($i = 0; $i < 3; $i++) {
                $p = $plans[$i] ?? null;
                if ($p !== null && $p['errors'] === []) {
                    $out[] = ['key' => chr(65 + $i), 'name' => $p['name'], 'theme' => $p['config']['theme'], 'summary' => $p['summary'], 'source' => 'ai', 'config' => $p['config']];
                    $ai++;
                } else {
                    $meta = $this->industries->planMeta((string) $input['industry'], $i + max(0, (int) $input['round'] - 1));
                    $out[] = ['key' => chr(65 + $i), 'name' => $meta['name'], 'theme' => $fallback[$i]['theme'], 'summary' => $meta['summary'], 'source' => 'fallback', 'config' => $fallback[$i]];
                }
            }
            if ($plans !== null && $ai < 3) {
                $warnings[] = $ai === 0 ? 'AI 生成的方案没通过校验，已换成行业默认方案（本次不扣点）。' : (3 - $ai).' 套 AI 方案没通过校验，已换成行业默认方案。';
            }
            $this->store->step($state, 'validate', 'done', null, $ai.' 套 AI 方案 + '.(3 - $ai).' 套默认方案');

            // 4b. 首屏没有图 → 配平台素材（开关 SITE_LIBRARY_AUTOFILL，默认关；失败不影响起稿）
            $filled = 0;
            try {
                [$configs, $filled] = app(HeroAutofill::class)->fill(array_column($out, 'config'), $input);
                foreach ($configs as $i => $c) {
                    $out[$i]['config'] = $c;
                }
            } catch (Throwable $e) {
                Log::warning('site-ai: 首屏配平台素材失败', ['error' => mb_substr($e->getMessage(), 0, 200)]);
            }

            // 4c. 三套各配一套现成模板（契约 74；页面要了才配，旧页面不认识新模板；开关 SITE_AI_TEMPLATES；失败不影响起稿）
            if (($input['templates'] ?? false) && config('site_ai.templates', true)) {
                try {
                    $out = app(\App\SiteTemplate\TemplateDresser::class)->dress($out, $input);
                } catch (Throwable $e) {
                    Log::warning('site-ai: 配模板失败', ['error' => mb_substr($e->getMessage(), 0, 200)]);
                }
            }

            // 5. 扣点（至少一套是 AI 出的）
            $charged = $this->points->finish($companyId, $userId, 'draft', $hold, $ai > 0);
            $settled = true;
            $config = $out[0]['config'];
            if ($this->hasType($config, 'stats')) {
                $warnings[] = '「数据亮点」里的数字是示例，请改成贵公司的真实数据。';
            }
            if (array_filter((array) $input['assets'], fn ($a) => $a['kind'] === 'photo') === []) {
                $warnings[] = $filled > 0
                    ? '没有上传现场照片：首屏先配了平台素材，可以在编辑器里换一套或换成自己的照片。'
                    : '没有上传现场照片：图片位置先用主题默认样式，建议换成自己的照片。';
            }

            $state['status'] = 'done';
            $state['source'] = $ai === 3 ? 'ai' : ($ai === 0 ? 'fallback' : 'mixed');
            $state['model'] = $model;
            $state['charged_points'] = $ai > 0 ? (float) $this->points->cost('draft') : 0.0;
            $state['charge_recorded'] = $charged !== null;
            $state['plans'] = $out;
            $state['summary'] = $this->summary($config);
            $state['reference'] = $ref;
            $state['warnings'] = array_values(array_unique($warnings));
            $state['finished_at'] = now()->toIso8601String();
            $this->store->put($state);
        } catch (Throwable $e) {
            Log::error('site-ai: 起稿出错', ['company_id' => $companyId, 'error' => mb_substr($e->getMessage(), 0, 300), 'at' => $e->getFile().':'.$e->getLine()]);
            $state['status'] = 'failed';
            $state['error'] = '生成没成功，请稍后再试（本次不扣点）。';
            $state['charged_points'] = 0.0;
            $this->store->put($state);
        } finally {
            if (! $settled) {
                // 出错没走到结算：冻结的点全退
                $this->points->finish($companyId, $userId, 'draft', $hold, false);
            }
            if ($lockOwner !== null) {
                Cache::restoreLock('site_ai:draft-lock:'.$companyId, $lockOwner)->release();
            }
        }

        return $state;
    }

    /**
     * 调模型 → 拼 3 份配置 → 校验；有错修一次。
     *
     * @return array{0: list<array{name: string, summary: string, config: array<string, mixed>, errors: list<array{path: string, message: string}>}>|null, 1: ?string, 2: bool}
     */
    private function generate(array $input, ?array $ref, array $skeleton, AutoFixer $fixer, array &$state): array
    {
        $messages = [
            ['role' => 'system', 'content' => $this->prompt->draftSystem()],
            ['role' => 'user', 'content' => $this->prompt->draftUser($input, $ref, $skeleton, (int) $input['round'])],
        ];
        $timeout = (int) config('site_ai.http.draft_timeout', 180);
        try {
            $r = $this->llm->callTool($messages, Prompt::DRAFT_TOOL, '提交官网起稿结果', Prompt::draftParameters(), $timeout);
        } catch (LlmFailure $e) {
            Log::warning('site-ai: 起稿模型调用失败', ['reason' => $e->reason]);
            // 重试一次（换个说法：同样的请求再来一次，模型链里会从头再试）
            try {
                $r = $this->llm->callTool($messages, Prompt::DRAFT_TOOL, '提交官网起稿结果', Prompt::draftParameters(), $timeout);
            } catch (LlmFailure $e2) {
                $this->store->step($state, 'generate', 'fail', null, '模型没有返回可用结果');

                return [null, null, false];
            }
        }
        $this->store->step($state, 'generate', 'done');
        $plans = $this->compose($r['data'], $input, $fixer);
        $errors = $this->allErrors($plans);
        if ($errors === []) {
            return [$plans, $r['model'], false];
        }

        // 修一次
        $this->store->step($state, 'repair', 'run', '自动修正不合规的地方');
        Log::info('site-ai: 起稿输出不合法，交回模型修正', ['count' => count($errors), 'first' => $errors[0]]);
        $messages[] = ['role' => 'user', 'content' => $this->prompt->repair($errors, $r['data'])];
        try {
            $r2 = $this->llm->callTool($messages, Prompt::DRAFT_TOOL, '提交官网起稿结果', Prompt::draftParameters(), $timeout);
            $plans2 = $this->compose($r2['data'], $input, $fixer);
            // 逐套取更好的那份
            foreach ($plans2 as $i => $p) {
                if (! isset($plans[$i]) || ($plans[$i]['errors'] !== [] && count($p['errors']) <= count($plans[$i]['errors']))) {
                    $plans[$i] = $p;
                }
            }
            $this->store->step($state, 'repair', $this->allErrors($plans) === [] ? 'done' : 'fail');

            return [$plans, $r2['model'], true];
        } catch (LlmFailure) {
            $this->store->step($state, 'repair', 'fail');

            return [$plans, $r['model'], true];
        }
    }

    /** @param list<array{errors: list<mixed>}> $plans */
    private function allErrors(array $plans): array
    {
        $all = [];
        foreach ($plans as $i => $p) {
            foreach ($p['errors'] as $e) {
                $all[] = ['path' => ($i > 0 ? 'plans['.$i.'] ' : '').$e['path'], 'message' => $e['message']];
            }
        }
        if (count($plans) < 3) {
            $all[] = ['path' => 'plans', 'message' => '要正好 3 套方案'];
        }

        return $all;
    }

    /**
     * 模型输出 → 3 份完整站点配置（各自修正、校验）。
     *
     * @param  array<string, mixed>  $data
     * @return list<array{name: string, summary: string, config: array<string, mixed>, errors: list<array{path: string, message: string}>}>
     */
    public function compose(array $data, array $input, AutoFixer $fixer): array
    {
        $site = is_array($data['site'] ?? null) ? $data['site'] : [];
        $base = $fixer->fixConfig([
            'theme' => 'steady-blue',
            'brand' => (is_array($site['brand'] ?? null) ? $site['brand'] : []) + ['name' => $input['company']],
            'nav' => $site['nav'] ?? [],
            'pages' => $site['pages'] ?? [],
            'seo' => $site['seo'] ?? [],
            'info' => $this->info($input),
        ]);
        // 客户的 logo 一定带上
        foreach ((array) $input['assets'] as $a) {
            if ($a['kind'] === 'logo') {
                $base['brand']['logo'] = $a['url'];
            }
        }
        if (($base['brand']['name'] ?? '') === '') {
            $base['brand']['name'] = mb_substr((string) $input['company'], 0, 40);
        }
        $themes = $this->validator->draftThemes();
        $used = [];
        $out = [];
        $plans = array_values(array_filter(is_array($data['plans'] ?? null) ? $data['plans'] : [], 'is_array'));
        foreach (array_slice($plans, 0, 3) as $i => $p) {
            $c = $base;
            $theme = in_array($p['theme'] ?? null, $themes, true) && ! in_array($p['theme'], $used, true) ? $p['theme'] : null;
            if ($theme === null) {
                $left = array_values(array_diff($themes, $used));
                $theme = $left[0] ?? ($themes[0] ?? 'steady-blue');
            }
            $used[] = $theme;
            $c['theme'] = $theme;
            $palette = (array) config('site_ai.themes.'.$theme, []);
            $c['brand']['primary'] = isset($p['primary']) && is_string($p['primary']) && preg_match('/^#[0-9a-fA-F]{6}$/', $p['primary']) ? strtoupper($p['primary']) : ($palette['primary'] ?? '#1F5FBF');
            $c['brand']['accent'] = isset($p['accent']) && is_string($p['accent']) && preg_match('/^#[0-9a-fA-F]{6}$/', $p['accent']) ? strtoupper($p['accent']) : ($palette['accent'] ?? '#F29B30');
            $c = $this->arrangeHome($c, is_array($p['home'] ?? null) ? $p['home'] : []);
            $out[] = [
                'name' => mb_substr(trim((string) ($p['name'] ?? '')), 0, 20) ?: '方案 '.chr(65 + $i),
                'summary' => mb_substr(trim((string) ($p['summary'] ?? '')), 0, 40),
                'config' => $c,
                'errors' => $this->validator->validate($c),
            ];
        }

        return $out;
    }

    /**
     * 按方案的 home 列表排首页：列出的按顺序、换变体；没列出的隐藏、放到后面。
     *
     * @param  array<string, mixed>  $c
     * @param  list<mixed>  $home
     * @return array<string, mixed>
     */
    private function arrangeHome(array $c, array $home): array
    {
        $idx = null;
        foreach ($c['pages'] as $i => $p) {
            if ($p['key'] === 'home') {
                $idx = $i;
            }
        }
        if ($idx === null || $home === []) {
            return $c;
        }
        $byId = [];
        foreach ($c['pages'][$idx]['sections'] as $s) {
            $byId[$s['id']] = $s;
        }
        $shown = [];
        foreach ($home as $h) {
            $id = is_array($h) ? (string) ($h['id'] ?? '') : (string) $h;
            if (! isset($byId[$id]) || isset($shown[$id])) {
                continue;
            }
            $s = $byId[$id];
            $s['visible'] = true;
            $v = is_array($h) ? (string) ($h['variant'] ?? '') : '';
            $def = $this->catalog->get($s['type']);
            if ($v !== '' && $def !== null && in_array($v, $def['variants'], true)) {
                $s['variant'] = $v;
            }
            $shown[$id] = $s;
        }
        if ($shown === []) {
            return $c;
        }
        $rest = [];
        foreach ($byId as $id => $s) {
            if (! isset($shown[$id])) {
                $s['visible'] = false;
                $rest[] = $s;
            }
        }
        $c['pages'][$idx]['sections'] = array_merge(array_values($shown), $rest);

        return $c;
    }

    /**
     * 行业默认组合修整 + 校验；还有错的区块拿掉，保证一定合法。
     *
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    private function safe(AutoFixer $fixer, array $config): array
    {
        $info = $config['info'] ?? [];
        $config = $fixer->fixConfig($config);
        $config['info'] = $fixer->prune($info, $this->validator->infoSchema()) ?? [];
        for ($k = 0; $k < 3; $k++) {
            $errors = $this->validator->validate($config);
            if ($errors === []) {
                break;
            }
            Log::warning('site-ai: 行业默认组合没过校验，去掉出错的部分', ['first' => $errors[0]]);
            $config = $fixer->dropInvalid($config, $errors);
        }

        return $config;
    }

    /** @return array<string, string> */
    private function info(array $input): array
    {
        return array_filter([
            'company' => mb_substr((string) $input['company'], 0, 200),
            'address' => mb_substr((string) ($input['address'] ?: $input['city']), 0, 200),
            'phone' => mb_substr((string) $input['phone'], 0, 200),
            'email' => mb_substr((string) $input['email'], 0, 200),
            'copyright' => mb_substr('© '.date('Y').' '.$input['company'], 0, 200),
        ], fn ($v) => $v !== '');
    }

    private function hasType(array $config, string $type): bool
    {
        foreach ((array) ($config['pages'] ?? []) as $p) {
            foreach ((array) ($p['sections'] ?? []) as $s) {
                if (($s['type'] ?? '') === $type && ($s['visible'] ?? true)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** 给进度区看的一句话总结（原型画面①的「已生成导航…首页 N 个区块、文案 N 字」） @return array<string, mixed> */
    public function summary(array $config): array
    {
        $chars = 0;
        $home = 0;
        foreach ((array) ($config['pages'] ?? []) as $p) {
            foreach ((array) ($p['sections'] ?? []) as $s) {
                if ($p['key'] === 'home' && ($s['visible'] ?? true)) {
                    $home++;
                }
                array_walk_recursive($s['props'], function ($v, $k) use (&$chars): void {
                    if (is_string($v) && ! preg_match('/^(asset|lib|static|page|https?|tel|mailto):/', $v)) {
                        $chars += mb_strlen(strip_tags($v));
                    }
                });
            }
        }

        return [
            'nav' => array_map(fn ($n) => $n['title'].(isset($n['children']) ? '（'.count($n['children']).' 个子栏目）' : ''), (array) ($config['nav'] ?? [])),
            'pages' => count((array) ($config['pages'] ?? [])),
            'home_sections' => $home,
            'chars' => $chars,
            'seo' => ($config['seo']['title'] ?? '') !== '' && ($config['seo']['description'] ?? '') !== '',
        ];
    }
}
