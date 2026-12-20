<?php

namespace App\SiteAi\Reference;

use DOMDocument;
use DOMElement;
use DOMXPath;

/**
 * 参考网站 → 只要「结构」：有哪些栏目（映射成我们的栏目键）、首页区块的类型顺序（映射成我们的区块类型）。
 * 原站的文字、图片一概不保存、不返回、不进提示词；HTML 只在内存里解析完就丢。
 */
class ReferenceAnalyzer
{
    /** 栏目键 → 认它的关键词（导航文字、链接路径） */
    public const COLUMN_WORDS = [
        'services' => ['业务', '服务', '产品', '解决方案', '检测', '评价', 'business', 'service', 'product', 'solution'],
        'cases' => ['案例', '业绩', 'case', 'project'],
        'disclosure' => ['公示', '信息公开', 'disclosure', 'publicity'],
        'news' => ['新闻', '资讯', '动态', 'news', 'media'],
        'about' => ['关于', '简介', '概况', '走进', '文化', 'about', 'company', 'profile'],
        'qualification' => ['资质', '荣誉', '证书', 'honor', 'cert', 'qualification'],
        'jobs' => ['招聘', '人才', '加入', 'job', 'career', 'join'],
        'downloads' => ['下载', '法规', '标准', 'download', 'law', 'regulation'],
        'contact' => ['联系', '留言', 'contact', 'message'],
    ];

    /** 区块类型 → 认它的关键词（class / id / 标题） */
    public const SECTION_WORDS = [
        'hero' => ['banner', 'slider', 'swiper', 'carousel', 'hero', 'slide', 'focus', 'kv'],
        'stats' => ['count', 'number', 'stat', 'digit', '数据', '数字'],
        'service_grid' => ['service', 'business', 'product', 'solution', '业务', '服务', '产品'],
        'intro' => ['about', 'intro', 'profile', '简介', '关于'],
        'case_wall' => ['case', '案例', '业绩'],
        'partners' => ['partner', 'client', 'customer', '合作', '客户'],
        'news_list' => ['news', '新闻', '资讯', '动态'],
        'disclosure' => ['公示', 'disclosure'],
        'certificates' => ['honor', 'cert', '荣誉', '资质', '证书'],
        'team' => ['team', 'expert', '团队', '专家'],
        'timeline' => ['history', 'timeline', '历程'],
        'jobs' => ['job', 'career', '招聘'],
        'downloads' => ['download', '下载'],
        'lead_form' => ['form', 'message', 'feedback', '留言', '预约', '咨询'],
        'contact' => ['contact', 'map', '联系', '地图'],
        'cta' => ['cta', 'call-to-action'],
    ];

    public function __construct(private readonly UrlGuard $guard, private readonly HttpTransport $transport) {}

    /**
     * @return array{columns: list<string>, sections: list<string>}
     *
     * @throws ReferenceRejected
     */
    public function analyze(string $url): array
    {
        $html = $this->fetch($url);

        return $this->extract($html);
    }

    /** 抓 HTML：逐跳过 UrlGuard、总时长 8 秒、≤2MB、最多 3 次跳转 */
    public function fetch(string $url): string
    {
        $cfg = (array) config('site_ai.reference', []);
        $deadline = microtime(true) + (float) ($cfg['timeout'] ?? 8);
        $max = (int) ($cfg['max_bytes'] ?? 2097152);
        $hops = (int) ($cfg['max_redirects'] ?? 3);
        for ($i = 0; $i <= $hops; $i++) {
            $target = $this->guard->check($url);
            $left = $deadline - microtime(true);
            if ($left <= 0.2) {
                throw new ReferenceRejected('参考网址打开超时（8 秒）');
            }
            $r = $this->transport->fetch($target, $left, $max, (string) ($cfg['user_agent'] ?? 'jdy2-site-ai'));
            if ($r['too_large']) {
                throw new ReferenceRejected('参考网页太大（超过 2MB）');
            }
            if ($r['status'] >= 300 && $r['status'] < 400 && $r['location']) {
                $url = self::resolveLocation($target['url'], $r['location']);

                continue;
            }
            if ($r['status'] < 200 || $r['status'] >= 300) {
                throw new ReferenceRejected('参考网址打不开（HTTP '.$r['status'].'）');
            }
            if ($r['content_type'] !== '' && ! str_contains($r['content_type'], 'html')) {
                throw new ReferenceRejected('参考网址不是网页');
            }

            return $r['body'];
        }

        throw new ReferenceRejected('参考网址跳转次数太多');
    }

