<?php

namespace App\FormulaAssist;

/**
 * 一句话 → 公式，固定规则（不调模型、不扣点）。
 *
 * 三种结果：认出来了（回公式）；说得不清楚（抛 Clarify，反问）；没认出来（回 null，由用户决定要不要交给模型）。
 * 原则：有两种理解就反问，不替用户选；不认识的词当成「表单里没有这个字段」来问，不硬套。
 *
 * 做法：先把话里的字段名换成占位（⟨序号⟩），引号里的字换成 ⟪序号⟫，剩下的才按说法去对，
 * 所以字段名里带「加」「月」「天」这些字不会被当成算法。
 */
final class SentenceParser
{
    private const F = '⟨\d+⟩';

    private const N = '\d+(?:\.\d+)?';

    private const UNIT = '工作日|天|日|周|星期|礼拜|季度|季|月|年';

    /** 这些字单独出现时是说法，不当字段名；要引用同名字段，写成 [字段名] */
    private const RESERVED = ['今天', '现在', '当前', '合计', '总和', '总计', '求和', '平均', '平均值', '最大', '最小', '最大值', '最小值', '如果', '否则', '日期', '工作日', '小时', '分钟', '季度', '月底', '月初', '月末', '年底', '年初'];

    private const NOISE_HEAD = '请|麻烦|帮我|帮忙|我想要?|我要|希望|需要|自动地?|自动算出?|算一下|算出来?|计算出?|求出?|得出|得到|设置成|设置为|设成|设为|这个字段|这一项|这里|它|应该|直接|把|将|从|自|由|按照|按|根据|依据|拿|用|取|等于|就是|是|为|填(?!表)|写|显示|的|,';

    private const NOISE_TAIL = '就行了?|就可以了?|即可|就好了?|好了|吧|呢|啊|哦|的话|来算|来计算|计算|得出来?|的结果|,|的';

    /** @var list<array<string, mixed>> */
    private array $used = [];

    /** @var list<string> */
    private array $strings = [];

    private string $blank = '';

    /** @var list<string> */
    private array $blankRefs = [];

    private bool $inclusive = false;

    /** 换好占位的整句，反问时拿它改写出给用户点的答案 */
    private string $full = '';

    public function __construct(private readonly FieldBook $book) {}

    /**
     * @return array{formula: string, zero: ?string, empty: ?string}|null zero / empty：没填时当 0 算、没填时空着的两种写法（只有数字运算才分）
     *
     * @throws Clarify
     */
    public function parse(string $sentence): ?array
    {
        $this->used = $this->strings = $this->blankRefs = [];
        $this->blank = '';
        $this->inclusive = false;
        $this->full = '';

        $s = $this->encode($sentence);
        $s = $this->stripTarget($s);
        if (str_contains($s, '⟨t⟩')) {
            throw new Clarify("「{$this->book->target['label']}」不能用自己来算自己。请换成用别的字段来算。");
        }
        $round = null;
        $this->full = $s;
        $s = $this->takeModifiers($s, $round);
        if ($this->clean($s) === '') {
            throw $this->vague();
        }

        $node = $this->expr($s, $this->want());
        if ($node === null) {
            if ($this->isVague($s)) {
                throw $this->vague();
            }

            return null;
        }
        if ($node['t'] === 'lit' && $this->want() === 'any') {
            return null; // 光是一段文字，不像公式
        }
        if ($node['t'] === 'date' && $this->needsDateOnly($node)) {
            $node['f'] = Templates::fill('date_only', ['d' => $node['f']]);
        }
        if ($round !== null) {
            if ($node['t'] !== 'num') {
                throw new Clarify('保留几位小数、取整只对数字有用，这句话算出来的不是数字。请去掉这一段再试。');
            }
            $node['f'] = sprintf($round, $node['f']);
            $node['safe'] = false; // 空着的东西一取整就成了 0
        }
        if ($this->refsIn($node['f']) === [] && preg_match('/\b(?:TODAY|NOW)\(/', $node['f']) !== 1) {
            throw $this->vague(); // 只有一个写死的数，不是算出来的
        }

        return $this->withBlank(self::seal($node));
    }

    private function want(): string
    {
        return ['num' => 'num', 'date' => 'date'][$this->book->target['kind']] ?? 'any';
    }

    // ---------- 把话拆成能对说法的样子 ----------

    private static function norm(string $s): string
    {
        return (string) preg_replace('/\s+/u', '', mb_convert_kana($s, 'as'));
    }

    private function encode(string $raw): string
    {
        $s = mb_convert_kana(trim($raw), 'as');
        $s = str_replace(['⟨', '⟩', '⟪', '⟫'], '', $s);
        $s = strtr($s, ['【' => '[', '】' => ']', '“' => '"', '”' => '"', '「' => '"', '」' => '"', '『' => '"', '』' => '"', '‘' => "'", '’' => "'", '。' => ',', '；' => ',', ';' => ',', '：' => ':', '！' => '']);

        // 明确写出来的字段：[明细-数量]
        $s = (string) preg_replace_callback('/\[([^\[\]]+)\]/u', function (array $m) use ($s): string {
            $name = self::norm($m[1]);
            $hits = $this->hits(static fn (array $f): bool => self::norm($f['ref']) === $name);
            if ($hits === []) {
                if ($name === self::norm($this->book->target['label'])) {
                    return '⟨t⟩';
                }
                $hits = $this->hits(static fn (array $f): bool => self::norm($f['label']) === $name);
            }
            if ($hits === []) {
                throw $this->missing(trim($m[1]), 'any');
            }

            return $this->put($hits, $m[0], $s);
        }, $s);
        // 引号里的：正好是字段名就当字段，不然是固定文字
        $s = (string) preg_replace_callback('/"([^"]*)"|\'([^\']*)\'/u', function (array $m) use ($s): string {
            $text = $m[2] ?? $m[1];
            $name = self::norm($text);
            $hits = $name === '' ? [] : $this->hits(static fn (array $f): bool => self::norm($f['label']) === $name || self::norm($f['ref']) === $name);
            if ($hits !== []) {
                return $this->put($hits, $m[0], $s);
            }
            if ($name !== '' && $name === self::norm($this->book->target['label'])) {
                return '⟨t⟩';
            }
            $this->strings[] = $text;

            return '⟪'.(count($this->strings) - 1).'⟫';
        }, $s);
        $s = (string) preg_replace('/\s+/u', '', $s);
        $s = $this->scanLabels($s);
        $s = strtr($s, [
            '>=' => '大于等于', '<=' => '小于等于', '≥' => '大于等于', '≤' => '小于等于', '!=' => '不等于', '≠' => '不等于', '<>' => '不等于',
            '>' => '大于', '<' => '小于', '==' => '等于', '=' => '等于', '×' => '乘', '✕' => '乘', '✖' => '乘', '*' => '乘', '÷' => '除以', '/' => '除以',
            '+' => '加', '－' => '减', '−' => '减', '—' => '减', '-' => '减', ':' => ',', '?' => '', '？' => '', '，' => ',',
        ]);
        if (preg_match('/\d{4}(?:减|除以|年|\.)\d{1,2}(?:减|除以|月|\.)\d{1,2}/u', $s) === 1) {
            throw new Clarify('公式里不能写死某一天。请加一个日期字段填上这一天，再说「从那个字段往后推……」。');
        }
        $s = (string) preg_replace('/(?<=⟩|\)|\d)[xX](?=⟨|\(|\d)/u', '乘', $s);
        $s = $this->numerals($s);
        // 换个说法就一样的几种
        $s = (string) preg_replace('/(没填|没写|未填)('.self::F.')/u', '$2$1', $s);
        $s = (string) preg_replace('/的?(?:第2天|次日|隔天|翌日)(?=$|,)/u', '加1天', $s);
        $s = (string) preg_replace('/^比('.self::F.')(晚|早)(?=[\d⟨])/u', '$1$2', $s);
        $s = (string) preg_replace('/(?<=⟩)晚(?=\d)/u', '往后推', $s);
        if (preg_match('/(?:相乘|相加|相减|之和|之差|乘积)$/u', $s) === 1) {
            $s = str_replace('⟩⟨', '⟩和⟨', $s);
        }
        $s = (string) preg_replace('/百分之('.self::N.')/u', '$1%', $s);
        $s = (string) preg_replace('/,+/u', ',', $s);

        $s = trim($s, ',');

        // 「总价 = 数量乘单价」：等号前面是结果叫什么，不参与计算
        return (string) preg_replace('/^(?!如果|要是|若|当)[^⟨⟪,()\d]{1,10}等于(?=⟨|\(|\d)/u', '', $s);
    }

    /** @return list<array<string, mixed>> */
    private function hits(callable $fn): array
    {
        return array_values(array_filter($this->book->fields, $fn));
    }

    /** 从左到右找字段名，长的优先 */
    private function scanLabels(string $s): string
    {
        /** @var array<string, array{re: string, hits: list<array<string, mixed>>}> $pats */
        $pats = [];
        $add = static function (string $re, array $f) use (&$pats): void {
            $pats[$re] ??= ['re' => '/\G(?:'.$re.')/u', 'hits' => []];
            $pats[$re]['hits'][] = $f;
        };
        foreach ($this->book->fields as $f) {
            $l = self::norm($f['label']);
            if ($l === '' || mb_strpos($s, $l) === false) {
                continue;
            }
            $q = preg_quote($l, '/');
            if (mb_strlen($l) > 1 && ! in_array($l, self::RESERVED, true)) {
                $add($q, $f);
            }
            if ($f['group'] !== '') {
                $add(preg_quote(self::norm($f['group']), '/').'(?:表?(?:里面|里|中|内))?(?:所有|每一?行|各行)?的?(?:所有|每一?行|各行)?的?[-.]?'.$q, $f);
            } elseif (mb_strlen($l) > 1) {
                $add('主表(?:里|中)?的?'.$q, $f);
            }
        }
        $t = self::norm($this->book->target['label']);
        $target = mb_strlen($t) > 1 ? '/\G'.preg_quote($t, '/').'/u' : null;

        $out = '';
        $n = strlen($s);
        for ($i = 0; $i < $n;) {
            if (preg_match('/\G(?:⟨[^⟩]*⟩|⟪[^⟫]*⟫)/u', $s, $m, 0, $i) === 1) {
                $out .= $m[0];
                $i += strlen($m[0]);

                continue;
            }
            $best = '';
            $hits = [];
            foreach ($pats as $p) {
                if (preg_match($p['re'], $s, $m, 0, $i) === 1 && strlen($m[0]) > strlen($best)) {
                    [$best, $hits] = [$m[0], $p['hits']];
                }
            }
            if ($target !== null && preg_match($target, $s, $m, 0, $i) === 1 && (strlen($m[0]) > strlen($best) || (strlen($m[0]) === strlen($best) && $out === ''))) {
                $out .= '⟨t⟩';
                $i += strlen($m[0]);

                continue;
            }
            // 「相差天数」里的「天数」是说法；「往后推 天数」里的才是字段
            if ($best !== '' && preg_match('/^(天数|月数|年数|年龄|工龄|小时数)$/u', $best) === 1 && preg_match('/(的|差|隔|几|多少|到今天|到现在)$/u', $out) === 1) {
                $best = '';
            }
            if ($best !== '') {
                $out .= $this->put($hits, $best, $s, $i);
                $i += strlen($best);

                continue;
            }
            preg_match('/\G./us', $s, $m, 0, $i);
            $out .= $m[0] ?? '';
            $i += max(1, strlen($m[0] ?? ''));
        }

        return $out;
    }

