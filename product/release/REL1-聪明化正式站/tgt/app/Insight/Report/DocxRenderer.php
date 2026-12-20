<?php

namespace App\Insight\Report;

use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpWord\Element\ListItemRun;
use PhpOffice\PhpWord\Element\Section;
use PhpOffice\PhpWord\Element\TextRun;
use PhpOffice\PhpWord\IOFactory;
use PhpOffice\PhpWord\PhpWord;
use PhpOffice\PhpWord\Settings;
use PhpOffice\PhpWord\Shared\Converter;
use PhpOffice\PhpWord\SimpleType\Jc;
use PhpOffice\PhpWord\SimpleType\TblWidth;
use PhpOffice\PhpWord\Style\Language;
use PhpOffice\PhpWord\Style\Tab;

/**
 * 把报告结构渲染成 .docx（PhpWord）。
 *
 * 三个节：封皮（标题 + 底部「报告下载人 / 公司名称 / 下载时间」）→ 目录 → 正文（页码从 1 起）。
 * 正文：A4、微软雅黑、一级章节带中文序号、带表头底色的表格、结论与建议用项目符号，
 * 附录列出报告要求与本次查询的步骤作为依据。
 * 每一节的页脚右下角都有「二维码 + 扫码查看详情」（QrStamp，指向手机端报告页）。
 *
 * 文件默认落在 local 磁盘 ai-reports/{company}/{id}.docx；下载时按下载人重新渲染一份临时文件。
 */
class DocxRenderer
{
    private const DISK = 'local';

    private const FONT = '微软雅黑';

    private const BLANK = '＿＿＿＿＿＿＿＿＿＿＿＿';

    /** 版式版本：封皮 / 目录 / 正文排版有变就 +1，用来告诉 WebOffice「同一份报告的源文件变了」 */
    public const LAYOUT_VERSION = 3;

    /**
     * 同一份内容 + 同一版式 + 同一公司名 + 同一个二维码地址 → 同一个指纹。
     * docx 本身每次渲染字节都不同（zip 时间戳、core.xml 日期），所以用这个指纹而不是文件 sha1 来判断「源文件有没有变」。
     *
     * @param  array<string, mixed>  $structure
     */
    public static function fingerprint(array $structure, string $company, int $reportId = 0): string
    {
        return sha1(self::LAYOUT_VERSION.'|'.json_encode($structure, JSON_UNESCAPED_UNICODE).'|'.$company.'|'.(QrStamp::viewUrl($reportId) ?? ''));
    }

    private const CN_NUM = ['零', '一', '二', '三', '四', '五', '六', '七', '八', '九', '十'];

