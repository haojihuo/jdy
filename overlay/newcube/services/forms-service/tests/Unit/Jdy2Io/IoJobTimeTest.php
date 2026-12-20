<?php

namespace Tests\Unit\Jdy2Io;

use App\Jdy2Io\IoJobStore;
use Tests\TestCase;

/** FD8 E04 P-02：导入导出记录的时间按北京时间显示（库里是 UTC） */
class IoJobTimeTest extends TestCase
{
    public function test_display_time_converts_utc_to_business_timezone(): void
    {
        config(['app.timezone' => 'UTC', 'jdy2_forms_io.display_timezone' => 'Asia/Shanghai']);
        $this->assertSame('2026-12-10 03:49:00', IoJobStore::displayTime('2026-12-09 19:49:00'));
        $this->assertNull(IoJobStore::displayTime(null));
        $this->assertSame('not a time', IoJobStore::displayTime('not a time'));
        $row = (object) ['id' => 1, 'type' => 'export', 'file_name' => 'a.xlsx', 'total_rows' => 1, 'created_count' => 0, 'updated_count' => 0,
            'skipped_count' => 0, 'failed_count' => 0, 'status' => 'done', 'filter_summary' => '', 'operator_id' => 5,
            'created_at' => '2026-12-09 19:49:00', 'finished_at' => null];
        $this->assertSame('2026-12-10 03:49:00', IoJobStore::present($row)['created_at']);
    }

    public function test_empty_timezone_keeps_raw(): void
    {
        config(['jdy2_forms_io.display_timezone' => '']);
        $this->assertSame('2026-12-09 19:49:00', IoJobStore::displayTime('2026-12-09 19:49:00'));
    }
}