    /** @param list<array<string, mixed>> $hits 同一个叫法对上的字段 */
    private function put(array $hits, string $said, string $whole, ?int $at = null): string
    {
        $byRef = [];
        foreach ($hits as $f) {
            $byRef[$f['ref']] = $f;
        }
        if (count($byRef) > 1) {
            $options = [];
            foreach ($byRef as $f) {
                $text = $at === null ? str_replace($said, '['.$f['ref'].']', $whole) : substr($whole, 0, $at).'['.$f['ref'].']'.substr($whole, $at + strlen($said));
                $options[] = ['label' => ($f['group'] !== '' ? "「{$f['group']}」明细里的" : '主表的')."「{$f['label']}」", 'text' => $this->decode($text)];
            }
            throw new Clarify('表单里有 '.count($byRef).' 个「'.trim($said, '"\'[]').'」，你说的是哪一个？', $options);
        }
        $f = reset($byRef);
        if (($why = $this->book->unusable($f)) !== null) {
            throw new Clarify($why);
        }
        foreach ($this->used as $i => $u) {
            if ($u['ref'] === $f['ref']) {
                return '⟨'.$i.'⟩';
            }
        }
        $this->used[] = $f;

        return '⟨'.(count($this->used) - 1).'⟩';
    }

    /** 占位换回人能看的话；字段写成 [名字]，再交回来时不会认错 */
    private function decode(string $s, bool $bracket = true): string
    {
        $s = (string) preg_replace_callback('/⟨(\d+|t)⟩/u', fn (array $m): string => $m[1] === 't' ? $this->book->target['label'] : ($bracket ? '['.$this->used[(int) $m[1]]['ref'].']' : $this->used[(int) $m[1]]['label']), $s);

        return (string) preg_replace_callback('/⟪(\d+)⟫/u', fn (array $m): string => '"'.$this->strings[(int) $m[1]].'"', $s);
    }

    private function numerals(string $s): string
    {
        // 九折、九五折、打 85 折
        $s = (string) preg_replace_callback('/,?(?:再)?(?:打|按)?('.self::N.'|[一二三四五六七八九]{1,2})折/u', static function (array $m): string {
            $n = is_numeric($m[1]) ? $m[1] : implode('', array_map(static fn (string $c): string => (string) self::cn($c), mb_str_split($m[1])));

            return '再乘'.self::num((float) $n / ((float) $n >= 10 ? 100 : 10));
        }, $s);
        $s = (string) preg_replace('/(?:加价|涨价|上浮|上涨|涨)(?='.self::N.'%|百分之)/u', '加', $s);
        $s = (string) preg_replace('/(?:降价|下浮|下调|优惠|降)(?='.self::N.'%|百分之)/u', '减', $s);
        $s = (string) preg_replace_callback('/('.self::N.'|[一二两三四五六七八九十]+)年半/u', static function (array $m): string {
            $n = is_numeric($m[1]) ? (float) $m[1] : self::cn($m[1]);

            return ($n * 12 + 6).'个月';
        }, $s);
        $s = (string) preg_replace('/半年/u', '6个月', $s);
        if (preg_match('/半个?月|个半月/u', $s) === 1) {
            throw new Clarify('「半个月」每个月不一样长，要按几天算？', [
                ['label' => '按 15 天', 'text' => $this->decode((string) preg_replace(['/个半月/u', '/半个?月/u'], ['个月加15天', '15天'], $s))],
            ]);
        }

        return (string) preg_replace_callback('/([零一二两三四五六七八九十百千]+)(?=个?(?:工作日|天|日|周|星期|礼拜|季度|月|年|小时|分钟|位|成|折|倍|%|个字)|$|,|再|⟨|乘|加|减|除)/u', static function (array $m): string {
            $n = $m[1] === '零' ? null : self::cn($m[1]);

            return $n === null ? $m[1] : (string) $n;
        }, $s);
    }

    private static function cn(string $s): ?int
    {
        $digit = ['零' => 0, '一' => 1, '二' => 2, '两' => 2, '三' => 3, '四' => 4, '五' => 5, '六' => 6, '七' => 7, '八' => 8, '九' => 9];
        $total = 0;
        $cur = null;
        foreach (mb_str_split($s) as $c) {
            if (isset($digit[$c])) {
                if ($cur !== null && $cur !== 0) {
                    return null;
                }
                $cur = $digit[$c];

                continue;
            }
            $unit = ['十' => 10, '百' => 100, '千' => 1000][$c] ?? null;
            if ($unit === null) {
                return null;
            }
            $total += ($cur ?? 1) * $unit;
            $cur = null;
        }

        return $total + ($cur ?? 0);
    }

    private function stripTarget(string $s): string
    {
        return (string) preg_replace('/^(?:'.self::NOISE_HEAD.')*⟨t⟩(?:的值|的计算方法|的算法)?(?:应该|自动)?(?:等于|就是|是|为|填|写|显示|怎么算|,|用|按|从|由|根据|(?=⟨)|(?=如果))/u', '', $s);
    }

    /** 整句的附加要求：没填怎么办、保留几位、算头算尾 */
    private function takeModifiers(string $s, ?string &$round): string
    {
        $cut = static function (string $re, string $s, ?array &$m): string {
            if (preg_match($re, $s, $m) !== 1) {
                $m = null;

                return $s;
            }

            return (string) preg_replace($re, ',', $s, 1);
        };
        $empty = '(?:没填|没写|没有填写?|没有值|没值|未填写?|不填|为空|是空的?|空着|空的)';
        // 点名的字段要在一小句的开头：「数量乘单价，没填就空着」里的单价不是在说谁没填
        $any = '(?:都|有[1一]?[个项]|任何[1一]?[个项]|其中[1一]?[个项]|任意[1一]?[个项]|只要有[1一]?[个项])?';
        $who = '(?:(?:^|,)(?:如果|要是|若|有|当)?('.self::F.'(?:(?:和|或者?|、|,)'.self::F.')*)'.$any.'|,?(?:如果|要是|若|有)?'.$any.')';
        $s = $cut('/'.$who.$empty.'(?:的话|的时候|时)?,?(?:就|则|那就|,)?(?:也|让它|显示|结果|写|填)*(?:空着|留空|为空|是空的?|空白|空|不显示|不算|不用算)(?:就行|即可|吧)?/u', $s, $m);
        if ($m !== null) {
            $this->blank = 'empty';
            preg_match_all('/'.self::F.'/u', $m[1] ?? '', $f);
            $this->blankRefs = array_map(fn (string $x): string => $this->field($x)['ref'], $f[0]);
        }
        $s = $cut('/'.$who.$empty.'(?:的话|的时候|时)?,?(?:就|则|,)?(?:当作?|按|算作?|看作|视为|为|是)(?:成|做)?(?:0|零)(?:来?算|处理|计算)?/u', $s, $m);
        if ($m !== null) {
            $this->blank = 'zero';
        }
        $s = $cut('/,?(?:结果)?(?:四舍五入)?,?(?:保留|精确到|留)(?:小数点?后?)?(\d+)位(?:小数)?,?(?:四舍五入)?/u', $s, $m);
        if ($m !== null) {
            $round = 'ROUND(%s,'.min(10, (int) $m[1]).')';
        }
        $s = $cut('/,?(?:结果)?(?:向上取整|往上取整|有零头就?(?:往上)?进1?一?|进1?一?法)/u', $s, $m);
        $round = $m !== null ? 'CEIL(%s)' : $round;
        $s = $cut('/,?(?:结果)?(?:向下取整|往下取整|去掉零头|舍去小数|抹零)/u', $s, $m);
        $round = $m !== null ? 'FLOOR(%s)' : $round;
        $s = $cut('/,?(?:结果)?(?:四舍五入(?:到整数|取整)?|取整数?|不要小数)/u', $s, $m);
        $round = $m !== null ? 'ROUND(%s,0)' : $round;
        $s = $cut('/,?(?:算头也?算尾|头尾都算|两头都算|首尾都算|含首尾|包含首尾|含当天|包含当天|当天也算)/u', $s, $m);
        $this->inclusive = $m !== null;
        // 月底怎么办：引擎本来就这么算，说不说都一样
        $s = $cut('/,?(?:遇到)?(?:月底|没有这1?一?天|当月没有这1?一?天)(?:的话|时)?(?:就|则)?(?:按|取|用|算)(?:当月|那个月)?(?:的)?(?:最后1?一?天|月底|月末)/u', $s, $m);

        $s = trim((string) preg_replace('/,+/u', ',', $s), ',');

        // 「单价没填就空着，否则数量乘单价」：前半句已经记下，剩下的就是算法
        return $this->blank === '' ? $s : (string) preg_replace('/^(?:否则|不然|其他情况?|填了|有值|都填了)(?:的话|时)?(?:,|就|则)*/u', '', $s);
    }

    private function clean(string $s): string
    {
        do {
            $before = $s;
            $s = (string) preg_replace('/^(?:'.self::NOISE_HEAD.')/u', '', $s);
            $s = (string) preg_replace('/(?:'.self::NOISE_TAIL.')$/u', '', $s);
        } while ($s !== $before && $s !== '');
        // 整句套着括号
        while (preg_match('/^\((.*)\)$/u', $s, $m) === 1 && self::balanced($m[1])) {
            $s = $m[1];
        }

        return $s;
    }

