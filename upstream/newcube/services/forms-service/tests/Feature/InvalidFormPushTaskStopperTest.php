<?php

namespace Tests\Feature;

use App\Domain\Forms\MessagePush\InvalidFormPushTaskStopper;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class InvalidFormPushTaskStopperTest extends TestCase
{
    public function test_only_removed_stable_field_keys_are_sent_to_crontab(): void
    {
        $stopper = app(InvalidFormPushTaskStopper::class);
        $old = [
            ['id' => 'field_1', 'code' => 'order_date', 'label' => '下单日期'],
            ['id' => 'field_2', 'code' => 'remark', 'label' => '备注'],
        ];
        $this->assertSame([], $stopper->removedFieldKeys($old, [
            ['id' => 'field_1', 'code' => 'order_date', 'label' => '新的显示名'],
            ['id' => 'field_2', 'code' => 'remark', 'label' => '备注'],
        ]));
        $this->assertSame(['field_1', 'order_date'], $stopper->removedFieldKeys($old, [
            ['id' => 'field_2', 'code' => 'remark', 'label' => '备注'],
        ]));
    }

    public function test_deleted_fields_use_one_scoped_callback_without_listing_tasks(): void
    {
        config(['services.crontab.url' => 'http://crontab.stub']);
        Http::fake(['http://crontab.stub/*' => Http::response([
            'ok' => true, 'disabled' => 2, 'unchanged' => 1, 'skipped' => 3,
        ])]);

        $result = app(InvalidFormPushTaskStopper::class)->stop(
            7, 2, 11, ['field_1', 'order_date'], 'Bearer test-token'
        );
        $this->assertSame(2, $result['stopped']);
        $this->assertSame('', $result['warning']);
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/Api.disablecompanyformtasks')
            && $request->hasHeader('Authorization', 'Bearer test-token')
            && $request['cid'] === 7
            && $request['systemId'] === 2
            && $request['columnId'] === 11
            && $request['deletedFieldKeys'] === ['field_1', 'order_date']
            && ! isset($request['formDeleted']));
    }

    public function test_empty_field_list_never_disables_the_whole_form(): void
    {
        config(['services.crontab.url' => 'http://crontab.stub']);
        Http::fake();

        $result = app(InvalidFormPushTaskStopper::class)->stop(7, 2, 11, [], 'test-token');
        $this->assertSame(0, $result['stopped']);
        Http::assertNothingSent();
    }

    public function test_callback_failure_is_reported_without_claiming_success(): void
    {
        config(['services.crontab.url' => 'http://crontab.stub']);
        Http::fake(['http://crontab.stub/*' => Http::response(['ok' => false, 'disabled' => 1], 200)]);

        $result = app(InvalidFormPushTaskStopper::class)->stop(7, 2, 11, ['field_1'], 'test-token');
        $this->assertSame(0, $result['stopped']);
        $this->assertNotSame('', $result['warning']);
    }
}
