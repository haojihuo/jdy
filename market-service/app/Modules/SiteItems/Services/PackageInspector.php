<?php

namespace App\Modules\SiteItems\Services;

use ZipArchive;

/**
 * 本地素材包检查（契约 29 J2 J3）。Q2 的 site-service 校验接口是权威；这里是第一道、永远执行的防线（纵深防御），
 * Q2 没部署时它就是「桩」。规则按 Q2 包格式（product/site-handoff/Q2-包格式.md）未发布前的自拟版，见 Q1 交接单 §2：
 *
 *   manifest.json   {kind: theme|section, key, name, version x.y.z, section_type?(区块), variants?[], themes?[], screenshots[]}
 *   schema.json     区块参数 JSON Schema（S1 §3.1 子集）；主题可放 customizable
 *   templates/*.mustache（或 variants/*.mustache、template.mustache）  无逻辑模板：Mustache 子集（变量、区段、反区段、注释）
 *   style.css       可选；禁 @import、expression、behavior、-moz-binding、javascript:、外部 url()（只许包内图片 / static: 平台图库）
 *   fixture.json    示例数据
 *   screenshots/*、images/*   png / jpg / webp / gif（按文件头核类型）
 *
 * 不收任何脚本：.js / .php / .blade / .svg / .html 以外的可执行或可夹带格式一律拒；模板里不许 <script>、on* 事件、javascript: 链接、
 * iframe / object / embed / form / base / meta / link / style 标签；data-jdy-* 只能是平台行为属性白名单。
 *
 * inspect() 不抛异常，返回 {ok, errors[{path,code,message}], warnings[], meta, files[]}。
 */
final class PackageInspector
{
    public const TEXT_EXT = ['json', 'mustache', 'css', 'txt', 'md'];

    public const IMAGE_EXT = ['png', 'jpg', 'jpeg', 'webp', 'gif'];

    /** FD7：Q2-包格式 §6 行为的子元素 / 参数属性（data-jdy-<名>），容器名见配置 behaviors */
    private const BEHAVIOR_PARTS = ['autoplay', 'interval', 'slide', 'prev', 'next', 'dot', 'tab', 'panel', 'toggle'];

    /** FD7：Q2-包格式 §4.1 的输出助手（{{前缀:名字}}）；pkg: 后面是包内文件名 */
    private const HELPERS = ['url', 'img', 'srcset', 'rich', 'nl2br', 'pkg'];

    private const FORBIDDEN_TAGS = ['script', 'iframe', 'frame', 'frameset', 'object', 'embed', 'applet', 'form', 'base', 'meta', 'link', 'style', 'foreignobject', 'template', 'portal'];

    /** @var list<array{path: string, code: string, message: string}> */
    private array $errors = [];

    /** @var list<array{path: string, code: string, message: string}> */
    private array $warnings = [];

    public function inspect(string $bytes, ?string $expectKind = null): array
    {
        $this->errors = [];
        $this->warnings = [];
        $cfg = (array) config('market_site_items');
        $max = (int) ($cfg['max_bytes'] ?? 5242880);
        if (strlen($bytes) === 0) {
            return $this->result(null, [], '', 'empty', '包是空的');
        }
        if (strlen($bytes) > $max) {
            return $this->result(null, [], '', 'too_large', '包不能超过 '.round($max / 1048576, 1).'MB');
        }
        if (substr($bytes, 0, 4) !== "PK\x03\x04") {
            return $this->result(null, [], '', 'not_zip', '包必须是 zip 格式');
        }
        $tmp = tempnam(sys_get_temp_dir(), 'mks');
        file_put_contents($tmp, $bytes);
        $zip = new ZipArchive;
        try {
            if ($zip->open($tmp, ZipArchive::CHECKCONS) !== true) {
                return $this->result(null, [], '', 'bad_zip', 'zip 文件损坏，打不开');
            }
            if ($zip->numFiles > (int) ($cfg['max_entries'] ?? 64)) {
                return $this->result(null, [], '', 'too_many_files', '包里文件太多（最多 '.(int) ($cfg['max_entries'] ?? 64).' 个）');
            }
            $files = $this->entries($zip, $cfg);
            if ($this->errors !== []) {
                return $this->result(null, array_keys($files), '');
            }
            $manifest = $this->manifest($files, $expectKind);
            if ($manifest !== null) {
                $this->checkJsonFiles($files);
                $this->checkTemplates($files, $manifest, (array) ($cfg['behaviors'] ?? []));
                $this->checkCss($files);
                $this->checkImages($files, $manifest);
            }

            return $this->result($manifest, array_keys($files), hash('sha256', $bytes));
        } finally {
            $zip->close();
            @unlink($tmp);
        }
    }

