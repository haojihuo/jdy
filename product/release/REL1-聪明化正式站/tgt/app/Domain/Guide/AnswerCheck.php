<?php

namespace App\Domain\Guide;

use App\Domain\Guide\Models\GuideEntry;

/**
 * 回答的程序核对（不靠模型自觉）：
 *   - 引用的资料必须真的存在（正文或目录里给过模型），其余去掉；
 *   - 有结论却一条有效引用都没有 → 改判「不确定」；
 *   - 总结论与逐项判断、逐项判断与它唯一引用的资料互相矛盾时，以更保守的为准；
 *   - 正文里的链接、图片一律去掉，站内入口与配图只能由资料条目带出；
 *   - 正文用「」括起来的名称、带单位的数字，资料和问题里都找不到的，列出来提示核对；
 *   - 需求分析另外核对：字段类型必须是系统真有的、建议的版本不能低于资料写明的最低版本。
 */
final class AnswerCheck
{
    private const OK = ['yes', 'partial', 'no', 'unknown', 'info'];

    private const EDITIONS = ['free', 'basic', 'pro', 'flagship'];

    private const ALIAS = ['文本' => '单行文本', '日期' => '日期时间', '时间' => '日期时间', '日期/时间' => '日期时间', '下拉' => '下拉框', '下拉单选' => '下拉框', '单选' => '单选按钮组', '单选按钮' => '单选按钮组',
        '多选' => '复选框组', '复选框' => '复选框组', '下拉多选' => '下拉复选框', '金额' => '数字', '成员' => '成员单选', '部门' => '部门单选', '关联数据' => '选择数据', '关联表单' => '选择数据', '子表' => '子表单'];

    private const LINK = '~!?\[([^\]\n]*)\]\((?:[^()\n]|\([^()\n]*\))*\)~u';

