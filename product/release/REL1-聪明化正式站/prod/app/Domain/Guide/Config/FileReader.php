<?php

namespace App\Domain\Guide\Config;

use App\Domain\Context\UntrustedData;
use App\Domain\Guide\Models\GuideAttachment;

/**
 * 这一轮里模型看附件的唯一入口：分批给，给过哪些行都记着。
 * 「还有多少行没读」由这里算，不听模型的；没给模型看过的行，一律算没读。
 */
final class FileReader
{
    public const BATCH_ROWS = 200;

    public const BATCH_CHARS = 20000;

    /** 一开始就放进提示词的量；剩下的让模型用 read_attachment 接着读 */
    private const FIRST_CHARS = 40000;

    private ?string $first = null;

    private int $left;

    /** @var array<int, true> 这一轮给模型看过内容的附件 */
    private array $touched = [];

    /** @var array<int, true> 模型主动接着读的附件 */
    private array $asked = [];

    /**
     * @param  array<int, array{id: int, name: string, uncertain: bool, current: bool, partial: bool, skipped: int, hidden: int, sheets: list<array{name: string, total: int, rows: list<string>}>, seen: array<int, list<array{0: int, 1: int}>>}>  $files  键 = 附件 id
     * @param  list<string>  $missing  随这条消息发出、但没读出来的附件名
     */
    public function __construct(private array $files, public readonly array $missing, int $chars)
    {
        $this->left = max(self::FIRST_CHARS, $chars);
    }

    public function isEmpty(): bool
    {
        return $this->files === [];
    }

    /** @return list<array{name: string, uncertain: bool, sheets: list<array{name: string, rows: list<string>}>}> 核对「这个值从哪来」用 */
    public function contents(): array
    {
        return array_values($this->files);
    }

    /** 放进提示词的写法：整段当资料包起来 */
    public function prompt(): string
    {
        if ($this->first !== null) {
            return $this->first;
        }
        $out = $this->files === [] ? '' : "\n\n".UntrustedData::NOTICE;
        $budget = self::FIRST_CHARS;
        foreach ($this->files as $id => $f) {
            $body = '附件编号：'.$id.'，文件名：'.$f['name'].($f['uncertain'] ? '（看图识别，可能认错）' : '');
            foreach ($f['sheets'] as $i => $s) {
                $body .= "\n".$this->title($s, $i).'共 '.$s['total'].' 行';
                for ($from = 1; $from <= count($s['rows']) && $budget > 0; $from = $to + 1) {
                    [$text, $to] = $this->take($id, $i, $from, $budget);
                    $budget -= mb_strlen($text);
                    $body .= "\n（第 {$from} 到 {$to} 行）\n".$text;
                }
            }
            $out .= "\n".UntrustedData::wrap('attachment', $body);
        }
        $gaps = $this->gaps(null);
        if ($gaps !== []) {
            $out .= "\n\n【还没读完的附件】\n".implode("\n", array_map(static fn (array $g): string => '- '.self::say($g), $gaps))."\n没读到的行不要猜，也不要说已经全部读完。";
        }
        if ($this->missing !== []) {
            $out .= "\n\n【没读到的附件】".implode('、', $this->missing).'。你没有看到它们的内容，必须明确告诉用户还没读到，不要猜里面写了什么。';
        }

        return $this->first = $out;
    }

    /** 工具 read_attachment：从某一行接着读一批 */
    public function read(int $id, int $sheet, int $from): string
    {
        $i = max(1, $sheet) - 1;
        $s = $this->files[$id]['sheets'][$i] ?? null;
        if ($s === null) {
            return '没有这个附件或这张表。';
        }
        $this->asked[$id] = true;
        $from = max(1, $from);
        if ($from > count($s['rows'])) {
            return $s['total'] > count($s['rows']) ? '这张表太长，系统只读出了前 '.count($s['rows']).' 行，后面的读不到；请让用户把表拆小再传。' : '已经到最后了。';
        }
        if ($this->left <= 0) {
            return '这一轮读得太多了，不能再读。请按已经读到的内容回答，并说明还有哪些行没读。';
        }
        [$text, $to] = $this->take($id, $i, $from, min(self::BATCH_CHARS, $this->left));

        return UntrustedData::NOTICE."\n".UntrustedData::wrap('attachment', $this->files[$id]['name'].' '.$this->title($s, $i)."第 {$from} 到 {$to} 行，共 {$s['total']} 行\n".$text);
    }