    /** 读出全部条目（路径、类型、内容），路径与解压大小不合规直接记错 */
    private function entries(ZipArchive $zip, array $cfg): array
    {
        $files = [];
        $total = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $st = $zip->statIndex($i);
            $name = (string) ($st['name'] ?? '');
            if ($name === '' || str_ends_with($name, '/')) {
                continue; // 目录条目
            }
            if (str_starts_with($name, '__MACOSX/') || basename($name) === '.DS_Store') {
                continue;
            }
            if (! preg_match('#^[A-Za-z0-9][A-Za-z0-9._-]*(/[A-Za-z0-9][A-Za-z0-9._-]*){0,3}$#', $name) || str_contains($name, '..')) {
                $this->error($name, 'bad_path', '文件路径只能用字母、数字、点、横线、下划线，最多 4 级，不能有 .. 或以点开头');

                continue;
            }
            // 符号链接（Unix 模式位 0120000）一律拒
            if ($zip->getExternalAttributesIndex($i, $opsys, $attr) && $opsys === ZipArchive::OPSYS_UNIX && (($attr >> 16) & 0170000) === 0120000) {
                $this->error($name, 'symlink', '包里不能有符号链接');

                continue;
            }
            $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
            if (! in_array($ext, array_merge(self::TEXT_EXT, self::IMAGE_EXT), true)) {
                $this->error($name, 'file_type', '不允许的文件类型 .'.$ext.'（服务商素材包不能带脚本或代码，只能是 json / mustache / css / 图片）');

                continue;
            }
            $size = (int) ($st['size'] ?? 0);
            $csize = max(1, (int) ($st['comp_size'] ?? 0));
            if ($size / $csize > (int) ($cfg['max_ratio'] ?? 100) && $size > 1048576) {
                $this->error($name, 'zip_bomb', '压缩比异常');

                continue;
            }
            $total += $size;
            if ($total > (int) ($cfg['max_unpacked_bytes'] ?? 12582912)) {
                $this->error($name, 'too_large_unpacked', '解压后超过上限');

                break;
            }
            $data = $zip->getFromIndex($i);
            if ($data === false || strlen($data) !== $size) {
                $this->error($name, 'bad_entry', '读不出这个文件');

                continue;
            }
            if (isset($files[strtolower($name)])) {
                $this->error($name, 'duplicate', '文件名重复（大小写不同也算）');

                continue;
            }
            $files[strtolower($name)] = ['name' => $name, 'ext' => $ext, 'data' => $data];
        }

