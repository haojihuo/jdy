<?php

namespace App\SiteAi\Rewrite;

use App\Site\Config\Formats;
use App\SiteAi\Billing\PointsLedger;
use App\SiteAi\Catalog\SectionCatalog;
use App\SiteAi\Draft\AutoFixer;
use App\SiteAi\Draft\Prompt;
use App\SiteAi\Llm\LlmFailure;
use App\SiteAi\Llm\ModelClient;
use App\SiteAi\Validation\SchemaCheck;
use Illuminate\Support\Facades\Log;

/**
 * 区块 AI 改写（更专业 / 更简洁 / 突出资质 / 突出案例 / 自定义一句话）与 SEO 生成。
 *
 * 改写只换文字：模型回来的 props 按原来的结构逐个取「文字类」参数（非图片 / 链接 / 颜色 / 选项 / 数字 / 开关），
 * 其余一律用原值；数组只按原来的项数取。合并后按区块 Schema 校验，不合法交回模型修一次，再不行报错不扣点。
 * 成功扣 2 点（SEO 同价，config site_ai.points.seo）。
 */
class RewriteService
{
    private const NON_TEXT_FORMATS = ['image', 'link', 'site-link', 'uri', 'color', 'icon', 'email', 'date', 'media', 'phone'];

    public function __construct(
        private readonly ModelClient $llm,
        private readonly Prompt $prompt,
        private readonly SectionCatalog $catalog,
        private readonly AutoFixer $fixer,
        private readonly PointsLedger $points,
    ) {}

    /**
     * @param  array<string, mixed>  $props
     * @param  array<string, mixed>  $context
     * @return array{props: array<string, mixed>, changed: list<string>, points: float, model: string}
     *
     * @throws RewriteFailed
     */
    public function rewrite(int $companyId, int $userId, string $type, array $props, string $mode, string $instruction, array $context): array
    {
        $type = $this->catalog->resolve($type);
        $def = $this->catalog->get($type);
        if ($def === null) {
            throw new RewriteFailed('SITE_AI_UNKNOWN_SECTION', '不认识这个区块', 422);
        }
        // 原来的图片引用要留着（修剪只为去掉未知参数、超长）：把原 props 里的图片都算作可用素材
        $images = [];
        array_walk_recursive($props, function ($v) use (&$images): void {
            if (is_string($v) && (SchemaCheck::imageOk($v) || Formats::library($v))) {
                $images[] = $v;
            }
        });
        $fixer = $this->fixer->withAssets($images);
        $orig = $fixer->prune($props, $def['schema']) ?? [];
        if ($this->texts($orig, $def['schema'], '') === []) {
            throw new RewriteFailed('SITE_AI_NOTHING_TO_REWRITE', '这个区块没有可改写的文字', 422);
        }
        $hold = $this->points->begin($companyId, $userId, 'rewrite');
        $messages = [
            ['role' => 'system', 'content' => $this->prompt->rewriteSystem()],
            ['role' => 'user', 'content' => $this->prompt->rewriteUser($type, $orig, $mode, $instruction, $context)],
        ];
        $timeout = (int) config('site_ai.http.small_timeout', 60);
        $last = [];
        for ($attempt = 0; $attempt < 2; $attempt++) {
            try {
                $r = $this->llm->callTool($messages, Prompt::PROPS_TOOL, '提交改写后的区块参数', Prompt::propsParameters(), $timeout);
            } catch (LlmFailure $e) {
                Log::warning('site-ai: 改写模型调用失败', ['reason' => $e->reason, 'attempt' => $attempt]);

                continue;
            }
            $got = is_array($r['data']['props'] ?? null) ? $r['data']['props'] : $r['data'];
            $merged = $this->merge($orig, is_array($got) ? $got : [], $def['schema']);
            $merged = $fixer->prune($merged, $def['schema']) ?? [];
            $errors = [];
            SchemaCheck::check($this->withoutLibrary($merged, $images), $def['schema'], 'props', $errors);
            $changed = $this->diff($orig, $merged, '');
            if ($errors === [] && $changed !== []) {
                $this->points->finish($companyId, $userId, 'rewrite', $hold, true);

                return ['props' => $merged, 'changed' => $changed, 'points' => $this->points->cost('rewrite'), 'model' => $r['model']];
            }
            $last = $errors !== [] ? $errors : [['path' => 'props', 'message' => '文字没有任何变化']];
            $messages[] = ['role' => 'user', 'content' => "你的输出有问题：\n".implode("\n", array_map(fn ($e) => '- '.$e['path'].'：'.$e['message'], array_slice($last, 0, 20)))."\n请修正后重新调用函数。"];
        }
        Log::info('site-ai: 改写两次都没成', ['type' => $type, 'errors' => array_slice($last, 0, 3)]);
        $this->points->finish($companyId, $userId, 'rewrite', $hold, false);

        throw new RewriteFailed('SITE_AI_FAILED', 'AI 改写没成功，请稍后再试（本次不扣点）', 422);
    }