    /**
     * @param  array<string, mixed>|null  $meta
     * @param  array<string, GuideEntry>  $seen  这一轮给模型看过正文的资料
     * @param  string  $question  用户说过的话（含前几轮），他自己报的数字不算没有依据
     * @param  list<string>  $unread  其中只看过目录、没看过正文的：逐项判断以资料自己标的支持程度为准
     * @return array{verdict: array<string, mixed>, answer: string, check: array<string, mixed>}
     */
    public static function run(?array $meta, string $body, array $seen, string $question, array $unread = [], bool $analysis = false): array
    {
        $fixes = [];
        $meta ??= [];
        $support = in_array($meta['support'] ?? '', self::OK, true) ? $meta['support'] : 'unknown';
        $dropped = [];
        $refs = self::ids($meta['refs'] ?? [], $seen, $dropped);

        $points = [];
        foreach (is_array($meta['points'] ?? null) ? array_slice($meta['points'], 0, $analysis ? 14 : 8) : [] as $p) {
            $name = is_array($p) ? self::plain($p['name'] ?? '', 60) : '';
            if ($name === '') {
                continue;
            }
            $s = in_array($p['support'] ?? '', ['yes', 'partial', 'no', 'unknown'], true) ? $p['support'] : 'unknown';
            $pr = self::ids($p['refs'] ?? [], $seen, $dropped);
            if ($pr === [] && $s !== 'unknown') {
                $fixes[] = "「{$name}」没有资料依据，改为不确定";
                $s = 'unknown';
            } elseif ($s === 'yes' && array_unique(array_map(static fn (string $id): string => $seen[$id]->support, $pr)) === ['no']) {
                $fixes[] = "「{$name}」引用的资料写的是不支持";
                $s = 'no';
            } elseif ($s === 'yes' && array_diff($pr, $unread) === [] && ! in_array('yes', array_map(static fn (string $id): string => $seen[$id]->support, $pr), true)) {
                $fixes[] = "「{$name}」引用的资料写的是部分支持";
                $s = 'partial';
            }
            // 组合推断：拼起来的每一项都得真能用，有一项资料写着不支持就不能算全支持
            $basis = ($p['basis'] ?? '') === 'combined' && in_array($s, ['yes', 'partial'], true) ? 'combined' : 'direct';
            if ($basis === 'combined' && $s === 'yes' && in_array('no', array_map(static fn (string $id): string => $seen[$id]->support, $pr), true)) {
                $fixes[] = "「{$name}」拼的几项里有不支持的，改为部分支持";
                $s = 'partial';
            }
            $points[] = ['name' => $name, 'support' => $s, 'basis' => $basis, 'note' => self::plain($p['note'] ?? '', 160), 'refs' => $pr] + ($analysis ? ['feature' => self::plain($p['feature'] ?? '', 40)] : []);
            $refs = array_merge($refs, $pr);
        }

        // 正文：去链接和图片，收集并编号引用
        $links = preg_match_all(self::LINK, $body);
        $body = (string) preg_replace(self::LINK, '$1', $body);
        $body = (string) preg_replace('~<[^>\n]{1,200}>|https?://\S+~u', '', $body);
        preg_match_all('/\[\[([a-z0-9-]+\.[a-z0-9-]+)\]\]/', $body, $m);
        $refs = array_values(array_unique(array_merge($refs, self::ids($m[1], $seen, $dropped))));
        $number = array_flip($refs);
        $body = (string) preg_replace_callback('/\s*\[\[([^\[\]\n]{1,300})\]\]/u', static function (array $x) use ($number): string {
            $ns = [];
            foreach (preg_split('/[\s,，、]+/u', $x[1]) ?: [] as $id) {
                if (isset($number[$id])) {
                    $ns[] = '['.($number[$id] + 1).']';
                }
            }

            return implode('', array_unique($ns));
        }, $body);

        if ($refs === [] && in_array($support, ['yes', 'partial', 'no'], true)) {
            $fixes[] = '没有任何资料依据，结论改为不确定';
            $support = 'unknown';
        }
        $kinds = array_values(array_unique(array_column($points, 'support')));
        if ($analysis) {
            $support = $points === [] ? ($support === 'info' ? 'info' : 'unknown') : self::overall($kinds, $support);
        } elseif (count($points) > 0 && in_array($support, ['yes', 'partial', 'no'], true)) {
            if ($kinds === ['unknown']) {
                $fixes[] = '逐项都没有依据，结论改为不确定';
                $support = 'unknown';
            } elseif ($support === 'yes' && $kinds !== ['yes']) {
                $fixes[] = '逐项里有做不到或有限制的，总结论改为部分支持';
                $support = $kinds === ['no'] ? 'no' : 'partial';
            } elseif ($support === 'partial' && $kinds === ['no']) {
                $support = 'no';
                $fixes[] = '逐项都不支持，总结论改为不支持';
            }
        }
        if ($dropped !== []) {
            $fixes[] = '去掉了没有依据的引用';
        }
        if ($links > 0) {
            $fixes[] = '去掉了模型自己写的链接';
        }

        $nav = [];
        $navIds = self::ids($meta['nav'] ?? [], $seen);
        foreach ($navIds ?: array_slice($refs, 0, 2) as $id) {
            foreach ((array) ($seen[$id]->payload['nav'] ?? []) as $n) {
                $nav[$n['path']] ??= $n + ['for' => $seen[$id]->audience === 'platform' ? 'platform' : 'tenant'];
            }
        }
        $images = [];
        $media = static fn (string $id): array => (array) ($seen[$id]->payload['images'] ?? []);
        // 模型没挑，或挑的那几条其实没有图：用前几条引用里第一条有图的
        $pick = array_filter(self::ids($meta['images'] ?? [], $seen), static fn (string $id): bool => $media($id) !== []);
        foreach ($pick ?: array_slice(array_filter(array_slice($refs, 0, 4), static fn (string $id): bool => $media($id) !== []), 0, 1) as $id) {
            foreach ($media($id) as $img) {
                $images[$img['name']] ??= $img + ['ref' => $id];
            }
        }
        $follow = [];
        foreach (is_array($meta['follow_ups'] ?? null) ? $meta['follow_ups'] : [] as $f) {
            if (is_string($f) && ($f = self::plain($f, 50)) !== '') {
                $follow[] = $f;
            }
        }

        $strange = [];
        $extra = [];
        if ($analysis) {
            $body = self::fieldTypes($body, $strange);
            $asks = [];
            foreach (is_array($meta['questions'] ?? null) ? $meta['questions'] : [] as $q) {
                if (is_array($q) && ($text = self::plain($q['q'] ?? '', 120)) !== '') {
                    $asks[] = ['q' => $text, 'options' => array_slice(array_values(array_filter(array_map(static fn ($o): string => self::plain($o, 40), (array) ($q['options'] ?? [])))), 0, 4)];
                }
            }
            $extra = ['plan' => self::plan($meta['plan'] ?? null, $points, $seen, $fixes), 'questions' => array_slice($asks, 0, 2),
                'assumptions' => array_slice(array_values(array_filter(array_map(static fn ($a): string => self::plain($a, 120), (array) ($meta['assumptions'] ?? [])))), 0, 3)];
        }

        $summary = self::plain($meta['summary'] ?? '', 240);
        $asking = $analysis && $points === [] && $extra['questions'] !== [];
        if ($asking) {
            $support = 'info'; // 只是在反问，不是「查不到依据」
        }
        if ($support === 'unknown' && ($summary === '' || ($meta['support'] ?? '') !== 'unknown')) {
            $summary = '资料库里没有找到足够的依据，不能确定是否支持。';
        }
        $evidence = $question;
        foreach ($seen as $e) {
            $evidence .= "\n".GuidePrompt::entry($e);
        }
        $said = $summary."\n".implode("\n", array_map(static fn (array $p): string => $p['name'].' '.$p['note'], $points))."\n".($extra['plan']['why'] ?? '')."\n";
        $open = [...array_values(array_unique($strange)), ...self::unverified($analysis ? $said.self::menus($body) : $said.$body, $said.($analysis ? self::claims($body) : $body),
            $analysis ? $evidence."\n".implode('，', $extra['assumptions'])."\n".self::coined($body, $points) : $evidence)];

        return [
            'verdict' => [
                'mode' => $analysis ? 'plan' : 'answer',
                'basis' => ($meta['basis'] ?? '') === 'combined' && in_array($support, ['yes', 'partial'], true) ? 'combined' : 'direct',
                'support' => $support,
                'summary' => $summary,
                'points' => $points,
                'refs' => array_map(static fn (string $id): array => self::ref($seen[$id]), $refs),
                'nav' => array_slice(array_values($nav), 0, 3),
                'images' => $support === 'unknown' ? [] : array_slice(array_values($images), 0, 3),
                'follow_ups' => array_slice(array_values(array_unique($follow)), 0, 3),
            ] + $extra,
            'answer' => trim($body),
            'check' => ['fixes' => array_values(array_unique($fixes)), 'unverified' => array_slice($open, 0, 12)],
        ];
    }