    /**
     * @param  array<string, mixed>  $structure  ReportComposer 的结构（含 meta）
     * @param  list<array<string, mixed>>  $steps
     * @param  array{downloader?:string|null, company?:string|null, downloaded_at?:string|null}  $cover  封皮底部三项，缺省画横线
     * @param  string|null  $relative  落盘相对路径；null = 报告的正式文件 ai-reports/{company}/{id}.docx
     * @return string 磁盘内相对路径
     */
    public function render(array $structure, array $steps, int $companyId, int $reportId, array $cover = [], ?string $relative = null): string
    {
        Settings::setOutputEscapingEnabled(true);

        $word = new PhpWord;
        $word->setDefaultFontName(self::FONT);
        $word->setDefaultFontSize(10.5);
        $word->getSettings()->setThemeFontLang(new Language(Language::ZH_CN));
        // 目录页码由 Word 打开时刷新（PhpWord 不排版，算不出页码）
        $word->getSettings()->setUpdateFields(true);

        $word->addTitleStyle(1, ['name' => self::FONT, 'size' => 15, 'bold' => true, 'color' => '1F2937'], ['spaceBefore' => Converter::pointToTwip(14), 'spaceAfter' => Converter::pointToTwip(6), 'keepNext' => true]);
        $word->addTitleStyle(2, ['name' => self::FONT, 'size' => 12.5, 'bold' => true, 'color' => '1D4ED8'], ['spaceBefore' => Converter::pointToTwip(8), 'spaceAfter' => Converter::pointToTwip(4), 'keepNext' => true]);
        $word->addParagraphStyle('Body', ['spaceAfter' => Converter::pointToTwip(6), 'lineHeight' => 1.4]);
        $word->addParagraphStyle('Quote', ['indentation' => ['left' => Converter::cmToTwip(0.5)], 'spaceAfter' => Converter::pointToTwip(6), 'shading' => ['fill' => 'F3F4F6']]);
        $word->addTableStyle('Data', ['borderSize' => 4, 'borderColor' => 'D1D5DB', 'cellMargin' => 60, 'alignment' => Jc::CENTER], ['bgColor' => 'E5EDFF', 'bold' => true]);

        // 页脚右下角要放 1.6cm 的二维码，下边距留 2.6cm、页脚距页边 0.6cm，二维码正好落在页边距里不挤正文
        $margins = ['marginLeft' => Converter::cmToTwip(2.2), 'marginRight' => Converter::cmToTwip(2.2), 'marginTop' => Converter::cmToTwip(2), 'marginBottom' => Converter::cmToTwip(2.6), 'footerHeight' => Converter::cmToTwip(0.6)];
        $meta = is_array($structure['meta'] ?? null) ? $structure['meta'] : [];
        $title = $this->text((string) ($structure['title'] ?? '')) ?: '数据报告';

        $qrUrl = QrStamp::viewUrl($reportId);
        $qrPng = $qrUrl !== null ? QrStamp::png($qrUrl) : null;

        try {
            // ---- 封皮 ----
            $coverSection = $word->addSection($margins);
            $this->addCover($coverSection, $title, $meta, $cover);
            $this->addFooter($coverSection, $qrPng, false);

            // ---- 目录 ----
            $toc = $word->addSection($margins);
            $toc->addText('目　录', ['size' => 18, 'bold' => true, 'color' => '1F2937'], ['alignment' => Jc::CENTER, 'spaceAfter' => Converter::pointToTwip(18)]);
            $toc->addTOC(['size' => 11, 'name' => self::FONT], ['tabLeader' => Tab::TAB_LEADER_DOT, 'indent' => Converter::cmToTwip(0.7)], 1, 2);
            $this->addFooter($toc, $qrPng, false);

            // ---- 正文 ----
            $section = $word->addSection($margins + ['pageNumberingStart' => 1]);
            $section->addHeader()->addText($title, ['size' => 8, 'color' => '9CA3AF'], ['alignment' => Jc::END, 'borderBottomSize' => 4, 'borderBottomColor' => 'E5E7EB']);
            $this->addFooter($section, $qrPng, true);

            $this->addBody($section, $structure, $meta, $steps);

            $relative ??= 'ai-reports/'.$companyId.'/'.$reportId.'.docx';
            $disk = Storage::disk(self::DISK);
            $disk->makeDirectory(dirname($relative));
            $absolute = $disk->path($relative);

            IOFactory::createWriter($word, 'Word2007')->save($absolute);
        } finally {
            if ($qrPng !== null) {
                @unlink($qrPng);
            }
        }

        return $relative;
    }

    /**
     * 页脚：中间页码（正文节才有），右下角「二维码 + 扫码查看详情」。
     * 二维码所在的页脚在 WebOffice 里由 weboffice-service 的页脚锁保护：每次保存都用登记时的页脚覆盖回去。
     */
    private function addFooter(Section $section, ?string $qrPng, bool $pageNumber): void
    {
        $footer = $section->addFooter();
        $pageStyle = ['size' => 8, 'color' => '6B7280'];

        if ($qrPng === null) {
            if ($pageNumber) {
                $footer->addPreserveText('第 {PAGE} 页', $pageStyle, ['alignment' => Jc::CENTER]);
            }

            return;
        }

        $table = $footer->addTable(['cellMargin' => 0, 'width' => 5000, 'unit' => TblWidth::PERCENT]);
        $table->addRow();
        $table->addCell(3000, ['valign' => 'bottom'])->addText(' ', $pageStyle);
        $middle = $table->addCell(3200, ['valign' => 'bottom']);
        if ($pageNumber) {
            $middle->addPreserveText('第 {PAGE} 页', $pageStyle, ['alignment' => Jc::CENTER]);
        } else {
            $middle->addText(' ', $pageStyle);
        }
        $run = $table->addCell(3000, ['valign' => 'bottom'])->addTextRun(['alignment' => Jc::END]);
        $run->addImage($qrPng, ['width' => Converter::cmToPixel(1.6), 'height' => Converter::cmToPixel(1.6)]);
        $run->addText('　'.QrStamp::TEXT, ['size' => 9, 'color' => '4B5563', 'name' => self::FONT]);
    }

