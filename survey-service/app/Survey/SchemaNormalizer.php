<?php

namespace App\Survey;

use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * 把编辑器送来的问卷结构清洗成服务端认可的形状：
 *   - 字段裁剪 / 默认值 / 长度上限；题目 id 缺失则补、重复则报错
 *   - 选项 / 行 id 规整；逻辑引用的题 / 选项不存在则丢弃（编辑器删题后遗留的悬空引用）
 *   - 跳题只允许往后跳
 * settings（行为设置）单独一套清洗。
 */
final class SchemaNormalizer
{
    public const VERSION = 1;

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function normalizeSchema(array $input): array
    {
        $maxQuestions = (int) config('survey.max_questions', 200);
        $questionsIn = is_array($input['questions'] ?? null) ? array_values($input['questions']) : [];
        if (count($questionsIn) > $maxQuestions) {
            $this->fail('questions', "题目最多 {$maxQuestions} 道");
        }

        $theme = is_array($input['theme'] ?? null) ? $input['theme'] : [];
        $ending = is_array($input['ending'] ?? null) ? $input['ending'] : [];
        $exam = is_array($input['exam'] ?? null) ? $input['exam'] : [];

        $questions = [];
        $seen = [];
        foreach ($questionsIn as $i => $q) {
            if (! is_array($q)) {
                continue;
            }
            $n = $this->normalizeQuestion($q, $i);
            if (isset($seen[$n['id']])) {
                $this->fail("questions.$i.id", '题目 id 重复：'.$n['id']);
            }
            $seen[$n['id']] = true;
            $questions[] = $n;
        }
        $questions = $this->normalizeLogic($questions);

        return [
            'version' => self::VERSION,
            'title' => $this->str($input['title'] ?? '', 200, '未命名问卷'),
            'description' => $this->str($input['description'] ?? '', 2000),
            'cover' => $this->url($input['cover'] ?? null, 1000),
            'theme' => [
                'color' => $this->color($theme['color'] ?? null, '#4f6bff'),
                'layout' => in_array($theme['layout'] ?? null, ['card', 'flat'], true) ? $theme['layout'] : 'card',
                'showNumber' => (bool) ($theme['showNumber'] ?? true),
                'showProgress' => (bool) ($theme['showProgress'] ?? true),
                'onePerPage' => (bool) ($theme['onePerPage'] ?? false),
            ],
            'questions' => $questions,
            'ending' => [
                'message' => $this->str($ending['message'] ?? '', 500, '感谢您的参与！'),
                'redirectUrl' => $this->url($ending['redirectUrl'] ?? null, 1000),
                'redirectSeconds' => max(0, min(60, (int) ($ending['redirectSeconds'] ?? 3))),
            ],
            'exam' => [
                'enabled' => (bool) ($exam['enabled'] ?? false),
                'timeLimit' => max(0, min(600, (int) ($exam['timeLimit'] ?? 0))),   // 分钟，0 不限时
                'passScore' => $this->score($exam['passScore'] ?? 60, 10000),
                'reveal' => in_array($exam['reveal'] ?? null, ['none', 'score', 'answers'], true) ? $exam['reveal'] : 'score',
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function normalizeSettings(array $input): array
    {
        $limit = $input['limit_per'] ?? 'none';
        if (! in_array($limit, ['none', 'device', 'ip', 'user'], true)) {
            $limit = 'none';
        }
        $access = ($input['access'] ?? 'public') === 'login' ? 'login' : 'public';
        if ($access === 'login' && $limit === 'none' && (bool) ($input['one_per_user'] ?? false)) {
            $limit = 'user';
        }

        return [
            'access' => $access,
            'start_at' => $this->datetime($input['start_at'] ?? null),
            'end_at' => $this->datetime($input['end_at'] ?? null),
            'max_responses' => max(0, min(10_000_000, (int) ($input['max_responses'] ?? 0))),
            'limit_per' => $limit,
            'collect_meta' => (bool) ($input['collect_meta'] ?? true),
            'allow_preview_draft' => (bool) ($input['allow_preview_draft'] ?? false),
        ];
    }

    /** @return array<string, mixed> */
    public function defaultSettings(): array
    {
        return $this->normalizeSettings([]);
    }

    /** @return array<string, mixed> */
    public function blankSchema(string $title = '未命名问卷'): array
    {
        return $this->normalizeSchema(['title' => $title, 'questions' => []]);
    }

    // ------------------------------------------------------------------

    /**
     * @param  array<string, mixed>  $q
     * @return array<string, mixed>
     */
    private function normalizeQuestion(array $q, int $index): array
    {
        $type = (string) ($q['type'] ?? '');
        if (! in_array($type, QuestionType::ALL, true)) {
            $this->fail("questions.$index.type", '不支持的题型：'.$type);
        }
        $id = $this->id($q['id'] ?? null, 'q');
        $props = is_array($q['props'] ?? null) ? $q['props'] : [];

        $out = [
            'id' => $id,
            'type' => $type,
            'title' => $this->str($q['title'] ?? '', 500, $type === QuestionType::PAGEBREAK ? '' : '未命名题目'),
            'description' => $this->str($q['description'] ?? '', 2000),
            'required' => QuestionType::isAnswerable($type) ? (bool) ($q['required'] ?? false) : false,
            'props' => $this->normalizeProps($type, $props),
        ];

        if (in_array($type, QuestionType::WITH_OPTIONS, true)) {
            $out['options'] = $this->normalizeItems($q['options'] ?? [], 'o', true, $index, '选项');
            if ($out['options'] === []) {
                $labels = match ($type) {
                    QuestionType::JUDGE => ['正确', '错误'],
                    QuestionType::SCALE => ['非常不同意', '不同意', '一般', '同意', '非常同意'],
                    default => ['选项1', '选项2'],
                };
                $out['options'] = array_map(fn ($l) => ['id' => $this->id(null, 'o'), 'label' => $l, 'allowInput' => false, 'image' => null], $labels);
            }
            if (in_array($type, [QuestionType::JUDGE, QuestionType::SCALE], true)) {
                // 判断 / 量表是固定版式：不支持「其他」填写和图片，判断题只留两项
                foreach ($out['options'] as &$o) {
                    $o['allowInput'] = false;
                    $o['image'] = null;
                }
                unset($o);
                $out['options'] = array_slice($out['options'], 0, $type === QuestionType::JUDGE ? 2 : 11);
            }
        }
        if (in_array($type, QuestionType::WITH_ROWS, true)) {
            $out['rows'] = $this->normalizeItems($q['rows'] ?? [], 'r', false, $index, '行');
            if ($out['rows'] === []) {
                $label = $type === QuestionType::BLANK ? '填空' : '项目';
                $out['rows'] = [
                    ['id' => $this->id(null, 'r'), 'label' => $label.'1'],
                    ['id' => $this->id(null, 'r'), 'label' => $label.'2'],
                ];
            }
            if ($type === QuestionType::BLANK) {
                $out['rows'] = array_slice($out['rows'], 0, 20);
            }
        }
        if (in_array($type, QuestionType::SCORABLE, true)) {
            $out['exam'] = $this->normalizeExam($out, is_array($q['exam'] ?? null) ? $q['exam'] : []);
        }

        $logic = is_array($q['logic'] ?? null) ? $q['logic'] : [];
        $out['logic'] = [
            'show' => null,
            'jumps' => [],
        ];
        if (is_array($logic['show'] ?? null) && isset($logic['show']['qid'])) {
            $values = array_values(array_filter(array_map(fn ($v) => is_scalar($v) ? (string) $v : '', (array) ($logic['show']['values'] ?? [])), fn ($v) => $v !== ''));
            $out['logic']['show'] = ['qid' => (string) $logic['show']['qid'], 'values' => $values];
        }
        foreach ((array) ($logic['jumps'] ?? []) as $j) {
            if (is_array($j) && isset($j['optionId'], $j['to']) && is_scalar($j['optionId']) && is_scalar($j['to'])) {
                $out['logic']['jumps'][] = ['optionId' => (string) $j['optionId'], 'to' => (string) $j['to']];
            }
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $p
     * @return array<string, mixed>
     */
    private function normalizeProps(string $type, array $p): array
    {
        return match ($type) {
            QuestionType::RADIO, QuestionType::SELECT => [
                'randomize' => (bool) ($p['randomize'] ?? false),
            ],
            QuestionType::CHECKBOX => [
                'randomize' => (bool) ($p['randomize'] ?? false),
                'min' => max(0, min(100, (int) ($p['min'] ?? 0))),
                'max' => max(0, min(100, (int) ($p['max'] ?? 0))),
            ],
            QuestionType::TEXT => [
                'format' => in_array($p['format'] ?? null, QuestionType::TEXT_FORMATS, true) ? $p['format'] : 'text',
                'placeholder' => $this->str($p['placeholder'] ?? '', 100),
                'maxLength' => max(0, min(1000, (int) ($p['maxLength'] ?? 0))),
                'min' => isset($p['min']) && is_numeric($p['min']) ? (float) $p['min'] : null,
                'max' => isset($p['max']) && is_numeric($p['max']) ? (float) $p['max'] : null,
            ],
            QuestionType::TEXTAREA => [
                'placeholder' => $this->str($p['placeholder'] ?? '', 100),
                'maxLength' => max(0, min(5000, (int) ($p['maxLength'] ?? 0))),
            ],
            QuestionType::DATE => [
                'withTime' => (bool) ($p['withTime'] ?? false),
            ],
            QuestionType::RATING => [
                'max' => in_array((int) ($p['max'] ?? 5), [3, 4, 5, 7, 10], true) ? (int) ($p['max'] ?? 5) : 5,
                'icon' => in_array($p['icon'] ?? null, ['star', 'heart', 'like', 'number'], true) ? $p['icon'] : 'star',
                'lowLabel' => $this->str($p['lowLabel'] ?? '', 30),
                'highLabel' => $this->str($p['highLabel'] ?? '', 30),
            ],
            QuestionType::NPS => [
                'lowLabel' => $this->str($p['lowLabel'] ?? '', 30, '不可能推荐'),
                'highLabel' => $this->str($p['highLabel'] ?? '', 30, '非常愿意推荐'),
            ],
            QuestionType::SLIDER => (function () use ($p): array {
                $min = (float) ($p['min'] ?? 0);
                $max = (float) ($p['max'] ?? 100);
                if ($max <= $min) {
                    $max = $min + 100;
                }
                $step = (float) ($p['step'] ?? 1);
                if ($step <= 0 || $step > ($max - $min)) {
                    $step = 1;
                }

                return ['min' => $min, 'max' => $max, 'step' => $step, 'unit' => $this->str($p['unit'] ?? '', 10)];
            })(),
            QuestionType::FILE => [
                'maxCount' => max(1, min((int) config('survey.max_files_per_question', 5), (int) ($p['maxCount'] ?? 1))),
                'maxSizeMb' => max(1, min((int) config('survey.max_file_mb', 10), (int) ($p['maxSizeMb'] ?? 10))),
                'accept' => in_array($p['accept'] ?? null, ['image', 'any'], true) ? $p['accept'] : 'any',
            ],
            QuestionType::CONTACT => (function () use ($p): array {
                $fields = array_values(array_intersect(QuestionType::CONTACT_FIELDS, array_map('strval', (array) ($p['fields'] ?? ['name', 'phone']))));
                if ($fields === []) {
                    $fields = ['name', 'phone'];
                }

                return ['fields' => $fields];
            })(),
            QuestionType::SECTION => [
                'content' => $this->str($p['content'] ?? '', 5000),
            ],
            QuestionType::SCALE => [
                'lowLabel' => $this->str($p['lowLabel'] ?? '', 30),
                'highLabel' => $this->str($p['highLabel'] ?? '', 30),
            ],
            QuestionType::NUMBER => (function () use ($p): array {
                $min = isset($p['min']) && is_numeric($p['min']) ? (float) $p['min'] : null;
                $max = isset($p['max']) && is_numeric($p['max']) ? (float) $p['max'] : null;
                if ($min !== null && $max !== null && $max < $min) {
                    [$min, $max] = [$max, $min];
                }
                $step = isset($p['step']) && is_numeric($p['step']) && (float) $p['step'] > 0 ? (float) $p['step'] : 1;

                return [
                    'min' => $min,
                    'max' => $max,
                    'step' => $step,
                    'decimals' => max(0, min(4, (int) ($p['decimals'] ?? 0))),
                    'unit' => $this->str($p['unit'] ?? '', 10),
                    'placeholder' => $this->str($p['placeholder'] ?? '', 100),
                ];
            })(),
            QuestionType::BLANK => [
                'placeholder' => $this->str($p['placeholder'] ?? '', 100),
            ],
            QuestionType::SIGNATURE => [
                'hint' => $this->str($p['hint'] ?? '', 100),
            ],
            default => [],
        };
    }

    /**
     * 题目的标准答案 / 分值 / 解析（考试模式）。答案引用的选项 / 填空项不存在则丢弃。
     *
     * @param  array<string, mixed>  $q  已清洗的题目（含 options / rows）
     * @param  array<string, mixed>  $e
     * @return array<string, mixed>
     */
    private function normalizeExam(array $q, array $e): array
    {
        $optionIds = array_map(fn ($o) => $o['id'], $q['options'] ?? []);
        $raw = $e['answer'] ?? null;
        $answer = null;
        switch ($q['type']) {
            case QuestionType::RADIO:
            case QuestionType::SELECT:
            case QuestionType::JUDGE:
                $answer = is_scalar($raw) && in_array((string) $raw, $optionIds, true) ? (string) $raw : null;
                break;
            case QuestionType::CHECKBOX:
                $vals = array_values(array_unique(array_filter(array_map(fn ($x) => is_scalar($x) ? (string) $x : '', (array) $raw), fn ($x) => in_array($x, $optionIds, true))));
                $answer = $vals === [] ? null : $vals;
                break;
            case QuestionType::TEXT:
                $answer = $this->acceptList($raw);
                break;
            case QuestionType::NUMBER:
                $answer = is_numeric($raw) ? (float) $raw : null;
                break;
            case QuestionType::BLANK:
                $map = [];
                foreach ($q['rows'] ?? [] as $r) {
                    $list = $this->acceptList(is_array($raw) ? ($raw[$r['id']] ?? null) : null);
                    if ($list !== null) {
                        $map[$r['id']] = $list;
                    }
                }
                $answer = $map === [] ? null : $map;
                break;
        }

        return [
            'score' => $this->score($e['score'] ?? 0, 1000),
            'answer' => $answer,
            'partial' => (bool) ($e['partial'] ?? false),
            'explanation' => $this->str($e['explanation'] ?? '', 2000),
        ];
    }

    /**
     * 文本类标准答案：数组或「a|b」字符串 → 去重的可接受答案列表。
     *
     * @return list<string>|null
     */
    private function acceptList(mixed $raw): ?array
    {
        $items = is_array($raw) ? $raw : (is_scalar($raw) ? explode('|', (string) $raw) : []);
        $out = [];
        foreach ($items as $it) {
            if (! is_scalar($it)) {
                continue;
            }
            $s = mb_substr(trim((string) $it), 0, 200);
            if ($s !== '' && ! in_array($s, $out, true)) {
                $out[] = $s;
            }
            if (count($out) >= 20) {
                break;
            }
        }

        return $out === [] ? null : $out;
    }

    private function score(mixed $v, float $max): float
    {
        $n = is_numeric($v) ? (float) $v : 0.0;

        return round(max(0, min($max, $n)), 1);
    }

    /**
     * @param  mixed  $items
     * @return list<array<string, mixed>>
     */
    private function normalizeItems(mixed $items, string $prefix, bool $withExtra, int $qIndex, string $what): array
    {
        $max = (int) config('survey.max_options', 100);
        $out = [];
        $seen = [];
        foreach (is_array($items) ? array_values($items) : [] as $it) {
            if (is_string($it)) {
                $it = ['label' => $it];
            }
            if (! is_array($it)) {
                continue;
            }
            $id = $this->id($it['id'] ?? null, $prefix);
            if (isset($seen[$id])) {
                $this->fail("questions.$qIndex", "{$what} id 重复：$id");
            }
            $seen[$id] = true;
            $row = ['id' => $id, 'label' => $this->str($it['label'] ?? '', 200, $what.(count($out) + 1))];
            if ($withExtra) {
                $row['allowInput'] = (bool) ($it['allowInput'] ?? false);
                $row['image'] = $this->url($it['image'] ?? null, 1000);
            }
            $out[] = $row;
            if (count($out) >= $max) {
                break;
            }
        }

        return $out;
    }

    /**
     * 逻辑引用清洗：显示逻辑的来源题必须是前面的选项题且选项存在；跳题目标必须在后面（或 __end）。
     *
     * @param  list<array<string, mixed>>  $questions
     * @return list<array<string, mixed>>
     */
    private function normalizeLogic(array $questions): array
    {
        $index = [];
        foreach ($questions as $i => $q) {
            $index[$q['id']] = $i;
        }
        $optionIds = function (array $q): array {
            return array_map(fn ($o) => $o['id'], $q['options'] ?? []);
        };

        foreach ($questions as $i => &$q) {
            if (in_array($q['type'], QuestionType::DISPLAY_ONLY, true) && $q['type'] !== QuestionType::SECTION) {
                $q['logic'] = ['show' => null, 'jumps' => []];

                continue;
            }
            $show = $q['logic']['show'];
            if ($show !== null) {
                $srcIdx = $index[$show['qid']] ?? null;
                $src = $srcIdx !== null ? $questions[$srcIdx] : null;
                if ($src === null || $srcIdx >= $i || ! in_array($src['type'], QuestionType::LOGIC_SOURCE, true)) {
                    $q['logic']['show'] = null;
                } else {
                    $valid = array_values(array_intersect($show['values'], $optionIds($src)));
                    $q['logic']['show'] = $valid === [] ? null : ['qid' => $show['qid'], 'values' => $valid];
                }
            }
            $jumps = [];
            if (in_array($q['type'], QuestionType::JUMP_SOURCE, true)) {
                $own = $optionIds($q);
                $usedOpt = [];
                foreach ($q['logic']['jumps'] as $j) {
                    if (! in_array($j['optionId'], $own, true) || isset($usedOpt[$j['optionId']])) {
                        continue;
                    }
                    if ($j['to'] !== '__end') {
                        $toIdx = $index[$j['to']] ?? null;
                        if ($toIdx === null || $toIdx <= $i || in_array($questions[$toIdx]['type'], [QuestionType::PAGEBREAK], true)) {
                            continue;
                        }
                    }
                    $usedOpt[$j['optionId']] = true;
                    $jumps[] = $j;
                }
            }
            $q['logic']['jumps'] = $jumps;
        }
        unset($q);

        return $questions;
    }

    // ------------------------------------------------------------------

    private function str(mixed $v, int $max, string $default = ''): string
    {
        if (! is_scalar($v)) {
            return $default;
        }
        $s = trim((string) $v);
        if ($s === '') {
            return $default;
        }

        return mb_substr($s, 0, $max);
    }

    private function url(mixed $v, int $max): ?string
    {
        if (! is_string($v)) {
            return null;
        }
        $v = trim($v);
        if ($v === '' || mb_strlen($v) > $max) {
            return null;
        }
        // 审计 Z-160：站内地址只认「单个 / 开头」。//host 和 /\host 浏览器会当成协议相对地址跳到站外
        if (! preg_match('#^(https?://|/(?![/\\\\]))#i', $v)) {
            return null;
        }

        return $v;
    }

    private function color(mixed $v, string $default): string
    {
        return is_string($v) && preg_match('/^#[0-9a-fA-F]{6}$/', $v) ? strtolower($v) : $default;
    }

    private function datetime(mixed $v): ?string
    {
        if (! is_string($v) || trim($v) === '') {
            return null;
        }
        $ts = strtotime($v);

        return $ts === false ? null : date('Y-m-d H:i:s', $ts);
    }

    private function id(mixed $v, string $prefix): string
    {
        if (is_string($v) && preg_match('/^[A-Za-z0-9_-]{1,40}$/', $v)) {
            return $v;
        }

        return $prefix.'_'.Str::lower(Str::random(8));
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => [$message]]);
    }
}