    private static function balanced(string $s): bool
    {
        $d = 0;
        foreach (str_split($s) as $c) {
            $d += $c === '(' ? 1 : ($c === ')' ? -1 : 0);
            if ($d < 0) {
                return false;
            }
        }

        return $d === 0;
    }

    /** @return array<string, mixed> */
    private function field(string $placeholder): array
    {
        return $this->used[(int) preg_replace('/\D/', '', $placeholder)];
    }

    // ---------- 逐种说法 ----------

    /**
     * @return array{f: string, t: string, p: int, safe: bool}|null
     *   t：num / date / text / choice / multi / lit；p：3 单个、2 乘除、1 加减；safe：有一项没填时结果本来就是空的
     */
    private function expr(string $s, string $want): ?array
    {
        $s = $this->clean($s);
        if ($s === '') {
            return null;
        }

        return $this->atomExact($s)
            ?? $this->fallback($s, $want)
            ?? $this->condition($s, $want)
            ?? $this->period($s)
            ?? ($want === 'date' ? $this->shift($s, $want) ?? $this->difference($s) : $this->difference($s) ?? $this->shift($s, $want))
            ?? $this->pick($s)
            ?? $this->aggregate($s, $want)
            ?? $this->concat($s, $want)
            ?? $this->arithmetic($s)
            ?? $this->textPart($s)
            ?? $this->atomLoose($s, $want);
    }

    /** @param list<string> $div 当过除数的部分：是 0 时整个结果空着，要包在最外层，不然外面再乘、再取整又会变回 0 */
    private static function node(string $f, string $t, int $p = 3, bool $safe = false, array $div = []): array
    {
        return ['f' => $f, 't' => $t, 'p' => $p, 'safe' => $safe, 'div' => array_values(array_unique($div))];
    }

    /** 把「除数是 0 就空着」落到公式上 */
    private static function seal(array $n): array
    {
        if ($n['div'] === []) {
            return $n;
        }
        $tests = [];
        foreach ($n['div'] as $d) {
            // 没填的不等于 0，但拿去除还是会得 0，所以没填也要算上
            if (preg_match('/^\[[^\[\]]+\]$/u', $d) === 1) {
                $tests[] = "ISEMPTY({$d})";
            }
            $tests[] = $d.'=0';
        }

        return self::node('IF('.(count($tests) === 1 ? $tests[0] : 'OR('.implode(',', $tests).')').',"",'.$n['f'].')', $n['t'], 3, $n['safe']);
    }

    private function ref(array $f): string
    {
        return '['.$f['ref'].']';
    }

    private function atomExact(string $s): ?array
    {
        if (preg_match('/^'.self::F.'$/u', $s) === 1) {
            $f = $this->field($s);
            if ($f['col']) {
                throw $this->askAggregate($f);
            }

            return self::node($this->ref($f), $f['kind'], 3, true);
        }
        if (preg_match('/^减?('.self::N.')(%?)$/u', $s, $m) === 1) {
            $v = ($m[2] === '%' ? self::num((float) $m[1] / 100) : $m[1]);

            return self::node((str_starts_with($s, '减') ? '-' : '').$v, 'num');
        }
        if (preg_match('/^⟪(\d+)⟫$/u', $s, $m) === 1) {
            return $this->literal($this->strings[(int) $m[1]]);
        }
        if (preg_match('/^(?:今天|今日|当天|当日|填表(?:当天|那天|日期|时间|的时候)?|提交(?:当天|日期|时间)|当前日期)$/u', $s) === 1) {
            return self::node('TODAY()', 'date', 3, true);
        }
        if (preg_match('/^(?:现在|此刻|当前时间|当前)$/u', $s) === 1) {
            return self::node('NOW()', 'date', 3, true);
        }

        return null;
    }

    private function literal(string $text): array
    {
        if (preg_match('/["\\\\\r\n]/u', $text) === 1) {
            throw new Clarify('要写的文字里不能带引号和换行，请去掉再试。');
        }

        return self::node('"'.$text.'"', 'lit', 3, true);
    }

    /** 有「甲」就用「甲」，没有就用……  */
    private function fallback(string $s, string $want): ?array
    {
        $has = '(?:填了|有填|有值|不为空|不是空的?|有的?|写了|填写了)';
        $no = '(?:没填|没写|没有填写?|没有值|没有|未填写?|为空|是空的?|空着|空的?|不填)';
        $use = '(?:就|则|,)*(?:直接)?(?:用|按照?|以|取|填|写|显示|等于|是|为|算|拿)?';
        $pats = [
            '/^(?:如果|要是|若|优先)?(?:有)?('.self::F.')(?:'.$has.')?(?:的话|时)?'.$use.'(?:它|\1|填的|手填的|这个)(?:的值|为准)?,?(?:如果|要是)?(?:'.$no.'|否则|不然|其他情况?)(?:的话|时|的时候)?'.$use.'(.+)$/u',
            '/^(?:优先|先)(?:用|按|取|以|看)?('.self::F.')(?:为准)?,?(?:如果|要是)?(?:它)?(?:'.$no.'|否则|不然)(?:的话|时|的时候)?(?:再|才)?'.$use.'(.+)$/u',
            '/^(?:以)?('.self::F.')为准,?(?:如果|要是)?(?:它)?(?:'.$no.'|否则|不然)(?:的话|时|的时候)?(?:再|才)?'.$use.'(.+)$/u',
            '/^(?:如果|要是|若|当)?('.self::F.')'.$no.'(?:的话|时|的时候)?(?:就|则|再|才|,)*'.$use.'(.+?)(?:,(?:'.$has.'|否则|不然)(?:的话|时)?(?:就|则|,)*(?:用|按|以)(?:它|\1|填的|手填的)(?:的值|为准)?)?$/u',
        ];
        foreach ($pats as $i => $re) {
            if (preg_match($re, $s, $m) !== 1) {
                continue;
            }
            $f = $this->field($m[1]);
            // 「甲没填就显示未登记，否则显示已登记」是如果 / 不然，不是「有值用甲」
            if ($i === 3 && preg_match('/否则|不然/u', $m[2]) === 1) {
                return null;
            }
            $kind = ['num' => 'num', 'date' => 'date'][$f['kind']] ?? 'any';
            $e = $this->expr($m[2], $kind !== 'any' ? $kind : $want) ?? $this->plain($m[2]);
            if ($e === null) {
                return null;
            }
            $e = self::seal($e);
            if ($e['t'] === 'date' && $this->needsDateOnly($e)) {
                $e['f'] = Templates::fill('date_only', ['d' => $e['f']]);
            }
            $r = $this->ref($f);
            if (! $e['safe'] && $this->blank === 'empty') {
                $e['f'] = $this->guard($e['f'], $this->refsIn($e['f']));
            }

            return self::node("IF(ISEMPTY({$r}),{$e['f']},{$r})", $e['t'] === 'lit' && $f['kind'] !== 'num' ? 'text' : $f['kind'], 3, true);
        }

        return null;
    }

    /** 如果……就……，否则…… */
    private function condition(string $s, string $want): ?array
    {
        $ops = '大于等于|小于等于|不小于|不低于|不少于|不大于|不超过|不高于|不多于|不等于|不晚于|不早于|不是|至少|最多|大于|超过|高于|多于|小于|低于|少于|不到|不足|不满|以上|以下|以内|等于|晚于|早于|没填|没写|未填|为空|是空的?|有值|填了|不为空|是|为';
        $then = '(?:的话|时|的时候)?(?:,|就|则|那么?)+(?:是|为|写|填|显示|算作?|用|取|等于|标记?为?|叫)*';
        $short = '(?:的话|时|的时候)?(?:,|就|则|那么?)*(?:是|为|写|填|显示|算作?|等于|标记?为?|叫)+';
        $else = '(?:,|;)*(?:否则|不然|其他情况?|其它情况?|其余|反之|没有就|不是就|别的)(?:的话)?(?:,|就|则|都|那么?)*(?:是|为|写|填|显示|算作?|用|取|等于|标记?为?|叫)*';
        $m = null;
        foreach ([$then, $short] as $t) {
            if (preg_match('/^(?:如果|要是|若|假如|当)?(.*?(?:'.$ops.').*?)'.$t.'(.+?)'.$else.'(.+)$/u', $s, $m) === 1) {
                break;
            }
            $m = null;
        }
        if ($m === null) {
            // 说了一半：「大于 100 就写超标」
            if (preg_match('/^(?:如果|要是|若|假如|当)(.*?(?:'.$ops.').*?)'.$then.'(.+)$/u', $s, $m) === 1 && $this->test($m[1], $ops) !== null && $this->value($m[2], $want) !== null) {
                throw new Clarify('不满足这个条件的时候，要显示什么？', [
                    ['label' => '空着', 'text' => $this->decode($s).'，否则空着'],
                    ['label' => '我来填', 'text' => $this->decode($s).'，否则写', 'submit' => false],
                ]);
            }

            return null;
        }
        if (preg_match('/如果|要是|否则|不然/u', $m[1].$m[2].$m[3]) === 1) {
            return null; // 好几层条件，固定规则不硬拆
        }
        $test = $this->test($m[1], $ops);
        $a = $this->value($m[2], $want);
        $b = $this->value($m[3], $want);
        if ($test === null || $a === null || $b === null) {
            return null;
        }
        [$a, $b] = [self::seal($a), self::seal($b)];
        $kinds = array_values(array_unique(array_filter([$a['t'], $b['t']], static fn (string $t): bool => $t !== 'empty')));
        $f = "IF({$test['f']},{$a['f']},{$b['f']})";
        if ($test['guard'] !== [] && $this->blank === '') {
            $f = $this->guard($f, $test['guard']);
        }

        return self::node($f, count($kinds) === 1 ? ($kinds[0] === 'lit' ? 'text' : $kinds[0]) : 'text', 3, $test['guard'] !== []);
    }

