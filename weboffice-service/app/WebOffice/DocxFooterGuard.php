<?php

namespace App\WebOffice;

use RuntimeException;
use ZipArchive;

/**
 * 页脚锁：把「业务登记时的 docx」的页脚原样套回「编辑器保存回来的 docx」。
 *
 * 用途：报告 Word 的页脚右下角有「二维码 + 扫码查看详情」，要求谁都改不掉。WPS 在线编辑无法锁定单个区域，
 * 所以服务端在每次保存落版本之前，把源文件的页脚（footer 部件 + 它引用的图片）整体替换进保存件：
 * 第 i 节用源文件第 i 节的页脚，节数超出就沿用源文件最后一节的；保存件里原有的页脚（无论改没改）一律丢弃。
 * 正文、页眉、样式等全部保留。
 *
 * 只认 docx（OOXML）。两边任一不是合法 docx 时抛 RuntimeException，调用方决定是否放行原件。
 */
final class DocxFooterGuard
{
    private const REL_FOOTER = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships/footer';

    private const CT_FOOTER = 'application/vnd.openxmlformats-officedocument.wordprocessingml.footer+xml';

    private const MEDIA_TYPES = [
        'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'gif' => 'image/gif',
        'bmp' => 'image/bmp', 'tif' => 'image/tiff', 'tiff' => 'image/tiff', 'emf' => 'image/x-emf', 'wmf' => 'image/x-wmf', 'svg' => 'image/svg+xml',
    ];

    /** @param  int  $maxUnzipMb  解压后总大小上限（MB），容器里按 WEBOFFICE_MAX_UNZIP_MB 注入，见 AppServiceProvider */
    public function __construct(private readonly int $maxUnzipMb = 200) {}

    /** 源文件有没有页脚可锁（没有就不用在每次保存时折腾） */
    public function hasFooters(string $docx): bool
    {
        [$zip, $tmp] = $this->open($docx);
        try {
            return array_filter($this->sourceFooters($zip)) !== [];
        } finally {
            $zip->close();
            @unlink($tmp);
        }
    }

    /**
     * 保存件的页脚（文字 + 图片数量）和源文件的是否还一样。编辑器重存会把 XML 重排，所以不比字节，比「人能看到的」：
     * 每一节页脚里的文字串 + 图片张数。不一样 = 用户动了页脚（删了二维码 / 改了文字），调用方据此让 WPS 重新拉文件。
     */
    public function footersLookSame(string $saved, string $source): bool
    {
        $want = $this->footerSignature($source);
        $have = $this->footerSignature($saved);
        if ($want === []) {
            return true;
        }
        if ($have === []) {
            return false;
        }
        // 保存件多出来的节按「沿用源最后一节」的规则比
        $last = array_key_last($want);
        foreach ($have as $i => $sig) {
            if ($sig !== $want[min($i, $last)]) {
                return false;
            }
        }

        return true;
    }

    /** @return list<string> 每一节页脚的「文字|图片数」签名，节数对齐源文件的沿用规则 */
    private function footerSignature(string $docx): array
    {
        [$zip, $tmp] = $this->open($docx);
        try {
            $sections = $this->resolveSections($this->sourceFooters($zip));
            $out = [];
            foreach ($sections as $byType) {
                ksort($byType);
                $sig = [];
                foreach ($byType as $type => $partName) {
                    $xml = (string) $zip->getFromName($partName);
                    preg_match_all('#<w:t(?:\s[^>]*)?>([^<]*)</w:t>#', $xml, $m);
                    $text = preg_replace('/\s+/u', '', implode('', $m[1])) ?? '';
                    $images = preg_match_all('#<(?:v:imagedata|a:blip)\b#', $xml);
                    $sig[] = $type.':'.$text.'|'.$images;
                }
                $out[] = implode(';', $sig);
            }

            return $out;
        } finally {
            $zip->close();
            @unlink($tmp);
        }
    }