    /** @return array<string, mixed> */
    public static function ref(GuideEntry $e): array
    {
        return ['id' => $e->key, 'entry_id' => $e->id, 'title' => $e->title, 'module' => $e->module_label, 'support' => $e->support, 'audience' => $e->audience,
            'confidence' => $e->payload['confidence'] ?? 'medium', 'sources' => array_slice((array) ($e->payload['sources'] ?? []), 0, 4), 'updated_at' => $e->updated_at?->toIso8601String()];
    }

    /**
     * 需求分析：总结论由逐项推出来，模型自己说得更保守就听它的。
     *
     * @param  list<string>  $kinds
     */
    private static function overall(array $kinds, string $said): string
    {
        $real = array_values(array_diff($kinds, ['unknown']));
        $got = match (true) {
            $real === [] => 'unknown',
            $kinds === ['yes'] => 'yes',
            $kinds === ['no'] => 'no',
            default => 'partial',
        };

        return $got === 'yes' && $said === 'partial' ? 'partial' : $got;
    }

    /**
     * 需要的版本：不能低于用到的功能在资料里写明的最低版本。
     *
     * @param  list<array<string, mixed>>  $points
     * @param  array<string, GuideEntry>  $seen
     * @param  list<string>  $fixes
     * @return array{edition: string, why: string, needs: list<array{title: string, edition: string}>}|null
     */
    private static function plan(mixed $raw, array $points, array $seen, array &$fixes): ?array
    {
        $needs = [];
        $floor = 0;
        foreach ($points as $p) {
            if (! in_array($p['support'], ['yes', 'partial'], true)) {
                continue;
            }
            foreach ($p['refs'] as $id) {
                $plans = array_intersect(self::EDITIONS, (array) ($seen[$id]->payload['plans'] ?? []));
                $min = $plans === [] ? 0 : (int) array_key_first($plans);
                if ($min > 0) {
                    $floor = max($floor, $min);
                    $needs[$id] = ['title' => $seen[$id]->title, 'edition' => self::EDITIONS[$min]];
                }
            }
        }
        // 行业场景是一整套做法，不是单个功能；有具体功能时只列功能
        $needs = array_filter($needs, static fn (string $id): bool => ! str_starts_with($id, 'scenario.'), ARRAY_FILTER_USE_KEY) ?: $needs;
        $raw = is_array($raw) ? $raw : [];
        $at = array_search($raw['edition'] ?? '', self::EDITIONS, true);
        if ($points === [] || ($at === false && $floor === 0)) {
            return null;
        }
        // 理由里明说某个版本装不下，就不能再建议它
        $why = (string) (is_string($raw['why'] ?? null) ? $raw['why'] : '');
        foreach (['免费版', '基础版', '专业版'] as $i => $name) {
            if (preg_match("/{$name}(?:(?!够用|足够|版|如果|若|以后)[^。；;]){0,20}(?:装不下|放不下|不够(?!再|时|可|就|的话|则))/u", $why) === 1) {
                $floor = max($floor, $i + 1);
            }
        }
        if ($at !== false && $at < $floor) {
            $fixes[] = '建议的版本低于最低要求，已调高';
        }

        return ['edition' => self::EDITIONS[max((int) $at, $floor)], 'why' => self::plain($raw['why'] ?? '', 200), 'needs' => array_slice(array_values($needs), 0, 8)];
    }

