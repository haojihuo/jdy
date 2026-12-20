<?php

namespace Tests\Feature;

use App\Services\SystemApps\DeletedFormPushTaskStopper;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class DeletedFormPushTaskStopperTest extends TestCase
{
    public function test_each_deleted_form_uses_a_scoped_crontab_callback(): void
    {
        config(['atomic.crontab_url' => 'http://crontab.stub']);
        Http::fake(fn (Request $request) => Http::response([
            'ok' => true,
            'disabled' => $request['columnId'] === 11 ? 2 : 1,
            'unchanged' => 0,
            'skipped' => 3,
        ]));

        $result = app(DeletedFormPushTaskStopper::class)->stop(7, 2, [11, 12, 11], 'fake-token');
        $this->assertSame(3, $result['stopped']);
        $this->assertSame([], $result['failed_column_ids']);
        Http::assertSentCount(2);
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/Api.disablecompanyformtasks')
            && $request->hasHeader('Authorization', 'Bearer fake-token')
            && $request['cid'] === 7
            && $request['systemId'] === 2
            && $request['columnId'] === 11
            && $request['formDeleted'] === true);
    }

    public function test_failed_column_is_reported_without_guessing_task_ids(): void
    {
        config(['atomic.crontab_url' => 'http://crontab.stub']);
        Http::fake(fn (Request $request) => Http::response(
            $request['columnId'] === 11
                ? ['ok' => true, 'disabled' => 1]
                : ['ok' => false, 'disabled' => 2],
            200
        ));

        $result = app(DeletedFormPushTaskStopper::class)->stop(7, 2, [11, 12], 'fake-token');
        $this->assertSame(1, $result['stopped']);
        $this->assertSame([12], $result['failed_column_ids']);
        $this->assertSame([], $result['failed_task_ids']);
        $this->assertNotSame('', $result['warning']);
    }

    public function test_pool_connection_failure_marks_chunk_unconfirmed(): void
    {
        config(['atomic.crontab_url' => 'http://crontab.stub']);
        Http::fake(function (Request $request) {
            if ($request['columnId'] === 12) {
                throw new ConnectionException('timeout');
            }

            return Http::response(['ok' => true, 'disabled' => 1]);
        });

        $result = app(DeletedFormPushTaskStopper::class)->stop(7, 2, [11, 12], 'fake-token');
        $this->assertSame(0, $result['stopped']);
        $this->assertSame([11, 12], $result['failed_column_ids']);
        $this->assertNotSame('', $result['warning']);
    }
}
