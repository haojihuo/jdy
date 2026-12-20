<?php

namespace App\Domain\Requirements;

use App\Domain\Attachments\AiSessionAttachment;
use App\Domain\Attachments\AttachmentScope;
use App\Domain\Attachments\AttachmentService;
use App\Domain\Attachments\LocalExtractor;
use App\Domain\Context\AiContextSetting;
use App\Domain\Context\ExternalAiGate;
use App\Domain\Context\UntrustedData;
use App\Models\AiGenSession;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * 会话附件里的表格数据：解析（本地、一次、落库）、按引用取值、给模型看的数据目录。
 *
 * 模型只拿到「有哪些表、哪些列、每列多少种取值、几个样例」，选项本身永远由这里按 options_from 取出来 ——
 * 让模型抄几十个选项，抄漏、抄错、编造都不会有任何报错。
 *
 * 查附件一律带 company_id + session_id，引用里写别的会话的附件编号取不到任何东西。
 */
class AttachmentTables
{
    /** 超过这么多个选项就不做下拉，改成关联一张基础资料表（契约） */
    public const MAX_OPTIONS = 200;

    private const VERSION = 1;

    /** 存库的选项文字上限与设计器一致 */
    private const OPTION_CHARS = 60;

    public function __construct(private readonly LocalExtractor $local) {}

    /**
     * 本会话所有附件的表格。
     *
     * @return list<array{attachment_id: int, filename: string, paste: bool, sheets: list<array<string, mixed>>, forms: list<array<string, mixed>>, summary: string}>
     */
    public function forSession(AiGenSession $session): array
    {
        try {
            // 只给此刻可读的（附件按消息生效，见 AttachmentScope）
            $rows = AttachmentScope::apply(AiSessionAttachment::query()
                ->where('company_id', $session->company_id)->where('session_id', $session->id), $session)
                ->orderBy('id')->get();
        } catch (Throwable $e) {
            Log::warning('ai.requirements.attachments_failed', ['session_id' => $session->id, 'error' => mb_substr($e->getMessage(), 0, 200)]);

            return [];
        }

        $out = [];

        foreach ($rows as $a) {
            // 企业后来关了附件、或收回了外发授权：已经上传的也不再用（列名和样例会进提示词）
            if (! self::isPaste($a) && $this->blocked($a)) {
                continue;
            }

            $digest = $a->status === AiSessionAttachment::STATUS_DONE ? (array) ($a->digest_json ?? []) : [];
            $sheets = $this->sheetsOf($a, $digest);
            $forms = array_values(array_filter((array) ($digest['forms'] ?? []), 'is_array'));

            if ($sheets === [] && $forms === []) {
                continue;
            }

            $out[] = [
                'attachment_id' => (int) $a->id,
                'filename' => (string) $a->filename,
                'paste' => self::isPaste($a),
                'sheets' => $sheets,
                'forms' => $forms,
                'summary' => (string) ($digest['summary'] ?? ''),
            ];
        }

        return $out;
    }

    /** 用户自己粘贴进来的长文字（契约 2.2 origin=paste）：是他说的话，不是第三方材料 */
    public static function isPaste(AiSessionAttachment $a): bool
    {
        $attrs = $a->getAttributes();

        return ($attrs['origin'] ?? null) === 'paste' || ($attrs['kind'] ?? null) === 'paste';
    }

    /** 粘贴文字的原文（抽硬要求用） */
    public function pastedText(AiSessionAttachment $a): string
    {
        $text = (string) ($a->extract_text ?? '');

        return $text !== '' ? $text : TableExtractor::toUtf8($this->bytes($a));
    }

    // ---------- 按引用取值 ----------

    /**
     * 解析模型给的引用 {attachment_id, sheet, column}。编号写错、表名写漏都尽量容忍，列名必须对得上。
     *
     * @param  list<array<string, mixed>>  $tables
     * @param  array<string, mixed>  $ref
     * @return array<string, mixed>|null {attachment_id, filename, sheet, column, values, count, row_count, type_guess}
     */
    public static function resolve(array $tables, array $ref): ?array
    {
        $id = (int) ($ref['attachment_id'] ?? $ref['attachmentId'] ?? 0);
        $file = trim((string) ($ref['filename'] ?? $ref['file'] ?? ''));
        $sheet = trim((string) ($ref['sheet'] ?? ''));
        $column = trim((string) ($ref['column'] ?? ''));

        if ($column === '') {
            return null;
        }

        $pool = array_values(array_filter($tables, static fn (array $t): bool => $id > 0 && $t['attachment_id'] === $id));

        if ($pool === [] && $file !== '') {
            $pool = array_values(array_filter($tables, static fn (array $t): bool => Names::score(self::base($t['filename']), self::base($file)) >= 2));
        }
        if ($pool === []) {
            // 给了编号却不是本会话的附件：不猜
            if ($id > 0) {
                return null;
            }
            $pool = $tables;
        }

        return self::pick($pool, $column, $sheet, 2) ?? self::pick($pool, $column, $sheet, 1);
    }

