<?php

namespace Tests\Unit;

use App\Domain\Forms\FormInstanceService;
use App\Support\FormRichTextValues;
use ReflectionMethod;
use Tests\TestCase;

/** 表单所有写入路径共用的那道处理，会不会清理富文本；普通文字字段不受影响 */
class Jdy2RichWriteTest extends TestCase
{
    private const BAD = '<p>正文</p><img src="/a.png" onerror="x()">';

    private const OK = '<p>正文</p><img src="/a.png">';

    private function schema(): array
    {
        return [
            ['id' => 'f1', 'type' => 'rich_text', 'code' => 'body', 'label' => '正文', 'specialSettings' => ['defaultValue' => self::BAD]],
            ['id' => 'f2', 'type' => 'textarea', 'code' => 'memo', 'label' => '备注', 'specialSettings' => []],
            ['id' => 's1', 'type' => 'subform', 'code' => 'rows', 'label' => '明细', 'specialSettings' => []],
            ['id' => 'c1', 'type' => 'rich_text', 'code' => 'cell', 'label' => '说明', 'parentId' => 's1', 'specialSettings' => []],
        ];
    }

    public function test_every_write_mode_is_cleaned(): void
    {
        $m = new ReflectionMethod(FormInstanceService::class, 'prepareWriteValues');
        $svc = app(FormInstanceService::class);
        foreach (['create', 'update', 'none'] as $mode) {
            [$root, $subs] = $m->invoke($svc, $this->schema(), ['body' => self::BAD, 'memo' => self::BAD], ['s1' => [['cell' => self::BAD]]], $mode);
            $this->assertSame(self::OK, $root['body'], $mode);
            $this->assertSame(self::BAD, $root['memo'], '普通文字原样保存，显示时按文字显示');
            $this->assertSame(self::OK, $subs['s1'][0]['cell'], $mode);
        }
    }

    public function test_default_value_is_cleaned(): void
    {
        $s = FormRichTextValues::cleanDefinition(['fieldSchema' => $this->schema()]);
        $this->assertSame(self::OK, $s['fieldSchema'][0]['specialSettings']['defaultValue']);
        $src = file_get_contents(app_path('Domain/Forms/FormDesignerDefinitionService.php'));
        $this->assertSame(1, substr_count($src, 'FormRichTextValues::cleanDefinition('));
    }
}
