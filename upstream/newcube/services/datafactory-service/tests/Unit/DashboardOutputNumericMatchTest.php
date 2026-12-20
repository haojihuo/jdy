<?php

namespace Tests\Unit;

use App\Services\Dashboard\DashboardOutputFilterCompiler;
use App\Services\Flow\FieldTypeToMysql;
use Illuminate\Database\Capsule\Manager as Capsule;
use PHPUnit\Framework\TestCase;

class DashboardOutputNumericMatchTest extends TestCase
{
    public function test_text_not_equal_uses_numeric_expression_without_keeping_nulls(): void
    {
        $capsule = new Capsule;
        $capsule->addConnection([
            'driver' => 'sqlite',
            'database' => ':memory:',
        ]);
        $query = $capsule->getConnection()->table('rows');
        (new DashboardOutputFilterCompiler)->apply($query, [[
            'field_code' => 'text',
            'operator' => 'neq',
            'value' => ['0'],
            'match' => 'number',
        ]], [
            'text' => FieldTypeToMysql::TYPE_TEXT,
        ]);
        $sql = $query->toSql();
        $this->assertStringContainsString('REGEXP', $sql);
        $this->assertStringContainsString('NOT IN', $sql);
        $this->assertStringNotContainsString('is null', strtolower($sql));
    }

    public function test_plain_text_not_equal_still_keeps_nulls(): void
    {
        $capsule = new Capsule;
        $capsule->addConnection([
            'driver' => 'sqlite',
            'database' => ':memory:',
        ]);
        $query = $capsule->getConnection()->table('rows');
        (new DashboardOutputFilterCompiler)->apply($query, [[
            'field_code' => 'text',
            'operator' => 'neq',
            'value' => ['0'],
        ]], [
            'text' => FieldTypeToMysql::TYPE_TEXT,
        ]);
        $sql = strtolower($query->toSql());
        $this->assertStringNotContainsString('regexp', $sql);
        $this->assertStringContainsString('is null', $sql);
    }

    public function test_mysql_numeric_match_hits_stored_rows(): void
    {
        $envFile = dirname(__DIR__, 3).'/forms-service/.env';
        if (! is_file($envFile)) {
            $this->markTestSkipped('没有本地 MySQL 配置');
        }
        $env = file_get_contents($envFile);
        preg_match('/^DB_PASSWORD=(.*)$/m', $env, $match);
        $password = trim($match[1] ?? '');
        try {
            $capsule = new Capsule;
            $capsule->addConnection([
                'driver' => 'mysql',
                'host' => '127.0.0.1',
                'port' => 3306,
                'database' => 'mysql',
                'username' => 'root',
                'password' => $password,
            ]);
            $connection = $capsule->getConnection();
            $connection->getPdo();
        } catch (\Throwable $e) {
            $this->markTestSkipped('本地 MySQL 不可用');
        }

        $connection->statement('CREATE TEMPORARY TABLE filter_num (id varchar(8) primary key, v text null)');
        $rows = [
            ['01', '100'], ['02', '-2.5'], ['03', '0'], ['04', 'ABC'], ['05', ''],
            ['nan', 'NaN'], ['inf', 'Infinity'], ['e16', '1e-16'], ['e308', '1e308'],
            ['e309', '1e309'], ['hex', '0x10'], ['bin', '0b10'], ['oct', '0o10'],
            ['pad', "\t100\n"],
        ];
        foreach ($rows as [$id, $value]) {
            $connection->insert('INSERT INTO filter_num (id, v) VALUES (?, ?)', [$id, $value]);
        }
        $connection->insert('INSERT INTO filter_num (id, v) VALUES (?, ?)', ['nil', null]);

        $query = $connection->table('filter_num');
        (new DashboardOutputFilterCompiler)->apply($query, [[
            'field_code' => 'v',
            'operator' => 'neq',
            'value' => ['0'],
            'match' => 'number',
        ]], [
            'v' => FieldTypeToMysql::TYPE_TEXT,
        ]);
        $sql = $query->toSql();
        $this->assertStringNotContainsString('DECIMAL(65,15)', $sql);
        $ids = $query->orderBy('id')->pluck('id')->all();
        $this->assertSame(['01', '02', 'e16', 'e308', 'pad'], $ids);
    }
}