    /** 字段表里的类型写成系统真有的名字；对不上的列出来提示 @param list<string> $strange */
    private static function fieldTypes(string $body, array &$strange): string
    {
        $col = null;
        $lines = explode("\n", $body);
        foreach ($lines as $i => $line) {
            if (! str_starts_with(ltrim($line), '|')) {
                $col = null;

                continue;
            }
            $cells = explode('|', $line);
            if ($col === null) {
                $at = array_search('类型', array_map('trim', $cells), true);
                $col = $at === false ? -1 : $at;

                continue;
            }
            $cell = trim($cells[$col] ?? '');
            if ($col < 0 || $cell === '' || preg_match('/^[-: ]+$/', $cell) === 1) {
                continue;
            }
            $kinds = [];
            foreach (preg_split('#\s*(?:/|、|或)\s*#u', trim((string) preg_replace('/[（(].*?[)）]/u', '', $cell))) ?: [] as $t) {
                $t = self::ALIAS[$t] ?? $t;
                $kinds[] = $t;
                if ($t !== '' && ! in_array($t, GuidePrompt::FIELD_TYPES, true)) {
                    $strange[] = '字段类型「'.$t.'」';
                }
            }
            preg_match('/[（(].*$/u', $cell, $tail);
            $cells[$col] = ' '.implode(' / ', $kinds).($tail[0] ?? '').' ';
            $lines[$i] = implode('|', $cells);
        }

        return implode("\n", $lines);
    }