    /**
     * 校验前把**原来就有的**平台素材引用（lib:）换成空：SchemaCheck 不认 lib:（AI 不许自己用），原有的又不能算错。
     *
     * @param  list<string>  $known
     */
    private function withoutLibrary(mixed $v, array $known): mixed
    {
        if (is_array($v)) {
            return array_map(fn ($x) => $this->withoutLibrary($x, $known), $v);
        }

        return is_string($v) && Formats::library($v) && in_array($v, $known, true) ? '' : $v;
    }

    /**
     * 只把文字类参数换成模型给的；结构以原来的为准。
     *
     * @param  array<string, mixed>  $schema
     */
    public function merge(mixed $orig, mixed $got, array $schema): mixed
    {
        $type = $schema['type'] ?? null;
        if (is_array($orig) && $orig !== [] && array_is_list($orig)) {
            $items = is_array($schema['items'] ?? null) ? $schema['items'] : [];
            $out = [];
            foreach ($orig as $i => $v) {
                $out[$i] = $this->merge($v, is_array($got) && array_is_list($got) ? ($got[$i] ?? null) : null, $items);
            }

            return $out;
        }
        if (is_array($orig)) {
            $props = is_array($schema['properties'] ?? null) ? $schema['properties'] : [];
            $out = [];
            foreach ($orig as $k => $v) {
                $out[$k] = $this->merge($v, is_array($got) ? ($got[$k] ?? null) : null, is_array($props[$k] ?? null) ? $props[$k] : []);
            }

            return $out;
        }
        if (is_string($orig) && $this->isText($schema) && is_string($got) && trim($got) !== '') {
            return $got;
        }

        return $orig;
    }

    /** @param array<string, mixed> $schema */
    private function isText(array $schema): bool
    {
        return ($schema['type'] ?? 'string') === 'string' && ! isset($schema['enum']) && ! in_array($schema['format'] ?? null, self::NON_TEXT_FORMATS, true);
    }

    /** 能改写的文字参数路径 @return list<string> */
    private function texts(mixed $v, array $schema, string $path): array
    {
        $out = [];
        if (is_array($v)) {
            $list = array_is_list($v);
            foreach ($v as $k => $x) {
                $sub = $list ? (is_array($schema['items'] ?? null) ? $schema['items'] : []) : (is_array($schema['properties'][$k] ?? null) ? $schema['properties'][$k] : []);
                array_push($out, ...$this->texts($x, $sub, $path.($list ? '['.$k.']' : ($path === '' ? '' : '.').$k)));
            }
        } elseif (is_string($v) && trim($v) !== '' && $this->isText($schema)) {
            $out[] = $path;
        }

        return $out;
    }

    /** @return list<string> */
    private function diff(mixed $a, mixed $b, string $path): array
    {
        if (is_array($a) && is_array($b)) {
            $out = [];
            $list = array_is_list($a);
            foreach ($a as $k => $x) {
                array_push($out, ...$this->diff($x, $b[$k] ?? null, $path.($list ? '['.$k.']' : ($path === '' ? '' : '.').$k)));
            }

            return $out;
        }

        return $a !== $b ? [$path] : [];
    }

