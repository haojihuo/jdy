<?php

namespace Tests\Unit;

use App\WebOffice\DocxFooterGuard;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use ZipArchive;

/**
 * 页脚锁：源文件的页脚整体套回保存件；正文 / 页眉 / 其它媒体不动；节数对不上时沿用最后一节。
 */
class DocxFooterGuardTest extends TestCase
{
    private const W = 'xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships" xmlns:v="urn:schemas-microsoft-com:vml"';

    private const REL_FOOTER = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships/footer';

    private const REL_HEADER = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships/header';

    private const REL_IMAGE = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships/image';

    /** @param  array<string, string>  $entries */
    public static function zip(array $entries): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'tz');
        $zip = new ZipArchive;
        $zip->open($tmp, ZipArchive::OVERWRITE);
        foreach ($entries as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->close();
        $bytes = (string) file_get_contents($tmp);
        @unlink($tmp);

        return $bytes;
    }

    /** @return array<string, string> */
    public static function unzip(string $bytes): array
    {
        $tmp = tempnam(sys_get_temp_dir(), 'tz');
        file_put_contents($tmp, $bytes);
        $zip = new ZipArchive;
        $zip->open($tmp);
        $out = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            $out[$name] = (string) $zip->getFromName($name);
        }
        $zip->close();
        @unlink($tmp);

        return $out;
    }

    private static function rels(array $rels): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">';
        foreach ($rels as $id => [$type, $target]) {
            $xml .= '<Relationship Id="'.$id.'" Type="'.$type.'" Target="'.$target.'"/>';
        }

        return $xml.'</Relationships>';
    }

    private static function footer(string $text, bool $image): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><w:ftr '.self::W.'><w:p><w:r><w:t>'.$text.'</w:t></w:r>'
            .($image ? '<w:r><w:pict><v:shape><v:imagedata r:id="rId1"/></v:shape></w:pict></w:r>' : '')
            .'</w:p></w:ftr>';
    }

    /** 两节：第 1 节页脚 LOCK-A（带二维码图片），第 2 节页脚 LOCK-B（带页码域） */
    public static function sourceDocx(): string
    {
        return self::zip([
            '[Content_Types].xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Default Extension="png" ContentType="image/png"/><Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/><Override PartName="/word/footer1.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.footer+xml"/><Override PartName="/word/footer2.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.footer+xml"/></Types>',
            '_rels/.rels' => self::rels(['rId1' => ['http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument', 'word/document.xml']]),
            'word/document.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><w:document '.self::W.'><w:body>'
                .'<w:p><w:r><w:t>COVER</w:t></w:r></w:p>'
                .'<w:p><w:pPr><w:sectPr><w:footerReference w:type="default" r:id="rId2"/><w:pgSz w:w="11906" w:h="16838"/></w:sectPr></w:pPr></w:p>'
                .'<w:p><w:r><w:t>BODY</w:t></w:r></w:p>'
                .'<w:sectPr><w:footerReference w:type="default" r:id="rId3"/><w:pgSz w:w="11906" w:h="16838"/><w:pgNumType w:start="1"/></w:sectPr>'
                .'</w:body></w:document>',
            'word/_rels/document.xml.rels' => self::rels(['rId2' => [self::REL_FOOTER, 'footer1.xml'], 'rId3' => [self::REL_FOOTER, 'footer2.xml']]),
            'word/footer1.xml' => self::footer('LOCK-A', true),
            'word/_rels/footer1.xml.rels' => self::rels(['rId1' => [self::REL_IMAGE, 'media/image1.png']]),
            'word/media/image1.png' => "\x89PNG-LOCK-A",
            'word/footer2.xml' => self::footer('LOCK-B PAGE', false),
        ]);
    }

    /**
     * 编辑器保存回来的：正文改了、页眉带自己的图、三个节——第 1 节页脚被改成 HACKED 且换了图，第 2 节没页脚，第 3 节是自闭合 sectPr。
     */
    public static function savedDocx(): string
    {
        return self::zip([
            '[Content_Types].xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Default Extension="png" ContentType="image/png"/><Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/><Override PartName="/word/header1.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.header+xml"/><Override PartName="/word/footer1.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.footer+xml"/></Types>',
            '_rels/.rels' => self::rels(['rId1' => ['http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument', 'word/document.xml']]),
            'word/document.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><w:document '.self::W.'><w:body>'
                .'<w:p><w:r><w:t>COVER EDITED</w:t></w:r></w:p>'
                .'<w:p><w:pPr><w:sectPr w:rsidR="00A1"><w:headerReference w:type="default" r:id="rId5"/><w:footerReference w:type="default" r:id="rId2"/><w:pgSz w:w="11906" w:h="16838"/></w:sectPr></w:pPr></w:p>'
                .'<w:p><w:r><w:t>BODY-TEXT-EDITED</w:t></w:r></w:p>'
                .'<w:p><w:pPr><w:sectPr><w:pgSz w:w="11906" w:h="16838"/></w:sectPr></w:pPr></w:p>'
                .'<w:p><w:r><w:t>NEW SECTION</w:t></w:r></w:p>'
                .'<w:sectPr/>'
                .'</w:body></w:document>',
            'word/_rels/document.xml.rels' => self::rels(['rId2' => [self::REL_FOOTER, 'footer1.xml'], 'rId5' => [self::REL_HEADER, 'header1.xml']]),
            'word/footer1.xml' => self::footer('HACKED', true),
            'word/_rels/footer1.xml.rels' => self::rels(['rId1' => [self::REL_IMAGE, 'media/image1.png']]),
            'word/media/image1.png' => "\x89PNG-HACKED",
            'word/header1.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><w:hdr '.self::W.'><w:p><w:r><w:pict><v:shape><v:imagedata r:id="rId1"/></v:shape></w:pict></w:r></w:p></w:hdr>',
            'word/_rels/header1.xml.rels' => self::rels(['rId1' => [self::REL_IMAGE, 'media/image9.png']]),
            'word/media/image9.png' => "\x89PNG-HEADER",
        ]);
    }

    public function test_source_footers_replace_saved_footers_section_by_section(): void
    {
        $guard = new DocxFooterGuard;
        $this->assertTrue($guard->hasFooters(self::sourceDocx()));

        $out = self::unzip($guard->restore(self::savedDocx(), self::sourceDocx()));

        // 正文、页眉及其图片原样保留
        $document = $out['word/document.xml'];
        $this->assertStringContainsString('BODY-TEXT-EDITED', $document);
        $this->assertStringContainsString('NEW SECTION', $document);
        $this->assertStringContainsString('<w:headerReference w:type="default" r:id="rId5"/>', $document);
        $this->assertSame("\x89PNG-HEADER", $out['word/media/image9.png']);
        $this->assertArrayHasKey('word/header1.xml', $out);

        // 三个节各有且只有一个 footerReference，且排在 sectPr 最前面；自闭合的 sectPr 被展开
        preg_match_all('#<w:sectPr\b[^>]*?(?:/>|>.*?</w:sectPr>)#s', $document, $sects);
        $this->assertCount(3, $sects[0]);
        $rIds = [];
        foreach ($sects[0] as $sect) {
            $this->assertSame(1, substr_count($sect, '<w:footerReference'), $sect);
            $this->assertMatchesRegularExpression('#<w:sectPr\b[^>]*><w:footerReference w:type="default" r:id="(rIdLockFooter\d+)"/>#', $sect);
            preg_match('#r:id="(rIdLockFooter\d+)"#', $sect, $m);
            $rIds[] = $m[1];
        }
        $this->assertStringNotContainsString('<w:sectPr/>', $document);

        // rId → 部件：第 1 节 LOCK-A（带图），第 2、3 节都是 LOCK-B（同一个部件）
        preg_match_all('#<Relationship Id="(rIdLockFooter\d+)" Type="'.preg_quote(self::REL_FOOTER, '#').'" Target="(footer\d+\.xml)"/>#', $out['word/_rels/document.xml.rels'], $rels, PREG_SET_ORDER);
        $this->assertCount(2, $rels);
        $targets = [];
        foreach ($rels as [, $id, $target]) {
            $targets[$id] = 'word/'.$target;
        }
        $this->assertStringContainsString('LOCK-A', $out[$targets[$rIds[0]]]);
        $this->assertStringContainsString('LOCK-B PAGE', $out[$targets[$rIds[1]]]);
        $this->assertSame($rIds[1], $rIds[2]);

        // 二维码图片跟着页脚过来了；被改过的页脚及其专属图片被清掉
        $footerARels = $out['word/_rels/'.basename($targets[$rIds[0]]).'.rels'];
        $this->assertMatchesRegularExpression('#Target="media/lock\d+\.png"#', $footerARels);
        preg_match('#Target="(media/lock\d+\.png)"#', $footerARels, $m);
        $this->assertSame("\x89PNG-LOCK-A", $out['word/'.$m[1]]);
        $this->assertArrayNotHasKey('word/media/image1.png', $out);
        $this->assertStringNotContainsString('HACKED', implode('', $out));

        // Content_Types：新页脚有 Override，旧的没留；png 的 Default 不重复
        $types = $out['[Content_Types].xml'];
        foreach ($targets as $part) {
            $this->assertSame(1, substr_count($types, 'PartName="/'.$part.'"'), $part);
        }
        $this->assertSame(1, substr_count($types, 'Extension="png"'));
        $this->assertStringNotContainsString('header1.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.footer', $types);
        $this->assertSame(1, substr_count($types, 'PartName="/word/header1.xml"'));
    }

    public function test_restore_is_idempotent_and_keeps_footers_when_saved_already_matches(): void
    {
        $guard = new DocxFooterGuard;
        $once = $guard->restore(self::savedDocx(), self::sourceDocx());
        $twice = self::unzip($guard->restore($once, self::sourceDocx()));
        $this->assertStringContainsString('LOCK-A', implode('', $twice));
        $this->assertSame(2, count(array_filter(array_keys($twice), static fn (string $n): bool => (bool) preg_match('#^word/footer\d+\.xml$#', $n))));
        preg_match_all('#<w:footerReference#', $twice['word/document.xml'], $m);
        $this->assertCount(3, $m[0]);
    }

    public function test_footers_look_same_compares_text_and_image_count_not_bytes(): void
    {
        $guard = new DocxFooterGuard;
        $source = self::sourceDocx();
        $this->assertFalse($guard->footersLookSame(self::savedDocx(), $source), '页脚被改成 HACKED');
        $this->assertTrue($guard->footersLookSame($source, $source));
        // 恢复过的保存件：三个节、XML 重排、图片换了名字 → 仍算一样
        $restored = $guard->restore(self::savedDocx(), $source);
        $this->assertTrue($guard->footersLookSame($restored, $source));
        // 只删掉二维码图片、文字还在 → 不一样
        $parts = self::unzip($restored);
        foreach ($parts as $name => $xml) {
            if (preg_match('#^word/footer\d+\.xml$#', $name)) {
                $parts[$name] = preg_replace('#<w:r><w:pict>.*?</w:pict></w:r>#s', '', $xml);
            }
        }
        $this->assertFalse($guard->footersLookSame(self::zip($parts), $source));
    }

    public function test_source_without_footers_leaves_saved_untouched(): void
    {
        $guard = new DocxFooterGuard;
        $plain = self::zip([
            '[Content_Types].xml' => '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"></Types>',
            'word/document.xml' => '<w:document '.self::W.'><w:body><w:p/><w:sectPr/></w:body></w:document>',
            'word/_rels/document.xml.rels' => self::rels([]),
        ]);
        $this->assertFalse($guard->hasFooters($plain));
        $this->assertSame(self::savedDocx(), $guard->restore(self::savedDocx(), $plain));
    }

    public function test_invalid_inputs_throw(): void
    {
        $guard = new DocxFooterGuard;
        $this->expectException(RuntimeException::class);
        $guard->restore('not a zip', self::sourceDocx());
    }
}
