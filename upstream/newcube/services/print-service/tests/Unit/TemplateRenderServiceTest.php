<?php

namespace Tests\Unit;

use App\Domain\PrintTemplate\TemplateRenderService;
use Tests\TestCase;

class TemplateRenderServiceTest extends TestCase
{
    public function test_it_renders_root_fields_and_uses_supplied_member_names(): void
    {
        $renderer = new TemplateRenderService;
        $renderer->setMemberNameMap(['7' => '张三']);

        $html = $renderer->render(
            $this->template([
                $this->cell('采购单：'),
                $this->fieldCell('order_no', '采购单号'),
                $this->fieldCell('owner', '采购员'),
            ]),
            ['root_values' => ['order_no' => 'PO-20260811', 'owner' => 7]],
            [
                ['code' => 'order_no', 'type' => 'input'],
                ['code' => 'owner', 'type' => 'member_picker'],
            ],
        );

        $this->assertStringContainsString('采购单：', $html);
        $this->assertStringContainsString('PO-20260811', $html);
        $this->assertStringContainsString('张三', $html);
    }

    public function test_it_expands_legacy_subform_rows(): void
    {
        $renderer = new TemplateRenderService;
        $template = $this->template(
            [
                $this->cell('物料'),
                $this->cell('数量'),
            ],
            [
                $this->fieldCell('sku', '物料'),
                $this->fieldCell('quantity', '数量'),
            ],
        );
        $template['subformRegions'] = [[
            'subformFieldCode' => 'items',
            'dataRowRange' => ['start' => 1, 'end' => 1],
        ]];

        $html = $renderer->render($template, [
            'subform_values' => [
                'items' => [
                    ['sku' => '鼠标', 'quantity' => 2],
                    ['sku' => '键盘', 'quantity' => 3],
                ],
            ],
        ]);

        $this->assertStringContainsString('鼠标', $html);
        $this->assertStringContainsString('键盘', $html);
        $this->assertStringContainsString('>2</td>', $html);
        $this->assertStringContainsString('>3</td>', $html);
    }

    public function test_it_repeats_v2_subform_headers_for_each_configured_page_chunk(): void
    {
        $renderer = new TemplateRenderService;
        $template = $this->template($this->cell('明细区域'));
        $template['subformRegions'] = [[
            'id' => 'detail-region',
            'mode' => 'single',
            'tables' => [['subformFieldId' => 'items', 'isPrimary' => true]],
            'anchorRow' => 1,
            'anchorCol' => 0,
            'spanRows' => 2,
            'spanCols' => 2,
            'cells' => [
                [$this->cell('物料'), $this->cell('数量')],
                [$this->fieldCell('sku', '物料'), $this->fieldCell('quantity', '数量')],
            ],
            'rowHeights' => [24, 24],
            'colWidths' => [100, 100],
            'displayDirection' => 'row',
            'showHeaders' => true,
            'pageBreakMode' => 'maxPerPage',
            'maxPerPage' => 1,
            'repeatHeaderOnNewPage' => true,
        ]];

        $html = $renderer->render($template, [
            'subform_values' => [
                'items' => [
                    ['sku' => 'A', 'quantity' => 1],
                    ['sku' => 'B', 'quantity' => 2],
                ],
            ],
        ]);

        $this->assertSame(2, substr_count($html, '>物料</td>'));
        $this->assertSame(1, substr_count($html, 'page-break-before: always;'));
        $this->assertStringContainsString('>A</td>', $html);
        $this->assertStringContainsString('>B</td>', $html);
    }

    public function test_it_escapes_all_text_and_only_renders_allowlisted_images(): void
    {
        config(['services.print.image_host_allowlist' => ['cdn.example.test']]);
        $renderer = new TemplateRenderService;
        $template = $this->template([
            $this->fieldCell('description', '说明'),
            $this->fieldCell('image', '图片'),
        ]);

        $html = $renderer->render(
            $template,
            ['root_values' => [
                'description' => '<script>alert(1)</script><b>内容</b>',
                'image' => 'https://untrusted.example.test/image.png',
            ]],
            [
                ['code' => 'description', 'type' => 'rich_text'],
                ['code' => 'image', 'type' => 'image_upload'],
            ],
        );

        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;&lt;b&gt;内容&lt;/b&gt;', $html);
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringNotContainsString('<img src="https://untrusted.example.test/image.png"', $html);

        $allowedHtml = $renderer->render(
            $template,
            ['root_values' => [
                'description' => '安全内容',
                'image' => 'https://cdn.example.test/image.png?x=1&y=2',
            ]],
            [
                ['code' => 'description', 'type' => 'rich_text'],
                ['code' => 'image', 'type' => 'image_upload'],
            ],
        );

        $this->assertStringContainsString('src="https://cdn.example.test/image.png?x=1&amp;y=2"', $allowedHtml);
    }

    /**
     * @param  array<int, array<string, mixed>>  ...$rows
     * @return array<string, mixed>
     */
    private function template(array ...$rows): array
    {
        return [
            'cells' => $rows,
            'rowHeights' => array_fill(0, count($rows), 24),
            'colWidths' => [100, 100, 100],
            'merges' => [],
            'paper' => [
                'type' => 'A4',
                'orientation' => 'portrait',
                'margins' => ['top' => 10, 'right' => 10, 'bottom' => 10, 'left' => 10],
            ],
            'printOptions' => ['heightMode' => 'dynamic'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function cell(string $value): array
    {
        return [
            'value' => $value,
            'style' => [],
            'merge' => null,
            'binding' => null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function fieldCell(string $code, string $label): array
    {
        return [
            'value' => "{{{$label}}}",
            'style' => [],
            'merge' => null,
            'binding' => [
                'type' => 'field',
                'fieldCode' => $code,
                'fieldLabel' => $label,
            ],
        ];
    }
}
