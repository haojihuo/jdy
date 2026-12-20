<?php

namespace App\Tools\Runtime;

use PhpOffice\PhpWord\Element\AbstractContainer;
use PhpOffice\PhpWord\Element\Text;
use PhpOffice\PhpWord\Element\TextRun;
use PhpOffice\PhpWord\IOFactory;
use Throwable;
use ZipArchive;

/**
 * 把附件抽成纯文本交给模型。支持 txt / csv / json / docx / xlsx / 文本型 PDF。
 * 扫描版 PDF 抽不出字时给出明确提示（本批不做 OCR 扫页）。
 */
class FileTextExtractor
{
    public function __construct(private readonly FileFetcher $files) {}

    /**
     * @param  array{name: string, url: string}  $file
     * @return array{name: string, text: string, chars: int, warning?: string}
     */
    public function extract(array $file): array
    {
        $name = (string) ($file['name'] ?? 'file');
        $url = (string) ($file['url'] ?? '');
        if ($url === '') {
            return ['name' => $name, 'text' => '', 'chars' => 0, 'warning' => '文件没有地址'];
        }

        $fetched = $this->files->fetch($url, $name);
        $ext = strtolower(pathinfo($fetched['name'], PATHINFO_EXTENSION));
        $budget = max(500, (int) config('tools.file.max_extract_chars', 30000));

        try {
            $text = match (true) {
                in_array($ext, ['txt', 'md', 'csv', 'log', 'json'], true)
                    || str_starts_with($fetched['mime'], 'text/')
                    || $fetched['mime'] === 'application/json' => $this->fromPlain($fetched['bytes']),
                $ext === 'docx'
                    || str_contains($fetched['mime'], 'wordprocessingml') => $this->fromDocx($fetched['bytes']),
                $ext === 'xlsx'
                    || str_contains($fetched['mime'], 'spreadsheetml') => $this->fromXlsx($fetched['bytes']),
                $ext === 'pdf' || $fetched['mime'] === 'application/pdf' => $this->fromPdf($fetched['bytes']),
                default => throw ToolException::badRequest("暂不支持抽取「.{$ext}」文件，请转成 Word / Excel / PDF / 文本"),
            };
        } catch (ToolException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw ToolException::unavailable('抽取文件文字失败：'.$e->getMessage(), retryable: true);
        }

        $text = $this->normalize($text);
        $warning = null;
        if ($text === '') {
            $warning = $ext === 'pdf'
                ? 'PDF 里没有可抽取的文字（可能是扫描件），请换成可复制文字的 PDF 或先转成 Word'
                : '文件里没有抽到文字';
        }
        $fullLen = mb_strlen($text);
        if ($fullLen > $budget) {
            $text = mb_substr($text, 0, $budget)."\n…（已截断，原文共 {$fullLen} 字）";
            $warning = ($warning ? $warning.'；' : '').'内容过长已截断';
        }

        $out = ['name' => $fetched['name'], 'text' => $text, 'chars' => mb_strlen($text)];
        if ($warning !== null) {
            $out['warning'] = $warning;
        }

        return $out;
    }

    private function fromPlain(string $bin): string
    {
        if (str_starts_with($bin, "\xEF\xBB\xBF")) {
            $bin = substr($bin, 3);
        }
        $text = mb_convert_encoding($bin, 'UTF-8', 'UTF-8, GBK, GB2312, BIG5, ISO-8859-1');

        return is_string($text) ? $text : $bin;
    }

