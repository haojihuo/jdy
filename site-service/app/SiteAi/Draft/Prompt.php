<?php

namespace App\SiteAi\Draft;

use App\SiteAi\Catalog\SectionCatalog;

/**
 * 提示词与输出约束（函数参数 JSON Schema）。文案改这里，不散在服务里。
 */
final class Prompt
{
    public const DRAFT_TOOL = 'submit_site_draft';

    public const PROPS_TOOL = 'submit_section_props';

    public const SEO_TOOL = 'submit_seo';

    public const STYLES = ['steady' => '稳重专业', 'tech' => '科技感', 'simple' => '简约大气', 'friendly' => '亲和'];

    public const REWRITE_MODES = [
        'professional' => '更专业：用词规范、行业术语准确、语气稳重可信',
        'concise' => '更简洁：去掉空话套话，每句更短，信息不丢',
        'qualification' => '突出资质：强调资质、规范、标准、专业能力（不编造具体证书编号和数字）',
        'cases' => '突出案例：强调服务过的行业类型、项目经验和交付成果（不编造具体客户名称和数字）',
        'custom' => '按客户的一句话要求改写',
    ];

    public function __construct(private readonly SectionCatalog $catalog) {}

    public function draftSystem(): string
    {
        return <<<TXT
你是「津点云」企业官网的策划与文案。根据客户信息为这家企业生成官网：选区块、排顺序、写文案。
只能使用下面列出的区块类型、变体和参数；不写代码、不写样式；只有 richtext 参数可以用 <p> <strong> <ul> <li> <br> 这几个简单标签。

## 可用区块（props 里带 * 的必填；str≤N 表示最多 N 个字；image 是图片引用；link 是链接）
{$this->catalog->describe()}

## 输出：调用函数 submit_site_draft，参数是一个 JSON 对象
- site：整站内容（三套方案共用）
  - brand：{name}（公司名称或简称，≤40 字）
  - nav：[{title（≤12 字）, link（"page:<页面键>"）, children（可选，同样格式）}]，第一项是首页
  - pages：[{key, title（≤30 字）, sections:[{id, type, variant, props}]}]，必须有 key = "home" 的首页；其余页面用骨架里的页面键；区块 id 全站唯一（s1、s2、s3…）
  - seo：{title（≤60 字）, keywords（≤100 字，英文逗号分隔）, description（≤200 字）}
- plans：正好 3 个对象，三套方案共用 site 的内容，只换主题和首页排版：
  {name（如「方案 A · 稳重蓝」）, theme（steady-blue | tech-dark | clean-white，三套各用一个、互不相同）, summary（≤30 字，说清这套的特点）, home:[{id, variant}]（首页区块的顺序和变体；没列出的首页区块在这套里隐藏）}

## 规则
1. 文案用简体中文，贴合客户的主营业务、行业和城市，专业可信，不夸大、不用「最」「第一」「顶级」之类的绝对化用语。
2. 不编造具体数字、年份、奖项、客户名称、资质证书编号；数据亮点（stats）没有客户给的数字时，原样保留骨架里的示例值。
3. 图片参数只能用「可用素材」里列出的引用（asset:数字）；没有素材就不要写图片参数。
4. 链接只用 page:<页面键>（站内页面）、tel:、mailto:；不写任何外部网址。
5. 列表类区块（案例、新闻、公示、证书、招聘、下载）的条目来自客户自己的表单：只写标题、副标题、条数等参数，不写 items。
6. 不要超过字数上限；必填参数一定要写；不要输出没列出的参数。
7. 如果给了参考网站结构，只参考它有哪些栏目和首页区块的先后顺序，不要模仿它的任何文字。
TXT;
    }

