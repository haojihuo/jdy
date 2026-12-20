<?php

namespace Tests\Hs;

use App\Hs\HsException;
use App\Hs\PlatformClient;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** 平台公共能力（站内信 / 审批）的 SDK 签名：假平台默认成功；控制面回 501 时抛 HsException::isNotImplemented()，业务代码据此容错。 */
class PlatformCapabilitiesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->useFixtureManifest();
    }

    public function test_notify_and_approvals_go_through_internal_channel(): void
    {
        $c = app(PlatformClient::class);

        $id = $c->notify([1, 3], '隐患整改通知', '请在 3 日内整改', ['link' => '/hazards/12', 'level' => 'warn']);
        $this->assertSame('msg-1', $id);
        $this->assertSame([1, 3], $this->sentNotifications[0]['user_ids']);
        $this->assertSame('/hazards/12', $this->sentNotifications[0]['link']);

        $apr = $c->startApproval('hazard_review', ['hazard_id' => 12], 3);
        $this->assertSame('apr-1', $apr);
        $this->assertSame('hazard_review', $this->startedApprovals[0]['flow_key']);

        $tasks = $c->myTasks(3, ['status' => 'todo']);
        $this->assertSame(['items' => [], 'total' => 0, 'page' => 1, 'page_size' => 20], $tasks);

        $c->actTask('T-1', 'approve', ['comment' => '同意']);
        Http::assertSent(fn ($r) => str_ends_with(parse_url($r->url(), PHP_URL_PATH) ?: '', '/approvals/tasks/T-1/act') && $r['action'] === 'approve');
    }

    public function test_not_implemented_from_control_plane_is_a_recognisable_exception(): void
    {
        $this->platformRespond(fn ($r) => str_contains($r->url(), '/internal/v1/notify')
            ? Http::response(['code' => 'HS_NOT_IMPLEMENTED', 'message' => '站内信能力尚未开通', 'scope' => 'platform.messages.send'], 501)
            : null);
        try {
            app(PlatformClient::class)->notify([1], 't', 'c');
            $this->fail('应抛 HsException');
        } catch (HsException $e) {
            $this->assertTrue($e->isNotImplemented());
            $this->assertSame(501, $e->status);
            $this->assertSame('platform.messages.send', $e->detail['scope']);
        }
        // 没开 scope 仍是 403
        $this->platformRespond(fn ($r) => Http::response(['code' => 'HS_SCOPE_DENIED', 'message' => 'x', 'scope' => 'platform.workflow.start'], 403));
        try {
            app(PlatformClient::class)->startApproval('f', [], 1);
            $this->fail('应抛 HsException');
        } catch (HsException $e) {
            $this->assertSame('HS_SCOPE_DENIED', $e->errorCode);
            $this->assertFalse($e->isNotImplemented());
        }
    }
}
