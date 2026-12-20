<?php

namespace Tests\Unit;

use App\Services\DataFactory\DatabaseSchemaService;
use App\Services\DataFactory\DynamicMysqlConnection;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class DatabaseSchemaServiceTest extends TestCase
{
    public function test_map_mysql_types(): void
    {
        $this->assertSame('integer', DatabaseSchemaService::mapMysqlTypeToFieldType('bigint'));
        $this->assertSame('decimal', DatabaseSchemaService::mapMysqlTypeToFieldType('double'));
        $this->assertSame('datetime', DatabaseSchemaService::mapMysqlTypeToFieldType('timestamp'));
        $this->assertSame('string', DatabaseSchemaService::mapMysqlTypeToFieldType('varchar'));
        $this->assertSame('boolean', DatabaseSchemaService::mapMysqlTypeToFieldType('tinyint', 'tinyint(1)'));
        $this->assertSame('integer', DatabaseSchemaService::mapMysqlTypeToFieldType('tinyint', 'tinyint(4)'));
        $this->assertSame('integer', DatabaseSchemaService::mapMysqlTypeToFieldType('tinyint', 'tinyint(10)'));
        $this->assertSame('boolean', DatabaseSchemaService::mapMysqlTypeToFieldType('tinyint', 'tinyint(1) unsigned'));
        $this->assertSame('text', DatabaseSchemaService::mapMysqlTypeToFieldType('longtext', 'longtext'));
        $this->assertSame('json', DatabaseSchemaService::mapMysqlTypeToFieldType('json', 'json'));
        $this->assertSame('time', DatabaseSchemaService::mapMysqlTypeToFieldType('time', 'time'));
    }

    public function test_safe_identifier_rejects_invalid(): void
    {
        $this->expectException(InvalidArgumentException::class);
        DynamicMysqlConnection::assertSafeIdentifier('users;drop', '表名');
    }

    public function test_safe_identifier_allows_chinese_table_name(): void
    {
        DynamicMysqlConnection::assertSafeIdentifier('其他对公付款_20260518164028', '表名');
        $quoted = DynamicMysqlConnection::quoteIdentifier('其他对公付款_20260518164028');
        $this->assertSame('`其他对公付款_20260518164028`', $quoted);
    }

    public function test_safe_identifier_rejects_backtick_in_name(): void
    {
        $this->expectException(InvalidArgumentException::class);
        DynamicMysqlConnection::assertSafeIdentifier('user`evil', '列名');
    }
}