    /**
     * 正文：摘要 → 各章节 → 结论 / 建议 / 口径说明 → 附录 A 报告要求 → 附录 B 数据依据。
     *
     * @param  array<string, mixed>  $structure
     * @param  array<string, mixed>  $meta
     * @param  list<array<string, mixed>>  $steps
     */
    private function addBody(Section $section, array $structure, array $meta, array $steps): void
    {

        $chapter = 0;
        $heading = function (string $text) use (&$chapter): string {
            $chapter++;
            // 模型常常自己带编号（「一、核心指标」「1. 趋势」「第二章 …」），去掉后统一编
            $text = preg_replace('/^\s*(?:第\s*[一二三四五六七八九十\d]+\s*[章节部分篇]|[一二三四五六七八九十]+\s*[、.．:：]|\d+(?:\.\d+)*\s*[、.．:：)）]?|[（(]\s*[一二三四五六七八九十\d]+\s*[）)])\s*/u', '', $text) ?? $text;

            return $this->cnNumber($chapter).'、'.($text !== '' ? $text : '分析');
        };

        if (! empty($structure['summary'])) {
            $section->addTitle($heading('摘要'), 1);
            $this->addMarkdown($section, (string) $structure['summary'], 'Quote');
        }

        foreach ($structure['sections'] ?? [] as $s) {
            $section->addTitle($heading($this->text((string) ($s['heading'] ?? '')) ?: '分析'), 1);
            if (! empty($s['body'])) {
                $this->addMarkdown($section, (string) $s['body']);
            }
            if (! empty($s['table']['columns'])) {
                $this->addTable($section, $s['table']['columns'], $s['table']['rows'] ?? []);
                $section->addTextBreak(0);
            }
        }

        foreach (['conclusions' => '结论', 'suggestions' => '建议', 'caveats' => '口径说明'] as $key => $label) {
            if (empty($structure[$key])) {
                continue;
            }
            $section->addTitle($heading($label), 1);
            foreach ($structure[$key] as $item) {
                $section->addListItemRun(0, null, 'Body')->addText($this->text((string) $item));
            }
        }

        if (! empty($meta['prompt'])) {
            $section->addTitle('附录 A　报告要求', 1);
            $this->addMarkdown($section, (string) $meta['prompt'], 'Quote');
        }

        $queries = array_values(array_filter($steps, static fn (array $s): bool => ($s['status'] ?? '') === 'done' && ! in_array($s['tool'] ?? '', ['list_forms', 'describe_form', 'resolve_time'], true)));
        if ($queries !== []) {
            $section->addTitle('附录 B　数据依据', 1);
            $rows = [];
            foreach ($queries as $i => $q) {
                $rows[] = [(string) ($i + 1), $this->text((string) ($q['title'] ?? '')), $this->describeArgs($q['args'] ?? []), $this->text((string) ($q['summary'] ?? ''))];
            }
            $this->addTable($section, ['#', '查询', '条件', '结果'], $rows, [600, 2400, 4200, 2000]);
        }
    }

    /** 下载用的临时文件路径（每次下载按下载人重新渲染，发完即删） */
    public function downloadPath(int $companyId, int $reportId): string
    {
        return 'ai-reports/'.$companyId.'/tmp/'.$reportId.'-'.bin2hex(random_bytes(6)).'.docx';
    }