    /** 「如果」后面的判断。guard：比日期早晚时，没填的日期会被当成 1970 年，所以自动加上「没填就空着」 */
    private function test(string $s, string $ops): ?array
    {
        foreach (['/^(.+?)(?:,)?(?:并且|而且|同时|且)(.+)$/u' => 'AND', '/^(.+?)(?:,)?(?:或者|或)(.+)$/u' => 'OR'] as $re => $fn) {
            if (preg_match($re, $s, $m) === 1) {
                $a = $this->test($m[1], $ops);
                $b = $this->test($m[2], $ops);

                return $a === null || $b === null ? null : ['f' => "{$fn}({$a['f']},{$b['f']})", 'guard' => array_values(array_unique([...$a['guard'], ...$b['guard']]))];
            }
        }
        $s = $this->clean($s);
        if (preg_match('/^('.self::F.')(没填|没写|未填|为空|是空的?)$/u', $s, $m) === 1) {
            return ['f' => 'ISEMPTY('.$this->ref($this->field($m[1])).')', 'guard' => []];
        }
        if (preg_match('/^('.self::F.')(有值|填了|不为空)$/u', $s, $m) === 1) {
            return ['f' => 'NOT(ISEMPTY('.$this->ref($this->field($m[1])).'))', 'guard' => []];
        }
        if (preg_match('/^(.*?)(?:在)?('.self::N.')(?:分|元|块|个|次|人|天|岁)?(?:及)?(以上|以下|以内)$/u', $s, $m) === 1) {
            if ($m[3] === '以下') {
                throw new Clarify("「{$m[2]} 以下」包不包括 {$m[2]} 本身？", [
                    ['label' => "包括（不超过 {$m[2]}）", 'text' => $this->whole($s, $m[1].'小于等于'.$m[2])],
                    ['label' => "不包括（低于 {$m[2]}）", 'text' => $this->whole($s, $m[1].'小于'.$m[2])],
                ]);
            }
            $s = $m[1].($m[3] === '以上' ? '大于等于' : '小于等于').$m[2];
        }
        if (preg_match('/^(大于|超过|低于|小于|不低于|不超过|高于|至少|'.self::N.')/u', $s) === 1) {
            $nums = $this->book->ofKind('num');
            throw new Clarify('这个条件说的是哪个字段？', array_map(fn (array $f): array => ['label' => "「{$f['label']}」", 'text' => $this->whole($s, '['.$f['ref'].']'.$s)], array_slice($nums, 0, 8)));
        }
        if (preg_match('/^(.+?)('.$ops.')(.+)$/u', $s, $m) !== 1) {
            return null;
        }
        $o = match (true) {
            in_array($m[2], ['大于等于', '不小于', '不低于', '不少于', '至少', '不早于'], true) => '>=',
            in_array($m[2], ['小于等于', '不大于', '不超过', '不高于', '不多于', '最多', '不晚于'], true) => '<=',
            in_array($m[2], ['大于', '超过', '高于', '多于', '晚于'], true) => '>',
            in_array($m[2], ['小于', '低于', '少于', '不到', '不足', '不满', '早于'], true) => '<',
            in_array($m[2], ['不等于', '不是'], true) => '!=',
            in_array($m[2], ['等于', '是', '为'], true) => '=',
            default => '',
        };
        if ($o === '') {
            return null;
        }
        $l = $this->expr($m[1], 'any');
        if ($l === null || $l['t'] === 'lit') {
            return null;
        }
        $l = self::seal($l);
        $right = (string) preg_replace('/^('.self::N.')(?:分|元|块|个|次|人|岁|公斤|千克|米|吨)$/u', '$1', $this->clean($m[3]));
        $r = $l['t'] !== 'num' && ! str_contains($right, '⟨') && preg_match('/今天|今日|现在/u', $right) !== 1
            ? $this->plain($right)
            : $this->expr($right, $l['t'] === 'num' ? 'num' : 'any');
        if ($r === null) {
            return null;
        }
        $r = self::seal($r);
        if ($l['t'] === 'date' && $r['t'] === 'date') {
            $day = static fn (array $n): string => $n['f'] === 'TODAY()' ? Templates::fill('date_only', ['d' => $n['f']]) : $n['f'];

            return ['f' => "TIMESTAMP({$day($l)}){$o}TIMESTAMP({$day($r)})", 'guard' => [...$this->refsIn($l['f']), ...$this->refsIn($r['f'])]];
        }
        if ($l['t'] === 'choice' && $r['t'] === 'lit' && is_array($f = $this->book->byRef(self::bare($l['f'])))) {
            $r['f'] = '"'.$this->option($f, trim($r['f'], '"')).'"';
        }

        return ['f' => $l['f'].$o.$r['f'], 'guard' => []];
    }

    /** [甲] → 甲 */
    private static function bare(string $ref): string
    {
        return (string) preg_replace('/^\[(.*)\]$/us', '$1', $ref);
    }

    /** 把句子里的一小段换掉，回整句（给反问的答案用） */
    private function whole(string $part, string $new): string
    {
        // 换一个光秃秃的数字时，别碰占位里的序号和别的数的一部分
        $re = '/'.(preg_match('/^[\d.]+$/', $part) === 1 ? '(?<![⟨⟪\d.])'.preg_quote($part, '/').'(?![\d.⟩⟫])' : preg_quote($part, '/')).'/u';

        return $this->decode($part !== '' && preg_match($re, $this->full) === 1 ? (string) preg_replace_callback($re, static fn (): string => $new, $this->full, 1) : $new);
    }

    /** @param array<string, mixed> $f */
    private function option(array $f, string $said): string
    {
        foreach ($f['options'] as $o) {
            if (self::norm($o['label']) === self::norm($said) || $o['value'] === $said) {
                return $o['value'];
            }
        }
        if ($f['options'] === []) {
            return $said;
        }
        throw new Clarify("「{$f['label']}」里没有「{$said}」这个选项。现有的选项是：".implode('、', array_slice(array_column($f['options'], 'label'), 0, 12)).'。请换成其中一个。');
    }

    /** 分支里写的内容：算式、空着、或者一段字 */
    private function value(string $s, string $want): ?array
    {
        $s = $this->clean($s);
        if (preg_match('/^(?:空着?|留空|空白|不填|不写|不显示|什么都不(?:写|填|显示))$/u', $s) === 1) {
            return self::node('""', 'empty');
        }
        if (in_array($this->book->target['kind'], ['choice', 'multi'], true) && ! str_contains($s, '⟨')) {
            $lit = preg_match('/^⟪(\d+)⟫$/u', $s, $m) === 1 ? $this->strings[(int) $m[1]] : $s;

            return self::node('"'.$this->option($this->book->target, $lit).'"', 'lit');
        }
        if ($want === 'any' && ! str_contains($s, '⟨') && preg_match('/^'.self::N.'%?$/u', $s) !== 1 && preg_match('/今天|现在/u', $s) !== 1) {
            return $this->plain($s) ?? $this->expr($s, $want);
        }

        return $this->expr($s, $want);
    }

    /** 没加引号、也不是字段的短词：当固定文字 */
    private function plain(string $s): ?array
    {
        $s = $this->clean($s);
        if (preg_match('/^⟪(\d+)⟫$/u', $s, $m) === 1) {
            return $this->literal($this->strings[(int) $m[1]]);
        }

        return $s !== '' && mb_strlen($s) <= 20 && preg_match('/[⟨⟪,"\\\\]/u', $s) !== 1 ? $this->literal($s) : null;
    }

    /** ……的月底、季初、年末 */
    private function period(string $s): ?array
    {
        if (preg_match('/^(.*?)(月|季度?|年度?)(?:的|份的?)?(初|首日|第1天|第一天|1号|一号|末|底|末尾|最后1天|最后一天)$/u', $s, $m) !== 1) {
            return null;
        }
        $unit = mb_substr($m[2], 0, 1);
        $key = ['月' => 'month', '季' => 'quarter', '年' => 'year'][$unit].(preg_match('/初|首|第|号/u', $m[3]) === 1 ? '_start' : '_end');
        $rest = $m[1];
        $move = 0;
        if (preg_match('/^(.*?)(下[1一]?个?|次|明|上[1一]?个?|去|前[1一]个|后[1一]个)(?:月|季度?|年)?的?$/u', $rest, $x) === 1) {
            $rest = $x[1];
            $move = preg_match('/^[上去前]/u', $x[2]) === 1 ? -1 : 1;
        }
        $pointed = false;
        do {
            $before = $rest;
            $rest = (string) preg_replace_callback('/(?:所在的?(?:月份?|季度?|年度?)|所在|所属|对应|那[1一]?个?|当|该|这[1一]?个?|本|今|的|,|当前)$/u', static function (array $m) use (&$pointed): string {
                $pointed = true;

                return '';
            }, $rest);
        } while ($rest !== $before);
        // 「往后推 3 个月初」这种不拆
        if (preg_match('/\d+个?$/u', $rest) === 1) {
            return null;
        }
        if ($this->clean($rest) === '') {
            if (! $pointed && $move === 0) {
                throw $this->askDate('你说的是哪个日期的'.$m[2].$m[3].'？', fn (string $d): string => $this->whole($s, $d.'所在'.$m[2].$m[3]));
            }
            $d = self::node('TODAY()', 'date', 3, true);
        } else {
            $d = $this->expr($rest, 'date');
        }
        if ($d === null) {
            return null;
        }
        if ($d['t'] !== 'date') {
            throw new Clarify('「'.$this->decode($rest, false)."」不是日期，算不出{$m[2]}{$m[3]}。请换成一个日期字段。");
        }
        if ($move !== 0) {
            $d['f'] = Templates::fill('add_months', ['d' => $d['f'], 'n' => (string) ($move * ['月' => 1, '季' => 3, '年' => 12][$unit])]);
        }

        return self::node(Templates::fill($key, ['d' => $d['f']]), 'date', 3, $d['safe']);
    }

    private const DIFF_UNIT = '(工作日|日历天|天数?|周数?|星期数?|月数?|年数?|小时数?|分钟数?|时长|多久|多长时间|时间)';