    /**
     * @param  array<string, mixed>  $input  DraftInput 归一后的数组
     * @param  array{columns: list<string>, sections: list<string>}|null  $reference
     * @param  array<string, mixed>  $skeleton  行业默认组合拼出来的方案 A（当起点）
     */
    public function draftUser(array $input, ?array $reference, array $skeleton, int $round): string
    {
        $assets = [];
        foreach ((array) ($input['assets'] ?? []) as $a) {
            $assets[] = ($a['kind'] === 'logo' ? 'logo' : '现场照片').'：'.$a['url'];
        }
        $cols = array_map(fn ($c) => IndustryLibrary::COLUMNS[$c]['title'] ?? $c, (array) ($input['columns'] ?? []));
        $lines = [
            '## 客户信息',
            '- 公司名称：'.$input['company'],
            '- 行业：'.($input['industry_name'] ?? $input['industry']),
            '- 主营业务：'.($input['business'] !== '' ? $input['business'] : '（客户没填）'),
            '- 所在城市：'.($input['city'] ?: '（没填）').'；电话：'.($input['phone'] ?: '（没填）').($input['address'] ? '；地址：'.$input['address'] : '').($input['email'] ? '；邮箱：'.$input['email'] : ''),
            '- 风格偏好：'.(self::STYLES[$input['style']] ?? '稳重专业'),
            '- 需要的栏目：'.($cols !== [] ? implode('、', $cols) : '按行业默认'),
            '- 可用素材：'.($assets !== [] ? implode('；', $assets) : '无（不要写图片参数）'),
        ];
        if ($reference !== null && ($reference['columns'] !== [] || $reference['sections'] !== [])) {
            $lines[] = '- 参考网站结构（只参考结构）：栏目 '.implode('、', $reference['columns']).'；首页区块顺序 '.implode(' → ', $reference['sections']);
        }
        if ($round > 1) {
            $lines[] = '- 这是第 '.$round.' 次生成（客户点了「换一批」）：三套方案的首页区块组合、变体要和常规做法有明显不同，文案换一种写法。';
        }
        $lines[] = '';
        $lines[] = '## 骨架（按它的页面和区块写；首页区块可以增删、调整顺序；所有文案改写成贴合这家公司的）';
        $lines[] = json_encode(self::slim($skeleton), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return implode("\n", $lines);
    }

    /** 骨架只给模型看它需要的：去掉 info / schema / path / visible */
    private static function slim(array $c): array
    {
        $pages = [];
        foreach ((array) ($c['pages'] ?? []) as $p) {
            $pages[] = ['key' => $p['key'], 'title' => $p['title'], 'sections' => array_map(fn ($s) => ['id' => $s['id'], 'type' => $s['type'], 'variant' => $s['variant'], 'props' => $s['props']], (array) $p['sections'])];
        }

        return ['brand' => ['name' => $c['brand']['name'] ?? ''], 'nav' => $c['nav'] ?? [], 'pages' => $pages, 'seo' => $c['seo'] ?? []];
    }

    /** @param list<array{path: string, message: string}> $errors */
    public function repair(array $errors, array $previous): string
    {
        $list = array_map(fn ($e) => '- '.($e['path'] !== '' ? $e['path'].'：' : '').$e['message'], array_slice($errors, 0, 40));

        return "你上次的输出有下面这些问题：\n".implode("\n", $list)
            ."\n\n你上次的输出：\n".json_encode($previous, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            ."\n\n请逐条修正，再完整调用一次函数（site 和 plans 都要给全）。";
    }

    /** @return array<string, mixed> */
    public static function draftParameters(): array
    {
        $loose = ['type' => 'object', 'additionalProperties' => true];

        return [
            'type' => 'object',
            'properties' => [
                'site' => [
                    'type' => 'object',
                    'properties' => [
                        'brand' => ['type' => 'object', 'properties' => ['name' => ['type' => 'string']], 'required' => ['name']],
                        'nav' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
                            'title' => ['type' => 'string'], 'link' => ['type' => 'string'], 'children' => ['type' => 'array', 'items' => $loose],
                        ], 'required' => ['title', 'link']]],
                        'pages' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
                            'key' => ['type' => 'string'], 'title' => ['type' => 'string'],
                            'sections' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
                                'id' => ['type' => 'string'], 'type' => ['type' => 'string'], 'variant' => ['type' => 'string'], 'props' => $loose,
                            ], 'required' => ['id', 'type', 'variant', 'props']]],
                        ], 'required' => ['key', 'title', 'sections']]],
                        'seo' => ['type' => 'object', 'properties' => [
                            'title' => ['type' => 'string'], 'keywords' => ['type' => 'string'], 'description' => ['type' => 'string'],
                        ]],
                    ],
                    'required' => ['brand', 'nav', 'pages', 'seo'],
                ],
                'plans' => ['type' => 'array', 'minItems' => 3, 'maxItems' => 3, 'items' => ['type' => 'object', 'properties' => [
                    'name' => ['type' => 'string'],
                    'theme' => ['type' => 'string', 'enum' => ['steady-blue', 'tech-dark', 'clean-white']],
                    'summary' => ['type' => 'string'],
                    'home' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['id' => ['type' => 'string'], 'variant' => ['type' => 'string']], 'required' => ['id']]],
                ], 'required' => ['name', 'theme', 'summary', 'home']]],
            ],
            'required' => ['site', 'plans'],
        ];
    }

    // ------------------------------------------------------------------ 区块改写

    public function rewriteSystem(): string
    {
        return <<<TXT
你是企业官网的文案编辑。客户让你改写官网上某一个区块的文字。
规则：
1. 只改文字，不改结构：输出的 props 与原来的键完全相同、数组项数相同、顺序相同。
2. 图片、链接、数字、开关、选项类参数原样照抄。
3. 每个文字参数不超过它的字数上限（见 schema）。
4. 全部用简体中文（不要把中文改成英文或中英混排），专业可信；不编造具体数字、年份、奖项、客户名称、证书编号；不用绝对化用语。
5. richtext 参数只用 <p> <strong> <ul> <li> <br>。
调用函数 submit_section_props 输出 {"props": {...}}。
TXT;
    }

    /** @param array<string, mixed> $props @param array<string, mixed> $context */
    public function rewriteUser(string $type, array $props, string $mode, string $instruction, array $context): string
    {
        $def = $this->catalog->get($type);
        $lines = [
            '区块：'.$type.'（'.($def['title'] ?? $type).'）',
            '参数 schema：'.json_encode($def['schema'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            '改写要求：'.(self::REWRITE_MODES[$mode] ?? self::REWRITE_MODES['professional']).($mode === 'custom' && $instruction !== '' ? '——「'.$instruction.'」' : ''),
        ];
        if (($context['company'] ?? '') !== '') {
            $lines[] = '公司：'.$context['company'].(($context['industry'] ?? '') !== '' ? '（'.$context['industry'].'）' : '');
        }
        if (($context['business'] ?? '') !== '') {
            $lines[] = '主营业务：'.$context['business'];
        }
        $lines[] = '原来的 props：'.json_encode($props, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return implode("\n", $lines);
    }

    /** @return array<string, mixed> */
    public static function propsParameters(): array
    {
        return ['type' => 'object', 'properties' => ['props' => ['type' => 'object', 'additionalProperties' => true]], 'required' => ['props']];
    }

    // ------------------------------------------------------------------ SEO

    public function seoSystem(): string
    {
        return <<<TXT
你是网站 SEO 编辑。根据企业官网某一页的内容写搜索引擎用的标题、关键词、描述。
要求：title ≤ 30 个汉字（最多 60 字符），含公司名和核心业务；keywords 5–8 个，英文逗号分隔，≤ 100 字；description 80–120 字，≤ 200 字，自然通顺、含城市和主营业务。
不编造数字和奖项；不用绝对化用语。调用函数 submit_seo 输出 {"title","keywords","description"}。
TXT;
    }

    /** @return array<string, mixed> */
    public static function seoParameters(): array
    {
        return ['type' => 'object', 'properties' => [
            'title' => ['type' => 'string'], 'keywords' => ['type' => 'string'], 'description' => ['type' => 'string'],
        ], 'required' => ['title', 'keywords', 'description']];
    }
}