    /**
     * 封皮：上方系统名，中部大标题 + 副标题 + 生成信息，底部「报告下载人 / 公司名称 / 下载时间」。
     *
     * @param  array<string, mixed>  $meta
     * @param  array{downloader?:string|null, company?:string|null, downloaded_at?:string|null}  $cover
     */
    private function addCover(Section $section, string $title, array $meta, array $cover): void
    {
        // 系统名太长的多半是会话标题（整句提示词），封皮上不印
        $system = $this->text((string) ($meta['system'] ?? ''));
        if (mb_strlen($system) > 20) {
            $system = '';
        }

        $section->addText($system !== '' ? $system : ' ', ['size' => 12, 'color' => '6B7280'], ['alignment' => Jc::CENTER, 'spaceBefore' => Converter::cmToTwip(1.5), 'spaceAfter' => Converter::cmToTwip(5)]);

        $section->addText($title, ['size' => 30, 'bold' => true, 'color' => '111827', 'name' => self::FONT], ['alignment' => Jc::CENTER, 'spaceAfter' => Converter::pointToTwip(14)]);

        $accent = $section->addTextRun(['alignment' => Jc::CENTER, 'spaceAfter' => Converter::pointToTwip(24)]);
        $accent->addText('────────────', ['size' => 12, 'color' => '1D4ED8']);

        $lines = array_values(array_filter([
            $meta['scope'] ?? null,
            isset($meta['generated_at']) && $meta['generated_at'] !== '' ? '报告生成时间：'.$meta['generated_at'] : null,
        ]));
        foreach ($lines as $line) {
            $section->addText($this->text((string) $line), ['size' => 11, 'color' => '4B5563'], ['alignment' => Jc::CENTER, 'spaceAfter' => Converter::pointToTwip(4)]);
        }

        $downloader = trim((string) ($cover['downloader'] ?? ''));
        $company = trim((string) ($cover['company'] ?? ''));
        $downloadedAt = trim((string) ($cover['downloaded_at'] ?? ''));

        // 底部三行，一行一项：标签 14pt，值带下划线；整块左缩进让它落在页面中部偏左，三行标签自然对齐
        $labelStyle = ['size' => 14, 'color' => '1F2937', 'name' => self::FONT];
        $valueStyle = ['size' => 14, 'color' => '1F2937', 'name' => self::FONT, 'underline' => 'single'];
        $rows = [
            ['报告下载人：', $downloader],
            ['公司名称：　', $company],   // 补一个全角空格，和五个字的「报告下载人」对齐
            ['下载时间：　', $downloadedAt],
        ];
        foreach ($rows as $i => [$label, $value]) {
            $para = $section->addTextRun([
                'indentation' => ['left' => Converter::cmToTwip(4.2)],
                'spaceBefore' => $i === 0 ? Converter::cmToTwip(8) : 0,
                'spaceAfter' => Converter::pointToTwip(14),
            ]);
            $para->addText($label, $labelStyle);
            $para->addText($value !== '' ? '　'.$this->text($value).'　' : self::BLANK, $valueStyle);
        }
    }

    private function cnNumber(int $n): string
    {
        if ($n <= 10) {
            return self::CN_NUM[$n];
        }
        if ($n < 20) {
            return '十'.self::CN_NUM[$n % 10];
        }

        return self::CN_NUM[intdiv($n, 10)].'十'.($n % 10 === 0 ? '' : self::CN_NUM[$n % 10]);
    }

    public function absolutePath(string $relative): string
    {
        return Storage::disk(self::DISK)->path($relative);
    }

    public function exists(string $relative): bool
    {
        return Storage::disk(self::DISK)->exists($relative);
    }

    public function delete(?string $relative): void
    {
        if ($relative !== null && $relative !== '') {
            Storage::disk(self::DISK)->delete($relative);
        }
    }

    /**
     * 轻量 Markdown：段落、无序 / 有序列表、**加粗**、管道表格。够报告用，不追求完整。
     */
    private function addMarkdown(Section $section, string $markdown, string $paragraphStyle = 'Body'): void
    {
        $lines = preg_split('/\r\n|\r|\n/', trim($markdown)) ?: [];
        $paragraph = [];
        $tableBuffer = [];

        $flushParagraph = function () use (&$paragraph, $section, $paragraphStyle): void {
            if ($paragraph === []) {
                return;
            }
            $run = $section->addTextRun($paragraphStyle);
            $this->addInline($run, implode(' ', $paragraph));
            $paragraph = [];
        };
        $flushTable = function () use (&$tableBuffer, $section): void {
            if (count($tableBuffer) < 2) {
                foreach ($tableBuffer as $line) {
                    $this->addInline($section->addTextRun('Body'), $line);
                }
                $tableBuffer = [];

                return;
            }
            $rows = array_values(array_filter(array_map(fn (string $l): array => $this->splitPipes($l), $tableBuffer), static fn (array $r): bool => $r !== [] && ! preg_match('/^:?-{2,}:?$/', $r[0])));
            $columns = array_shift($rows) ?? [];
            if ($columns !== []) {
                $this->addTable($section, $columns, $rows);
            }
            $tableBuffer = [];
        };

        foreach ($lines as $line) {
            $trim = trim($line);

            if (str_starts_with($trim, '|')) {
                $flushParagraph();
                $tableBuffer[] = $trim;

                continue;
            }
            if ($tableBuffer !== []) {
                $flushTable();
            }

            if ($trim === '') {
                $flushParagraph();

                continue;
            }
            if (preg_match('/^#{1,6}\s+(.*)$/u', $trim, $m)) {
                $flushParagraph();
                $section->addTitle($this->text($m[1]), 2);

                continue;
            }
            if (preg_match('/^[-*•]\s+(.*)$/u', $trim, $m)) {
                $flushParagraph();
                $this->addInline($section->addListItemRun(0, null, 'Body'), $m[1]);

                continue;
            }
            if (preg_match('/^\d+[.、)]\s*(.*)$/u', $trim, $m)) {
                $flushParagraph();
                $this->addInline($section->addListItemRun(0, 'Number', 'Body'), $m[1]);

                continue;
            }
            $paragraph[] = $trim;
        }

        if ($tableBuffer !== []) {
            $flushTable();
        }
        $flushParagraph();
    }

