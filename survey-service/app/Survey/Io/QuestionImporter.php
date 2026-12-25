<?php

namespace App\Survey\Io;

use App\Models\Survey;
use App\Models\SurveyVersion;
use App\Survey\QuestionType as T;
use App\Survey\SchemaNormalizer;
use Illuminate\Support\Str;

/**
 * 格子文字 → 题目。浏览器送来的只是文字，类型、范围、引用全部在这里判断。
 * 一次把错误全部列出来；有一处错误就整份不导入。不写库，写库在 SurveyIoController。
 */
final class QuestionImporter
{
    public const MODES = ['new', 'append', 'update', 'replace'];

    public const MAX_ROWS = 500;

    public const MAX_COLS = 30;

    public const MAX_CHARS = 2_000_000;

    /** @var list<array<string, mixed>> */
    private array $errors = [];

    /** @var list<array<string, mixed>> */
    private array $warnings = [];

    /** @var list<array<string, mixed>> */
    private array $renames = [];

    /** @var array<string, int> 列 => 第几列（从 0 起） */
    private array $cols = [];

    private int $row = 0;

    /** @var list<string> 用户选了「跳过」的题号 */
    private array $skippedNos = [];

    public function __construct(private readonly SchemaNormalizer $normalizer) {}

    /**
     * @param  array<string, mixed>  $in  mode / file_name / questions / info / unsupported
     * @return array{preview: array<string, mixed>, schema: array<string, mixed>|null, count: int, renames: list<array<string, mixed>>}
     */
    public function build(array $in, ?Survey $survey): array
    {
        $this->errors = $this->warnings = $this->renames = $this->cols = $this->skippedNos = [];
        $mode = (string) $in['mode'];
        [$headers, $rows, $info] = $this->shape($in);
        $hasResponses = $survey !== null && $survey->responses()->exists();
        $old = $survey?->schema ?? $this->normalizer->blankSchema();
        $oldQs = in_array($mode, ['update', 'replace'], true) ? array_column($old['questions'], null, 'id') : [];
        $locked = $hasResponses && $mode === 'update' ? $this->locked($survey) : [];
        $choice = is_array($in['unsupported'] ?? null) ? $in['unsupported'] : [];

        $this->mapHeaders($headers);
        $items = isset($this->cols['type'], $this->cols['title']) ? $this->readRows($rows, $survey, $oldQs, $locked, $choice) : [];
        $oldNos = $mode === 'update' ? array_flip(array_filter(QuestionSheet::numbers($old['questions']))) : [];
        $this->readLogic($items, $mode === 'update' ? $old['questions'] : [], $oldNos);

        $built = array_column($items, 'q');
        $questions = match ($mode) {
            'append' => [...$old['questions'], ...$built],
            'update' => $this->merge($old['questions'], $built),
            default => $built,
        };
        $max = (int) config('survey.max_questions', 200);
        if (count($questions) > $max) {
            $had = count($questions) - count($built);
            $this->error('', '', "一份问卷最多 {$max} 题，这次导入后有 ".count($questions).' 题'.($mode === 'append' ? "（原有 {$had} 题）" : ''), null, 0);
        }
        if ($items === [] && $this->errors === []) {
            $this->error('', '', '没有读到题目，请从第 2 行开始填', null, 0);
        }

        $schema = $old;
        if (in_array($mode, ['new', 'replace'], true)) {
            $schema = $this->applyInfo($schema, $info, $mode, (string) ($in['file_name'] ?? ''));
        } elseif (array_filter($info, fn ($v) => $v !== '') !== []) {
            $this->warnings[] = ['row' => 0, 'column' => '问卷信息', 'message' => '这种导入方式不改问卷标题、结束语和考试设置，「问卷信息」表已忽略'];
        }
        $schema['questions'] = $questions;
        $this->advise($schema, $items);
        $final = null;
        if ($this->errors === []) {
            $final = $this->normalizer->normalizeSchema($schema);
            $this->assertNothingLost($schema, $final);
            $final = $this->errors === [] ? $final : null;
        }

        return ['preview' => $this->preview($items, $survey, $hasResponses), 'schema' => $final, 'count' => count($items), 'renames' => $this->renames];
    }

    /** 每种导入方式现在能不能用 @return array<string, array{ok: bool, reason: string}> */
    public static function modes(?Survey $survey, bool $hasResponses): array
    {
        if ($survey === null) {
            return [];
        }

        return [
            'append' => ['ok' => true, 'reason' => ''],
            'update' => ['ok' => true, 'reason' => $hasResponses ? '已有答卷：不能改题型，不能删选项' : ''],
            'replace' => ['ok' => ! $hasResponses, 'reason' => $hasResponses ? '已有答卷，不能整份覆盖。可以先复制一份问卷再改' : ''],
        ];
    }

    // ---------------- 形状和上限 ----------------

