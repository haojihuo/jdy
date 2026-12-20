<?php

namespace Tests\Unit;

use App\Publish\ImportFailure;
use PHPUnit\Framework\TestCase;

/** H2（2026-12-20）：发布失败清单逐条归类，给「继续发布」提示措辞用 */
class H2ImportFailureKindTest extends TestCase
{
    public function test_downstream_outages_are_retryable(): void
    {
        foreach ([
            ['step' => 'data_flows', 'message' => 'Server Error', 'http_status' => 500],
            ['step' => 'data_flows', 'message' => 'x', 'http_status' => 502],
            ['step' => 'data_flows', 'message' => 'x', 'http_status' => 503],
            ['step' => 'data_flows', 'message' => "SQLSTATE[42S22]: Column not found: 1054 Unknown column 'company_id'", 'http_status' => 0],
            ['step' => 'data_flows', 'message' => "SQLSTATE[42S02]: Base table or view not found", 'http_status' => 422],
            ['step' => 'prints', 'message' => 'cURL error 7: Failed to connect to 127.0.0.1 port 9: Connection refused', 'http_status' => 0],
            ['step' => 'flows', 'message' => 'cURL error 28: Operation timed out', 'http_status' => 0],
            ['step' => 'pages', 'message' => 'x', 'http_status' => 429],
        ] as $error) {
            $this->assertSame(ImportFailure::KIND_RETRYABLE, ImportFailure::kindOf($error), json_encode($error));
            $this->assertTrue(ImportFailure::isRetryable($error));
        }
    }

    public function test_other_kinds(): void
    {
        $this->assertSame(ImportFailure::KIND_SOFT, ImportFailure::kindOf(['message' => 'x', 'http_status' => 409, 'remote_code' => ImportFailure::QUOTA_EXCEEDED]));
        $this->assertSame(ImportFailure::KIND_SOFT, ImportFailure::kindOf(['message' => 'x', 'http_status' => 500, 'remote_code' => ImportFailure::SOURCE_EMPTY]));
        $this->assertSame(ImportFailure::KIND_DEPENDENT, ImportFailure::kindOf(['step' => 'pages', 'message' => '报表页「A」对应的报表没有建成，页面里暂时没有数据。', 'http_status' => 0]));
        $this->assertSame(ImportFailure::KIND_NOTICE, ImportFailure::kindOf(['step' => 'data_flows', 'message' => '报表「A」已建好，但定时刷新没配上（Bad Gateway）。', 'http_status' => 502]));
        $this->assertSame(ImportFailure::KIND_NEEDS_FIX, ImportFailure::kindOf(['step' => 'flows', 'message' => '审批节点没有审批人', 'http_status' => 422]));
        $this->assertSame(ImportFailure::KIND_NEEDS_FIX, ImportFailure::kindOf(['step' => 'prints', 'message' => '打印服务不可用', 'remote_code' => null]));
        $this->assertFalse(ImportFailure::isRetryable(['message' => '字段编码重复', 'http_status' => 422]));
    }
}