    /**
     * @return string 处理后的 docx 字节
     */
    public function restore(string $saved, string $source): string
    {
        [$src, $srcTmp] = $this->open($source);
        try {
            $sections = $this->resolveSections($this->sourceFooters($src));   // 节序 => [type => 源部件名]
            if ($sections === []) {
                return $saved;
            }
            $parts = [];                                                      // 源部件名 => ['xml' =>, 'rels' => [...]]
            foreach ($sections as $byType) {
                foreach ($byType as $partName) {
                    $parts[$partName] ??= $this->readFooterPart($src, $partName);
                }
            }
        } finally {
            $src->close();
            @unlink($srcTmp);
        }

        [$zip, $tmp] = $this->open($saved, '保存件不是合法的 docx');
        $closed = false;
        try {
            $document = (string) $zip->getFromName('word/document.xml');
            $rels = (string) $zip->getFromName('word/_rels/document.xml.rels');
            $contentTypes = (string) $zip->getFromName('[Content_Types].xml');
            if ($document === '' || $rels === '' || $contentTypes === '') {
                throw new RuntimeException('保存件缺少 document.xml / rels / [Content_Types].xml');
            }
            $originalEntries = $this->entries($zip);
            $taken = $originalEntries;

            // 1) 摘掉保存件里原有的页脚：关系、footerReference、部件、部件 rels、只被页脚用到的媒体、Content_Types 覆盖项
            $oldFooterParts = [];
            $rels = preg_replace_callback('#<Relationship\b[^>]*/>#', function (array $m) use (&$oldFooterParts): string {
                $attrs = $this->attrs($m[0]);
                if (($attrs['Type'] ?? '') === self::REL_FOOTER) {
                    $oldFooterParts[] = $this->resolvePart($attrs['Target'] ?? '');

                    return '';
                }

                return $m[0];
            }, $rels) ?? $rels;
            $document = preg_replace('#<w:footerReference\b[^>]*/>#', '', $document) ?? $document;

            $keptTargets = [];
            foreach ($originalEntries as $entry) {
                if (! str_ends_with($entry, '.rels')) {
                    continue;
                }
                $owner = $entry === '_rels/.rels' ? '' : preg_replace('#^(.*?)/?_rels/(.+)\.rels$#', '$1/$2', $entry);
                if (in_array(ltrim((string) $owner, '/'), $oldFooterParts, true)) {
                    continue;
                }
                $base = $owner === '' ? '' : dirname((string) $owner);
                foreach ($this->relationships((string) $zip->getFromName($entry)) as $rel) {
                    if (($rel['TargetMode'] ?? '') !== 'External') {
                        $keptTargets[] = $this->resolvePart($rel['Target'], $base);
                    }
                }
            }
            foreach ($oldFooterParts as $partName) {
                $relsName = 'word/_rels/'.basename($partName).'.rels';
                foreach ($this->relationships((string) $zip->getFromName($relsName)) as $rel) {
                    if (($rel['TargetMode'] ?? '') === 'External') {
                        continue;
                    }
                    $target = $this->resolvePart($rel['Target']);
                    if (! in_array($target, $keptTargets, true) && $zip->locateName($target) !== false) {
                        $zip->deleteName($target);
                    }
                }
                if ($zip->locateName($relsName) !== false) {
                    $zip->deleteName($relsName);
                }
                if ($zip->locateName($partName) !== false) {
                    $zip->deleteName($partName);
                }
                $contentTypes = $this->dropOverride($contentTypes, $partName);
            }

            // 2) 把源文件页脚装进去（新名字避开保存件里出现过的所有条目名，不在同一会话里删了又加同名）
            $footerNo = 0;
            $mediaNo = 0;
            $installed = [];                                  // 源部件名 => 新 rId
            $newRels = '';
            $newTypes = '';
            $defaults = [];
            foreach ($parts as $srcName => $part) {
                do {
                    $footerNo++;
                    $newName = 'word/footer'.$footerNo.'.xml';
                } while (in_array($newName, $taken, true));
                $taken[] = $newName;
                $rId = 'rIdLockFooter'.$footerNo;
                $installed[$srcName] = $rId;

                $relXml = '';
                foreach ($part['rels'] as $rel) {
                    if ($rel['bytes'] === null) {
                        $relXml .= '<Relationship Id="'.$this->esc($rel['Id']).'" Type="'.$this->esc($rel['Type']).'" Target="'.$this->esc($rel['Target']).'"'.($rel['TargetMode'] !== '' ? ' TargetMode="'.$this->esc($rel['TargetMode']).'"' : '').'/>';

                        continue;
                    }
                    do {
                        $mediaNo++;
                        $mediaName = 'word/media/lock'.$mediaNo.'.'.$rel['ext'];
                    } while (in_array($mediaName, $taken, true));
                    $taken[] = $mediaName;
                    $zip->addFromString($mediaName, $rel['bytes']);
                    $defaults[$rel['ext']] = self::MEDIA_TYPES[$rel['ext']] ?? 'application/octet-stream';
                    $relXml .= '<Relationship Id="'.$this->esc($rel['Id']).'" Type="'.$this->esc($rel['Type']).'" Target="media/'.basename($mediaName).'"/>';
                }
                if ($relXml !== '') {
                    $zip->addFromString('word/_rels/footer'.$footerNo.'.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'."\n".'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'.$relXml.'</Relationships>');
                }
                $zip->addFromString($newName, $part['xml']);
                $newRels .= '<Relationship Id="'.$rId.'" Type="'.self::REL_FOOTER.'" Target="footer'.$footerNo.'.xml"/>';
                $contentTypes = $this->dropOverride($contentTypes, $newName);
                $newTypes .= '<Override PartName="/'.$newName.'" ContentType="'.self::CT_FOOTER.'"/>';
            }

            $rels = str_replace('</Relationships>', $newRels.'</Relationships>', $rels);
            foreach ($defaults as $ext => $type) {
                if (! preg_match('#<Default\b[^>]*Extension="'.preg_quote($ext, '#').'"#i', $contentTypes)) {
                    $newTypes .= '<Default Extension="'.$ext.'" ContentType="'.$type.'"/>';
                }
            }
            $contentTypes = str_replace('</Types>', $newTypes.'</Types>', $contentTypes);

            // 3) 每一节的 sectPr 开头插 footerReference（schema 要求页眉页脚引用排在最前）
            $lastSection = array_key_last($sections);
            $i = -1;
            $document = preg_replace_callback('#<w:sectPr\b[^>]*?(/>|>)#', function (array $m) use (&$i, $sections, $lastSection, $installed): string {
                $i++;
                $refs = '';
                foreach ($sections[min($i, $lastSection)] as $type => $srcName) {
                    $refs .= '<w:footerReference w:type="'.$type.'" r:id="'.$installed[$srcName].'"/>';
                }
                if ($m[1] === '/>') {
                    return substr($m[0], 0, -2).'>'.$refs.'</w:sectPr>';
                }

                return $m[0].$refs;
            }, $document) ?? $document;

            if (! str_contains(substr($document, 0, 4000), 'xmlns:r=')) {
                $document = preg_replace('#<w:document\b#', '<w:document xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"', $document, 1) ?? $document;
            }

            $zip->addFromString('word/document.xml', $document);
            $zip->addFromString('word/_rels/document.xml.rels', $rels);
            $zip->addFromString('[Content_Types].xml', $contentTypes);
            if (! $zip->close()) {
                throw new RuntimeException('写回 docx 失败');
            }
            $closed = true;

            return (string) file_get_contents($tmp);
        } finally {
            if (! $closed) {
                $zip->close();
            }
            @unlink($tmp);
        }
    }

