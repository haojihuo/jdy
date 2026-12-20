<?php

namespace App\Domain\Attachments;

use App\Domain\Requirements\TableExtractor;
use ZipArchive;

/**
 * 没有 Kimi 文件解析时的本地兜底：txt / md / csv 直接读；docx / xlsx / pptx 解压读 XML 里的文字；
 * pdf 只做最朴素的抽取（未压缩或 FlateDecode 流里的 Tj / TJ 文字），扫描件和 CID 字体抽不出来时返回空串，
 * 由调用方提示「需要 Kimi 文件解析」。只抽文字，不执行任何内容。
 *
 * 防压缩炸弹（XA · RA P2-7）：zip 只看前 MAX_ZIP_ENTRIES 个匹配条目，单条目实际最多读 MAX_ENTRY_BYTES，
 * 所有条目累计最多 MAX_TOTAL_BYTES（按真正读出来的字节算，不信 zip 里自报的大小）；PDF 每个流解压上限 MAX_STREAM_BYTES、
 * 全部流累计上限 MAX_TOTAL_BYTES，最多看 MAX_PDF_STREAMS 个流。超了就停，按已抽到的算。
 */
final class LocalExtractor
{
    public const MAX_ZIP_ENTRIES = 200;

    public const MAX_ENTRY_BYTES = 20 * 1024 * 1024;

    public const MAX_TOTAL_BYTES = 30 * 1024 * 1024;

    public const MAX_STREAM_BYTES = 4 * 1024 * 1024;

    public const MAX_PDF_STREAMS = 2000;

    /** 表格给模型看多少行：看得出结构就够 */
    public const PREVIEW_ROWS = 60;

    public function extract(string $bytes, string $ext): string
    {
        $ext = strtolower($ext);
        $text = match ($ext) {
            'txt', 'md' => $this->plain($bytes),
            'csv', 'tsv' => $this->preview($this->plain($bytes)),
            'docx' => $this->docx($bytes),
            'xlsx' => $this->xlsx($bytes),
            'pptx' => $this->pptx($bytes),
            'pdf' => $this->pdf($bytes),
            default => '',
        };

        return trim(preg_replace("/[ \t]+\n/", "\n", preg_replace("/\n{3,}/", "\n\n", $text) ?? $text) ?? $text);
    }

    /**
     * 表格类附件的完整数据（契约 30 · 第 3 节）：每张表、每列去重后的全部取值。
     *
     * @return array{sheets: list<array<string, mixed>>, truncated: bool}
     */
    public function tables(string $bytes, string $ext): array
    {
        return (new TableExtractor)->extract($bytes, $ext);
    }

    /** 已经抽成文字的材料里的表格 */
    public function textTables(string $text): array
    {
        return (new TableExtractor)->extractText($text);
    }

    private function preview(string $text): string
    {
        $lines = preg_split('/\r\n|\r|\n/', $text) ?: [];
        $out = array_slice($lines, 0, self::PREVIEW_ROWS);

        if (count($lines) > self::PREVIEW_ROWS) {
            $out[] = '…（共 '.count($lines).' 行，其余行略）';
        }

        return implode("\n", $out);
    }

    private function plain(string $bytes): string
    {
        return TableExtractor::toUtf8($bytes);
    }

