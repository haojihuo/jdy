<?php

namespace App\Survey\Io;

use App\Survey\QuestionType as T;

/**
 * 「题目」工作表的定义：列、题型名称、题型设置。模板、导出、导入共用这一份，保证导出来的能原样导回。
 */
final class QuestionSheet
{
    /** 列 => [表头, 必填, 列宽] */
    public const COLUMNS = [
        'no' => ['题号', true, 8],
        'type' => ['题型', true, 12],
        'title' => ['题目', true, 38],
        'description' => ['说明', false, 24],
        'required' => ['必填', false, 8],
        'options' => ['选项', false, 26],
        'rows' => ['行/项目', false, 22],
        'props' => ['题型设置', false, 26],
        'score' => ['分值', false, 8],
        'answer' => ['正确答案', false, 18],
        'partial' => ['少选给分', false, 10],
        'explanation' => ['答案解析', false, 26],
        'show' => ['显示条件', false, 20],
        'jumps' => ['跳题', false, 20],
        'sys' => ['系统编号', false, 24],
    ];

    /** 导出题目时默认不带的列 */
    public const ANSWER_COLUMNS = ['answer', 'partial', 'explanation'];

    public const LABELS = [
        T::RADIO => '单选', T::CHECKBOX => '多选', T::SELECT => '下拉', T::JUDGE => '判断',
        T::TEXT => '单行文本', T::TEXTAREA => '多行文本', T::BLANK => '多项填空', T::NUMBER => '数字',
        T::DATE => '日期', T::CONTACT => '联系方式', T::RATING => '评分', T::SCALE => '量表',
        T::NPS => 'NPS', T::SLIDER => '滑块', T::MATRIX_RADIO => '矩阵单选', T::MATRIX_CHECKBOX => '矩阵多选',
        T::SORT => '排序', T::FILE => '文件上传', T::SIGNATURE => '手写签名', T::SECTION => '段落说明', T::PAGEBREAK => '分页符',
    ];

    private const ALIASES = [
        '日期时间' => T::DATE, 'nps量表' => T::NPS, '文本' => T::TEXT, '签名' => T::SIGNATURE, '分页' => T::PAGEBREAK, '段落' => T::SECTION,
    ];

    /** 选项后面加它 = 选中后可以填字 */
    public const FILL = '【填空】';

    public const FILLABLE = [T::RADIO, T::CHECKBOX, T::SELECT];

    public const DEFAULT_SCORE = 5.0;

    /** 多项填空里不判分的那一空。不能用空行：路上的中间件会去掉格子首尾的换行，答案就错位了 */
    public const NO_ANSWER = '—';

    /**
     * 题型设置：题型 => [中文名 => [字段, 种类, 最小/枚举, 最大]]
     * 种类：bool / int / num / str（第 3 项 = 最多字数）/ enum（第 3 项 = 中文 => 值）/ fields
     */
    public static function propDefs(string $type): array
    {
        $rand = ['选项随机' => ['randomize', 'bool']];
        $ends = ['左侧文字' => ['lowLabel', 'str', 30], '右侧文字' => ['highLabel', 'str', 30]];

        return match ($type) {
            T::RADIO, T::SELECT => $rand,
            T::CHECKBOX => ['最少' => ['min', 'int', 0, 100], '最多' => ['max', 'int', 0, 100]] + $rand,
            T::TEXT => [
                '格式' => ['format', 'enum', ['文字' => 'text', '数字' => 'number', '手机号' => 'phone', '邮箱' => 'email', '身份证' => 'idcard']],
                '最多字数' => ['maxLength', 'int', 0, 1000], '最小' => ['min', 'num'], '最大' => ['max', 'num'], '提示' => ['placeholder', 'str', 100],
            ],
            T::TEXTAREA => ['最多字数' => ['maxLength', 'int', 0, 5000], '提示' => ['placeholder', 'str', 100]],
            T::BLANK => ['提示' => ['placeholder', 'str', 100]],
            T::NUMBER => [
                '最小' => ['min', 'num'], '最大' => ['max', 'num'], '步长' => ['step', 'num'], '小数位' => ['decimals', 'int', 0, 4],
                '单位' => ['unit', 'str', 10], '提示' => ['placeholder', 'str', 100],
            ],
            T::DATE => ['带时间' => ['withTime', 'bool']],
            T::CONTACT => ['字段' => ['fields', 'fields']],
            T::RATING => [
                '最高分' => ['max', 'enum', ['3' => 3, '4' => 4, '5' => 5, '7' => 7, '10' => 10]],
                '图标' => ['icon', 'enum', ['星星' => 'star', '爱心' => 'heart', '点赞' => 'like', '数字' => 'number']],
            ] + $ends,
            T::SCALE, T::NPS => $ends,
            T::SLIDER => ['最小' => ['min', 'num'], '最大' => ['max', 'num'], '步长' => ['step', 'num'], '单位' => ['unit', 'str', 10]],
            T::FILE => [
                '数量' => ['maxCount', 'int', 1, (int) config('survey.max_files_per_question', 5)],
                '大小' => ['maxSizeMb', 'int', 1, (int) config('survey.max_file_mb', 10)],
                '类型' => ['accept', 'enum', ['图片' => 'image', '不限' => 'any']],
            ],
            T::SIGNATURE => ['提示' => ['hint', 'str', 100]],
            default => [],
        };
    }

