<?php

namespace App\Survey;

use App\Models\SurveyFile;
use Illuminate\Validation\ValidationException;

/**
 * 提交校验：按发布版 schema 重放显示 / 跳题逻辑，只保留可见题的答案；必填、格式、范围逐题检查。
 * 错误按题目 id 返回（errors.{qid}），H5 据此定位到题。
 * $lenient（考试超时自动交卷）：不校验必答，不合法的答案直接丢弃而不是报错。
 */
final class AnswerValidator
{
    /**
     * @param  array<string, mixed>  $schema
     * @param  array<string, mixed>  $rawAnswers
     * @param  array<string, mixed>  $rawOthers
     * @return array{answers: array<string, mixed>, others: array<string, array<string, string>>, file_ids: list<string>}
     */
    public function validate(array $schema, array $rawAnswers, array $rawOthers, int $surveyId, bool $lenient = false): array
    {
        $questions = $schema['questions'] ?? [];
        $byId = [];
        foreach ($questions as $q) {
            $byId[$q['id']] = $q;
        }

        // 先把答案粗清洗成按题型能识别的形状，再算可见性（逻辑依赖答案）
        $pre = [];
        foreach ($rawAnswers as $qid => $v) {
            if (isset($byId[(string) $qid])) {
                $pre[(string) $qid] = $v;
            }
        }
        $visible = Visibility::visibleIds($questions, $pre);
        $visibleSet = array_fill_keys($visible, true);

        $errors = [];
        $answers = [];
        $others = [];
        $fileIds = [];

        foreach ($questions as $q) {
            $qid = $q['id'];
            $type = $q['type'];
            if (! QuestionType::isAnswerable($type) || ! isset($visibleSet[$qid])) {
                continue;
            }
            $raw = $pre[$qid] ?? null;
            $has = $this->hasValue($type, $raw);
            if (! $has) {
                if ($q['required'] && ! $lenient) {
                    $errors[$qid] = '此题为必答题';
                }

                continue;
            }
            try {
                $value = $this->normalizeAnswer($lenient ? ['required' => false] + $q : $q, $raw, $surveyId, $fileIds);
            } catch (\InvalidArgumentException $e) {
                if (! $lenient) {
                    $errors[$qid] = $e->getMessage();
                }

                continue;
            }
            $answers[$qid] = $value;

            // 「其他」填写内容：只保留选中的、允许填写的选项
            $otherIn = is_array($rawOthers[$qid] ?? null) ? $rawOthers[$qid] : [];
            if ($otherIn !== [] && isset($q['options'])) {
                $selected = is_array($value) ? $value : [$value];
                foreach ($q['options'] as $o) {
                    if (! ($o['allowInput'] ?? false) || ! in_array($o['id'], $selected, true)) {
                        continue;
                    }
                    $txt = $otherIn[$o['id']] ?? '';
                    if (is_scalar($txt) && trim((string) $txt) !== '') {
                        $others[$qid][$o['id']] = mb_substr(trim((string) $txt), 0, 500);
                    }
                }
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages(array_map(fn ($m) => [$m], $errors));
        }

        return ['answers' => $answers, 'others' => $others, 'file_ids' => $fileIds];
    }

    private function hasValue(string $type, mixed $raw): bool
    {
        if ($raw === null) {
            return false;
        }
        if (is_string($raw)) {
            return trim($raw) !== '';
        }
        if (is_array($raw)) {
            if ($type === QuestionType::CONTACT) {
                foreach ($raw as $v) {
                    if (is_scalar($v) && trim((string) $v) !== '') {
                        return true;
                    }
                }

                return false;
            }
            if (in_array($type, [QuestionType::MATRIX_RADIO, QuestionType::MATRIX_CHECKBOX, QuestionType::BLANK], true)) {
                foreach ($raw as $v) {
                    if ((is_string($v) && trim($v) !== '') || (is_array($v) && $v !== [])) {
                        return true;
                    }
                }

                return false;
            }

            return $raw !== [];
        }

        return is_int($raw) || is_float($raw) || is_bool($raw);
    }

    /**
     * @param  array<string, mixed>  $q
     * @param  list<string>  $fileIds
     */
    private function normalizeAnswer(array $q, mixed $raw, int $surveyId, array &$fileIds): mixed
    {
        $type = $q['type'];
        $props = $q['props'] ?? [];
        $optionIds = array_map(fn ($o) => $o['id'], $q['options'] ?? []);
        $rowIds = array_map(fn ($r) => $r['id'], $q['rows'] ?? []);

        switch ($type) {
            case QuestionType::RADIO:
            case QuestionType::SELECT:
            case QuestionType::JUDGE:
            case QuestionType::SCALE:
                $v = is_scalar($raw) ? (string) $raw : '';
                if (! in_array($v, $optionIds, true)) {
                    throw new \InvalidArgumentException('选项无效');
                }

                return $v;

            case QuestionType::CHECKBOX:
                $vals = array_values(array_unique(array_filter(array_map(fn ($x) => is_scalar($x) ? (string) $x : '', (array) $raw), fn ($x) => in_array($x, $optionIds, true))));
                if ($vals === []) {
                    throw new \InvalidArgumentException('选项无效');
                }
                $min = (int) ($props['min'] ?? 0);
                $max = (int) ($props['max'] ?? 0);
                if ($min > 0 && count($vals) < $min) {
                    throw new \InvalidArgumentException("至少选择 {$min} 项");
                }
                if ($max > 0 && count($vals) > $max) {
                    throw new \InvalidArgumentException("最多选择 {$max} 项");
                }

                return $vals;

            case QuestionType::TEXT:
                $s = is_scalar($raw) ? trim((string) $raw) : '';
                $maxLen = (int) ($props['maxLength'] ?? 0);
                if ($maxLen > 0 && mb_strlen($s) > $maxLen) {
                    throw new \InvalidArgumentException("最多 {$maxLen} 个字");
                }
                if (mb_strlen($s) > 1000) {
                    throw new \InvalidArgumentException('内容过长');
                }
                $this->checkFormat((string) ($props['format'] ?? 'text'), $s, $props);

                return $s;

            case QuestionType::TEXTAREA:
                $s = is_scalar($raw) ? trim((string) $raw) : '';
                $maxLen = (int) ($props['maxLength'] ?? 0);
                if ($maxLen > 0 && mb_strlen($s) > $maxLen) {
                    throw new \InvalidArgumentException("最多 {$maxLen} 个字");
                }
                if (mb_strlen($s) > 5000) {
                    throw new \InvalidArgumentException('内容过长');
                }

                return $s;

            case QuestionType::DATE:
                $s = is_scalar($raw) ? trim((string) $raw) : '';
                $withTime = (bool) ($props['withTime'] ?? false);
                $ok = $withTime
                    ? preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}(:\d{2})?$/', $s)
                    : preg_match('/^\d{4}-\d{2}-\d{2}$/', $s);
                if (! $ok || strtotime($s) === false) {
                    throw new \InvalidArgumentException('日期格式不正确');
                }

                return str_replace('T', ' ', $s);

            case QuestionType::RATING:
                $n = is_numeric($raw) ? (int) $raw : -1;
                $max = (int) ($props['max'] ?? 5);
                if ($n < 1 || $n > $max) {
                    throw new \InvalidArgumentException('评分无效');
                }

                return $n;

            case QuestionType::NPS:
                $n = is_numeric($raw) ? (int) $raw : -1;
                if ($n < 0 || $n > 10) {
                    throw new \InvalidArgumentException('分值无效');
                }

                return $n;

            case QuestionType::SLIDER:
                if (! is_numeric($raw)) {
                    throw new \InvalidArgumentException('数值无效');
                }
                $n = (float) $raw;
                $min = (float) ($props['min'] ?? 0);
                $max = (float) ($props['max'] ?? 100);
                if ($n < $min || $n > $max) {
                    throw new \InvalidArgumentException("数值须在 {$min} ~ {$max} 之间");
                }

                return $n == (int) $n ? (int) $n : round($n, 2);

            case QuestionType::MATRIX_RADIO:
                $out = [];
                foreach ((array) $raw as $rid => $cid) {
                    if (in_array((string) $rid, $rowIds, true) && is_scalar($cid) && in_array((string) $cid, $optionIds, true)) {
                        $out[(string) $rid] = (string) $cid;
                    }
                }
                if ($out === []) {
                    throw new \InvalidArgumentException('请至少完成一行');
                }
                if ($q['required'] && count($out) < count($rowIds)) {
                    throw new \InvalidArgumentException('每一行都需要选择');
                }

                return $out;

            case QuestionType::MATRIX_CHECKBOX:
                $out = [];
                foreach ((array) $raw as $rid => $cids) {
                    if (! in_array((string) $rid, $rowIds, true)) {
                        continue;
                    }
                    $vals = array_values(array_unique(array_filter(array_map(fn ($x) => is_scalar($x) ? (string) $x : '', (array) $cids), fn ($x) => in_array($x, $optionIds, true))));
                    if ($vals !== []) {
                        $out[(string) $rid] = $vals;
                    }
                }
                if ($out === []) {
                    throw new \InvalidArgumentException('请至少完成一行');
                }
                if ($q['required'] && count($out) < count($rowIds)) {
                    throw new \InvalidArgumentException('每一行都需要选择');
                }

                return $out;

            case QuestionType::SORT:
                $vals = array_values(array_unique(array_filter(array_map(fn ($x) => is_scalar($x) ? (string) $x : '', (array) $raw), fn ($x) => in_array($x, $rowIds, true))));
                if (count($vals) !== count($rowIds)) {
                    throw new \InvalidArgumentException('请对全部项目排序');
                }

                return $vals;

            case QuestionType::NUMBER:
                $s = is_scalar($raw) ? trim((string) $raw) : '';
                if ($s === '' || ! is_numeric($s)) {
                    throw new \InvalidArgumentException('请输入数字');
                }
                $n = (float) $s;
                if (isset($props['min']) && $props['min'] !== null && $n < (float) $props['min']) {
                    throw new \InvalidArgumentException('不能小于 '.$this->num((float) $props['min']));
                }
                if (isset($props['max']) && $props['max'] !== null && $n > (float) $props['max']) {
                    throw new \InvalidArgumentException('不能大于 '.$this->num((float) $props['max']));
                }
                $n = round($n, (int) ($props['decimals'] ?? 0));

                return $n == (int) $n ? (int) $n : $n;

            case QuestionType::BLANK:
                $out = [];
                foreach ($rowIds as $rid) {
                    $v = is_array($raw) && isset($raw[$rid]) && is_scalar($raw[$rid]) ? trim((string) $raw[$rid]) : '';
                    if ($v === '') {
                        if ($q['required']) {
                            throw new \InvalidArgumentException('请填写全部空格');
                        }

                        continue;
                    }
                    if (mb_strlen($v) > 200) {
                        throw new \InvalidArgumentException('每空最多 200 个字');
                    }
                    $out[$rid] = $v;
                }
                if ($out === []) {
                    throw new \InvalidArgumentException('请填写');
                }

                return $out;

            case QuestionType::FILE:
            case QuestionType::SIGNATURE:
                $ids = array_values(array_unique(array_filter(array_map(fn ($x) => is_array($x) ? (string) ($x['file_id'] ?? '') : (is_scalar($x) ? (string) $x : ''), (array) $raw), fn ($x) => $x !== '')));
                if ($ids === []) {
                    throw new \InvalidArgumentException($type === QuestionType::SIGNATURE ? '请签名' : '请上传文件');
                }
                $maxCount = $type === QuestionType::SIGNATURE ? 1 : (int) ($props['maxCount'] ?? 1);
                if (count($ids) > $maxCount) {
                    throw new \InvalidArgumentException("最多上传 {$maxCount} 个文件");
                }
                $files = SurveyFile::query()->where('survey_id', $surveyId)->where('question_id', $q['id'])
                    ->whereNull('response_id')->whereIn('file_id', $ids)->get();
                if ($files->count() !== count($ids)) {
                    throw new \InvalidArgumentException('文件已失效，请重新上传');
                }
                foreach ($ids as $fid) {
                    $fileIds[] = $fid;
                }

                return $files->map(fn (SurveyFile $f) => ['file_id' => $f->file_id, 'name' => $f->name, 'size' => $f->size, 'mime' => $f->mime])->values()->all();

            case QuestionType::CONTACT:
                $fields = (array) ($props['fields'] ?? ['name', 'phone']);
                $out = [];
                foreach ($fields as $f) {
                    $v = isset($raw[$f]) && is_scalar($raw[$f]) ? trim((string) $raw[$f]) : '';
                    if ($v === '') {
                        if ($q['required']) {
                            throw new \InvalidArgumentException('请填写完整');
                        }

                        continue;
                    }
                    if ($f === 'phone' && ! preg_match('/^1\d{10}$/', $v)) {
                        throw new \InvalidArgumentException('手机号格式不正确');
                    }
                    if ($f === 'email' && ! filter_var($v, FILTER_VALIDATE_EMAIL)) {
                        throw new \InvalidArgumentException('邮箱格式不正确');
                    }
                    $out[$f] = mb_substr($v, 0, 100);
                }
                if ($out === []) {
                    throw new \InvalidArgumentException('请填写联系方式');
                }

                return $out;
        }

        throw new \InvalidArgumentException('题型无效');
    }