    /**
     * 按用户的说法找列：他点了文件 / 列名就按名字找，没点就拿字段名去对。
     *
     * @param  list<array<string, mixed>>  $tables
     * @param  array{file?: ?string, sheet?: ?string, column?: ?string, weak?: bool}  $hint
     * @return array<string, mixed>|null
     */
    public static function locate(array $tables, array $hint, string $fieldName): ?array
    {
        $file = trim((string) ($hint['file'] ?? ''));
        $sheet = trim((string) ($hint['sheet'] ?? ''));
        $column = trim((string) ($hint['column'] ?? ''));
        $pool = $tables;

        if ($file !== '') {
            $named = array_values(array_filter($tables, static fn (array $t): bool => Names::score(self::base($t['filename']), self::base($file)) >= 1));
            $pool = $named !== [] ? $named : $tables;
        }

        // 点名了列就只认这个列名；对不上宁可说取不到，也不拿别的列顶替
        if ($column !== '') {
            $hit = self::pick($pool, $column, $sheet, 2) ?? self::pick($pool, $column, $sheet, 1);

            if ($hit !== null || ! ($hint['weak'] ?? false)) {
                return $hit;
            }
        }

        $hit = self::pick($pool, $fieldName, $sheet, 2) ?? self::pick($pool, $fieldName, $sheet, 1);

        if ($hit !== null) {
            return $hit;
        }

        // 「部门.xlsx」里只有一列，或者这张表就叫「部门」：名称列就是要的那一列
        $sheets = [];

        foreach ($pool as $t) {
            foreach ($t['sheets'] as $s) {
                $sheets[] = [$t, $s];
            }
        }

        $named = array_values(array_filter($sheets, static fn (array $x): bool => Names::score($x[1]['name'], $fieldName) >= 1
            || Names::score(self::base($x[0]['filename']), $fieldName) >= 1
            || str_contains(Names::fold(self::base($x[0]['filename'])), Names::core($fieldName))));
        $candidates = $named !== [] ? $named : (count($sheets) === 1 ? $sheets : []);

        foreach ($candidates as [$t, $s]) {
            $usable = array_values(array_filter($s['columns'], static fn (array $c): bool => $c['distinct_count'] > 0));

            if (count($usable) === 1) {
                return self::found($t, $s, $usable[0]);
            }
            if ($named === []) {
                continue;
            }
            foreach ($usable as $c) {
                if (preg_match('/(名称|名字|名)$/u', $c['name']) === 1) {
                    return self::found($t, $s, $c);
                }
            }
        }

        return null;
    }

    /** @param  list<array<string, mixed>>  $tables */
    private static function pick(array $tables, string $column, string $sheet, int $minScore): ?array
    {
        $best = null;
        $bestScore = 0;

        foreach ($tables as $t) {
            foreach ($t['sheets'] as $s) {
                $sheetScore = $sheet === '' ? 0 : Names::score($s['name'], $sheet);

                foreach ($s['columns'] as $c) {
                    $score = Names::score($c['name'], $column);

                    if ($score < $minScore || $c['distinct_count'] < 1) {
                        continue;
                    }
                    $total = $score * 10 + $sheetScore;

                    if ($total > $bestScore) {
                        $bestScore = $total;
                        $best = self::found($t, $s, $c);
                    }
                }
            }
        }

        return $best;
    }

    private static function found(array $t, array $s, array $c): array
    {
        return [
            'attachment_id' => $t['attachment_id'],
            'filename' => $t['filename'],
            'sheet' => $s['name'],
            'column' => $c['name'],
            'values' => self::options($c['distinct']),
            'count' => (int) $c['distinct_count'],
            'row_count' => (int) ($s['row_count'] ?? 0),
            'type_guess' => $c['type_guess'],
            // 选项太多要建基础资料表时，按这张表的列来建
            'columns' => array_map(static fn (array $x): array => [
                'name' => $x['name'],
                'type_guess' => $x['type_guess'],
                'values' => $x['type_guess'] === TypeGuess::ENUM ? self::options($x['distinct']) : [],
            ], array_slice($s['columns'], 0, 20)),
        ];
    }