    public const CONTACT = ['姓名' => 'name', '手机' => 'phone', '邮箱' => 'email', '单位' => 'company'];

    public const REVEAL = ['不显示成绩' => 'none', '显示分数' => 'score', '显示分数和解析' => 'answers'];

    public const INFO = ['问卷标题', '开头说明', '结束语', '考试模式', '限时分钟', '及格分', '交卷后显示'];

    public static function typeOf(string $label): ?string
    {
        $k = mb_strtolower((string) preg_replace('/\s+/u', '', $label));
        foreach (self::LABELS as $type => $name) {
            if ($k === mb_strtolower($name) || $k === mb_strtolower($name).'题') {
                return $type;
            }
        }

        return self::ALIASES[$k] ?? null;
    }

    public static function letter(int $i): string
    {
        return XlsxBook::col($i);
    }

    /** A → 0，AA → 26；不是字母返回 null */
    public static function letterIndex(string $s): ?int
    {
        $s = strtoupper(mb_convert_kana($s, 'a'));
        if (preg_match('/^[A-Z]{1,2}$/', $s) !== 1) {
            return null;
        }
        $n = 0;
        foreach (str_split($s) as $c) {
            $n = $n * 26 + ord($c) - 64;
        }

        return $n - 1;
    }

    /** 一行里的文字：换行和多余空白并成一个空格（选项一行一个，本身不能带换行） */
    public static function line(string $s): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $s));
    }

    // ---------------- 写出 ----------------

    /** @return list<string> */
    public static function header(bool $withAnswers): array
    {
        $out = [];
        foreach (self::COLUMNS as $k => [$name, $must]) {
            if ($withAnswers || ! in_array($k, self::ANSWER_COLUMNS, true)) {
                $out[$k] = $name.($must ? '*' : '');
            }
        }

        return $out;
    }

    /**
     * 题号：能回答的题 1、2、3……（和编辑页一致）；段落说明是「说明1」，供跳题引用；分页符没有。
     *
     * @param  list<array<string, mixed>>  $questions
     * @return array<string, string> 题目编号 => 题号
     */
    public static function numbers(array $questions): array
    {
        $n = $s = 0;
        $out = [];
        foreach ($questions as $q) {
            $out[$q['id']] = match (true) {
                T::isAnswerable($q['type']) => (string) ++$n,
                $q['type'] === T::SECTION => '说明'.(++$s),
                default => '',
            };
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $schema
     * @return list<array<string, string>> 列 => 文字
     */
    public static function rows(array $schema, int $surveyId): array
    {
        $questions = array_values($schema['questions'] ?? []);
        $no = self::numbers($questions);
        $byId = array_column($questions, null, 'id');
        $exam = (bool) ($schema['exam']['enabled'] ?? false);
        $out = [];
        foreach ($questions as $q) {
            $type = $q['type'];
            $letters = fn (array $src, array $ids) => implode('、', array_map(fn ($i) => self::letter((int) $i),
                array_keys(array_filter($src['options'] ?? [], fn ($o) => in_array($o['id'], $ids, true)))));
            $row = [
                'no' => $no[$q['id']],
                'type' => self::LABELS[$type],
                'title' => (string) $q['title'],
                'description' => $type === T::SECTION && ($q['props']['content'] ?? '') !== '' ? (string) $q['props']['content'] : (string) ($q['description'] ?? ''),
                'required' => T::isAnswerable($type) ? ($q['required'] ? '是' : '否') : '',
                'options' => implode("\n", array_map(fn ($o) => self::line($o['label']).(($o['allowInput'] ?? false) ? self::FILL : ''), $q['options'] ?? [])),
                'rows' => implode("\n", array_map(fn ($r) => self::line($r['label']), $q['rows'] ?? [])),
                'props' => self::propText($type, $q['props'] ?? []),
                'score' => '', 'answer' => '', 'partial' => '', 'explanation' => '',
                'show' => '', 'jumps' => '',
                'sys' => "S{$surveyId}-{$q['id']}",
            ];
            if (in_array($type, T::SCORABLE, true)) {
                $e = $q['exam'] ?? [];
                if ($exam) {
                    $row['score'] = self::num((float) ($e['score'] ?? 0));
                }
                $row['answer'] = self::answerText($q, $letters);
                $row['partial'] = ($e['partial'] ?? false) ? '是' : '';
                $row['explanation'] = (string) ($e['explanation'] ?? '');
            }
            $show = $q['logic']['show'] ?? null;
            if (is_array($show) && isset($byId[$show['qid']])) {
                $row['show'] = "第 {$no[$show['qid']]} 题=".$letters($byId[$show['qid']], $show['values']);
            }
            $lines = [];
            foreach ($q['logic']['jumps'] ?? [] as $j) {
                $lines[] = $letters($q, [$j['optionId']]).'→'.($j['to'] === '__end' ? '结束' : "第 {$no[$j['to']]} 题");
            }
            $row['jumps'] = implode("\n", $lines);
            $out[] = $row;
        }

        return $out;
    }

    /** @param  array<string, mixed>  $q */
    private static function answerText(array $q, \Closure $letters): string
    {
        $a = $q['exam']['answer'] ?? null;
        if ($a === null) {
            return '';
        }

        return match ($q['type']) {
            T::TEXT => implode('|', (array) $a),
            T::NUMBER => self::num((float) $a),
            T::BLANK => implode("\n", array_map(fn ($r) => implode('|', (array) ($a[$r['id']] ?? [self::NO_ANSWER])), $q['rows'] ?? [])),
            default => $letters($q, (array) $a),
        };
    }

    /** 只写和默认值不同的设置 @param  array<string, mixed>  $props */
    private static function propText(string $type, array $props): string
    {
        $def = self::defaults($type);
        $out = [];
        foreach (self::propDefs($type) as $name => $d) {
            $v = $props[$d[0]] ?? null;
            if ($v === null || $v === '' || (isset($def[$d[0]]) && $v == $def[$d[0]])) {
                continue;
            }
            $text = match ($d[1]) {
                'bool' => $v ? '是' : '否',
                'enum' => (string) array_search($v, $d[2], false),
                'fields' => implode('、', array_keys(array_filter(self::CONTACT, fn ($f) => in_array($f, (array) $v, true)))),
                'str' => addcslashes(str_replace('；', '\\；', self::line((string) $v)), ';'),
                default => self::num((float) $v),
            };
            $out[] = $name.'='.$text;
        }

        return implode('；', $out);
    }

    /** @return array<string, mixed> */
    public static function defaults(string $type): array
    {
        static $cache = [];

        return $cache[$type] ??= app(\App\Survey\SchemaNormalizer::class)->normalizeSchema(['questions' => [['type' => $type]]])['questions'][0]['props'];
    }

    public static function num(float $n): string
    {
        return $n == (int) $n && abs($n) < 1e15 ? (string) (int) $n : rtrim(rtrim(sprintf('%.6F', $n), '0'), '.');
    }

    /**
     * 写成 xlsx：题目、问卷信息、填写说明
     *
     * @param  list<array<string, string>>  $rows
     * @param  array<string, string>  $info
     */
    public static function write(string $path, array $rows, array $info, bool $withAnswers = true): void
    {
        $head = self::header($withAnswers);
        $keys = array_keys($head);
        $book = new XlsxBook($path);
        $book->sheet('题目', [
            'widths' => array_map(fn ($k) => self::COLUMNS[$k][2], $keys),
            'hidden_cols' => [array_search('sys', $keys, true)],
            'text_cols' => count($keys),
            'lists' => [array_search('type', $keys, true) => array_values(self::LABELS), array_search('required', $keys, true) => ['是', '否']],
        ]);
        $book->row(array_map(fn ($k) => ['v' => $head[$k], 's' => self::COLUMNS[$k][1] ? XlsxBook::S_HEADER_REQUIRED : XlsxBook::S_HEADER], $keys));
        foreach ($rows as $r) {
            $book->row(array_map(fn ($k) => self::guard((string) ($r[$k] ?? '')), $keys), XlsxBook::S_TEXT);
        }
        $book->sheet('问卷信息', ['widths' => [16, 60, 50], 'text_cols' => 2]);
        $book->row(['项目', '内容', '怎么填'], XlsxBook::S_HEADER);
        $tips = ['问卷标题' => '新建时不填就用文件名', '考试模式' => '是 / 否', '限时分钟' => '0 = 不限时，最多 600', '交卷后显示' => implode(' / ', array_keys(self::REVEAL))];
        foreach (self::INFO as $k) {
            $book->row([$k, self::guard($info[$k] ?? ''), $tips[$k] ?? ''], XlsxBook::S_TEXT);
        }
        $book->sheet('填写说明', ['widths' => [18, 100]]);
        $book->row(['项目', '说明'], XlsxBook::S_HEADER);
        foreach (self::help() as $h) {
            $book->row($h, XlsxBook::S_WRAP);
        }
        $book->close();
    }

    /** 原文本来就以「'=」这类开头时多加一个 '，导回时去掉一个，正好还原（以 = 开头的由 XlsxBook 加） */
    private static function guard(string $s): string
    {
        return preg_match('/^\'+[=+\-@\t\r]/', $s) === 1 ? "'".$s : $s;
    }

    /** @param  array<string, mixed>  $schema @return array<string, string> */
    public static function info(array $schema): array
    {
        $e = $schema['exam'] ?? [];

        return [
            '问卷标题' => (string) ($schema['title'] ?? ''),
            '开头说明' => (string) ($schema['description'] ?? ''),
            '结束语' => (string) ($schema['ending']['message'] ?? ''),
            '考试模式' => ($e['enabled'] ?? false) ? '是' : '否',
            '限时分钟' => (string) (int) ($e['timeLimit'] ?? 0),
            '及格分' => self::num((float) ($e['passScore'] ?? 60)),
            '交卷后显示' => (string) array_search($e['reveal'] ?? 'score', self::REVEAL, true),
        ];
    }

    /** @return list<array<string, string>> */
    public static function sample(): array
    {
        $s = [
            ['1', '单选', '您是否用过我们的产品？', '', '是', "用过\n没用过", '', '', '', '', '', '', '', 'B→第 6 题'],
            ['2', '多选', '您喜欢哪些功能？', '最多选 3 项', '是', "表单\n流程\n报表\n其他".self::FILL, '', '最少=1；最多=3', '', '', '', '', '第 1 题=A', ''],
            ['3', '评分', '总体满意度', '', '是', '', '', '最高分=5', '', '', '', '', '第 1 题=A', ''],
            ['4', '矩阵单选', '请评价以下方面', '', '是', "不满意\n一般\n满意", "响应速度\n服务态度", '', '', '', '', '', '', ''],
            ['5', '排序', '请按重要程度排序', '', '否', '', "价格\n质量\n服务", '', '', '', '', '', '', ''],
            ['6', '多行文本', '您的建议', '', '否', '', '', '最多字数=500', '', '', '', '', '', ''],
            ['7', '判断', '灭火器每月检查一次', '', '是', "正确\n错误", '', '', '5', 'A', '', '每月至少检查一次', '', ''],
            ['8', '手写签名', '请签名', '', '是', '', '', '提示=请写本人姓名', '', '', '', '', '', ''],
        ];

        return array_map(fn ($r) => array_combine(array_keys(self::COLUMNS), [...$r, '']), $s);
    }

    /** @return list<array{0: string, 1: string}> */
    private static function help(): array
    {
        $q = (int) config('survey.max_questions', 200);
        $o = (int) config('survey.max_options', 100);

        return [
            ['先看这里', "一行一道题，从第 2 行开始填。带 * 的列必须有。有一处错误就整份不导入，按提示改完再传。\n一份问卷最多 {$q} 题（段落说明和分页符也算），一题最多 {$o} 个选项。文件最大 2MB，只认 .xlsx。"],
            ['题号', '自己编，不能重复，跳题和显示条件要用它。段落说明、分页符可以不填。'],
            ['题型', implode('、', self::LABELS)],
            ['必填', '是 / 否，空着算「否」。'],
            ['选项', '一格里一行一个，按 Alt+Enter 换行。选项后面加「'.self::FILL.'」，选中后可以填字，只有单选、多选、下拉能用。判断题空着就是「正确 / 错误」。'],
            ['行/项目', '矩阵的行、排序的项目、多项填空的每一空，一行一个。多项填空最多 20 个。'],
            ['用字母指选项', '第一个选项是 A，第二个是 B，以此类推，第 27 个是 AA。写选项原文也可以；选项重名时必须用字母。'],
            ['显示条件', '第 1 题=A、C　表示第 1 题选了 A 或 C 才显示。只能指前面的单选、多选、下拉、判断、量表。'],
            ['跳题', "B→第 6 题　多条就换行；跳到结尾写 C→结束。箭头也可以写成 ->。\n只有单选、下拉、判断、量表能跳，只能往后跳，不能跳到分页符。"],
            ['分值、正确答案', "只有单选、下拉、判断、多选、单行文本、数字、多项填空能判分，单题最多 1000 分，最多 1 位小数。分值空着按 5 分。\n多选写 A、C；文本有几种正确写法用 | 隔开，如 北京|北京市；多项填空每一空一行，某一空不判分就写 —。只在考试模式下计分。"],
            ['少选给分', '是 / 否，只有多选和多项填空能用。'],
            ['题型设置', "名称=值，几个设置用分号隔开，如 最少=1；最多=3。值里要写分号时写成 \\；。\n".implode("\n", array_filter(array_map(
                fn ($t) => self::propDefs($t) === [] ? '' : self::LABELS[$t].'：'.implode('、', array_map(self::propHelp(...), array_keys(self::propDefs($t)), self::propDefs($t))),
                array_keys(self::LABELS)
            )))],
            ['段落说明', '正文写在「说明」列，不收答案。'],
            ['系统编号', '隐藏列，系统用来认出原来的题，不要改。自己新加的题空着。'],
            ['问卷信息', '只在新建问卷和「整份覆盖」时使用。谁能填、开始和截止时间、最多几份不在这里改。'],
        ];
    }

    /** @param  array<int, mixed>  $d */
    private static function propHelp(string $name, array $d): string
    {
        return $name.match ($d[1]) {
            'bool' => '（是/否）',
            'int' => "（{$d[2]}～{$d[3]}）",
            'enum' => '（'.implode('/', array_keys($d[2])).'）',
            'fields' => '（'.implode('、', array_keys(self::CONTACT)).'）',
            'str' => "（最多 {$d[2]} 字）",
            default => '（数字）',
        };
    }
}
