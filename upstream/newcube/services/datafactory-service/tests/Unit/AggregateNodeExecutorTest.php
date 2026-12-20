<?php

namespace Tests\Unit;

use App\Services\Flow\AggregateNodeExecutor;
use PHPUnit\Framework\TestCase;

class AggregateNodeExecutorTest extends TestCase
{
    public function test_build_sql_group_and_metrics(): void
    {
        $ex = new AggregateNodeExecutor;
        $upstream = 'SELECT `dept` AS `dept`, `salary` AS `salary`, `name` AS `name` FROM `t0`';
        $sql = $ex->buildSql([
            'groupFields' => [
                ['fieldCode' => 'dept', 'fieldName' => '部门', 'fieldType' => 'string', 'sortOrder' => 0],
            ],
            'metrics' => [
                ['fieldCode' => 'salary', 'fieldName' => '工资', 'fieldType' => 'decimal', 'aggregateFunc' => 'sum', 'aliasCode' => 'total_salary', 'aliasName' => '工资总额', 'sortOrder' => 0],
                ['fieldCode' => 'name', 'fieldName' => '姓名', 'fieldType' => 'string', 'aggregateFunc' => 'count', 'aliasCode' => 'cnt', 'aliasName' => '人数', 'sortOrder' => 1],
            ],
        ], $upstream);

        self::assertStringContainsString('GROUP BY `dept`', $sql);
        self::assertStringContainsString('SUM(`salary`) AS `total_salary`', $sql);
        self::assertStringContainsString('COUNT(`name`) AS `cnt`', $sql);
    }

    public function test_build_sql_count_distinct(): void
    {
        $ex = new AggregateNodeExecutor;
        $sql = $ex->buildSql([
            'metrics' => [
                ['fieldCode' => 'uid', 'fieldName' => '用户', 'fieldType' => 'string', 'aggregateFunc' => 'count_distinct', 'aliasCode' => 'uc', 'aliasName' => '去重人数', 'sortOrder' => 0],
            ],
        ], 'SELECT `uid` AS `uid` FROM `x`');

        self::assertStringContainsString('COUNT(DISTINCT `uid`) AS `uc`', $sql);
        self::assertStringNotContainsString('GROUP BY', $sql);
    }

    public function test_build_sql_var_stddev_median(): void
    {
        $ex = new AggregateNodeExecutor;
        $upstream = 'SELECT `dept` AS `dept`, `x` AS `x` FROM `t0`';
        $sql = $ex->buildSql([
            'groupFields' => [
                ['fieldCode' => 'dept', 'fieldName' => '部门', 'fieldType' => 'string', 'sortOrder' => 0],
            ],
            'metrics' => [
                ['fieldCode' => 'x', 'fieldName' => '分数', 'fieldType' => 'decimal', 'aggregateFunc' => 'var_samp', 'aliasCode' => 'vx', 'aliasName' => '方差', 'sortOrder' => 0],
                ['fieldCode' => 'x', 'fieldName' => '分数', 'fieldType' => 'decimal', 'aggregateFunc' => 'stddev_samp', 'aliasCode' => 'sx', 'aliasName' => '标准差', 'sortOrder' => 1],
                ['fieldCode' => 'x', 'fieldName' => '分数', 'fieldType' => 'decimal', 'aggregateFunc' => 'median', 'aliasCode' => 'mx', 'aliasName' => '中位数', 'sortOrder' => 2],
            ],
        ], $upstream);

        self::assertStringContainsString('VAR_SAMP(`x`) AS `vx`', $sql);
        self::assertStringContainsString('STDDEV_SAMP(`x`) AS `sx`', $sql);
        self::assertStringContainsString('GROUP_CONCAT(`x`', $sql);
        self::assertStringContainsString(' AS `mx`', $sql);
    }

    public function test_build_sql_datetime_group_mode(): void
    {
        $ex = new AggregateNodeExecutor;
        $sql = $ex->buildSql([
            'groupFields' => [
                [
                    'fieldCode' => 'pay_time',
                    'fieldName' => '付款时间',
                    'fieldType' => 'datetime',
                    'selectedGroupMode' => '年-月',
                    'sortOrder' => 0,
                ],
            ],
            'metrics' => [
                [
                    'fieldCode' => 'amt',
                    'fieldName' => '金额',
                    'fieldType' => 'decimal',
                    'aggregateFunc' => 'sum',
                    'aliasCode' => 'total_amt',
                    'aliasName' => '金额合计',
                    'sortOrder' => 0,
                ],
            ],
        ], 'SELECT `pay_time` AS `pay_time`, `amt` AS `amt` FROM `t0`');

        self::assertStringContainsString("DATE_FORMAT(`pay_time`, '%Y-%m')", $sql);
        self::assertStringContainsString('GROUP BY DATE_FORMAT(`pay_time`', $sql);
        self::assertStringContainsString('SUM(`amt`) AS `total_amt`', $sql);
    }
}