    // ---------------------------------------------------------------- 源文件解析

    /**
     * @return array<int, array<string, string>> 节序 => [w:type => 部件名（word/footerN.xml）]，没有页脚的节是空数组
     */
    private function sourceFooters(ZipArchive $zip): array
    {
        $document = (string) $zip->getFromName('word/document.xml');
        $rels = (string) $zip->getFromName('word/_rels/document.xml.rels');
        if ($document === '' || $rels === '') {
            throw new RuntimeException('源文件不是合法的 docx');
        }
        $targets = [];
        foreach ($this->relationships($rels) as $rel) {
            if ($rel['Type'] === self::REL_FOOTER) {
                $targets[$rel['Id']] = $this->resolvePart($rel['Target']);
            }
        }

        $sections = [];
        preg_match_all('#<w:sectPr\b[^>]*?(?:/>|>.*?</w:sectPr>)#s', $document, $all);
        foreach ($all[0] as $index => $sectPr) {
            $sections[$index] = [];
            preg_match_all('#<w:footerReference\b[^>]*/>#', $sectPr, $refs);
            foreach ($refs[0] as $ref) {
                $attrs = $this->attrs($ref);
                $rId = $attrs['r:id'] ?? '';
                if (isset($targets[$rId]) && $zip->locateName($targets[$rId]) !== false) {
                    $sections[$index][$attrs['w:type'] ?? 'default'] = $targets[$rId];
                }
            }
        }

        return $sections;
    }