    /**
     * @param  array<string, mixed>  $in
     * @return array{0: list<string>, 1: list<array{row_no: int, cells: list<string>}>, 2: array<string, string>}
     */
    private function shape(array $in): array
    {
        $limit = fn (string $m) => throw new IoException('SURVEY_IMPORT_LIMIT', $m);
        $chars = 0;
        $text = function (mixed $v) use (&$chars, $limit): string {
            if ($v === null) {
                return '';
            }
            if (! is_scalar($v)) {
                $limit('文件内容格式不对，请重新选择文件');
            }
            $s = is_bool($v) ? ($v ? '是' : '否') : (string) $v;
            if (! mb_check_encoding($s, 'UTF-8')) {
                $limit('文件里有无法识别的字符');
            }
            $n = mb_strlen($s);
            $chars += $n;
            if ($n > XlsxBook::MAX_CELL || $chars > self::MAX_CHARS) {
                $limit('文件里的文字太多，请拆开导入');
            }

            return preg_replace('/^\'(?=\'*[=+\-@\t\r])/', '', str_replace(["\r\n", "\r"], "\n", $s)) ?? '';
        };
        $sheet = $in['questions'] ?? null;
        if (! is_array($sheet) || ! is_array($sheet['headers'] ?? null) || ! is_array($sheet['rows'] ?? null)) {
            $limit('没有读到「题目」表');
        }
        if (count($sheet['headers']) > self::MAX_COLS) {
            $limit('「题目」表最多 '.self::MAX_COLS.' 列');
        }
        if (count($sheet['rows']) > self::MAX_ROWS) {
            $limit('「题目」表最多 '.self::MAX_ROWS.' 行');
        }
        $headers = array_map($text, array_values($sheet['headers']));
        $rows = [];
        foreach (array_values($sheet['rows']) as $i => $r) {
            $cells = is_array($r) ? ($r['cells'] ?? null) : null;
            if (! is_array($cells) || count($cells) > self::MAX_COLS) {
                $limit('第 '.($i + 2).' 行的格式不对');
            }
            $no = is_numeric($r['row_no'] ?? null) ? (int) $r['row_no'] : $i + 2;
            $rows[] = ['row_no' => max(2, min(1_048_576, $no)), 'cells' => array_map($text, array_values($cells))];
        }
        $info = [];
        foreach (array_slice(is_array($in['info'] ?? null) ? array_values($in['info']) : [], 0, 50) as $p) {
            if (is_array($p) && count($p) >= 2) {
                $p = array_values($p);
                $k = trim($text($p[0]));
                if (in_array($k, QuestionSheet::INFO, true)) {
                    $info[$k] = trim($text($p[1]));
                }
            }
        }

        return [$headers, $rows, $info];
    }

    /** @param  list<string>  $headers */
    private function mapHeaders(array $headers): void
    {
        $norm = fn (string $s) => (string) preg_replace('/[\s*＊]+/u', '', str_replace('／', '/', $s));
        $names = [];
        foreach (QuestionSheet::COLUMNS as $k => [$name]) {
            $names[$norm($name)] = $k;
        }
        $this->row = 1;
        foreach ($headers as $i => $h) {
            $h = $norm($h);
            if ($h === '') {
                continue;
            }
            $k = $names[$h] ?? null;
            if ($k === null) {
                $this->warnings[] = ['row' => 1, 'column' => $h, 'message' => "不认识的列「{$h}」，已忽略"];
            } elseif (isset($this->cols[$k])) {
                $this->errors[] = ['row' => 1, 'column' => $h, 'column_letter' => XlsxBook::col($i), 'value' => $h, 'message' => "「{$h}」这一列出现了两次"];
            } else {
                $this->cols[$k] = $i;
            }
        }
        foreach (['type', 'title'] as $k) {
            if (! isset($this->cols[$k])) {
                $name = QuestionSheet::COLUMNS[$k][0];
                $this->errors[] = ['row' => 1, 'column' => $name, 'column_letter' => '', 'value' => '', 'message' => "缺少「{$name}」这一列，请用下载的模板填写"];
            }
        }
    }

    // ---------------- 逐行 ----------------

    /**
     * @param  list<array{row_no: int, cells: list<string>}>  $rows
     * @param  array<string, array<string, mixed>>  $oldQs
     * @param  array<string, array{type: string, options: array<string, string>, rows: array<string, string>}>  $locked
     * @param  array<int|string, mixed>  $choice
     * @return list<array<string, mixed>>
     */
    private function readRows(array $rows, ?Survey $survey, array $oldQs, array $locked, array $choice): array
    {
        $items = [];
        $nos = $sys = [];
        foreach ($rows as $r) {
            $this->row = $r['row_no'];
            $c = [];
            foreach (QuestionSheet::COLUMNS as $k => $_) {
                $raw = isset($this->cols[$k]) ? ($r['cells'][$this->cols[$k]] ?? '') : '';
                $c[$k] = trim($raw);
            }
            if (implode('', array_diff_key($c, ['sys' => 1])) === '') {
                continue;
            }
            $before = count($this->errors);
            $label = $c['type'];
            $type = QuestionSheet::typeOf($label);
            $item = ['row_no' => $this->row, 'no' => $c['no'], 'c' => $c, 'skipped' => false, 'type_label' => $label];
            if ($type === null && $label !== '') {
                $pick = $choice[(string) $this->row] ?? $choice[$this->row] ?? null;
                if ($pick === 'skip') {
                    $nos[$c['no']] = true;
                    $items[] = ['skipped' => true] + $item;

                    continue;
                }
                if ($pick === 'textarea') {
                    $type = T::TEXTAREA;
                    foreach (['options', 'rows', 'props', 'score', 'answer', 'partial', 'explanation', 'jumps'] as $k) {
                        $c[$k] = '';
                    }
                    $item['c'] = $c;
                    $this->warn('type', "「{$label}」已改成多行文本，原来的选项和设置不导入");
                } else {
                    $this->error('type', $label, "不支持题型「{$label}」，请改成多行文本、跳过这一题，或者改文件", ['textarea', 'skip']);
                }
            } elseif ($type === null) {
                $this->error('type', '', '没有填题型');
            }

            if ($c['no'] !== '') {
                if (mb_strlen($c['no']) > 20) {
                    $this->error('no', $c['no'], '题号最多 20 个字');
                } elseif (isset($nos[$c['no']])) {
                    $this->error('no', $c['no'], "题号「{$c['no']}」重复了");
                }
                $nos[$c['no']] = true;
            } elseif ($type !== null && T::isAnswerable($type)) {
                $this->error('no', '', '没有填题号');
            }

            // 系统编号：问卷编号要对得上，题目也要真的在这份问卷里；否则一律当新题
            $prev = null;
            if ($survey !== null && $oldQs !== [] && preg_match('/^S(\d{1,18})-([A-Za-z0-9_-]{1,40})$/', $c['sys'], $m) === 1 && (int) $m[1] === $survey->id && isset($oldQs[$m[2]])) {
                if (isset($sys[$m[2]])) {
                    $this->error('sys', $c['sys'], "系统编号和第 {$sys[$m[2]]} 行重复。复制出来的题，请把它的系统编号清空");
                } else {
                    $sys[$m[2]] = $this->row;
                    $prev = $oldQs[$m[2]];
                }
            }
            if ($type !== null) {
                $item['q'] = $this->question($type, $c, $prev, $prev !== null ? ($locked[$prev['id']] ?? null) : null);
                $item['matched'] = $prev !== null;
            } else {
                $item['q'] = ['id' => $this->id('q'), 'type' => T::TEXTAREA, 'title' => $c['title'], 'options' => [], 'rows' => [], 'logic' => ['show' => null, 'jumps' => []], 'required' => false, 'props' => [], 'unknown' => true];
            }
            $item['bad'] = count($this->errors) > $before;
            $items[] = $item;
        }
        // 跳过的行不进结果，但它的题号要留着，好提示「你跳过了它，可别的题还在用」
        $this->skippedNos = array_values(array_filter(array_map(fn ($i) => $i['skipped'] ? $i['no'] : '', $items), fn ($n) => $n !== ''));

        return array_values(array_filter($items, fn ($i) => ! $i['skipped']));
    }