    /** 从甲到乙相差几天 / 几个月 / 几年 / 几小时 */
    private function difference(string $s): ?array
    {
        $tail = '(?:之间|中间|为止)?的?(?:[1一]?共|总共)?的?(?:相差|相隔|间隔|差了?|隔了?|有|已经|过了?|用了?|经过了?|是)*(?:多少|几)?个?(?:完整的?|整)?'.self::DIFF_UNIT.'$/u';
        $a = $b = $unit = null;
        if (preg_match('/^(.+?)(?:到现在|到今天|至今)?(?:的|来|计算|推算|算出?|求|,)*(?:年龄|周岁|工龄|司龄)$/u', $s, $m) === 1 || preg_match('/^(?:年龄|周岁|工龄|司龄),?(?:从|按|用)?(.+)$/u', $s, $m) === 1) {
            [$a, $b, $unit] = [$this->expr($m[1], 'date'), self::node('TODAY()', 'date', 3, true), '年'];
        } elseif (preg_match('/还|剩|^离|^距/u', $s) === 1 && preg_match('/^(?:离|距离?)?('.self::F.'|.+?)(?:还|距今|离今天|距离今天)*(?:剩下?余?|剩余|有|差)的?(?:多少|几)?个?'.self::DIFF_UNIT.'$/u', $s, $m) === 1) {
            [$a, $b, $unit] = [self::node('TODAY()', 'date', 3, true), $this->expr($m[1], 'date'), $m[2]];
        } elseif (preg_match('/^(.+?)(到|至|和|与|跟|距离|距|离|减去?)(.+?)'.$tail, $s, $m) === 1) {
            if (str_starts_with($m[2], '减') && preg_match('/加|减|乘|除/u', $m[3]) === 1) {
                return null; // 「结束减开始加 1 天」：按加减来问单位
            }
            $x = $this->dateSide($m[1]);
            $y = $this->dateSide($m[3]);
            if ($x === null || $y === null) {
                return null;
            }
            [$a, $b, $unit] = [$x, $y, $m[4]];
            $isEnd = static fn (string $t): bool => preg_match('/结束|截止|到期|完成|终止|归还|离开|止$|今天|现在/u', $t) === 1;
            $isStart = static fn (string $t): bool => preg_match('/开始|起始|起$|生效|到达|进场/u', $t) === 1;
            $nameA = $this->decode($m[1], false);
            $nameB = $this->decode($m[3], false);
            if (str_starts_with($m[2], '减') || (! in_array($m[2], ['到', '至'], true) && (($isEnd($nameA) && ! $isEnd($nameB)) || ($isStart($nameB) && ! $isStart($nameA))))) {
                [$a, $b] = [$b, $a];
            }
        } else {
            return null;
        }
        if ($a === null || $b === null) {
            return null;
        }
        foreach ([$a, $b] as $side) {
            if ($side['t'] !== 'date') {
                throw new Clarify('算相差多少要用两个日期，「'.trim(self::bare($side['f']), '"').'」不是日期字段。');
            }
        }

        return $this->diffNode($a, $b, $unit);
    }

    private function dateSide(string $s): ?array
    {
        $s = $this->clean($s);
        if (($atom = $this->atomExact($s)) !== null) {
            return $atom;
        }
        if (preg_match('/⟨/u', $s) === 1 || mb_strlen($s) > 12 || preg_match('/如果|否则/u', $s) === 1) {
            return $this->expr($s, 'date');
        }
        throw $this->missing($this->decode($s, false), 'date_time');
    }

    private function diffNode(array $a, array $b, string $unit): array
    {
        $refs = [...$this->refsIn($a['f']), ...$this->refsIn($b['f'])];
        $u = (string) preg_replace('/数$/u', '', $unit);
        if (in_array($u, ['时长', '多久', '多长时间', '时间'], true)) {
            $opts = [];
            foreach (['天', '个月', '年', '小时'] as $x) {
                $opts[] = ['label' => "按{$x}算", 'text' => $this->whole($unit, '几'.$x)];
            }
            throw new Clarify('相差多少，要按什么单位算？', $opts);
        }
        if ($u === '小时' || $u === '分钟') {
            $f = "ROUND((TIMESTAMP({$b['f']})-TIMESTAMP({$a['f']}))/".($u === '小时' ? '3600,2)' : '60,0)');

            return self::node($this->guard($f, $refs), 'num', 3, true);
        }
        if ($u === '工作日') {
            return self::node($this->guard(Templates::fill('diff_workdays', ['a' => $a['f'], 'b' => $b['f']]), $refs), 'num', 3, true);
        }
        if ($u === '周' || $u === '星期') {
            return self::node($this->guard('ROUND('.Templates::fill('diff_days', ['a' => $a['f'], 'b' => $b['f']]).'/7,1)', $refs), 'num', 3, true);
        }
        $key = ['月' => 'diff_months', '年' => 'diff_years'][$u] ?? 'diff_days';
        $f = Templates::fill($key, ['a' => $a['f'], 'b' => $b['f']]);
        if ($this->inclusive) {
            return self::node($this->guard($f.'+1', $refs), 'num', 3, true);
        }

        return self::node($f, 'num', 3, true);
    }

    /** 从某个日期往后 / 往前推多久，可以连着推 */
    private function shift(string $s, string $want): ?array
    {
        $item = '(?:'.self::N.'|'.self::F.')个?(?:'.self::UNIT.')?';
        $dur = $item.'(?:(?:零|又|加|和|,)?'.$item.')*';
        $pre = '往后|向后|以后|之后|后面?|往前|向前|以前|之前|前面?|提前|提早|早|推迟|延后|顺延|延长|延|加上?|增加|减去?|倒推|倒退|过|满|推';
        $post = '以后|之后|后|以前|之前|前';
        $one = '(?:的|再|然后|并且?|,|起|算起|开始|那[1一]?天|当天)*(?:('.$pre.')(?:推迟?|推算|延长?|数|算|退|去|上|满|整|了|有效期?(?:是|为)?|期限(?:是|为)?|第)*('.$dur.')('.$post.')?|('.$dur.')('.$post.'))';
        $flat = (string) preg_replace('/\((?!\?)/', '(?:', $one);
        $end = '(?:的|那|当|[1一])*(?:天|日期|日|时候)?(?:到期|截止|结束|提醒|通知|为止|失效)?(?:日期|时间|日)?$/u';

        // 「6 年后到期，从发证日期算起」
        if (preg_match('/^(?:有效期?(?:是|为)?|期限(?:是|为)?|满|过)?('.$dur.')(?:有效|('.$post.'))?(?:到期|截止|失效)?,?(?:从|自|以(?!后|前)|按)(.+?)(?:开始|起|算起|为起点|为准)?(?:算|计算|推算|推)?$/u', $s, $m) === 1 && preg_match('/'.self::UNIT.'|⟨/u', $m[1]) === 1) {
            $base = $this->expr($m[3], 'date');
            if ($base !== null && $base['t'] === 'date') {
                return $this->move($base, $m[1], str_contains($m[2] ?? '', '前'));
            }
        }
        if ($want === 'date' && preg_match('/^((?:'.$flat.')+)'.$end, $s) === 1) {
            // 开头就是一个日期字段：不缺起点，走下面
            if (preg_match('/^('.self::F.')/u', $s, $x) !== 1 || $this->field($x[1])['kind'] === 'num') {
                throw $this->askDate('要从哪个日期开始推？', fn (string $d): string => $this->whole($s, '从'.$d.$s));
            }
        }
        if (preg_match('/^(.+?)((?:'.$flat.')+)'.$end, $s, $m) !== 1) {
            // 说了从哪推，没说推多久
            if (preg_match('/^(.+?)(?:往后|向后|往前|向前|推迟|提前|顺延|延长|推算|推)(?:推迟?|推算|延)?(?:几天|几个月|几年|多少天|[1一]?段时间|多久)?$/u', $s, $m) === 1 && ($base = $this->expr($m[1], 'date')) !== null && $base['t'] === 'date') {
                throw $this->askDuration($m[1], preg_match('/往前|向前|提前/u', $s) === 1);
            }

            return null;
        }
        $hasUnit = preg_match('/(?:'.self::N.'|⟩)个?(?:'.self::UNIT.')/u', $m[2]) === 1;
        $base = $this->atomExact($this->clean($m[1])) ?? ($hasUnit ? $this->expr($m[1], 'date') : null);
        if ($base === null && $want === 'date' && preg_match('/推/u', $m[2]) === 1) {
            $base = $this->expr($m[1], 'date');
        }
        if ($base === null) {
            return null;
        }
        if ($base['t'] !== 'date') {
            if ($hasUnit && $want === 'date') {
                throw new Clarify('「'.$this->decode($m[1], false).'」不是日期，不能往后推。请换成一个日期字段。');
            }

            return null;
        }
        if (preg_match_all('/'.$one.'/u', $m[2], $steps, PREG_SET_ORDER) < 1) {
            return null;
        }
        // 「结束日期减开始日期」是相减，不是往前推
        if (count($steps) === 1 && ! $hasUnit && preg_match('/^('.self::F.')$/u', $steps[0][2] ?? '', $x) === 1 && $this->field($x[1])['kind'] === 'date') {
            return null;
        }
        foreach ($steps as $st) {
            preg_match_all('/'.self::F.'/u', $st[2] ?? '', $x);
            if ($want !== 'date' && array_filter($x[0], fn (string $p): bool => $this->field($p)['kind'] === 'date') !== []) {
                return null;
            }
        }
        foreach ($steps as $st) {
            $head = $st[1] ?? '';
            $d = ($st[2] ?? '') !== '' ? $st[2] : ($st[4] ?? '');
            $tail = ($st[3] ?? '') !== '' ? $st[3] : ($st[5] ?? '');
            $back = $head !== '' && preg_match('/^(?:过|满)$/u', $head) !== 1 ? preg_match('/前|早|减|倒/u', $head) === 1 : str_contains($tail, '前');
            $base = $this->move($base, $d, $back);
        }

        return $base;
    }

    /** 两个里面挑一个：较晚 / 较早的日期；还有绝对值 */
    private function pick(string $s): ?array
    {
        if (preg_match('/^(.+)的绝对值$/u', $s, $m) === 1) {
            $n = $this->expr($m[1], 'num');

            return $n === null || $n['t'] !== 'num' ? null : self::node("ABS({$n['f']})", 'num', 3, false, $n['div']);
        }
        if (preg_match('/^('.self::F.')(?:和|与|跟|、|或者?)('.self::F.')(?:这?两个|2个)?(?:里面?|中|之间|当中)?的?(?:比?较|更|最)?(晚|早|靠后|靠前)的?(?:那[1一]?个|[1一]个|[1一]天|日期)?$/u', $s, $m) !== 1) {
            return null;
        }
        [$a, $b] = [$this->atomExact($m[1]), $this->atomExact($m[2])];
        if ($a['t'] !== 'date' || $b['t'] !== 'date') {
            return null;
        }
        $late = in_array($m[3], ['晚', '靠后'], true);

        return self::node($this->guard("IF(TIMECOMPARE({$a['f']},{$b['f']}),".($late ? "{$a['f']},{$b['f']}" : "{$b['f']},{$a['f']}").')', [$a['f'], $b['f']]), 'date', 3, true);
    }