    /**
     * 取值 → 选项：去空、去重、保序（截到设计器的长度上限以后再去一次重）。
     *
     * @param  array<int, mixed>  $values
     * @return list<string>
     */
    public static function options(array $values): array
    {
        $out = [];

        foreach ($values as $value) {
            $value = mb_substr(TableExtractor::cleanValue((string) $value), 0, self::OPTION_CHARS);

            if ($value !== '') {
                $out['#'.$value] = $value;
            }
        }

        return array_values($out);
    }

    /** 「附件『部门.xlsx』的『部门名称』」 */
    public static function cite(array $source): string
    {
        return '附件『'.$source['filename'].'』的『'.$source['column'].'』';
    }

    /** 取不到时告诉用户附件里到底有什么 */
    public static function describeColumns(array $tables): string
    {
        $parts = [];

        foreach (array_slice($tables, 0, 3) as $t) {
            $names = [];

            foreach ($t['sheets'] as $s) {
                foreach ($s['columns'] as $c) {
                    $names[$c['name']] = true;
                }
            }
            if ($names !== []) {
                $parts[] = '『'.$t['filename'].'』里有：'.implode('、', array_slice(array_map('strval', array_keys($names)), 0, 12)).(count($names) > 12 ? '等 '.count($names).' 列' : '');
            }
        }

        return implode('；', $parts);
    }

    // ---------- 给模型看的目录 ----------

    /**
     * 数据目录：附件编号、表、列、种数、样例、建议控件。不含完整取值。外来内容，包在不可信数据声明里。
     *
     * @param  list<array<string, mixed>>  $tables
     */
    public static function promptText(array $tables, int $maxChars = 6000): string
    {
        $lines = [];

        foreach ($tables as $t) {
            $lines[] = '附件 attachment_id='.$t['attachment_id'].'「'.$t['filename'].'」';

            foreach ($t['sheets'] as $s) {
                $lines[] = '  表 sheet="'.$s['name'].'"（'.$s['row_count'].' 行数据）的列：';

                foreach (array_slice($s['columns'], 0, 60) as $c) {
                    $line = '    - column="'.$c['name'].'"：'.$c['distinct_count'].' 种不同取值，建议控件：'.TypeGuess::label($c['type_guess']);

                    if (! TypeGuess::isPersonal($c['type_guess']) && $c['samples'] !== []) {
                        $line .= '，例如 '.implode(' / ', array_map(static fn ($v): string => mb_substr((string) $v, 0, 20), $c['samples']));
                    }
                    $lines[] = $line;
                }
            }

            foreach (array_slice($t['forms'], 0, 10) as $f) {
                $fields = [];

                foreach (array_slice(array_values(array_filter((array) ($f['fields'] ?? []), 'is_array')), 0, 60) as $x) {
                    $note = trim((string) ($x['note'] ?? ''));
                    $fields[] = trim((string) ($x['name'] ?? '')).'（'.trim((string) ($x['type'] ?? '')).($note !== '' ? '，'.mb_substr($note, 0, 60) : '').'）';
                }
                if ($fields !== []) {
                    $lines[] = '  识别出的单据「'.($f['name'] ?? '').'」的栏目：'.implode('、', $fields);
                }
            }
        }

        if ($lines === []) {
            return '';
        }

        $text = implode("\n", $lines);
        $text = mb_strlen($text) > $maxChars ? mb_substr($text, 0, $maxChars).'…（后面的列略）' : $text;

        return UntrustedData::NOTICE."\n".UntrustedData::wrap('attachment_tables', $text);
    }

    // ---------- 解析与落库 ----------

    /** @return list<array<string, mixed>> */
    private function sheetsOf(AiSessionAttachment $a, array $digest): array
    {
        if (TableExtractor::supports((string) $a->ext)) {
            $sheets = $this->parsed($a);

            if ($sheets !== []) {
                return $sheets;
            }
        } elseif ($a->kind !== AiSessionAttachment::KIND_IMAGE && (string) $a->extract_text !== '') {
            // PDF / PPT：解析服务回来的文字里常常带着 Markdown 表
            $sheets = $this->named($this->local->textTables((string) $a->extract_text)['sheets'], (string) $a->filename);

            if ($sheets !== []) {
                return $sheets;
            }
        }

        return self::fromDigest($digest);
    }