    /** 方案里自己起的名字：表单名（加粗的）、字段名（表格第一列）、需求名，不拿去资料里找 */
    private static function coined(string $body, array $points): string
    {
        preg_match_all('/\*\*([^*\n]{1,40})\*\*|^\s*\|\s*([^|\n]{1,40}?)\s*\|/mu', $body, $m);

        return implode('，', array_filter([...$m[1], ...$m[2], ...array_column($points, 'name')]));
    }

    /** 方案里说到菜单、按钮的句子：名字必须是系统真有的。新建的系统、报表叫什么名字随他起 */
    private static function menus(string $body): string
    {
        $body = (string) preg_replace('/^\s*\|.*$/mu', '', $body);
        $body = (string) preg_replace('/(?:新建|建|创建|命名为|取名|叫|例如|比如|如|放)(?:一个|一张)?(?:「[^」\n]{1,24}」[、和及]?)+/u', '', $body);
        preg_match_all('/(?:点|点击|打开|进入|进|到|在|用|选|选择|勾选|启用|设为|配|设)(?:一个|一条)?「[^」\n]{1,24}」(?:\s*(?:→|->|>)\s*「[^」\n]{1,24}」)*/u', $body, $m);

        return implode("\n", $m[0]);
    }

    /** 方案里的天数、张数是设计出来的，不用核对；标了依据的、或在说上限额度的句子才核对 */
    private static function claims(string $body): string
    {
        $out = [];
        foreach (preg_split('/(?<=[。；;\n])/u', $body) ?: [] as $s) {
            if (preg_match('/\[\d+\]|最多|上限|不超过|额度|单次|MB|GB|算力点|(?:免费|基础|专业|旗舰)版/u', $s) === 1) {
                $out[] = $s;
            }
        }

        return implode("\n", $out);
    }

    /** @return list<string> */
    private static function unverified(string $names, string $numbers, string $evidence): array
    {
        $match = new EvidenceMatch($evidence);
        $out = [];
        preg_match_all('/「([^「」\n]{1,24})」/u', $names, $m);
        foreach ($m[1] as $t) {
            // 「A → B」「A > B」这类菜单路径拆开逐段核对
            foreach (preg_split('/\s*(?:→|->|>|›|\/)\s*/u', $t) ?: [] as $part) {
                // 一整句话、算式是在转述意思，不是菜单或按钮名
                if ($part === '' || mb_strlen($part) > 12 || preg_match('/[，,。；、？?！=+×]|\s/u', $part) === 1) {
                    continue;
                }
                if (! $match->name($part)) {
                    $out[] = '「'.$part.'」';
                }
            }
        }

        return array_slice(array_values(array_unique([...$out, ...$match->strangers($numbers)])), 0, 12);
    }

    /**
     * @param  array<string, GuideEntry>  $seen
     * @param  list<string>  $dropped
     * @return list<string>
     */
    private static function ids(mixed $list, array $seen, array &$dropped = []): array
    {
        $out = [];
        foreach (is_array($list) ? $list : [] as $id) {
            if (! is_string($id)) {
                continue;
            }
            if (isset($seen[$id])) {
                $out[] = $id;
            } else {
                $dropped[] = $id;
            }
        }

        return array_values(array_unique($out));
    }

    private static function plain(mixed $v, int $max): string
    {
        $s = is_string($v) ? $v : '';
        $s = (string) preg_replace([self::LINK, '~<[^>\n]{1,200}>|https?://\S+~u', '/\s*\[\[[^\]]*\]\]/u', '/\s+/u'], ['$1', '', '', ' '], $s);

        return trim(mb_substr($s, 0, $max));
    }
}
