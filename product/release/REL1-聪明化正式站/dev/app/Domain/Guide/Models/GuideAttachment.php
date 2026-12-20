<?php

namespace App\Domain\Guide\Models;

use App\Domain\Attachments\AiSessionAttachment;

/**
 * 配置助手的附件：形状（toCard）和 AI 工作台的附件一致，表分开。message_id = 发出它的那一轮。
 * 原文件加密后分块存在 ai_guide_attachment_blobs，读完就删；读出来的内容加密存 extract_text：[{name, rows: [每行文字]}]。
 */
class GuideAttachment extends AiSessionAttachment
{
    public const CARD_COLUMNS = [...parent::CARD_COLUMNS, 'read_ranges'];

    protected $table = 'ai_guide_attachments';

    protected function casts(): array
    {
        return ['extract_text' => 'encrypted', 'read_ranges' => 'array'];
    }

    public function toCard(): array
    {
        return parent::toCard() + ['rows' => $this->rows()];
    }

    /** 共多少行、系统读出多少行、AI 看过多少行。没识别完是 null；没随消息发出时 unread_rows 是 null */
    private function rows(): ?array
    {
        $d = (array) ($this->digest_json ?? []);
        if ($this->status !== self::STATUS_DONE || ! isset($d['sheets'])) {
            return null;
        }
        $sent = $this->message_id !== null;
        $sheets = [];
        foreach ((array) $d['sheets'] as $i => $s) {
            $read = self::covered((array) ($this->read_ranges[$i] ?? []));
            $sheets[] = ['name' => (string) $s['name'], 'total_rows' => (int) $s['total'], 'extracted_rows' => (int) $s['extracted'], 'read_rows' => $read, 'unread_rows' => $sent ? (int) $s['total'] - $read : null];
        }
        $sum = static fn (string $k): int => (int) array_sum(array_column($sheets, $k));

        return ['total_rows' => $sum('total_rows'), 'extracted_rows' => $sum('extracted_rows'), 'read_rows' => $sum('read_rows'), 'unread_rows' => $sent ? $sum('unread_rows') : null,
            'exact' => empty($d['partial']), 'skipped_sheets' => (int) ($d['skipped'] ?? 0), 'hidden_sheets' => (int) ($d['hidden'] ?? 0), 'sheets' => $sheets];
    }

    /** @param list<array{0: int, 1: int}> $ranges 合并重叠和相连的区间 */
    public static function merge(array $ranges): array
    {
        sort($ranges);
        $out = [];
        foreach ($ranges as [$a, $b]) {
            $last = count($out) - 1;
            if ($last >= 0 && $a <= $out[$last][1] + 1) {
                $out[$last][1] = max($out[$last][1], $b);
            } else {
                $out[] = [$a, $b];
            }
        }

        return $out;
    }

    /** @param list<array{0: int, 1: int}> $ranges */
    public static function covered(array $ranges): int
    {
        return (int) array_sum(array_map(static fn (array $r): int => $r[1] - $r[0] + 1, self::merge($ranges)));
    }
}