    /** @return list<array<string, mixed>> */
    private function parsed(AiSessionAttachment $a): array
    {
        $stored = $a->getAttributes()['extract_json'] ?? null;
        $stored = is_string($stored) ? json_decode($stored, true) : $stored;

        if (is_array($stored) && is_array($stored['sheets'] ?? null) && ($stored['v'] ?? self::VERSION) === self::VERSION) {
            return $stored['sheets'];
        }

        $bytes = $this->bytes($a);

        if ($bytes === '') {
            return [];
        }

        $data = $this->local->tables($bytes, (string) $a->ext);
        $data['sheets'] = $this->named($data['sheets'], (string) $a->filename);

        try {
            // 不碰 updated_at：附件重试逻辑靠它判断「是不是还在识别」
            AiSessionAttachment::query()->whereKey($a->id)->toBase()->update([
                'extract_json' => json_encode(['v' => self::VERSION] + $data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
            ]);
        } catch (Throwable $e) {
            Log::warning('ai.requirements.extract_store_failed', ['attachment_id' => $a->id, 'error' => mb_substr($e->getMessage(), 0, 200)]);
        }

        return $data['sheets'];
    }

    /** csv 和名单没有表名：用文件名 */
    private function named(array $sheets, string $filename): array
    {
        return array_values(array_map(static function (array $s) use ($filename): array {
            if (trim((string) $s['name']) === '') {
                $s['name'] = self::base($filename);
            }

            return $s;
        }, $sheets));
    }

    /**
     * 图片 / 扫描件没有「完整数据」，沿用识别结果：识别出来的列取值和字段选项也能当选项来源。
     *
     * @return list<array<string, mixed>>
     */
    private static function fromDigest(array $digest): array
    {
        $sheets = [];
        $column = static function (string $name, mixed $values): ?array {
            $values = self::options(is_array($values) ? array_filter($values, 'is_scalar') : []);
            $name = TableExtractor::cleanValue($name);

            return $name === '' ? null : [
                'name' => $name,
                'distinct' => $values,
                'distinct_count' => count($values),
                'filled' => count($values),
                'samples' => array_slice($values, 0, 5),
                'type_guess' => TypeGuess::guess($name, $values, count($values), count($values), $values !== []),
            ];
        };

        foreach ((array) ($digest['tables'] ?? []) as $t) {
            if (! is_array($t)) {
                continue;
            }

            $values = is_array($t['values'] ?? null) ? $t['values'] : [];
            $columns = [];

            foreach ((array) ($t['columns'] ?? []) as $name) {
                if (is_string($name)) {
                    $columns[] = $column($name, $values[$name] ?? []);
                }
            }
            $columns = array_values(array_filter($columns));

            if ($columns !== []) {
                $sheets[] = ['name' => (string) ($t['name'] ?? '表格'), 'columns' => $columns, 'row_count' => 0];
            }
        }

        foreach ((array) ($digest['forms'] ?? []) as $f) {
            $columns = [];

            foreach (is_array($f) ? (array) ($f['fields'] ?? []) : [] as $x) {
                if (is_array($x) && is_array($x['options'] ?? null) && $x['options'] !== []) {
                    $columns[] = $column((string) ($x['name'] ?? ''), $x['options']);
                }
            }
            $columns = array_values(array_filter($columns));

            if ($columns !== []) {
                $sheets[] = ['name' => (string) ($f['name'] ?? '单据'), 'columns' => $columns, 'row_count' => 0];
            }
        }

        return $sheets;
    }

    private function bytes(AiSessionAttachment $a): string
    {
        try {
            return (string) Storage::disk((string) (AttachmentService::cfg()['disk'] ?? 'local'))->get((string) $a->storage_path);
        } catch (Throwable) {
            return '';
        }
    }

    private function blocked(AiSessionAttachment $a): bool
    {
        try {
            return ! AiContextSetting::forCompany((int) $a->company_id)['attachments_enabled']
                || ExternalAiGate::attachmentBlock((int) $a->company_id, (string) $a->kind) !== null;
        } catch (Throwable) {
            return true;
        }
    }

    public static function base(string $filename): string
    {
        return (string) preg_replace('/\.(xlsx?|csv|tsv|docx?|txt|md|pdf|pptx?|png|jpe?g|webp)$/i', '', trim($filename));
    }
}