    public static function resolveLocation(string $base, string $loc): string
    {
        $loc = trim($loc);
        if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $loc)) {
            return $loc;
        }
        $b = parse_url($base);
        $origin = ($b['scheme'] ?? 'http').'://'.($b['host'] ?? '').(isset($b['port']) ? ':'.$b['port'] : '');
        if (str_starts_with($loc, '//')) {
            return ($b['scheme'] ?? 'http').':'.$loc;
        }
        if (str_starts_with($loc, '/')) {
            return $origin.$loc;
        }
        $dir = preg_replace('#/[^/]*$#', '/', (string) ($b['path'] ?? '/')) ?: '/';

        return $origin.$dir.$loc;
    }

    /** @return array{columns: list<string>, sections: list<string>} */
    public function extract(string $html): array
    {
        if (trim($html) === '') {
            return ['columns' => [], 'sections' => []];
        }
        $doc = new DOMDocument;
        $prev = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_COMPACT);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        $xp = new DOMXPath($doc);

        // 栏目：导航区里的链接（文字 + 路径都只用来匹配关键词）
        $columns = [];
        $navLinks = $xp->query('//nav//a | //header//a | //*[contains(translate(@class,"MENUAV","menuav"),"nav") or contains(translate(@class,"MENUAV","menuav"),"menu") or contains(translate(@id,"MENUAV","menuav"),"nav") or contains(translate(@id,"MENUAV","menuav"),"menu")]//a');
        $seen = 0;
        foreach ($navLinks ?: [] as $a) {
            if (! $a instanceof DOMElement || ++$seen > 80) {
                continue;
            }
            $text = mb_strtolower(trim(preg_replace('/\s+/u', '', $a->textContent) ?? ''));
            if ($text === '' || mb_strlen($text) > 12) {
                continue;
            }
            $hay = $text.' '.strtolower($a->getAttribute('href'));
            $key = $this->match($hay, self::COLUMN_WORDS);
            if ($key !== null && ! in_array($key, $columns, true)) {
                $columns[] = $key;
            }
        }

        // 首页区块：body 下的大块（section、带 class / id 的 div），按出现顺序
        $sections = [];
        $blocks = $xp->query('//body//section | //body/div//div[@class or @id][count(ancestor::div) <= 3] | //body/div[@class or @id] | //main/*');
        foreach ($blocks ?: [] as $el) {
            if (! $el instanceof DOMElement || count($sections) >= 14) {
                continue;
            }
            $hay = strtolower($el->getAttribute('class').' '.$el->getAttribute('id'));
            $heading = $xp->query('.//h1|.//h2|.//h3', $el);
            if ($heading && $heading->length > 0) {
                $hay .= ' '.mb_strtolower(mb_substr(trim($heading->item(0)->textContent), 0, 12));
            }
            $type = $this->match($hay, self::SECTION_WORDS);
            if ($type !== null && end($sections) !== $type && ! in_array($type, $sections, true)) {
                $sections[] = $type;
            }
        }

        return ['columns' => $columns, 'sections' => $sections];
    }

    /** @param array<string, list<string>> $dict */
    private function match(string $hay, array $dict): ?string
    {
        foreach ($dict as $key => $words) {
            foreach ($words as $w) {
                if (preg_match('/[a-z]/', $w) ? preg_match('/(^|[^a-z])'.preg_quote($w, '/').'/', $hay) : str_contains($hay, $w)) {
                    return $key;
                }
            }
        }

        return null;
    }
}