    /**
     * SEO 生成：给一页的文字（或整站），回 {title, keywords, description}。
     *
     * @param  array<string, mixed>  $config  站点配置（S1 形状，pages 数组或对象都行）
     * @return array{seo: array{title: string, keywords: string, description: string}, points: float, model: string}
     *
     * @throws RewriteFailed
     */
    public function seo(int $companyId, int $userId, array $config, string $pageKey, array $context): array
    {
        $text = $this->pageText($config, $pageKey);
        if (mb_strlen($text) < 4 && ($context['business'] ?? '') === '') {
            throw new RewriteFailed('SITE_AI_NOTHING_TO_REWRITE', '页面上还没有文字，先写点内容再生成 SEO', 422);
        }
        $hold = $this->points->begin($companyId, $userId, 'seo');
        $company = (string) ($context['company'] ?? ($config['brand']['name'] ?? ($config['info']['company'] ?? '')));
        $user = '公司：'.$company
            .(($context['city'] ?? '') !== '' ? "\n城市：".$context['city'] : '')
            .(($context['business'] ?? '') !== '' ? "\n主营业务：".$context['business'] : '')
            ."\n页面：".($pageKey === '' ? '整站（首页）' : $pageKey)
            ."\n页面文字（节选）：".mb_substr($text, 0, 2500);
        $messages = [['role' => 'system', 'content' => $this->prompt->seoSystem()], ['role' => 'user', 'content' => $user]];
        for ($attempt = 0; $attempt < 2; $attempt++) {
            try {
                $r = $this->llm->callTool($messages, Prompt::SEO_TOOL, '提交 SEO 标题、关键词、描述', Prompt::seoParameters(), (int) config('site_ai.http.small_timeout', 60));
            } catch (LlmFailure) {
                continue;
            }
            $d = $r['data'];
            $clean = fn ($s, $n) => mb_substr(trim(preg_replace('/\s+/u', ' ', strip_tags((string) $s)) ?? ''), 0, $n);
            $seo = [
                'title' => $clean($d['title'] ?? '', 60),
                'keywords' => $clean(str_replace(['，', '、', ';', '；'], ',', (string) ($d['keywords'] ?? '')), 100),
                'description' => $clean($d['description'] ?? '', 200),
            ];
            if ($seo['title'] !== '' && $seo['description'] !== '') {
                $this->points->finish($companyId, $userId, 'seo', $hold, true);

                return ['seo' => $seo, 'points' => $this->points->cost('seo'), 'model' => $r['model']];
            }
            $messages[] = ['role' => 'user', 'content' => 'title 和 description 不能为空，请重新调用函数。'];
        }

        $this->points->finish($companyId, $userId, 'seo', $hold, false);

        throw new RewriteFailed('SITE_AI_FAILED', 'AI 生成 SEO 没成功，请稍后再试（本次不扣点）', 422);
    }

    private function pageText(array $config, string $pageKey): string
    {
        $pages = (array) ($config['pages'] ?? []);
        if ($pages !== [] && ! array_is_list($pages)) {
            $list = [];
            foreach ($pages as $k => $p) {
                $list[] = (array) $p + ['key' => $k];
            }
            $pages = $list;
        }
        $parts = [];
        foreach ($pages as $p) {
            if (! is_array($p) || ($pageKey !== '' && ($p['key'] ?? '') !== $pageKey)) {
                continue;
            }
            $parts[] = (string) ($p['title'] ?? '');
            foreach ((array) ($p['sections'] ?? []) as $s) {
                if (is_array($s) && is_array($s['props'] ?? null)) {
                    array_walk_recursive($s['props'], function ($v) use (&$parts): void {
                        if (is_string($v) && ! preg_match('/^(asset|lib|static|page|https?|tel|mailto):|^#/', $v)) {
                            $parts[] = trim(strip_tags($v));
                        }
                    });
                }
            }
            if ($pageKey === '') {
                break; // 整站：首页就够
            }
        }

        return trim(implode(' ', array_filter($parts)));
    }
}