    /**
     * @param  array<string, string>  $c
     * @param  array<string, mixed>|null  $prev  原题（按原题更新 / 整份覆盖时认出来的）
     * @param  array{type: string, options: array<string, string>, rows: array<string, string>}|null  $lock  已有答卷且发布过的题
     * @return array<string, mixed>
     */
    private function question(string $type, array $c, ?array $prev, ?array $lock): array
    {
        $has = fn (string $k) => isset($this->cols[$k]);
        if ($lock !== null && $lock['type'] !== $type) {
            $this->error('type', $c['type'], '已有答卷，不能把「'.QuestionSheet::LABELS[$lock['type']].'」改成「'.QuestionSheet::LABELS[$type].'」。请新加一题');
        }
        $same = $prev !== null && $prev['type'] === $type;
        $q = [
            'id' => $prev['id'] ?? $this->id('q'), 'type' => $type, 'title' => $c['title'],
            'description' => $same ? (string) ($prev['description'] ?? '') : '',
            'required' => $same ? (bool) $prev['required'] : false,
            'props' => $same ? $prev['props'] : QuestionSheet::defaults($type),
            'logic' => $same ? $prev['logic'] : ['show' => null, 'jumps' => []],
        ];
        if ($c['title'] === '' && $type !== T::PAGEBREAK) {
            $this->error('title', '', '没有填题目');
        }
        $this->maxLen('title', $c['title'], 500);

        if ($has('description')) {
            if ($type === T::SECTION) {
                $this->maxLen('description', $c['description'], 5000);
                $q['props']['content'] = $c['description'];
                $q['description'] = $same && ($prev['props']['content'] ?? '') !== '' ? $q['description'] : '';
            } else {
                $this->maxLen('description', $c['description'], 2000);
                $q['description'] = $c['description'];
            }
        }
        if ($has('required')) {
            $must = $this->yesNo('required', $c['required']);
            if ($must && ! T::isAnswerable($type)) {
                $this->warn('required', QuestionSheet::LABELS[$type].'不收答案，「必填」已忽略');
            }
            $q['required'] = $must && T::isAnswerable($type);
        }
        $this->listPart($q, 'options', $c, $same ? $prev : null, $lock);
        $this->listPart($q, 'rows', $c, $same ? $prev : null, $lock);
        if ($has('props')) {
            $q['props'] = $this->props($type, $c['props'], $q);
        }
        $this->exam($q, $c, $same ? $prev : null);

        return $q;
    }