    private function num(float $n): string
    {
        return $n == (int) $n ? (string) (int) $n : (string) $n;
    }

    /** @param  array<string, mixed>  $props */
    private function checkFormat(string $format, string $s, array $props): void
    {
        switch ($format) {
            case 'number':
                if (! is_numeric($s)) {
                    throw new \InvalidArgumentException('请输入数字');
                }
                $n = (float) $s;
                if (isset($props['min']) && $props['min'] !== null && $n < (float) $props['min']) {
                    throw new \InvalidArgumentException('不能小于 '.$props['min']);
                }
                if (isset($props['max']) && $props['max'] !== null && $n > (float) $props['max']) {
                    throw new \InvalidArgumentException('不能大于 '.$props['max']);
                }
                break;
            case 'phone':
                if (! preg_match('/^1\d{10}$/', $s)) {
                    throw new \InvalidArgumentException('手机号格式不正确');
                }
                break;
            case 'email':
                if (! filter_var($s, FILTER_VALIDATE_EMAIL)) {
                    throw new \InvalidArgumentException('邮箱格式不正确');
                }
                break;
            case 'idcard':
                if (! preg_match('/^\d{17}[\dXx]$/', $s)) {
                    throw new \InvalidArgumentException('身份证号格式不正确');
                }
                break;
        }
    }
}