    private function move(array $base, string $dur, bool $back): array
    {
        preg_match_all('/('.self::N.'|'.self::F.')个?('.self::UNIT.')?/u', $dur, $items, PREG_SET_ORDER);
        $months = $days = $works = [];
        foreach ($items as $it) {
            $unit = $it[2] ?? '';
            $isField = str_starts_with($it[1], '⟨');
            if ($isField) {
                $f = $this->field($it[1]);
                if ($f['kind'] !== 'num') {
                    throw new Clarify($f['kind'] === 'date'
                        ? "「{$f['label']}」是日期，不能当「推多久」用。要算两个日期相差多少，可以说「从甲到乙相差几天」。"
                        : "「{$f['label']}」不是数字字段，不能当「推多久」用。请先把它改成数字字段。");
                }
                if ($f['col']) {
                    throw $this->askAggregate($f);
                }
                $unit = $unit !== '' ? $unit : $this->unitOf($f, $it[1]);
                $v = $this->ref($f);
            } else {
                $v = $it[1];
                if ($unit === '') {
                    throw new Clarify("推「{$v}」什么？", array_map(fn (string $u): array => ['label' => "{$v} {$u}", 'text' => $this->whole($v, $v.$u)], ['天', '个月', '年']));
                }
            }
            $unit = ['日' => '天', '星期' => '周', '礼拜' => '周', '季' => '季度'][$unit] ?? $unit;
            $times = ['年' => 12, '季度' => 3, '月' => 1, '周' => 7, '天' => 1, '工作日' => 1][$unit];
            if (! $isField) {
                $n = (float) $v * $times;
                if (floor($n) !== $n) {
                    throw new Clarify("「{$v}{$unit}」不是整数，日期推不准。请换成整的天数或月数。");
                }
                $part = [(string) (int) $n, true];
            } else {
                $part = [$times === 1 ? $v : "{$times}*{$v}", false];
            }
            if (in_array($unit, ['年', '季度', '月'], true)) {
                $months[] = $part;
            } elseif ($unit === '工作日') {
                $works[] = $part;
            } else {
                $days[] = $part;
            }
        }
        foreach ([['add_months', $months], ['add_days', $days], ['add_workdays', $works]] as [$key, $parts]) {
            if ($parts === []) {
                continue;
            }
            $sum = 0;
            $terms = [];
            foreach ($parts as [$v, $lit]) {
                $lit ? $sum += (int) $v : $terms[] = $v;
            }
            if ($terms === []) {
                $n = (string) ($back ? -$sum : $sum);
            } elseif (count($terms) === 1 && $sum === 0) {
                $n = ! $back ? $terms[0] : (preg_match('/^(\d+)\*(.+)$/u', $terms[0], $x) === 1 ? "-{$x[1]}*{$x[2]}" : "-1*{$terms[0]}");
            } else {
                $n = implode('+', $terms).($sum > 0 ? "+{$sum}" : '');
                $n = $back ? "-1*({$n})" : $n;
            }
            $f = Templates::fill($key, ['d' => $base['f'], 'n' => $n]);
            // 按天推的老函数把没填当 0，要自己加上「没填就空着」；按月推的本来就会空着
            if ($terms !== [] && $key !== 'add_months') {
                $f = $this->guard($f, $this->refsIn($n));
            }
            $base = self::node($f, 'date', 3, $base['safe']);
        }

        return $base;
    }

    /** 字段名里带着单位：有效月数、周期（天）、使用年限 */
    private function unitOf(array $f, string $placeholder): string
    {
        $l = self::norm($f['label']);
        $found = [];
        foreach (['工作日' => '/工作日/u', '天' => '/天|日数/u', '周' => '/周(?!期|转|年|边)|星期/u', '月' => '/月/u', '季度' => '/季/u', '年' => '/年/u'] as $u => $re) {
            if (preg_match($re, $l) === 1) {
                $found[] = $u;
            }
        }
        if (count($found) === 1) {
            return $found[0];
        }
        throw new Clarify("「{$f['label']}」里填的数，是天、月还是年？", array_map(
            fn (string $u): array => ['label' => "是{$u}", 'text' => $this->whole($placeholder, $placeholder.($u === '月' ? '个月' : $u))],
            ['天', '月', '年'],
        ));
    }

    /** 合计、平均、最大、最小、几行 */
    private function aggregate(string $s, string $want): ?array
    {
        $words = ['SUM' => '合计|总和|求和|之和|总计|汇总|都?加起来|加总|总额|相加|总数|累计|的和', 'AVERAGE' => '平均值?数?|均值|均数', 'MAX' => '最大值?|最高值?|最多|最大的?|里最大的', 'MIN' => '最小值?|最低值?|最少|最小的?|里最小的', 'COUNT' => '有?几行|有?多少行|行数|有?几条|有?多少条|条数|个数'];
        if (! str_contains($s, '⟨') && preg_match('/(?:'.$words['COUNT'].')$/u', $s) === 1) {
            $cols = $this->hits(static fn (array $f): bool => $f['col'] && $f['kind'] === 'num' && str_contains($s, self::norm($f['group'])));
            if ($cols !== []) {
                throw new Clarify('数行数要看一个每行都会填的数字列，用哪一列？', array_map(static fn (array $f): array => ['label' => "「{$f['label']}」", 'text' => "[{$f['ref']}]有几行"], array_slice($cols, 0, 6)));
            }
        }
        foreach ($words as $fn => $w) {
            if (preg_match('/^(?:所有|每[1一]?行|各行|全部|整列|的|求)*(.+?)(?:这[1一]?列)?(?:都|全部|的|里|中)*(?:'.$w.')$/u', $s, $m) !== 1
                && preg_match('/^(?:'.$w.')(?:所有|每[1一]?行|各行|全部|的|,)*(.+)$/u', $s, $m) !== 1) {
                continue;
            }
            $inner = $this->clean($m[1]);
            if (preg_match('/^'.self::F.'$/u', $inner) === 1) {
                $f = $this->field($inner);
                if (! $f['col']) {
                    if ($f['group'] !== '') {
                        throw new Clarify("「{$f['label']}」和现在这个字段在同一行里，一行只有一个值，不用合计。要合计整列，请在主表里放一个字段来算。");
                    }
                    throw new Clarify("「{$f['label']}」只有一个值，没有可以{$this->aggWord($fn)}的。要{$this->aggWord($fn)}明细里的一列，请说清楚是哪张明细的哪一列。", array_map(
                        fn (array $c): array => ['label' => "「{$c['group']}」里的「{$c['label']}」", 'text' => "[{$c['ref']}]的".$this->aggWord($fn)],
                        array_slice($this->hits(static fn (array $c): bool => $c['col'] && $c['kind'] === 'num'), 0, 6),
                    ));
                }
                if ($f['kind'] !== 'num') {
                    throw new Clarify("「{$f['label']}」不是数字，不能{$this->aggWord($fn)}。".($fn === 'COUNT' ? '数行数请换成明细里每行都会填的一个数字列。' : ''));
                }

                return self::node("{$fn}({$this->ref($f)})", 'num', 3, false);
            }
            // 「数量乘单价的合计」：括号里不能再算
            if ($fn !== 'COUNT' && preg_match_all('/'.self::F.'/u', $inner, $all) > 0) {
                $cols = array_values(array_filter(array_map(fn (string $x): array => $this->field($x), $all[0]), static fn (array $f): bool => $f['col']));
                if ($cols !== [] && preg_match('/乘|除|减/u', $inner) === 1 && preg_match('/合计|总和|平均|最大|最小/u', $inner) !== 1) {
                    $g = $cols[0]['group'];
                    throw new Clarify('要先一行一行算、再合计，得分两步：先在「'.$g.'」明细里加一列（用「'.$this->decode($inner, false).'」来算），再回来说「'.$g.'里那一列的合计」。');
                }
            }
            $parts = preg_split('/(?:、|,|和|与|跟|以及|还有|加上?)/u', $inner) ?: [];
            if (count($parts) < 2 || $fn === 'COUNT' || preg_match('/乘|除/u', $inner) === 1) {
                continue;
            }
            $nodes = [];
            foreach ($parts as $p) {
                if (($n = $this->expr($p, 'num')) === null) {
                    return null;
                }
                if ($n['t'] !== 'num') {
                    if (in_array($n['t'], ['text', 'choice', 'lit'], true) && $want !== 'num') {
                        return null; // 留给「连在一起」
                    }
                    throw new Clarify('「'.$this->decode($p, false).'」不是数字，不能一起算。请换成数字字段。');
                }
                $nodes[] = $n;
            }
            $fs = array_column($nodes, 'f');
            $div = array_merge(...array_column($nodes, 'div'));

            return match ($fn) {
                'SUM' => self::node(implode('+', $fs), 'num', 1, false, $div),
                'AVERAGE' => self::node('('.implode('+', $fs).')/'.count($fs), 'num', 2, false, $div),
                default => self::node("{$fn}(".implode(',', $fs).')', 'num', 3, false, $div),
            };
        }

        return null;
    }

    private function aggWord(string $fn): string
    {
        return ['SUM' => '合计', 'AVERAGE' => '平均', 'MAX' => '最大值', 'MIN' => '最小值', 'COUNT' => '行数'][$fn];
    }

    private function askAggregate(array $f): Clarify
    {
        $p = '['.$f['ref'].']';
        if ($f['kind'] !== 'num') {
            return new Clarify("「{$f['group']}」有很多行，「{$f['label']}」有很多个值，放不进这一个字段。明细里的数字列可以合计、平均、取最大最小。");
        }

        return new Clarify("「{$f['group']}」有很多行，「{$f['label']}」要怎么汇总成一个数？", array_map(
            fn (string $w): array => ['label' => $w, 'text' => $this->full === '' ? "{$p}的{$w}" : str_replace($p, "({$p}的{$w})", $this->decode($this->full))],
            ['合计', '平均', '最大值', '最小值'],
        ));
    }