    /** @return array<string, string>|null 压缩包里匹配的条目 → 内容 */
    private function zipEntries(string $bytes, string $pattern): ?array
    {
        if (! class_exists(ZipArchive::class)) {
            return null;
        }
        $tmp = tempnam(sys_get_temp_dir(), 'aiatt');
        if ($tmp === false) {
            return null;
        }
        try {
            file_put_contents($tmp, $bytes);
            $zip = new ZipArchive;
            if ($zip->open($tmp) !== true) {
                return null;
            }
            $out = [];
            $total = 0;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = (string) $zip->getNameIndex($i);
                if (preg_match($pattern, $name) !== 1) {
                    continue;
                }
                if (count($out) >= self::MAX_ZIP_ENTRIES || $total >= self::MAX_TOTAL_BYTES) {
                    break;
                }
                $stat = $zip->statIndex($i);
                $declared = is_array($stat) ? (int) ($stat['size'] ?? 0) : 0;
                // 自报大小超过单条目上限的直接跳过；读的长度按「自报大小」与剩余额度取小（getFromIndex 会按长度先分配缓冲，
                // 不能直接给上限；自报偏小的炸弹也只会被截断在自报大小，libzip 不会读出比它更多的字节）
                if ($declared > self::MAX_ENTRY_BYTES || $declared <= 0) {
                    continue;
                }
                $want = min($declared, self::MAX_ENTRY_BYTES, self::MAX_TOTAL_BYTES - $total);
                $data = $zip->getFromIndex($i, $want);
                if (! is_string($data)) {
                    continue;
                }
                $total += strlen($data);
                $out[$name] = $data;
            }
            $zip->close();

            return $out;
        } finally {
            @unlink($tmp);
        }
    }

    private static function xmlText(string $xml): string
    {
        return html_entity_decode(strip_tags($xml), ENT_QUOTES | ENT_XML1, 'UTF-8');
    }

    private function docx(string $bytes): string
    {
        $entries = $this->zipEntries($bytes, '#^word/document\.xml$#') ?? [];
        $xml = (string) ($entries['word/document.xml'] ?? '');
        $xml = str_replace(['</w:p>', '<w:tab/>', '<w:br/>', '</w:tc>'], ["\n", "\t", "\n", "\t"], $xml);

        return self::xmlText($xml);
    }

    /**
     * 给模型看的前几十行。列按单元格坐标对齐（空单元格留空），表名按工作簿里的真实对应关系。
     * 程序要用的完整数据走 tables()，不从这里取。
     */
    private function xlsx(string $bytes): string
    {
        $out = [];

        foreach ((new TableExtractor)->xlsxRows($bytes) as $sheet) {
            $out[] = '## '.$sheet['name'];

            foreach (array_slice($sheet['rows'], 0, self::PREVIEW_ROWS) as $row) {
                $out[] = implode("\t", $row);
            }
            if (count($sheet['rows']) > self::PREVIEW_ROWS) {
                // 把总数说出来：只写「其余略」时模型会把看到的几十行当成全部
                $out[] = '…（共 '.count($sheet['rows']).' 行，其余行略）';
            }
        }

        return implode("\n", $out);
    }

    private function pptx(string $bytes): string
    {
        $entries = $this->zipEntries($bytes, '#^ppt/slides/slide\d+\.xml$#') ?? [];
        uksort($entries, static fn (string $a, string $b): int => (int) preg_replace('/\D/', '', $a) <=> (int) preg_replace('/\D/', '', $b));
        $out = [];
        $n = 0;
        foreach ($entries as $xml) {
            $n++;
            $texts = preg_match_all('#<a:t>(.*?)</a:t>#s', $xml, $m) ? array_map(static fn (string $t): string => html_entity_decode($t, ENT_QUOTES | ENT_XML1, 'UTF-8'), $m[1]) : [];
            $out[] = "## 第 {$n} 页\n".implode("\n", $texts);
        }

        return implode("\n\n", $out);
    }

    private function pdf(string $bytes): string
    {
        $chunks = [];
        $total = 0;
        if (preg_match_all('#stream\r?\n(.*?)\r?\nendstream#s', $bytes, $m)) {
            foreach (array_slice($m[1], 0, self::MAX_PDF_STREAMS) as $stream) {
                if ($total >= self::MAX_TOTAL_BYTES) {
                    break;
                }
                // 解压带上限：超过 MAX_STREAM_BYTES 的流直接当解不开（压缩炸弹 10MB 能解出 GB 级）
                $data = @gzuncompress($stream, self::MAX_STREAM_BYTES);
                if ($data === false) {
                    $data = @gzinflate(substr($stream, 2), self::MAX_STREAM_BYTES);
                }
                if ($data === false) {
                    $data = $stream;
                }
                $total += strlen($data);
                if (preg_match_all('#\((?:\\\\.|[^\\\\)])*\)\s*Tj|\[(?:[^\]]*)\]\s*TJ#s', $data, $tm)) {
                    $line = [];
                    foreach ($tm[0] as $op) {
                        if (preg_match_all('#\(((?:\\\\.|[^\\\\)])*)\)#s', $op, $sm)) {
                            foreach ($sm[1] as $s) {
                                $line[] = stripcslashes($s);
                            }
                        }
                    }
                    $chunks[] = implode('', $line);
                }
            }
        }
        $text = implode("\n", $chunks);
        // 抽出来的不是可读文字（CID 字体的二进制码）就当没抽到
        if (! mb_check_encoding($text, 'UTF-8') || preg_match_all('/[\p{L}\p{N}]/u', $text) < 20) {
            return '';
        }

        return $text;
    }
}