    /**
     * 选项 / 行：先按文字对上原来的；数量没变、同一位置文字不同 = 改名；其余当新的
     *
     * @param  array<string, mixed>  $q
     * @param  array<string, string>  $c
     * @param  array<string, mixed>|null  $prev
     * @param  array<string, mixed>|null  $lock
     */
    private function listPart(array &$q, string $part, array $c, ?array $prev, ?array $lock): void
    {
        $type = $q['type'];
        $isOpt = $part === 'options';
        $what = $isOpt ? '选项' : '行/项目';
        if (! in_array($type, $isOpt ? T::WITH_OPTIONS : T::WITH_ROWS, true)) {
            if ($c[$part] !== '') {
                $this->error($part, $c[$part], QuestionSheet::LABELS[$type]."没有{$what}，这一格要空着");
            }

            return;
        }
        if (! isset($this->cols[$part]) && $prev !== null) {
            $q[$part] = $prev[$part] ?? [];

            return;
        }
        $lines = array_values(array_filter(array_map(QuestionSheet::line(...), explode("\n", $c[$part])), fn ($l) => $l !== ''));
        if ($lines === [] && $type === T::JUDGE) {
            $lines = ['正确', '错误'];
        } elseif ($lines === [] && $type === T::SCALE) {
            $lines = ['非常不同意', '不同意', '一般', '同意', '非常同意'];
        }
        $max = match (true) {
            $type === T::JUDGE => 2,
            $type === T::SCALE => 11,
            $type === T::BLANK => 20,
            default => (int) config('survey.max_options', 100),
        };
        if ($lines === []) {
            $this->error($part, '', "没有填{$what}");
        } elseif ($type === T::JUDGE && count($lines) !== 2) {
            $this->error($part, $c[$part], '判断题正好要 2 个选项，现在是 '.count($lines).' 个');
        } elseif (count($lines) > $max) {
            $this->error($part, '', "{$what}最多 {$max} 个，现在是 ".count($lines).' 个');
        }
        $new = [];
        foreach ($lines as $l) {
            $fill = false;
            if ($isOpt && str_ends_with($l, QuestionSheet::FILL)) {
                $l = trim(mb_substr($l, 0, -mb_strlen(QuestionSheet::FILL)));
                $fill = true;
                if (! in_array($type, QuestionSheet::FILLABLE, true)) {
                    $this->error($part, $l, QuestionSheet::LABELS[$type].'不能用「'.QuestionSheet::FILL.'」，只有单选、多选、下拉可以');
                }
            }
            if ($l === '') {
                $this->error($part, QuestionSheet::FILL, "{$what}没有文字");
            } elseif (mb_strlen($l) > 200) {
                $this->error($part, mb_substr($l, 0, 30).'…', "{$what}最多 200 字，这一个有 ".mb_strlen($l).' 字');
            }
            $new[] = ['id' => null, 'label' => $l] + ($isOpt ? ['allowInput' => $fill, 'image' => null] : []);
        }
        $labels = array_column($new, 'label');
        if (count(array_unique($labels)) < count($labels)) {
            $this->warn($part, "{$what}里有重复的文字，答案、跳题和显示条件要用字母指");
        }

        $old = $prev[$part] ?? [];
        $used = [];
        $take = function (int $i, array $o) use (&$new, &$used, $isOpt): void {
            $new[$i]['id'] = $o['id'];
            $used[$o['id']] = true;
            if ($isOpt) {
                $new[$i]['image'] = $o['image'] ?? null;
            }
        };
        // 重名时优先对同一位置的
        foreach ($new as $i => $n) {
            if (isset($old[$i]) && QuestionSheet::line($old[$i]['label']) === $n['label']) {
                $take($i, $old[$i]);
            }
        }
        foreach ($new as $i => $n) {
            foreach ($new[$i]['id'] === null ? $old : [] as $o) {
                if (! isset($used[$o['id']]) && QuestionSheet::line($o['label']) === $n['label']) {
                    $take($i, $o);
                    break;
                }
            }
        }
        if (count($old) === count($new)) {
            foreach ($new as $i => $n) {
                if ($new[$i]['id'] === null && ! isset($used[$old[$i]['id']])) {
                    $take($i, $old[$i]);
                    if ($lock !== null && isset($lock[$part][$old[$i]['id']])) {
                        $this->renames[] = ['row' => $this->row, 'title' => $q['title'], 'from' => $old[$i]['label'], 'to' => $n['label']];
                    }
                }
            }
        }
        foreach ($old as $o) {
            if (! isset($used[$o['id']]) && $lock !== null && isset($lock[$part][$o['id']])) {
                $this->error($part, $o['label'], "已有答卷，不能删除「{$o['label']}」。只能改文字或在后面加新的；改文字时数量要和原来一样");
            }
        }
        foreach ($new as &$n) {
            $n['id'] ??= $this->id($isOpt ? 'o' : 'r');
        }
        unset($n);
        $q[$part] = $new;
    }