    private function fromDocx(string $bin): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'aitool_docx_');
        if ($tmp === false) {
            throw ToolException::unavailable('无法创建临时文件');
        }
        try {
            file_put_contents($tmp, $bin);
            // docx 也是 zip：交给 PhpWord 整包解析之前先看解压后有多大
            $this->assertZipSane($tmp, 'Word（.docx）');
            $phpWord = IOFactory::load($tmp, 'Word2007');
            $parts = [];
            foreach ($phpWord->getSections() as $section) {
                $parts[] = $this->containerText($section);
            }

            return implode("\n", array_filter($parts, static fn (string $s): bool => trim($s) !== ''));
        } finally {
            @unlink($tmp);
        }
    }

    private function containerText(AbstractContainer $container): string
    {
        $parts = [];
        foreach ($container->getElements() as $el) {
            if ($el instanceof Text) {
                $parts[] = $el->getText();
            } elseif ($el instanceof TextRun) {
                $parts[] = $this->containerText($el);
            } elseif ($el instanceof AbstractContainer) {
                $parts[] = $this->containerText($el);
            } elseif (method_exists($el, 'getText')) {
                $t = $el->getText();
                if (is_string($t)) {
                    $parts[] = $t;
                } elseif (is_array($t)) {
                    $parts[] = implode('', array_map('strval', $t));
                }
            }
        }

        return implode('', $parts);
    }

    /**
     * 压缩炸弹检查（审计 Z-189）：下载上限只管压缩包本身（15MB），十几 MB 的 xlsx / docx 可以解出几个 GB，
     * getFromName / PhpWord 都是整个读进内存，会把 worker 撑爆。解压前按目录里登记的大小把关。
     */
    private function assertZipSane(string $path, string $label): void
    {
        $zip = new ZipArchive;
        if ($zip->open($path) !== true) {
            return; // 不是 zip：交给后面的解析器报「不是有效文件」
        }
        try {
            $this->assertZipEntriesSane($zip, $label);
        } finally {
            $zip->close();
        }
    }

    private function assertZipEntriesSane(ZipArchive $zip, string $label): void
    {
        $maxEntries = max(1, (int) config('tools.file.max_zip_entries', 2000));
        $maxTotal = max(1, (int) config('tools.file.max_unzip_mb', 100)) * 1024 * 1024;

        if ($zip->numFiles > $maxEntries) {
            throw ToolException::badRequest($label.' 文件内部条目过多，无法处理');
        }
        $total = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            if ($stat === false) {
                throw ToolException::badRequest('不是有效的 '.$label.' 文件');
            }
            $total += (int) $stat['size'];
            if ($total > $maxTotal) {
                throw ToolException::badRequest(sprintf('%s 文件解压后超过 %d MB 上限，无法处理', $label, (int) ($maxTotal / 1024 / 1024)));
            }
        }
    }

    private function fromXlsx(string $bin): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'aitool_xlsx_');
        if ($tmp === false) {
            throw ToolException::unavailable('无法创建临时文件');
        }
        file_put_contents($tmp, $bin);
        $zip = new ZipArchive;
        if ($zip->open($tmp) !== true) {
            @unlink($tmp);
            throw ToolException::badRequest('不是有效的 Excel（.xlsx）文件');
        }
        try {
            $this->assertZipEntriesSane($zip, 'Excel（.xlsx）');
            $shared = $this->xlsxSharedStrings((string) $zip->getFromName('xl/sharedStrings.xml'));
            $lines = [];
            for ($i = 1; $i <= 5; $i++) {
                $sheet = $zip->getFromName("xl/worksheets/sheet{$i}.xml");
                if ($sheet === false) {
                    break;
                }
                $rows = $this->xlsxSheetRows((string) $sheet, $shared);
                if ($rows === []) {
                    continue;
                }
                $lines[] = "【工作表 {$i}】";
                foreach ($rows as $row) {
                    $lines[] = implode("\t", $row);
                }
            }

            return implode("\n", $lines);
        } finally {
            $zip->close();
            @unlink($tmp);
        }
    }

    /** @return list<string> */
    private function xlsxSharedStrings(string $xml): array
    {
        if ($xml === '') {
            return [];
        }
        $out = [];
        if (preg_match_all('/<si\b[^>]*>(.*?)<\/si>/su', $xml, $matches) === false) {
            return [];
        }
        foreach ($matches[1] as $si) {
            if (preg_match_all('/<t[^>]*>(.*?)<\/t>/su', $si, $tm) === false) {
                $out[] = '';

                continue;
            }
            $out[] = html_entity_decode(implode('', $tm[1]), ENT_QUOTES | ENT_XML1, 'UTF-8');
        }

        return $out;
    }

    /**
     * @param  list<string>  $shared
     * @return list<list<string>>
     */
    private function xlsxSheetRows(string $xml, array $shared): array
    {
        $rows = [];
        if (preg_match_all('/<row\b[^>]*>(.*?)<\/row>/su', $xml, $rowMatches) === false) {
            return [];
        }
        foreach (array_slice($rowMatches[1], 0, 500) as $rowXml) {
            $cells = [];
            if (preg_match_all('/<c\b([^>]*)>(.*?)<\/c>|<c\b([^>]*)\/>/su', $rowXml, $cellMatches, PREG_SET_ORDER) === false) {
                continue;
            }
            foreach ($cellMatches as $c) {
                $attrs = $c[1] !== '' ? $c[1] : ($c[3] ?? '');
                $body = $c[2] ?? '';
                $type = '';
                if (preg_match('/\bt="([^"]*)"/', $attrs, $tm) === 1) {
                    $type = $tm[1];
                }
                $v = '';
                if (preg_match('/<v>(.*?)<\/v>/su', $body, $vm) === 1) {
                    $v = html_entity_decode($vm[1], ENT_QUOTES | ENT_XML1, 'UTF-8');
                }
                if ($type === 's' && ctype_digit($v)) {
                    $v = $shared[(int) $v] ?? $v;
                } elseif ($type === 'inlineStr' && preg_match('/<t[^>]*>(.*?)<\/t>/su', $body, $tm) === 1) {
                    $v = html_entity_decode($tm[1], ENT_QUOTES | ENT_XML1, 'UTF-8');
                }
                $cells[] = $v;
            }
            if (implode('', $cells) !== '') {
                $rows[] = $cells;
            }
        }

        return $rows;
    }

    /** 只抽文本型 PDF；扫描件会得到空串 */
    private function fromPdf(string $bin): string
    {
        $parts = [];
        if (preg_match_all('/\((?:\\\\.|[^\\\\)])*\)\s*Tj/s', $bin, $m) > 0) {
            foreach ($m[0] as $token) {
                if (preg_match('/^\((.*)\)\s*Tj$/s', $token, $tm) === 1) {
                    $parts[] = $this->pdfUnescape($tm[1]);
                }
            }
        }
        if (preg_match_all('/\[(.*?)\]\s*TJ/s', $bin, $m2) > 0) {
            foreach ($m2[1] as $arr) {
                if (preg_match_all('/\((?:\\\\.|[^\\\\)])*\)/', $arr, $sm) > 0) {
                    foreach ($sm[0] as $s) {
                        $parts[] = $this->pdfUnescape(substr($s, 1, -1));
                    }
                }
            }
        }
        $text = implode('', $parts);
        // 过滤明显的二进制噪声
        $text = preg_replace('/[^\P{C}\n\t]+/u', ' ', $text) ?? $text;

        return $text;
    }

    private function pdfUnescape(string $s): string
    {
        return stripcslashes(str_replace(['\\n', '\\r', '\\t'], ["\n", "\r", "\t"], $s));
    }

    private function normalize(string $text): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $text = preg_replace("/[ \t]+\n/", "\n", $text) ?? $text;
        $text = preg_replace("/\n{3,}/", "\n\n", $text) ?? $text;

        return trim($text);
    }
}