    /**
     * 还有哪些行没给模型看过。$sources = 卡片用到的附件名；这条消息带的和模型主动接着读的总是算在内；null = 全部。
     *
     * @param  list<string>|null  $sources
     * @return list<array{file: string, sheet: string, total_rows: int, read_rows: int, unread_rows: int, exact: bool, skipped_sheets: int, hidden_sheets: int}>
     */
    public function gaps(?array $sources = []): array
    {
        $out = [];
        foreach ($this->files as $id => $f) {
            if ($sources !== null && ! $f['current'] && ! isset($this->asked[$id]) && ! in_array($f['name'], $sources, true)) {
                continue;
            }
            $told = false; // 整个文件的问题只在第一条上说一次
            foreach ($f['sheets'] as $i => $s) {
                $read = GuideAttachment::covered($f['seen'][$i] ?? []);
                $whole = ! $told && ($f['partial'] || $f['skipped'] > 0 || $f['hidden'] > 0);
                if ($read < $s['total'] || $whole) {
                    $out[] = ['file' => $f['name'], 'sheet' => $s['name'], 'total_rows' => $s['total'], 'read_rows' => $read, 'unread_rows' => $s['total'] - $read,
                        'exact' => ! $f['partial'], 'skipped_sheets' => $told ? 0 : $f['skipped'], 'hidden_sheets' => $told ? 0 : $f['hidden']];
                    $told = true;
                }
            }
        }

        return $out;
    }

    /** 程序写在回答最后的提醒；都读完了就是空串 */
    public function note(): string
    {
        $lines = $this->missing === [] ? [] : ['这些附件我还没读到内容：'.implode('、', $this->missing).'。等它们识别完，再发一次。'];
        foreach ($this->gaps() as $g) {
            $lines[] = self::say($g);
        }

        return $lines === [] ? '' : "\n\n**附件没有读完**\n".implode("\n", array_map(static fn (string $l): string => '- '.$l, $lines));
    }

    /** @param array<string, mixed> $g gaps() 的一条 */
    public static function say(array $g): string
    {
        $say = '附件「'.$g['file'].'」'.($g['sheet'] === '' ? '' : '的「'.$g['sheet'].'」').'共 '.$g['total_rows'].' 行，读了 '.$g['read_rows'].' 行'.($g['unread_rows'] > 0 ? '，还有 '.$g['unread_rows'].' 行没读' : '');
        $say .= $g['exact'] ? '' : '；文件没能完整识别，实际行数可能更多';
        $say .= $g['skipped_sheets'] > 0 ? '；另有 '.$g['skipped_sheets'].' 张表没读' : '';

        return $say.($g['hidden_sheets'] > 0 ? '；有 '.$g['hidden_sheets'].' 张隐藏的表没读' : '');
    }

    /** 这一轮确实给模型看过的行记到附件上，下一轮接着算 */
    public function save(): void
    {
        foreach (array_keys($this->touched) as $id) {
            GuideAttachment::query()->whereKey($id)->toBase()->update(['read_ranges' => json_encode((object) $this->files[$id]['seen'])]);
        }
    }

    /** @return array{0: string, 1: int} 文字、读到第几行。至少给一行，不会原地打转 */
    private function take(int $id, int $i, int $from, int $chars): array
    {
        $rows = $this->files[$id]['sheets'][$i]['rows'];
        $out = [];
        $used = 0;
        for ($n = $from; $n <= count($rows) && count($out) < self::BATCH_ROWS; $n++) {
            $used += mb_strlen($rows[$n - 1]) + 1;
            if ($out !== [] && $used > $chars) {
                break;
            }
            $out[] = $rows[$n - 1];
        }
        $to = $from + count($out) - 1;
        $text = implode("\n", $out);
        $this->left -= mb_strlen($text);
        $this->touched[$id] = true;
        $this->files[$id]['seen'][$i] = GuideAttachment::merge([...($this->files[$id]['seen'][$i] ?? []), [$from, $to]]);

        return [$text, $to];
    }

    private function title(array $sheet, int $i): string
    {
        return '第 '.($i + 1).' 张表'.($sheet['name'] === '' ? '' : '「'.$sheet['name'].'」').'：';
    }
}
