<?php

namespace Tests\Unit;

use App\Services\Flow\CleanTypeCaster;
use App\Services\Flow\FieldTypeToMysql;
use PHPUnit\Framework\TestCase;

class FieldTypeToMysqlTest extends TestCase
{
    public function test_mysql_mapping_table(): void
    {
        self::assertSame('varchar(255)', FieldTypeToMysql::mysqlType('string'));
        self::assertSame('text', FieldTypeToMysql::mysqlType('text'));
        self::assertSame('decimal(18,4)', FieldTypeToMysql::mysqlType('number'));
        self::assertSame('decimal(18,4)', FieldTypeToMysql::mysqlType('decimal'));
        self::assertSame('bigint', FieldTypeToMysql::mysqlType('integer'));
        self::assertSame('date', FieldTypeToMysql::mysqlType('date'));
        self::assertSame('time', FieldTypeToMysql::mysqlType('time'));
        self::assertSame('datetime', FieldTypeToMysql::mysqlType('datetime'));
        self::assertSame('tinyint(1)', FieldTypeToMysql::mysqlType('boolean'));
        self::assertSame('json', FieldTypeToMysql::mysqlType('json'));
        self::assertSame('json', FieldTypeToMysql::mysqlType('array'));
        self::assertSame('varchar(255)', FieldTypeToMysql::mysqlType('unknown_xyz'));
    }

    public function test_file_inferred_aliases(): void
    {
        self::assertSame('integer', FieldTypeToMysql::normalizeInferredFileType('int'));
        self::assertSame('boolean', FieldTypeToMysql::normalizeInferredFileType('bool'));
        self::assertSame('string', FieldTypeToMysql::normalizeInferredFileType(null));
        self::assertSame('string', FieldTypeToMysql::normalizeInferredFileType(''));
        self::assertSame('number', FieldTypeToMysql::normalizeInferredFileType('decimal'));
    }

    public function test_code_like_forces_string(): void
    {
        $idCard = "\u{8eab}\u{4efd}\u{8bc1}";
        $orderNo = "\u{8ba2}\u{5355}\u{7f16}\u{53f7}";
        $stu = "\u{5b66}\u{53f7}";
        self::assertSame('string', FieldTypeToMysql::applyCodeLikeOverride('integer', $idCard, 'id_no'));
        self::assertSame('string', FieldTypeToMysql::applyCodeLikeOverride('number', $orderNo, $orderNo));
        self::assertSame('string', FieldTypeToMysql::applyCodeLikeOverride('integer', $stu, $stu));
        self::assertSame('integer', FieldTypeToMysql::applyCodeLikeOverride('integer', 'qty', 'qty'));
        self::assertSame('text', FieldTypeToMysql::applyCodeLikeOverride('text', $stu, $stu));
    }

    public function test_comment_strips_backticks(): void
    {
        self::assertSame('name', FieldTypeToMysql::comment('`name`'));
    }

    public function test_cast_for_mysql_invalid_becomes_null(): void
    {
        $c = new CleanTypeCaster;
        self::assertNull($c->castForMysql('abc', 'integer'));
        self::assertNull($c->castForMysql('not-a-date', 'date'));
        self::assertNull($c->castForMysql('nope', 'boolean'));
        self::assertSame(1, $c->castForMysql('true', 'boolean'));
        self::assertSame(0, $c->castForMysql('false', 'boolean'));
        self::assertNull($c->castForMysql('{', 'json'));
        self::assertSame('[1]', $c->castForMysql('[1]', 'json'));
        self::assertNull($c->castForMysql('', 'integer'));
        self::assertSame(0, $c->castForMysql(0, 'integer'));
        self::assertEqualsWithDelta(-3.14, (float) $c->castForMysql('-3.14', 'decimal'), 0.0001);
        self::assertSame('2026-01-02', $c->castForMysql('2026-01-02', 'date'));
        self::assertSame('2026-01-02 15:04:05', $c->castForMysql('2026-01-02 15:04:05', 'datetime'));
        self::assertNull($c->castForMysql('not-a-datetime', 'datetime'));
    }
}