    /** 把几样连在一起 */
    private function concat(string $s, string $want): ?array
    {
        if ($want !== 'any') {
            return null;
        }
        $sepWord = ['短?横杠|短?横线|减号?|连字符' => '-', '空格' => ' ', '斜杠|斜线|除以' => '/', '逗号' => '，', '顿号' => '、', '下划线' => '_', '冒号' => '：', '点' => '.'];
        $sep = '';
        $join = '连起来|连在[1一]?起|拼起来|拼在[1一]?起|拼接|连接(?:起来)?|合在[1一]?起|组合(?:起来|在[1一]?起)?|接起来|接在[1一]?起';
        if (preg_match('/^(.+?),?(?:中间|之间|每个之间)?(?:用|以|加|加上|放|拿)(?:[1一]?个)?(⟪\d+⟫|短?横杠|短?横线|减号?|连字符|空格|斜杠|斜线|除以|逗号|顿号|下划线|冒号|点)(?:来)?(?:隔开|分开|分隔|连着|间隔|'.$join.')?$/u', $s, $m) === 1
            && (preg_match('/中间|之间|隔|分|连|拼/u', $s) === 1)) {
            if (str_starts_with($m[2], '⟪')) {
                $sep = $this->strings[(int) preg_replace('/\D/', '', $m[2])];
            } else {
                foreach ($sepWord as $re => $c) {
                    if (preg_match('/^(?:'.$re.')$/u', $m[2]) === 1) {
                        $sep = $c;
                    }
                }
            }
            $list = (string) preg_replace('/(?:依次|直接)?(?:'.$join.'),?$/u', '', $m[1]);
        } elseif (preg_match('/^(.+?)(?:依次|直接)?(?:'.$join.')$/u', $s, $m) === 1) {
            $list = $m[1];
        } else {
            // 「姓名-电话」
            if (preg_match('/^'.self::F.'(?:减'.self::F.')+$/u', $s) === 1) {
                preg_match_all('/'.self::F.'/u', $s, $all);
                if (array_filter($all[0], fn (string $x): bool => in_array($this->field($x)['kind'], ['text', 'choice'], true)) !== []) {
                    return $this->concat(implode('和', $all[0]).'中间用减', $want);
                }
            }
            // 「姓名加电话」：有文字就是连在一起
            if (preg_match('/^(?:'.self::F.'|⟪\d+⟫)(?:(?:加上?|、|和)(?:'.self::F.'|⟪\d+⟫))+$/u', $s) !== 1) {
                return null;
            }
            preg_match_all('/'.self::F.'/u', $s, $all);
            $texty = array_filter($all[0], fn (string $x): bool => in_array($this->field($x)['kind'], ['text', 'choice', 'date'], true));
            if ($texty === [] && ! str_contains($s, '⟪')) {
                return null;
            }
            $list = $s;
        }
        $list = (string) preg_replace('/(?:依次|直接|,)$/u', '', $list);
        $parts = preg_split('/(?:、|,|和|与|跟|以及|加上?|后面接?)/u', $list) ?: [];
        if (count($parts) < 2) {
            return null;
        }
        $args = $alone = [];
        foreach ($parts as $i => $p) {
            $n = str_contains($p, '⟨') || preg_match('/今天|现在/u', $p) === 1 ? $this->expr($p, 'any') : $this->plain($p);
            if ($n === null) {
                return null;
            }
            $n = self::seal($n);
            $alone[] = preg_match('/^\[[^\[\]]+\]$/u', $n['f']) === 1 ? "ISEMPTY({$n['f']})" : '';
            if ($i > 0 && $sep !== '') {
                $args[] = $this->literal($sep)['f'];
            }
            $args[] = $n['t'] === 'date' && $this->needsDateOnly($n) ? Templates::fill('date_only', ['d' => $n['f']]) : $n['f'];
        }

        $f = 'CONCAT('.implode(',', $args).')';
        // 都没填时别只剩一个分隔符
        if ($sep !== '' && ! in_array('', $alone, true)) {
            $f = 'IF(AND('.implode(',', $alone).'),"",'.$f.')';
        }

        return self::node($f, 'text', 3, false);
    }

    private const OP = '(再|然后|最后|之后|以后|后)?(加上|加|减去|减掉|减|扣掉|扣除|乘以|乘上|乘|除以|除)';

    private function arithmetic(string $s): ?array
    {
        $s = (string) preg_replace('/(⟩|\)|\d)的('.self::N.'%|'.self::F.'倍|'.self::N.'倍)$/u', '$1乘$2', $s);
        $s = (string) preg_replace('/的[1一]?半$/u', '除以2', $s);
        $s = (string) preg_replace('/('.self::N.'|⟩)倍/u', '$1', $s);

        $pair = static fn (string $re): string => '/^(.+?)(?:和|与|跟|、|同)(.+?)(?:'.$re.')$/u';
        if (preg_match($pair('的?乘积|相乘|乘起来|的积'), $s, $m) === 1) {
            $s = $m[1].'乘'.$m[2];
        } elseif (preg_match($pair('的?差额?|之差|相减|的差值'), $s, $m) === 1) {
            $s = $m[1].'减'.$m[2];
        } elseif (preg_match('/^(.+?)比(.+?)(多|少)(?:了)?(?:多少|几)?$/u', $s, $m) === 1) {
            $s = $m[3] === '多' ? $m[1].'减'.$m[2] : $m[2].'减'.$m[1];
        } elseif (preg_match('/^(.+?)占(.+?)的?(?:百分比|百分之几|比例|比重|占比)$/u', $s, $m) === 1) {
            $a = $this->expr($m[1], 'num');
            $b = $this->expr($m[2], 'num');
            if ($a === null || $b === null) {
                return null;
            }
            $pct = str_contains($s, '百分') ? ['*100', '2'] : ['', '4'];

            return self::node("ROUND({$this->par($a, 2)}/{$this->par($b, 3)}{$pct[0]},{$pct[1]})", 'num', 3, false, [...$a['div'], ...$b['div'], $b['f']]);
        }

        // 顶层的运算词
        $parts = [];
        $ops = [];
        $depth = 0;
        $buf = '';
        for ($i = 0, $n = strlen($s); $i < $n;) {
            if ($depth === 0 && $buf !== '' && preg_match('/\G,?'.self::OP.'/u', $s, $m, 0, $i) === 1) {
                $parts[] = $buf;
                $ops[] = [$m[2], ($m[1] ?? '') !== ''];
                $buf = '';
                $i += strlen($m[0]);

                continue;
            }
            preg_match('/\G./us', $s, $m, 0, $i);
            $depth += $m[0] === '(' ? 1 : ($m[0] === ')' ? -1 : 0);
            $buf .= $m[0];
            $i += strlen($m[0]);
        }
        if ($ops === [] || $buf === '') {
            return null;
        }
        $parts[] = $buf;
        $kind = static fn (string $w): string => str_starts_with($w, '乘') ? '*' : (str_starts_with($w, '除') ? '/' : (str_starts_with($w, '加') ? '+' : '-'));

        foreach ($ops as $i => [$w]) {
            if ($w === '除') {
                [$a, $b] = [$this->decode($parts[$i]), $this->decode($parts[$i + 1])];
                throw new Clarify('是谁除以谁？', [['label' => "{$a} 除以 {$b}", 'text' => "{$a}除以{$b}"], ['label' => "{$b} 除以 {$a}", 'text' => "{$b}除以{$a}"]]);
            }
        }
        // 先加减、后乘除，又没说「再」、没打括号：两种算法结果不同，要问
        $pctAdd = static fn (int $i): bool => in_array($kind($ops[$i][0]), ['+', '-'], true) && preg_match('/^'.self::N.'%/u', $parts[$i + 1]) === 1;
        for ($j = 1; $j < count($ops); $j++) {
            if (! in_array($kind($ops[$j][0]), ['*', '/'], true) || $ops[$j][1]) {
                continue;
            }
            $i = $j - 1;
            while ($i > 0 && in_array($kind($ops[$i][0]), ['*', '/'], true)) {
                $i--;
            }
            if (in_array($kind($ops[$i][0]), ['+', '-'], true) && ! $pctAdd($i)) {
                $join = function (int $from, int $to) use ($parts, $ops): string {
                    $t = $parts[$from];
                    for ($k = $from; $k < $to; $k++) {
                        $t .= $ops[$k][0].$parts[$k + 1];
                    }

                    return $this->decode($t);
                };
                $tail = '';
                for ($k = $j + 1; $k < count($ops); $k++) {
                    $tail .= $this->decode($ops[$k][0].$parts[$k + 1]);
                }
                $one = '('.$join(0, $j).')'.$ops[$j][0].$this->decode($parts[$j + 1]).$tail;
                $two = $join(0, $i).$ops[$i][0].'('.$join($i + 1, $j + 1).')'.$tail;
                throw new Clarify('先算哪一步？两种算法结果不一样。', [['label' => $one, 'text' => $one], ['label' => $two, 'text' => $two]]);
            }
        }

        $stack = $this->operand($parts[0]);
        if ($stack === null) {
            return null;
        }
        foreach ($ops as $i => [$w]) {
            $o = $kind($w);
            $raw = $parts[$i + 1];
            if ($pctAdd($i)) {
                if (preg_match('/^('.self::N.')%(?:的?[^⟨\d]{0,4})$/u', $raw, $p) !== 1) {
                    return null;
                }
                // 前面是个写死的数，(1-10%) 就是 1-0.1；前面是字段，「加 6%」是涨 6%
                if (preg_match('/^-?[\d.]+$/', $stack['f']) === 1) {
                    $stack = self::node($stack['f'].$o.self::num((float) $p[1] / 100), 'num', 1, false, $stack['div']);

                    continue;
                }
                $rate = self::num(1 + ($o === '+' ? 1 : -1) * (float) $p[1] / 100);
                $stack = self::node($this->par($stack, 2).'*'.$rate, 'num', 2, false, $stack['div']);

                continue;
            }
            // 相差几天以后「再加 1 天」
            $r = $this->operand(preg_match('/DATEDIF\(|TIMESTAMP\(/', $stack['f']) === 1 ? (string) preg_replace('/^(\d+)个?(?:天|月|年|小时)$/u', '$1', $raw) : $raw);
            if ($r === null) {
                return null;
            }
            if ($stack['t'] === 'date' && $r['t'] === 'date' && $o === '-' && $i === 0) {
                $said = $parts[0].$w.$raw;
                throw new Clarify('两个日期相差多少，要按什么单位算？', array_map(
                    fn (string $u): array => ['label' => "按{$u}算", 'text' => $this->whole($said, (count($ops) > 1 ? '(' : '').'从'.$raw.'到'.$parts[0].'相差几'.$u.(count($ops) > 1 ? ')' : ''))],
                    ['天', '个月', '年', '小时'],
                ));
            }
            foreach ([[$stack, $parts[0]], [$r, $raw]] as [$side, $said]) {
                if ($side['t'] !== 'num') {
                    $name = $this->decode($this->clean($said), false);
                    throw new Clarify($side['t'] === 'date'
                        ? "「{$name}」是日期，不能直接加减乘除。想往后推，请带上单位，例如「往后推 30 天」。"
                        : "「{$name}」不是数字字段，不能拿来算。请换一个数字字段，或者先把它改成数字字段。");
                }
            }
            if ($o === '/') {
                // 除数是 0 时引擎会得 0，容易当成真的结果，所以空着（见 seal）
                $div = preg_match('/^-?[\d.]+$/', $r['f']) === 1 && (float) $r['f'] !== 0.0 ? [] : [$r['f']];
                $stack = self::node($this->par($stack, 2).'/'.$this->par($r, 3), 'num', 2, false, [...$stack['div'], ...$r['div'], ...$div]);
            } elseif ($o === '*') {
                $stack = self::node($this->par($stack, 2).'*'.$this->par($r, 3), 'num', 2, false, [...$stack['div'], ...$r['div']]);
            } else {
                $stack = self::node($stack['f'].$o.$this->par($r, 2), 'num', 1, false, [...$stack['div'], ...$r['div']]);
            }
        }

        return $stack;
    }