    private function addInline(TextRun|ListItemRun $run, string $text): void
    {
        $parts = preg_split('/(\*\*[^*]+\*\*|`[^`]+`)/u', $text, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [$text];
        foreach ($parts as $part) {
            if (str_starts_with($part, '**') && str_ends_with($part, '**')) {
                $run->addText($this->text(substr($part, 2, -2)), ['bold' => true]);
            } elseif (str_starts_with($part, '`') && str_ends_with($part, '`')) {
                $run->addText($this->text(substr($part, 1, -1)), ['name' => 'Consolas', 'color' => '374151']);
            } else {
                $run->addText($this->text($part));
            }
        }
    }

    /**
     * @param  list<string>  $columns
     * @param  list<list<string>>  $rows
     * @param  list<int>|null  $widths  twip
     */
    private function addTable(Section $section, array $columns, array $rows, ?array $widths = null): void
    {
        $count = count($columns);
        if ($count === 0) {
            return;
        }
        $total = 9200;
        $widths ??= array_fill(0, $count, (int) floor($total / $count));

        $table = $section->addTable('Data');
        $table->addRow(null, ['tblHeader' => true]);
        foreach ($columns as $i => $col) {
            $table->addCell($widths[$i] ?? 1500, ['bgColor' => 'E5EDFF', 'valign' => 'center'])
                ->addText($this->text((string) $col), ['bold' => true, 'size' => 9.5], ['alignment' => Jc::CENTER]);
        }
        foreach ($rows as $row) {
            $table->addRow();
            for ($i = 0; $i < $count; $i++) {
                $value = (string) ($row[$i] ?? '');
                $numeric = is_numeric(str_replace([',', '%'], '', $value));
                $table->addCell($widths[$i] ?? 1500, ['valign' => 'center'])
                    ->addText($this->text($value), ['size' => 9.5], ['alignment' => $numeric ? Jc::END : Jc::START]);
            }
        }
    }

    /** @return list<string> */
    private function splitPipes(string $line): array
    {
        $line = trim($line, '| ');

        return array_map('trim', explode('|', $line));
    }

    private function describeArgs(array $args): string
    {
        $parts = [];
        if (! empty($args['time']['start'])) {
            $parts[] = ($args['time']['start']).' ~ '.($args['time']['end'] ?? $args['time']['start']);
        }
        if (! empty($args['metrics'])) {
            $parts[] = implode('、', array_map(static fn ($m): string => ($m['name'] ?? $m['field'] ?? '').'('.($m['aggregation'] ?? 'sum').')', $args['metrics']));
        }
        if (! empty($args['metric'])) {
            $parts[] = ($args['metric']['field'] ?? '').'('.($args['metric']['aggregation'] ?? '').')'.(isset($args['mode']) ? ' '.($args['mode'] === 'last_year' ? '同比' : '环比') : '');
        }
        if (! empty($args['dimensions'])) {
            $parts[] = '按 '.implode('、', array_map(static fn ($d): string => is_array($d) ? (string) ($d['field'] ?? '') : (string) $d, $args['dimensions']));
        }
        if (! empty($args['filters'])) {
            $parts[] = implode('；', array_map(static fn ($f): string => ($f['field'] ?? '').' '.($f['operator'] ?? '').' '.(is_array($f['value'] ?? null) ? implode(',', array_map('strval', $f['value'])) : (string) ($f['value'] ?? '')), $args['filters']));
        }

        return $this->text(implode(' / ', $parts));
    }

    /** 转义交给 PhpWord（Settings::setOutputEscapingEnabled），这里只去掉 XML 不认的控制字符 */
    private function text(string $s): string
    {
        return preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $s) ?? $s;
    }
}