    /** @param  array<string, mixed>  $q @return array<string, mixed> */
    private function props(string $type, string $text, array $q): array
    {
        $defs = QuestionSheet::propDefs($type);
        $out = QuestionSheet::defaults($type);
        if ($type === T::SECTION) {
            $out['content'] = $q['props']['content'] ?? '';
        }
        $seen = [];
        foreach (preg_split('/(?<!\\\\)[；;]|\n/u', $text) ?: [] as $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }
            $kv = preg_split('/\s*[=＝]\s*/u', $part, 2) ?: [];
            $name = $kv[0] ?? '';
            if (count($kv) < 2) {
                $this->error('props', $part, "「{$part}」要写成 名称=值");

                continue;
            }
            $v = str_replace(['\\；', '\\;'], ['；', ';'], trim($kv[1]));
            if (! isset($defs[$name])) {
                $this->error('props', $part, QuestionSheet::LABELS[$type]."没有「{$name}」这个设置".($defs === [] ? '' : '，可以用：'.implode('、', array_keys($defs))));

                continue;
            }
            if (isset($seen[$name])) {
                $this->error('props', $part, "「{$name}」写了两次");

                continue;
            }
            $seen[$name] = true;
            if ($v === '') {
                continue;
            }
            [$field, $kind] = $defs[$name];
            switch ($kind) {
                case 'bool':
                    $out[$field] = $this->yesNo('props', $v, $name);
                    break;
                case 'int':
                    [$lo, $hi] = [$defs[$name][2], $defs[$name][3]];
                    if (preg_match('/^\d{1,6}$/', $v) !== 1 || (int) $v < $lo || (int) $v > $hi) {
                        $this->error('props', $part, "「{$name}」要填 {$lo}～{$hi} 的整数");
                    } else {
                        $out[$field] = (int) $v;
                    }
                    break;
                case 'num':
                    if (! self::isNumber($v)) {
                        $this->error('props', $part, "「{$name}」要填数字");
                    } else {
                        $out[$field] = (float) $v;
                    }
                    break;
                case 'str':
                    $this->maxLen('props', $v, $defs[$name][2], "「{$name}」");
                    $out[$field] = $v;
                    break;
                case 'enum':
                    if (! isset($defs[$name][2][$v])) {
                        $this->error('props', $part, "「{$name}」只能填：".implode('、', array_keys($defs[$name][2])));
                    } else {
                        $out[$field] = $defs[$name][2][$v];
                    }
                    break;
                case 'fields':
                    $list = array_values(array_filter(preg_split('/[、,，\/\s]+/u', $v) ?: []));
                    $bad = array_diff($list, array_keys(QuestionSheet::CONTACT));
                    if ($bad !== [] || $list === []) {
                        $this->error('props', $part, '「字段」只能填：'.implode('、', array_keys(QuestionSheet::CONTACT)));
                    } else {
                        $out[$field] = array_values(array_intersect(array_values(QuestionSheet::CONTACT), array_map(fn ($l) => QuestionSheet::CONTACT[$l], $list)));
                    }
                    break;
            }
        }
        // 互相矛盾的设置：保存程序会悄悄改掉，这里要报出来
        $lo = $out['min'] ?? null;
        $hi = $out['max'] ?? null;
        if ($type === T::CHECKBOX) {
            $n = count($q['options'] ?? []);
            if ($hi > 0 && $lo > $hi) {
                $this->error('props', $text, '「最少」不能大于「最多」');
            } elseif ($n > 0 && max($lo, $hi) > $n) {
                $this->error('props', $text, "一共 {$n} 个选项，「最少」「最多」不能超过它");
            }
        } elseif (in_array($type, [T::TEXT, T::NUMBER], true) && $lo !== null && $hi !== null && $lo > $hi) {
            $this->error('props', $text, '「最小」不能大于「最大」');
        } elseif ($type === T::SLIDER && $lo >= $hi) {
            $this->error('props', $text, '「最小」要小于「最大」');
        }
        if (isset($out['step']) && ($out['step'] <= 0 || ($type === T::SLIDER && $hi > $lo && $out['step'] > $hi - $lo))) {
            $this->error('props', $text, '「步长」要大于 0，并且不超过最大和最小的差');
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $q
     * @param  array<string, string>  $c
     * @param  array<string, mixed>|null  $prev
     */
    private function exam(array &$q, array $c, ?array $prev): void
    {
        $type = $q['type'];
        if (! in_array($type, T::SCORABLE, true)) {
            foreach (['score' => '分值', 'answer' => '正确答案', 'explanation' => '答案解析'] as $k => $name) {
                if (trim($c[$k]) !== '') {
                    $this->error($k, $c[$k], QuestionSheet::LABELS[$type]."不能判分，「{$name}」要空着");
                }
            }
            if ($c['partial'] !== '' && $this->yesNo('partial', $c['partial'])) {
                $this->error('partial', $c['partial'], '只有多选和多项填空能「少选给分」');
            }

            return;
        }
        $e = $prev['exam'] ?? ['score' => QuestionSheet::DEFAULT_SCORE, 'answer' => null, 'partial' => false, 'explanation' => ''];
        if ($c['score'] !== '') {
            if (! self::isNumber($c['score']) || (float) $c['score'] < 0 || (float) $c['score'] > 1000 || abs(round((float) $c['score'], 1) - (float) $c['score']) > 1e-9) {
                $this->error('score', $c['score'], '分值要填 0～1000 的数，最多 1 位小数');
            } else {
                $e['score'] = (float) $c['score'];
            }
        }
        if (isset($this->cols['answer'])) {
            $e['answer'] = trim($c['answer']) === '' ? null : $this->answer($q, $c['answer']);
        } elseif ($prev !== null && isset($q['options']) && $e['answer'] !== null) {
            // 没带答案列：原答案留着；答案指着的选项这次被删了就要说一声
            $ids = array_column($q['options'], 'id');
            if (array_diff((array) $e['answer'], $ids) !== []) {
                $this->warn('options', '原来的正确答案指向了被删掉的选项，请到编辑页重新设置答案');
            }
        }
        if (isset($this->cols['partial'])) {
            $e['partial'] = $this->yesNo('partial', $c['partial']);
            if ($e['partial'] && ! in_array($type, [T::CHECKBOX, T::BLANK], true)) {
                $this->error('partial', $c['partial'], '只有多选和多项填空能「少选给分」');
            }
        }
        if (isset($this->cols['explanation'])) {
            $this->maxLen('explanation', $c['explanation'], 2000);
            $e['explanation'] = $c['explanation'];
        }
        $q['exam'] = $e;
    }

    /** @param  array<string, mixed>  $q */
    private function answer(array $q, string $text): mixed
    {
        $accept = function (string $s): ?array {
            $list = array_values(array_unique(array_filter(array_map('trim', preg_split('/[|｜]/u', $s) ?: []), fn ($x) => $x !== '')));
            if (count($list) > 20) {
                $this->error('answer', $s, '一个答案最多 20 种正确写法');
            }
            foreach ($list as $x) {
                $this->maxLen('answer', $x, 200, '每种写法');
            }

            return $list === [] ? null : $list;
        };
        switch ($q['type']) {
            case T::TEXT:
                return $accept(trim($text));
            case T::NUMBER:
                if (! self::isNumber(trim($text))) {
                    $this->error('answer', $text, '数字题的正确答案要填数字');

                    return null;
                }

                return (float) trim($text);
            case T::BLANK:
                $lines = explode("\n", $text);
                if (count($lines) > count($q['rows'])) {
                    $this->error('answer', $text, '一共 '.count($q['rows']).' 个空，正确答案写了 '.count($lines).' 行');

                    return null;
                }
                $map = [];
                foreach ($lines as $i => $l) {
                    if (trim($l) === QuestionSheet::NO_ANSWER) {
                        continue;
                    }
                    if (($a = $accept($l)) !== null) {
                        $map[$q['rows'][$i]['id']] = $a;
                    }
                }

                return $map === [] ? null : $map;
            case T::CHECKBOX:
                return $this->refs('answer', trim($text), $q);
            default:
                $ids = $this->refs('answer', trim($text), $q);
                if (count($ids) > 1) {
                    $this->error('answer', $text, QuestionSheet::LABELS[$q['type']].'只能有 1 个正确答案');
                }

                return $ids[0] ?? null;
        }
    }

    /**
     * 选项引用：字母或原文，多个用顿号 / 逗号分开 → 选项编号
     *
     * @param  array<string, mixed>  $src
     * @return list<string>
     */
    private function refs(string $col, string $text, array $src, string $where = ''): array
    {
        $opts = $src['options'] ?? [];
        $one = function (string $t) use ($opts, $col, $where): ?string {
            $hits = array_values(array_filter($opts, fn ($o) => QuestionSheet::line($o['label']) === $t));
            $i = QuestionSheet::letterIndex($t);
            if ($i !== null && isset($opts[$i])) {
                if ($hits !== [] && $hits[0]['id'] !== $opts[$i]['id']) {
                    $this->warn($col, "「{$t}」按字母理解，指的是{$where}第 ".($i + 1)." 个选项「{$opts[$i]['label']}」");
                }

                return $opts[$i]['id'];
            }
            if (count($hits) > 1) {
                $this->error($col, $t, "{$where}有几个选项都叫「{$t}」，请改用字母");

                return $hits[0]['id'];
            }

            return $hits[0]['id'] ?? null;
        };
        $text = QuestionSheet::line($text);
        // 选项原文里可能本来就有顿号、逗号，先整格对一次
        foreach ($opts as $o) {
            if (mb_strlen($text) > 2 && QuestionSheet::line($o['label']) === $text) {
                return ($id = $one($text)) === null ? [] : [$id];
            }
        }
        $ids = [];
        foreach (array_filter(array_map('trim', preg_split('/[、,，;；]/u', $text) ?: []), fn ($t) => $t !== '') as $t) {
            $id = $one($t);
            // 试卷里常见的连写：ABD
            if ($id === null && preg_match('/^[A-Za-z]{2,26}$/', $t) === 1) {
                $each = array_map(fn ($ch) => $opts[QuestionSheet::letterIndex($ch)]['id'] ?? null, str_split($t));
                if (! in_array(null, $each, true)) {
                    array_push($ids, ...$each);

                    continue;
                }
            }
            if ($id === null) {
                $this->error($col, $t, "{$where}没有选项「{$t}」");
            } else {
                $ids[] = $id;
            }
        }
        // 按选项顺序去重，写 C、A 和 A、C 结果一样
        return array_values(array_filter(array_column($opts, 'id'), fn ($id) => in_array($id, $ids, true)));
    }

    // ---------------- 显示条件、跳题 ----------------

    /**
     * @param  list<array<string, mixed>>  $items
     * @param  list<array<string, mixed>>  $oldList  按原题更新时，文件里没有的题要按原位置算先后
     * @param  array<string, string>  $oldNos  原题号 => 题目编号
     */
    private function readLogic(array &$items, array $oldList, array $oldNos): void
    {
        $merged = $oldList === [] ? array_column($items, 'q') : $this->merge($oldList, array_column($items, 'q'));
        $pos = array_flip(array_column($merged, 'id'));
        $byId = array_column($merged, null, 'id');
        $byNo = [];
        foreach ($items as $it) {
            if ($it['no'] !== '') {
                $byNo[$it['no']] ??= $it['q']['id'];
            }
        }
        $find = function (string $col, string $no) use ($byNo, $oldNos, $byId): ?array {
            if (isset($byNo[$no])) {
                return $byId[$byNo[$no]];
            }
            if (in_array($no, $this->skippedNos, true)) {
                $this->error($col, $no, "第 {$no} 题选了跳过，但这里还要用它");
            } elseif (isset($oldNos[$no])) {
                $this->warn($col, "文件里没有第 {$no} 题，按问卷里现有的第 {$no} 题处理");

                return $byId[$oldNos[$no]];
            } else {
                $this->error($col, $no, "没有第 {$no} 题");
            }

            return null;
        };
        foreach ($items as &$it) {
            $this->row = $it['row_no'];
            $q = &$it['q'];
            $c = $it['c'];
            $before = count($this->errors);
            if (! isset($q['unknown']) && isset($this->cols['show'])) {
                $q['logic']['show'] = null;
                if ($c['show'] !== '') {
                    $q['logic']['show'] = $this->show($q, $c['show'], $find, $pos);
                }
            }
            if (! isset($q['unknown']) && isset($this->cols['jumps'])) {
                $q['logic']['jumps'] = [];
                if ($c['jumps'] !== '') {
                    $q['logic']['jumps'] = $this->jumps($q, $c['jumps'], $find, $pos);
                }
            }
            $it['bad'] = $it['bad'] || count($this->errors) > $before;
            unset($q);
        }
        unset($it);
    }

    /** @param  array<string, mixed>  $q @param  array<string, int>  $pos @return array{qid: string, values: list<string>}|null */
    private function show(array $q, string $text, \Closure $find, array $pos): ?array
    {
        if ($q['type'] === T::PAGEBREAK) {
            $this->error('show', $text, '分页符不能设显示条件');

            return null;
        }
        if (str_contains($text, "\n") || preg_match('/^(?:第\s*)?(.+?)\s*题?\s*[=＝]\s*(.+)$/u', $text, $m) !== 1) {
            $this->error('show', $text, '显示条件只能写一条，格式是：第 1 题=A、C');

            return null;
        }
        $src = $find('show', trim($m[1]));
        if ($src === null || isset($src['unknown'])) {
            return null;
        }
        if (! in_array($src['type'], T::LOGIC_SOURCE, true)) {
            $this->error('show', $text, "第 {$m[1]} 题是".QuestionSheet::LABELS[$src['type']].'，只能用单选、多选、下拉、判断、量表');

            return null;
        }
        if ($pos[$src['id']] >= $pos[$q['id']]) {
            $this->error('show', $text, "要看第 {$m[1]} 题的答案，但它不在这一题前面");

            return null;
        }
        $ids = $this->refs('show', $m[2], $src, "第 {$m[1]} 题");

        return $ids === [] ? null : ['qid' => $src['id'], 'values' => $ids];
    }

    /** @param  array<string, mixed>  $q @param  array<string, int>  $pos @return list<array{optionId: string, to: string}> */
    private function jumps(array $q, string $text, \Closure $find, array $pos): array
    {
        if (! in_array($q['type'], T::JUMP_SOURCE, true)) {
            $this->error('jumps', $text, QuestionSheet::LABELS[$q['type']].'不能设跳题，只有单选、下拉、判断、量表可以');

            return [];
        }
        $out = [];
        foreach (array_filter(array_map('trim', preg_split('/\n|[；;]/u', $text) ?: [])) as $line) {
            if (preg_match('/^(.+?)\s*(?:→|->|=>|－>|=|＝)\s*(?:第\s*)?(.+?)\s*题?$/u', $line, $m) !== 1) {
                $this->error('jumps', $line, '跳题要写成：B→第 6 题，或 C→结束');

                continue;
            }
            $ids = $this->refs('jumps', $m[1], $q);
            if (in_array($m[2], ['结束', '结尾', '末尾'], true)) {
                $to = '__end';
            } else {
                $dst = $find('jumps', $m[2]);
                if ($dst === null) {
                    continue;
                }
                if ($dst['type'] === T::PAGEBREAK) {
                    $this->error('jumps', $line, '不能跳到分页符，请跳到它后面的题');

                    continue;
                }
                if ($pos[$dst['id']] <= $pos[$q['id']]) {
                    $this->error('jumps', $line, "要跳到第 {$m[2]} 题，但只能往后跳");

                    continue;
                }
                $to = $dst['id'];
            }
            foreach ($ids as $id) {
                if (isset($out[$id])) {
                    $this->error('jumps', $line, '同一个选项写了两条跳题');
                }
                $out[$id] = ['optionId' => $id, 'to' => $to];
            }
        }

        return array_values($out);
    }

    // ---------------- 合并、信息、收尾 ----------------

    /** 按原题更新：认出来的原地换，其余加到末尾；文件里没有的题不动 @return list<array<string, mixed>> */
    private function merge(array $old, array $built): array
    {
        $new = array_column($built, null, 'id');
        $out = [];
        foreach ($old as $q) {
            $out[] = $new[$q['id']] ?? $q;
            unset($new[$q['id']]);
        }

        return [...$out, ...array_values($new)];
    }

    /** @param  array<string, mixed>  $schema @param  array<string, string>  $info @return array<string, mixed> */
    private function applyInfo(array $schema, array $info, string $mode, string $file): array
    {
        $this->row = 0;
        $err = fn (string $k, string $m) => $this->errors[] = ['row' => 0, 'column' => '问卷信息·'.$k, 'column_letter' => 'B', 'value' => mb_substr($info[$k], 0, 60), 'message' => "「{$k}」{$m}"];
        $title = $info['问卷标题'] ?? '';
        if ($title === '' && $mode === 'new') {
            $title = mb_substr(trim((string) preg_replace('/\.xlsx$/i', '', basename(str_replace('\\', '/', $file)))), 0, 200) ?: '未命名问卷';
        }
        foreach (['问卷标题' => 200, '开头说明' => 2000, '结束语' => 500] as $k => $max) {
            if (mb_strlen($info[$k] ?? '') > $max) {
                $err($k, "最多 {$max} 字");
            }
        }
        $schema['title'] = $title !== '' ? $title : $schema['title'];
        if (isset($info['开头说明'])) {
            $schema['description'] = $info['开头说明'];
        }
        if (($info['结束语'] ?? '') !== '') {
            $schema['ending']['message'] = $info['结束语'];
        }
        if (($info['考试模式'] ?? '') !== '') {
            $v = self::boolText($info['考试模式']);
            $v === null ? $err('考试模式', '要填 是 或 否') : $schema['exam']['enabled'] = $v;
        }
        if (($info['限时分钟'] ?? '') !== '') {
            preg_match('/^\d{1,4}$/', $info['限时分钟']) !== 1 || (int) $info['限时分钟'] > 600
                ? $err('限时分钟', '要填 0～600 的整数') : $schema['exam']['timeLimit'] = (int) $info['限时分钟'];
        }
        if (($info['及格分'] ?? '') !== '') {
            ! self::isNumber($info['及格分']) || (float) $info['及格分'] < 0 || (float) $info['及格分'] > 10000 || abs(round((float) $info['及格分'], 1) - (float) $info['及格分']) > 1e-9
                ? $err('及格分', '要填 0～10000 的数，最多 1 位小数') : $schema['exam']['passScore'] = (float) $info['及格分'];
        }
        if (($info['交卷后显示'] ?? '') !== '') {
            ! isset(QuestionSheet::REVEAL[$info['交卷后显示']])
                ? $err('交卷后显示', '只能填：'.implode('、', array_keys(QuestionSheet::REVEAL))) : $schema['exam']['reveal'] = QuestionSheet::REVEAL[$info['交卷后显示']];
        }

        return $schema;
    }

    /** 不拦的提醒 @param  array<string, mixed>  $schema @param  list<array<string, mixed>>  $items */
    private function advise(array $schema, array $items): void
    {
        if ($items === []) {
            return;
        }
        if ($schema['exam']['enabled'] ?? false) {
            foreach ($items as $it) {
                if (isset($it['q']['exam']) && ($it['q']['exam']['score'] ?? 0) > 0 && $it['q']['exam']['answer'] === null) {
                    $this->row = $it['row_no'];
                    $this->warn('answer', '有分值但没有正确答案，这一题不会计分');
                }
            }
        }
        if (array_filter($schema['questions'], fn ($q) => $q['required'] ?? false) === []) {
            $this->warnings[] = ['row' => 0, 'column' => '必填', 'message' => '整份问卷没有一道必填题'];
        }
    }

    /**
     * 兜底：保存程序会把它不认的内容悄悄丢掉或截断。前面都检查过，这里再对一遍，少了就不导
     *
     * @param  array<string, mixed>  $want
     * @param  array<string, mixed>  $got
     */
    private function assertNothingLost(array $want, array $got): void
    {
        foreach ($want['questions'] as $i => $q) {
            $g = $got['questions'][$i] ?? null;
            $same = $g !== null && $g['id'] === $q['id'] && $g['type'] === $q['type'] && $g['title'] === trim((string) $q['title'])
                && count($g['options'] ?? []) === count($q['options'] ?? []) && count($g['rows'] ?? []) === count($q['rows'] ?? [])
                && ($g['logic']['show'] === null) === ($q['logic']['show'] === null)
                && count($g['logic']['show']['values'] ?? []) === count($q['logic']['show']['values'] ?? [])
                && count($g['logic']['jumps']) === count($q['logic']['jumps']);
            if (! $same) {
                $n = QuestionSheet::numbers($want['questions'])[$q['id']] ?? '';
                $this->errors[] = ['row' => 0, 'column' => '题目', 'column_letter' => '', 'value' => mb_substr((string) $q['title'], 0, 60),
                    'message' => "第 {$n} 题保存后会丢内容（多半是它的显示条件或跳题指向了改掉的题），请检查后再导入"];
            }
        }
    }

    /**
     * 已有答卷时动不得的部分：发布过的每一版里的题型、选项、行
     *
     * @return array<string, array{type: string, options: array<string, string>, rows: array<string, string>}>
     */
    private function locked(Survey $survey): array
    {
        $out = [];
        $schemas = SurveyVersion::query()->where('survey_id', $survey->id)->orderBy('version')->get()->pluck('schema')->all();
        if ($survey->published_schema !== null) {
            $schemas[] = $survey->published_schema;
        }
        foreach ($schemas as $s) {
            foreach ($s['questions'] ?? [] as $q) {
                $x = $out[$q['id']] ?? ['type' => $q['type'], 'options' => [], 'rows' => []];
                $x['type'] = $q['type'];
                foreach (['options', 'rows'] as $k) {
                    foreach ($q[$k] ?? [] as $o) {
                        $x[$k][$o['id']] = $o['label'];
                    }
                }
                $out[$q['id']] = $x;
            }
        }

        return $out;
    }

    /** @param  list<array<string, mixed>>  $items @return array<string, mixed> */
    private function preview(array $items, ?Survey $survey, bool $hasResponses): array
    {
        $noOf = [];
        foreach ($items as $it) {
            $noOf[$it['q']['id']] = $it['no'];
        }
        $warnRows = array_flip(array_column($this->warnings, 'row'));
        $list = array_map(fn ($it) => [
            'row_no' => $it['row_no'], 'number' => $it['no'],
            'type' => isset($it['q']['unknown']) ? null : $it['q']['type'],
            'type_label' => isset($it['q']['unknown']) ? $it['type_label'] : QuestionSheet::LABELS[$it['q']['type']],
            'title' => mb_substr($it['q']['title'], 0, 500),
            'required' => $it['q']['required'],
            'options' => array_map(fn ($o) => $o['label'].(($o['allowInput'] ?? false) ? QuestionSheet::FILL : ''), array_slice($it['q']['options'] ?? [], 0, 100)),
            'rows' => array_column(array_slice($it['q']['rows'] ?? [], 0, 100), 'label'),
            'show_text' => mb_substr($it['c']['show'], 0, 200),
            'jumps_text' => array_slice(array_values(array_filter(array_map('trim', explode("\n", $it['c']['jumps'])))), 0, 100),
            'matched' => $it['matched'] ?? false,
            'status' => $it['bad'] ? 'error' : (isset($warnRows[$it['row_no']]) ? 'warning' : 'ok'),
        ], $items);
        $bad = count(array_filter($items, fn ($i) => $i['bad']));

        return [
            'ok' => $this->errors === [],
            'counts' => ['total' => count($items), 'valid' => count($items) - $bad, 'error' => count($this->errors), 'warning' => count($this->warnings)],
            'questions' => $list, 'errors' => $this->errors, 'warnings' => $this->warnings, 'renames' => $this->renames,
            'allowed_modes' => self::modes($survey, $hasResponses),
        ];
    }

    // ---------------- 小工具 ----------------

    /** @param  list<string>|null  $actions */
    private function error(string $col, string $value, string $message, ?array $actions = null, ?int $row = null): void
    {
        $name = QuestionSheet::COLUMNS[$col][0] ?? '';
        $this->errors[] = [
            'row' => $row ?? $this->row, 'column' => $name, 'column_letter' => isset($this->cols[$col]) ? XlsxBook::col($this->cols[$col]) : '',
            'value' => mb_substr($value, 0, 100), 'message' => $message,
        ] + ($actions === null ? [] : ['actions' => $actions]);
    }

    private function warn(string $col, string $message): void
    {
        $this->warnings[] = ['row' => $this->row, 'column' => QuestionSheet::COLUMNS[$col][0] ?? '', 'message' => $message];
    }

    private function maxLen(string $col, string $v, int $max, string $what = ''): void
    {
        if (($n = mb_strlen($v)) > $max) {
            $what = $what !== '' ? $what : '「'.QuestionSheet::COLUMNS[$col][0].'」';
            $this->error($col, mb_substr($v, 0, 30).'…', "{$what}最多 {$max} 字，现在有 {$n} 字");
        }
    }

    private function yesNo(string $col, string $v, string $name = ''): bool
    {
        $b = $v === '' ? false : self::boolText($v);
        if ($b === null) {
            $this->error($col, $v, '「'.($name !== '' ? $name : QuestionSheet::COLUMNS[$col][0]).'」要填 是 或 否');
        }

        return (bool) $b;
    }

    private static function boolText(string $v): ?bool
    {
        return match (mb_strtolower(trim($v))) {
            '是', '必填', 'y', 'yes', 'true', '1', '√', '✓' => true,
            '否', '选填', '非必填', 'n', 'no', 'false', '0', '×' => false,
            default => null,
        };
    }

    private static function isNumber(string $v): bool
    {
        return preg_match('/^-?\d{1,12}(\.\d{1,6})?$/', $v) === 1;
    }

    private function id(string $prefix): string
    {
        return $prefix.'_'.Str::lower(Str::random(8));
    }
}
