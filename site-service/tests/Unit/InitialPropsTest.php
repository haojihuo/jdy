<?php

namespace Tests\Unit;

use App\Site\Catalog\SectionRegistry;
use PHPUnit\Framework\TestCase;

/** 新区块初始参数 = fixture.props 叠加 variant_props[变体]（S3 编辑器同口径） */
class InitialPropsTest extends TestCase
{
    public function test_variant_props_deep_merge_objects_and_replace_lists(): void
    {
        $def = ['fixture' => [
            'props' => ['sticky' => true, 'button' => ['text' => '', 'link' => ''], 'items' => [['t' => 'a'], ['t' => 'b']]],
            'variant_props' => ['center' => ['button' => ['text' => '在线预约'], 'items' => [['t' => 'c']]]],
        ]];
        $this->assertSame(['sticky' => true, 'button' => ['text' => '在线预约', 'link' => ''], 'items' => [['t' => 'c']]],
            SectionRegistry::initialProps($def, 'center'));
        $this->assertSame($def['fixture']['props'], SectionRegistry::initialProps($def, 'plain'));
        $this->assertSame([], SectionRegistry::initialProps(null, 'x'));
    }
}
