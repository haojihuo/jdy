<?php

namespace Tests\Unit;

use App\Services\Flow\OutputPhysicalColumnNaming;
use PHPUnit\Framework\TestCase;

class OutputPhysicalColumnNamingTest extends TestCase
{
    public function test_unique_physical_names_split_duplicate_chinese_labels(): void
    {
        $n = new OutputPhysicalColumnNaming;
        $name = "\u{5546}\u{54c1}\u{540d}\u{79f0}";
        $code = "\u{4ea7}\u{54c1}\u{7f16}\u{7801}";
        $out = $n->uniquePhysicalNames([$name, $code, $name, 'field_1']);

        self::assertSame(['c_0', 'c_1', 'c_2', 'field_1'], $out);
        self::assertCount(4, array_unique($out));
    }

    public function test_label_to_physical_map_keeps_first_duplicate_only(): void
    {
        $n = new OutputPhysicalColumnNaming;
        $name = "\u{5546}\u{54c1}\u{540d}\u{79f0}";
        $map = $n->labelToPhysicalMap([$name, $name, 'field_1']);

        self::assertSame('c_0', $map[$name]);
        self::assertSame('field_1', $map['field_1']);
        self::assertCount(2, $map);
    }
}