    /**
     * 没有页脚的节沿用前一节的（Word 本来就是这么继承的）；开头没有的用后面第一个有的。
     *
     * @param  array<int, array<string, string>>  $sections
     * @return array<int, array<string, string>>
     */
    private function resolveSections(array $sections): array
    {
        if (array_filter($sections) === []) {
            return [];
        }
        $first = null;
        foreach ($sections as $byType) {
            if ($byType !== []) {
                $first = $byType;
                break;
            }
        }
        $resolved = [];
        $current = $first;
        foreach ($sections as $index => $byType) {
            if ($byType !== []) {
                $current = $byType;
            }
            $resolved[$index] = $current;
        }

        return $resolved;
    }

    /**
     * @return array{xml: string, rels: list<array{Id: string, Type: string, Target: string, TargetMode: string, bytes: ?string, ext: string}>}
     */
    private function readFooterPart(ZipArchive $zip, string $partName): array
    {
        $rels = [];
        foreach ($this->relationships((string) $zip->getFromName('word/_rels/'.basename($partName).'.rels')) as $rel) {
            $bytes = null;
            $ext = '';
            if (($rel['TargetMode'] ?? '') !== 'External') {
                $target = $this->resolvePart($rel['Target']);
                $bytes = $zip->locateName($target) !== false ? (string) $zip->getFromName($target) : null;
                $ext = strtolower(pathinfo($target, PATHINFO_EXTENSION)) ?: 'bin';
            }
            $rels[] = ['Id' => $rel['Id'], 'Type' => $rel['Type'], 'Target' => $rel['Target'], 'TargetMode' => $rel['TargetMode'] ?? '', 'bytes' => $bytes, 'ext' => $ext];
        }

        return ['xml' => (string) $zip->getFromName($partName), 'rels' => $rels];
    }

    // ---------------------------------------------------------------- 工具

    /** @return array{0: ZipArchive, 1: string} zip 与临时文件路径（调用方 close 后删掉） */
    private function open(string $docx, string $error = '不是合法的 docx'): array
    {
        $tmp = tempnam(sys_get_temp_dir(), 'wofg');
        file_put_contents($tmp, $docx);
        $zip = new ZipArchive;
        if ($zip->open($tmp) !== true) {
            @unlink($tmp);
            throw new RuntimeException($error);
        }
        // 解压炸弹（Z-162）：后面会把部件整段读进内存，先按目录里登记的解压后大小把总量卡住。
        // 几十 KB 的压缩包可以声明出几个 G 的内容，一次保存就能吃光这个 fpm 进程的内存
        $limit = max(1, $this->maxUnzipMb) * 1024 * 1024;
        $total = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            $total += is_array($stat) ? (int) ($stat['size'] ?? 0) : 0;
            if ($total > $limit) {
                $zip->close();
                @unlink($tmp);
                throw new RuntimeException('文档解压后超过大小上限');
            }
        }

        return [$zip, $tmp];
    }

    /** @return list<string> */
    private function entries(ZipArchive $zip): array
    {
        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if (is_string($name) && $name !== '') {
                $names[] = $name;
            }
        }

        return $names;
    }

    /** @return list<array<string, string>> */
    private function relationships(string $xml): array
    {
        if ($xml === '') {
            return [];
        }
        preg_match_all('#<Relationship\b[^>]*/>#', $xml, $m);

        return array_values(array_filter(array_map(fn (string $tag): array => $this->attrs($tag), $m[0]), static fn (array $a): bool => isset($a['Id'], $a['Type'], $a['Target'])));
    }

    /** @return array<string, string> */
    private function attrs(string $tag): array
    {
        preg_match_all('#([\w:]+)="([^"]*)"#', $tag, $m, PREG_SET_ORDER);
        $attrs = [];
        foreach ($m as [, $k, $v]) {
            $attrs[$k] = html_entity_decode($v, ENT_QUOTES | ENT_XML1);
        }

        return $attrs;
    }

    /** 关系 Target（相对 base 或以 / 开头的绝对部件名）→ zip 内条目名 */
    private function resolvePart(string $target, string $base = 'word'): string
    {
        if (str_starts_with($target, '/')) {
            return ltrim($target, '/');
        }
        $segments = [];
        foreach (explode('/', trim($base, '/').'/'.$target) as $seg) {
            if ($seg === '..') {
                array_pop($segments);
            } elseif ($seg !== '' && $seg !== '.') {
                $segments[] = $seg;
            }
        }

        return implode('/', $segments);
    }

    private function dropOverride(string $contentTypes, string $partName): string
    {
        return preg_replace('#<Override\b[^>]*PartName="/'.preg_quote($partName, '#').'"[^>]*/>#', '', $contentTypes) ?? $contentTypes;
    }

    private function esc(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_XML1, 'UTF-8');
    }
}