        return $files;
    }

    private function manifest(array $files, ?string $expectKind): ?array
    {
        if (! isset($files['manifest.json'])) {
            $this->error('manifest.json', 'missing', '缺 manifest.json');

            return null;
        }
        $m = json_decode($files['manifest.json']['data'], true);
        if (! is_array($m) || array_is_list($m)) {
            $this->error('manifest.json', 'bad_json', 'manifest.json 不是 JSON 对象');

            return null;
        }
        $kind = (string) ($m['kind'] ?? '');
        if (! in_array($kind, ['theme', 'section'], true)) {
            $this->error('manifest.kind', 'enum', 'kind 只能是 theme 或 section');

            return null;
        }
        if ($expectKind !== null && $kind !== $expectKind) {
            $this->error('manifest.kind', 'kind_mismatch', '这个商品是「'.($expectKind === 'theme' ? '主题' : '区块').'」，包里的 kind 是 '.$kind);
        }
        $key = (string) ($m['key'] ?? '');
        if (! preg_match('/^[a-z][a-z0-9_-]{1,29}$/', $key)) {
            $this->error('manifest.key', 'pattern', 'key 只能用小写字母开头的字母、数字、横线、下划线，2–30 位');
        }
        $name = trim((string) ($m['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 40 || $name !== strip_tags($name)) {
            $this->error('manifest.name', 'invalid', 'name 必填，40 字以内，纯文本');
        }
        if (! preg_match('/^\d{1,3}\.\d{1,3}\.\d{1,3}$/', (string) ($m['version'] ?? ''))) {
            $this->error('manifest.version', 'pattern', 'version 格式为 x.y.z');
        }
        $sectionType = null;
        if ($kind === 'section') {
            $sectionType = (string) ($m['section_type'] ?? $key);
            if (! preg_match('/^[a-z][a-z0-9_]{1,29}$/', $sectionType)) {
                $this->error('manifest.section_type', 'pattern', 'section_type 只能用小写字母、数字、下划线');
            }
        }
        // Q2-包格式 §2：variants 是 [{key, name}]；也收旧写法 ["key", …]
        $variants = array_values(array_map(fn ($v) => is_array($v) ? (string) ($v['key'] ?? '') : (is_scalar($v) ? (string) $v : ''), (array) ($m['variants'] ?? [])));
        if (count($variants) > 12) {
            $this->error('manifest.variants', 'too_many', '变体最多 12 个');
        }
        foreach ($variants as $i => $v) {
            if (! preg_match('/^[a-z][a-z0-9_-]{0,23}$/', $v)) {
                $this->error('manifest.variants['.$i.']', 'pattern', '变体名只能用小写字母、数字、横线、下划线');
            }
        }
        $themes = array_values(array_map('strval', (array) ($m['themes'] ?? ['*'])));
        foreach ($themes as $i => $t) {
            if ($t !== '*' && ! preg_match('/^[a-z][a-z0-9_-]{1,40}$/', $t)) {
                $this->error('manifest.themes['.$i.']', 'pattern', '适配主题写主题键或 *');
            }
        }
        $shots = array_values(array_map('strval', (array) ($m['screenshots'] ?? [])));
        if ($shots === []) {
            $shots = array_values(array_map(fn ($f) => $f['name'], array_filter($files, fn ($f, $k) => str_starts_with($k, 'screenshots/') && in_array($f['ext'], self::IMAGE_EXT, true), ARRAY_FILTER_USE_BOTH)));
            sort($shots);
        }
        if ($shots === []) {
            $this->error('manifest.screenshots', 'missing', '至少放 1 张截图（screenshots/ 目录）');
        }
        if (count($shots) > 10) {
            $this->error('manifest.screenshots', 'too_many', '截图最多 10 张');
        }
        foreach ($shots as $i => $s) {
            $f = $files[strtolower($s)] ?? null;
            if ($f === null || ! in_array($f['ext'], self::IMAGE_EXT, true)) {
                $this->error('manifest.screenshots['.$i.']', 'missing', '截图文件不在包里或不是图片：'.$s);
            }
        }
        // Q2-包格式 §1：schema.json / templates 区块必需、主题禁止（主题只有 manifest tokens + style.css）
        if ($kind === 'section' && ! isset($files['schema.json'])) {
            $this->error('schema.json', 'missing', '缺 schema.json');
        }
        if ($kind === 'section' && ! isset($files['fixture.json'])) {
            $this->error('fixture.json', 'missing', '区块要带 fixture.json（示例数据，审核预览用）');
        }
        if ($kind === 'theme' && (isset($files['schema.json']) || $this->templates($files) !== [])) {
            $this->error('templates/', 'theme_forbidden', '主题包不能带 schema.json / 模板（只放 manifest tokens + style.css）');
        }
        if ($kind === 'theme' && ! isset($files['style.css'])) {
            $this->error('style.css', 'missing', '主题包要带 style.css');
        }
        if ($kind === 'section' && $this->templates($files) === []) {
            $this->error('templates/', 'missing', '至少一个模板（templates/<变体>.mustache）');
        }
        $desc = mb_substr(trim(strip_tags((string) ($m['description'] ?? ''))), 0, 200);

        return ['kind' => $kind, 'key' => $key, 'name' => mb_substr($name, 0, 40), 'version' => (string) ($m['version'] ?? ''), 'section_type' => $sectionType,
            'variants' => $variants !== [] ? $variants : array_values(array_map(fn ($f) => pathinfo($f['name'], PATHINFO_FILENAME), $this->templates($files))),
            'themes' => $themes, 'screenshots' => $shots, 'description' => $desc,
            // Q2-包格式 §2 的展示字段（Q5 浏览列表用；纯文本、截断）
            'category' => mb_substr(strip_tags((string) (is_scalar($m['category'] ?? null) ? $m['category'] : '')), 0, 20),
            'industry' => self::words($m['industry'] ?? []), 'tags' => self::words($m['tags'] ?? [])];
    }

    private static function words(mixed $v): array
    {
        return array_values(array_slice(array_filter(array_map(fn ($x) => is_scalar($x) ? mb_substr(trim(strip_tags((string) $x)), 0, 8) : '', (array) $v)), 0, 5));
    }

    /** @return array<string, array> 模板文件 */
    private function templates(array $files): array
    {
        return array_filter($files, fn ($f, $k) => $f['ext'] === 'mustache', ARRAY_FILTER_USE_BOTH);
    }

    private function checkJsonFiles(array $files): void
    {
        foreach ($files as $f) {
            if ($f['ext'] !== 'json') {
                continue;
            }
            if (strlen($f['data']) > 262144) {
                $this->error($f['name'], 'too_large', 'JSON 文件不能超过 256KB');

                continue;
            }
            $doc = json_decode($f['data'], true);
            if (json_last_error() !== JSON_ERROR_NONE) {
                $this->error($f['name'], 'bad_json', 'JSON 格式不对：'.json_last_error_msg());

                continue;
            }
            // fixture / schema 里的文本最终也会被渲染：夹带脚本的字符串直接拒（渲染器会转义，这里是第二道）。按解码后的字符串查（< 之类的写法也逃不掉）
            $strings = [];
            $doc = is_array($doc) ? $doc : [$doc];
            array_walk_recursive($doc, static function ($v, $k) use (&$strings) {
                $strings[] = (string) $k;
                if (is_string($v)) {
                    $strings[] = $v;
                }
            });
            $this->scanMarkup($f['name'], implode("\n", $strings), true);
        }
    }

    private function checkTemplates(array $files, array $manifest, array $behaviors): void
    {
        foreach ($this->templates($files) as $f) {
            $src = $f['data'];
            if (strlen($src) > 131072) {
                $this->error($f['name'], 'too_large', '单个模板不能超过 128KB');

                continue;
            }
            if (! mb_check_encoding($src, 'UTF-8')) {
                $this->error($f['name'], 'encoding', '模板必须是 UTF-8');

                continue;
            }
            $this->checkMustache($f['name'], $src);
            $this->scanMarkup($f['name'], $src, false);
            if (preg_match_all('/\sdata-jdy-([a-z0-9_-]+)\s*=?/i', $src, $mm)) {
                // FD7：与 Q2-包格式 §6 对齐——容器之外还有子元素 / 参数属性（轮播 slide/prev/next/dot/autoplay/interval、选项卡 tab/panel、折叠 toggle/panel）
                $known = array_merge($behaviors, self::BEHAVIOR_PARTS);
                foreach ($mm[1] as $attr) {
                    $base = strtolower(explode('-', $attr)[0]);
                    if (! in_array($base, $known, true)) {
                        $this->error($f['name'], 'behavior', '不认识的行为属性 data-jdy-'.$attr.'（只能用 '.implode(' / ', array_map(fn ($b) => 'data-jdy-'.$b, $behaviors)).'）');
                    }
                }
            }
            // style="" 属性里的 CSS 与 style.css 同一套过滤
            if (preg_match_all('/\sstyle\s*=\s*("([^"]*)"|\'([^\']*)\')/i', $src, $sm)) {
                foreach ($sm[0] as $i => $_) {
                    $this->cssRules($f['name'], html_entity_decode($sm[2][$i] !== '' ? $sm[2][$i] : $sm[3][$i], ENT_QUOTES | ENT_HTML5), $files);
                }
            }
        }
    }

    /** Mustache 子集：{{var}} {{a.b}} {{.}} {{#sec}} {{^sec}} {{/sec}} {{! 注释}}；不许 {{{ }}} {{& }} {{> }} {{< }} {{= =}} {{$ }}，区段要配对 */
    private function checkMustache(string $path, string $src): void
    {
        if (str_contains($src, '{{{')) {
            $this->error($path, 'raw_output', '不能用 {{{ }}} 输出未转义内容');
        }
        $stack = [];
        $n = preg_match_all('/\{\{(.*?)\}\}/s', $src, $m, PREG_OFFSET_CAPTURE);
        for ($i = 0; $i < $n; $i++) {
            $tag = trim($m[1][$i][0]);
            if ($tag === '') {
                $this->error($path, 'empty_tag', '空标签 {{}}');

                continue;
            }
            $sigil = $tag[0];
            if ($sigil === '!') {
                continue;
            }
            if (in_array($sigil, ['{', '&', '>', '<', '=', '$'], true)) {
                $this->error($path, 'tag_forbidden', '模板只支持变量、区段与条件：不能用 {{'.$sigil.' …}}（未转义输出 / 引入文件 / 改分隔符 / 继承）');

                continue;
            }
            $isSection = in_array($sigil, ['#', '^', '/'], true);
            $name = $isSection ? trim(substr($tag, 1)) : $tag;
            // FD7：与 Q2-包格式 §4.1 对齐——变量可带输出助手 url: img: srcset: rich: nl2br: pkg:（区段不行）；
            // 名字 = . | @index @number @first @last | 路径（段 = 字段名或 0–99 的数组下标）
            if (! $isSection && preg_match('/^([a-z][a-z0-9]{0,15}):(.*)$/s', $name, $hm)) {
                if (! in_array($hm[1], self::HELPERS, true)) {
                    $this->error($path, 'tag_name', '不认识的输出助手：{{'.mb_substr($tag, 0, 40).'}}（只能用 '.implode(': ', self::HELPERS).':）');

                    continue;
                }
                $name = trim($hm[2]);
                if ($hm[1] === 'pkg') {
                    if (! preg_match('#^[A-Za-z0-9_][A-Za-z0-9_./-]{0,120}$#', $name) || str_contains($name, '..')) {
                        $this->error($path, 'tag_name', '包内文件名不合法：{{'.mb_substr($tag, 0, 40).'}}');
                    }

                    continue;
                }
            }
            if ($name !== '.' && ! preg_match('/^(@(index|number|first|last)|[A-Za-z_][A-Za-z0-9_]{0,31}(\.([A-Za-z_][A-Za-z0-9_]{0,31}|[0-9]{1,2})){0,7})$/', $name)) {
                $this->error($path, 'tag_name', '标签名不合法：{{'.mb_substr($tag, 0, 40).'}}（只能是字段名，不能调函数或写表达式）');

                continue;
            }
            if ($sigil === '#' || $sigil === '^') {
                $stack[] = $name;
                if (count($stack) > 8) {
                    $this->error($path, 'too_deep', '区段嵌套不能超过 8 层');
                }
            } elseif ($sigil === '/') {
                $open = array_pop($stack);
                if ($open !== $name) {
                    $this->error($path, 'unbalanced', '区段 {{/'.$name.'}} 没有对应的开始标签');
                }
            }
        }
        if ($stack !== []) {
            $this->error($path, 'unbalanced', '区段没有闭合：{{#'.end($stack).'}}');
        }
        if (preg_match('/\{\{(?![^{}]*\}\})/', $src)) {
            $this->warn($path, 'stray_braces', '有不成对的 {{，会当普通文字输出');
        }
    }

    /** 夹带脚本 / 危险标签 / 事件属性 / 危险协议（模板全文 + JSON 字符串） */
    private function scanMarkup(string $path, string $src, bool $isData): void
    {
        $plain = html_entity_decode((string) preg_replace('/\{\{.*?\}\}/s', '', $src), ENT_QUOTES | ENT_HTML5);
        $flat = (string) preg_replace('/[\x00-\x20]+/', '', strtolower($plain));
        foreach (self::FORBIDDEN_TAGS as $t) {
            if (preg_match('/<\s*\/?\s*'.$t.'\b/i', $plain)) {
                $this->error($path, 'tag_'.$t, ($isData ? '数据里' : '模板里').'不能有 <'.$t.'> 标签（不允许任何脚本，样式写进 style.css）');
            }
        }
        if (preg_match('/<[^>]*\son[a-z]+\s*=/i', $plain) || ($isData && preg_match('/\son[a-z]+\s*=\s*["\']/i', $plain))) {
            $this->error($path, 'event_attr', '不能有 on* 事件属性（交互只能用 data-jdy-carousel / tabs / accordion / lightbox）');
        }
        foreach (['javascript:', 'vbscript:', 'data:text/html', 'data:application', 'data:image/svg'] as $proto) {
            if (str_contains($flat, $proto)) {
                $this->error($path, 'protocol', '不能出现 '.$proto.' 链接');
            }
        }
        if (! $isData && preg_match('/<\s*(img|source|video|audio|a)\b[^>]*\s(src|href|srcset|poster)\s*=\s*["\']?\s*(https?:)?\/\//i', $plain)) {
            $this->error($path, 'external_ref', '模板里不能直接引外部地址（图片用包内文件或参数，链接用参数）');
        }
        if (! $isData && preg_match('/\sxlink:href\s*=|<\s*use\b/i', $plain)) {
            $this->error($path, 'svg_ref', 'SVG 不能用 <use> / xlink:href 引用');
        }
    }

    private function checkCss(array $files): void
    {
        foreach ($files as $f) {
            if ($f['ext'] !== 'css') {
                continue;
            }
            if (strlen($f['data']) > 102400) {
                $this->error($f['name'], 'too_large', 'CSS 不能超过 100KB');

                continue;
            }
            $this->cssRules($f['name'], $f['data'], $files);
        }
    }

    /** J2 CSS 过滤 */
    private function cssRules(string $path, string $css, array $files): void
    {
        $css = (string) preg_replace('#/\*.*?\*/#s', '', $css);
        if (str_contains($css, '\\')) {
            $this->error($path, 'css_escape', 'CSS 里不能用反斜杠转义（防止绕过过滤）');
        }
        $low = strtolower($css);
        foreach (['@import' => '@import', 'expression(' => 'expression()', 'behavior' => 'behavior', '-moz-binding' => '-moz-binding', 'javascript:' => 'javascript:',
            '</style' => '</style>', '<script' => '<script>', '@charset' => null] as $needle => $label) {
            if ($label !== null && str_contains($low, $needle)) {
                $this->error($path, 'css_forbidden', 'CSS 里不能用 '.$label);
            }
        }
        if (preg_match_all('/url\s*\(\s*([\'"]?)(.*?)\1\s*\)/is', $css, $m)) {
            foreach ($m[2] as $u) {
                $u = trim($u);
                // FD7：模板 style 属性里的 background-image:url({{img:…}}) / url({{pkg:…}})（Q2-包格式 §4.3），值由渲染器再过滤
                if (preg_match('/^\{\{\s*(img|pkg):[^{}]+\}\}$/', $u)) {
                    continue;
                }
                if (str_starts_with($u, 'static:')) {
                    if (! preg_match('#^static:[a-z0-9][a-z0-9/._-]{0,200}$#i', $u) || str_contains($u, '..')) {
                        $this->error($path, 'css_url', '平台图库地址不合法：'.mb_substr($u, 0, 80));
                    }

                    continue;
                }
                $rel = ltrim((string) preg_replace('#^\./#', '', $u), '/');
                if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $u) || str_starts_with($u, '//') || str_contains($u, '..') || ! isset($files[strtolower($rel)])
                    || ! in_array($files[strtolower($rel)]['ext'], self::IMAGE_EXT, true)) {
                    $this->error($path, 'css_url', 'url() 只能引用包内图片或平台图库（static:…）：'.mb_substr($u, 0, 80));
                }
            }
        } elseif (preg_match('/url\s*\(/i', $css)) {
            $this->error($path, 'css_url', 'url() 写法不认识');
        }
        if (preg_match('/@font-face/i', $css) && ! preg_match('/@font-face\s*\{[^}]*src\s*:\s*url\(\s*[\'"]?static:/i', $css)) {
            $this->warn($path, 'font_face', '@font-face 只能用平台图库里的字体');
        }
    }

    /** 图片按文件头核对类型（防止把 HTML / SVG 改名成 .png） */
    private function checkImages(array $files, array $manifest): void
    {
        foreach ($files as $f) {
            if (! in_array($f['ext'], self::IMAGE_EXT, true)) {
                continue;
            }
            if (self::imageMime($f['data']) === null) {
                $this->error($f['name'], 'image_type', '文件内容不是 png / jpg / webp / gif 图片');
            } elseif (strlen($f['data']) > 2097152) {
                $this->error($f['name'], 'too_large', '单张图片不能超过 2MB');
            }
        }
    }

    public static function imageMime(string $data): ?string
    {
        return match (true) {
            str_starts_with($data, "\x89PNG\r\n\x1a\n") => 'image/png',
            str_starts_with($data, "\xFF\xD8\xFF") => 'image/jpeg',
            str_starts_with($data, 'GIF87a'), str_starts_with($data, 'GIF89a') => 'image/gif',
            str_starts_with($data, 'RIFF') && substr($data, 8, 4) === 'WEBP' => 'image/webp',
            default => null,
        };
    }

    private function error(string $path, string $code, string $message): void
    {
        if (count($this->errors) < 100) {
            $this->errors[] = ['path' => $path, 'code' => $code, 'message' => $message];
        }
    }

    private function warn(string $path, string $code, string $message): void
    {
        if (count($this->warnings) < 50) {
            $this->warnings[] = ['path' => $path, 'code' => $code, 'message' => $message];
        }
    }

    private function result(?array $meta, array $files, string $sha, ?string $code = null, ?string $message = null): array
    {
        if ($code !== null) {
            $this->error('', $code, (string) $message);
        }

        return ['ok' => $this->errors === [], 'errors' => $this->errors, 'warnings' => $this->warnings, 'meta' => $meta, 'files' => array_values($files), 'sha256' => $sha];
    }
}