    private function operand(string $s): ?array
    {
        $c = $this->clean($s);

        return $c === '' ? null : $this->expr($c, 'num');
    }

    private function par(array $n, int $need): string
    {
        return $n['p'] < $need ? '('.$n['f'].')' : $n['f'];
    }

    /** 前几位、后几位、年份、月份 */
    private function textPart(string $s): ?array
    {
        if (preg_match('/^('.self::F.')的?(前|后|左边|右边|开头|最后|末尾)(?:的)?('.self::N.')(?:位|个字|个字符|个数字|个)?$/u', $s, $m) === 1) {
            $fn = in_array($m[2], ['前', '左边', '开头'], true) ? 'LEFT' : 'RIGHT';

            return self::node("{$fn}({$this->ref($this->field($m[1]))},".(int) $m[3].')', 'text', 3, true);
        }
        if (preg_match('/^('.self::F.'|今天|现在)(?:是|所在|对应)?的?(?:哪)?([1一]?年份?|[1一]?月份?|几月|几号)$/u', $s, $m) === 1) {
            $d = $this->atomExact($m[1]);
            if ($d['t'] !== 'date') {
                throw new Clarify('「'.$this->decode($m[1], false).'」不是日期字段，取不出年份、月份。');
            }
            $fn = str_contains($m[2], '年') ? 'YEAR' : (str_contains($m[2], '月') ? 'MONTH' : 'DAY');

            return self::node($this->guard("{$fn}({$d['f']})", $this->refsIn($d['f'])), 'num', 3, true);
        }
        if (preg_match('/^(?:和|跟|同|与)?('.self::F.')(?:[1一]?样|相同|[1一]?致|保持[1一]?致|带过来|同步)$/u', $s, $m) === 1) {
            return $this->atomExact($m[1]);
        }

        return null;
    }

    /** 剩下的：如果是一个像字段名的短词，说明表单里没有这个字段 */
    private function atomLoose(string $s, string $want): ?array
    {
        $name = $this->decode($s, false);
        if ($s === $this->clean($this->full) || mb_strlen($name) > 12 || preg_match('/如果|要是|否则|不然|每|当|时候|怎么|多少|什么|几|自动|所有|其他|⟪|根据|按照|小于|大于|超过|是|的.*的/u', $name) === 1) {
            return null;
        }
        // 里面还有认出来的字段、或者带着数，那是一句没看懂的话，不是一个字段名
        if (preg_match('/[⟨⟪\d]/u', $s) === 1 || mb_strlen($name) < 2 || preg_match('/^[\p{L}_]+$/u', $name) !== 1) {
            return null;
        }
        throw $this->missing($name, $want === 'date' ? 'date_time' : ($want === 'num' ? 'number' : 'any'));
    }

    // ---------- 反问 ----------

    private function missing(string $name, string $type): Clarify
    {
        $name = mb_substr($name, 0, 30);
        $kind = ['date_time' => 'date', 'number' => 'num'][$type] ?? null;
        $pool = $this->hits(static fn (array $f): bool => $kind === null || $f['kind'] === $kind);
        $score = static function (array $f) use ($name): float {
            similar_text(self::norm($f['label']), self::norm($name), $pct);

            return $pct;
        };
        usort($pool, static fn (array $a, array $b): int => $score($b) <=> $score($a));
        $whole = $this->full !== '' ? $this->decode($this->full, false) : '';
        $options = [];
        foreach (array_slice($pool, 0, 5) as $f) {
            if ($whole !== '' && str_contains($whole, $name)) {
                $options[] = ['label' => '用「'.FieldBook::name($f).'」', 'text' => str_replace($name, '['.$f['ref'].']', $whole)];
            }
        }
        $newType = $type !== 'any' ? $type : (preg_match('/日期|时间|日$/u', $name) === 1 ? 'date_time' : 'number');

        return new Clarify("表单里没有「{$name}」这个字段。".($options !== [] ? '你说的是下面哪一个？没有的话，可以先加上它。' : '可以先加上它，再来设置。'), $options, [['label' => $name, 'type' => $newType]]);
    }

    private function askDate(string $q, callable $text): Clarify
    {
        $options = [];
        foreach (array_slice($this->book->ofKind('date'), 0, 8) as $f) {
            $options[] = ['label' => "「{$f['label']}」", 'text' => $text('['.$f['ref'].']')];
        }
        $options[] = ['label' => '填表当天', 'text' => $text('今天')];

        return new Clarify($q, $options);
    }

    private function askDuration(string $base, bool $back): Clarify
    {
        $b = '从'.$this->decode($this->clean($base)).($back ? '往前推' : '往后推');
        $options = [['label' => '30 天', 'text' => $b.'30天'], ['label' => '6 个月', 'text' => $b.'6个月'], ['label' => '1 年', 'text' => $b.'1年']];
        foreach (array_slice($this->book->ofKind('num'), 0, 4) as $f) {
            $options[] = ['label' => "按「{$f['label']}」里填的数", 'text' => $b.'['.$f['ref'].']'];
        }
        $options[] = ['label' => '我来写', 'text' => $b, 'submit' => false];

        return new Clarify('要推多久？', $options);
    }

    private function isVague(string $s): bool
    {
        return preg_match('/⟨|⟪|\d/u', $s) !== 1 && mb_strlen($s) <= 14;
    }

    private function vague(): Clarify
    {
        $t = $this->book->target;
        $options = [];
        if ($t['kind'] === 'date') {
            foreach (array_slice($this->book->ofKind('date'), 0, 3) as $f) {
                $options[] = ['label' => "从「{$f['label']}」往后推……", 'text' => "从[{$f['ref']}]往后推1年", 'submit' => false];
            }

            return new Clarify("「{$t['label']}」要从哪个日期推、推多久？例如「从某某日期往后推 6 年」。", $options);
        }

        return new Clarify("「{$t['label']}」要用哪几个字段来算、怎么算？请把字段名说出来，例如「数量乘单价」。");
    }

    // ---------- 没填怎么办 ----------

    /** @return list<string> 带方括号的写法 */
    private function refsIn(string $formula): array
    {
        preg_match_all('/\[[^\[\]]+\]/u', $formula, $m);

        return array_values(array_unique($m[0]));
    }

    /** @param list<string> $refs 带方括号的写法 */
    private function guard(string $formula, array $refs): string
    {
        $refs = array_values(array_unique($refs));
        if ($refs === []) {
            return $formula;
        }
        $tests = array_map(static fn (string $r): string => "ISEMPTY({$r})", $refs);

        return 'IF('.(count($tests) === 1 ? $tests[0] : 'OR('.implode(',', $tests).')').',"",'.$formula.')';
    }

    /** @return array{formula: string, zero: ?string, empty: ?string} */
    private function withBlank(array $node): array
    {
        $f = $node['f'];
        if ($this->blankRefs !== []) {
            return ['formula' => $this->guard($f, array_map(static fn (string $r): string => '['.$r.']', $this->blankRefs)), 'zero' => null, 'empty' => null];
        }
        // 明细的一列不能判断填没填；没有行时合计本来就是 0
        $refs = array_values(array_filter($this->refsIn($f), fn (string $r): bool => ! (is_array($x = $this->book->byRef(self::bare($r))) && $x['col'])));
        if ($node['safe'] || $refs === []) {
            return ['formula' => $f, 'zero' => null, 'empty' => null];
        }
        $guarded = $this->guard($f, $refs);
        if ($node['t'] !== 'num') {
            // 拿数字判断出来的结论：没填会被当成 0，得出「不合格」这种假结论，所以默认空着，用户可以改
            $nums = str_starts_with($f, 'IF(') ? array_values(array_filter($refs, fn (string $r): bool => is_array($x = $this->book->byRef(self::bare($r))) && $x['kind'] === 'num')) : [];
            if ($nums !== [] && $this->blank !== 'empty') {
                $empty = $this->guard($f, $nums);

                return ['formula' => $this->blank === 'zero' ? $f : $empty, 'zero' => $f, 'empty' => $empty];
            }

            return ['formula' => $this->blank === 'empty' ? $guarded : $f, 'zero' => null, 'empty' => null];
        }

        // 数字没填可以当 0，日期没填不行（相差几天再乘单价会得 0，再减 1 会得 -1）：有日期的一律空着
        $dates = array_values(array_filter($refs, fn (string $r): bool => is_array($x = $this->book->byRef(self::bare($r))) && $x['kind'] === 'date'));
        if ($dates !== []) {
            $f = $this->guard($f, $dates);
        }

        return ['formula' => $this->blank === 'empty' ? $guarded : $f, 'zero' => $f, 'empty' => $guarded];
    }

    /** 按天推出来的日期带着 08:00:00：放进文字，或放进要显示时分、而来源只有年月日的字段时，只留年月日 */
    private function needsDateOnly(array $node): bool
    {
        if (preg_match('/^(?:DATE|DATE_FORMAT|YEARBEGIN|YEAREND|NOW)\(/', $node['f']) === 1 || preg_match('/^\[[^\[\]]+\]$/u', $node['f']) === 1) {
            return false;
        }
        $t = $this->book->target;
        if ($t['kind'] !== 'date') {
            return true;
        }
        if (! str_contains($t['format'], 'H') || $node['f'] === 'TODAY()') {
            return false;
        }
        foreach ($this->refsIn($node['f']) as $r) {
            $f = $this->book->byRef(self::bare($r));
            if (is_array($f) && $f['kind'] === 'date' && str_contains($f['format'], 'H')) {
                return false;
            }
        }

        return true;
    }

    private static function num(float $v): string
    {
        return rtrim(rtrim(number_format($v, 6, '.', ''), '0'), '.');
    }
}
