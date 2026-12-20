<?php

namespace Tests\Modules\Core;

use App\Modules\Core\Services\Notifier;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * 站内通知发送：对着收件箱接口的真代码（server/crontab-patches/partner-notify-files）测，不自己编应答。
 * 起因：正式站 2026-12-08 ~ 12-12 有 28 条站内通知全部「HTTP 400」，库里看不出为什么，而且明知会被拒还重试了 3 次。
 */
class NotifyDeliveryTest extends CoreTestCase
{
    /** 收件箱里落了哪些消息 */
    private array $inbox = [];

    /** 设成闭包就先于真接口应答：fn (array $payload, \Closure $real) => Response */
    private ?\Closure $intercept = null;

    private string $runtime = '';

    protected function setUp(): void
    {
        parent::setUp();
        $file = base_path('../server/crontab-patches/partner-notify-files/configs/jdy2_partner_notify.php');
        if (! is_file($file)) {
            $this->markTestSkipped('没有收件箱接口源码（只部署了 partner-service）');
        }
        require_once $file;
        $this->inbox = [];
        $this->runtime = sys_get_temp_dir().'/ptn-notify-'.bin2hex(random_bytes(4));
        $GLOBALS['jdy2_partner_notify_config_override'] = ['token' => '', 'internal_token' => 'test-service-token', 'runtime_dir' => $this->runtime];
        $GLOBALS['jdy2_partner_notify_inserter'] = function (array $meta) {
            $this->inbox[] = $meta;

            return count($this->inbox);
        };
        $GLOBALS['jdy2_partner_notify_publisher'] = fn () => true;
        config(['partner.notify.inbox_url' => 'http://crontab.test/web/jdy2_partner_notify.php', 'partner.notify.internal_service_token' => 'test-service-token']);
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['crontab.test/*' => function (HttpRequest $r) {
            $real = function () use ($r) {
                [$status, $body] = $this->receive($r->body(), $r->header('X-Internal-Service-Token')[0] ?? '');

                return Http::response($body, $status);
            };

            return $this->intercept ? ($this->intercept)($r->data(), $real) : $real();
        }]);
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['jdy2_partner_notify_config_override'], $GLOBALS['jdy2_partner_notify_inserter'], $GLOBALS['jdy2_partner_notify_publisher']);
        // setUp 里跳过用例时 runtime 还是空串，glob('/*') 会列出系统根目录并删掉 /bin 链接（2026-12-15 开发服务器因此登不上），所以只清自己建的临时目录
        if (str_starts_with($this->runtime, sys_get_temp_dir().'/ptn-notify-') && is_dir($this->runtime)) {
            foreach (glob($this->runtime.'/*') ?: [] as $f) {
                unlink($f);
            }
            rmdir($this->runtime);
        }
        parent::tearDown();
    }

    private function receive(string $raw, string $token = 'test-service-token'): array
    {
        return \jdy2_partner_notify_handle(['REQUEST_METHOD' => 'POST', 'HTTP_X_INTERNAL_SERVICE_TOKEN' => $token], $raw);
    }

    /** 正式站 28 条失败记录的全部 8 种样子：事件、当时的标题 / 正文 / 链接、接口拒收的原因、出现次数 */
    private static function prodFailures(): array
    {
        return [
            ['flow.notify', '合作伙伴申请已通过', '恭喜，您已成为基础合作伙伴。', 'partner-join?no=PA261208163044ZDNEUU', 'invalid_link', 1],
            ['membership.activated', '合作伙伴已开通', '「合作伙伴·基础合作伙伴」已开通，有效期：长期。', 'partner-center_memberships?id=2', 'invalid_link', 3],
            ['flow.approved', 'flow.approved', '', 'partner-join?no=PA261208163044ZDNEUU', 'title_and_content_required', 1],
            ['coop.profile_review_result', 'coop.profile_review_result', '', '/partner-center/profile', 'title_and_content_required', 3],
            ['score.tag_granted', '获得标签「新晋伙伴」', '入驻 90 天内', 'partner-center_score', 'invalid_link', 2],
            ['coop.new_lead_assigned', 'coop.new_lead_assigned', '', '/partner-center/pool?tab=new', 'title_and_content_required', 9],
            ['coop.new_lead_recalled', 'coop.new_lead_recalled', '', '/partner-center/pool', 'title_and_content_required', 8],
            ['coop.directory_status_changed', 'coop.directory_status_changed', '', '/partner-center/profile', 'title_and_content_required', 1],
        ];
    }

    private function row(array $over = []): int
    {
        return (int) DB::table('pt_notify_outbox')->insertGetId($over + [
            'event' => 'coop.accepted', 'channel' => 'inbox', 'company_id' => 100, 'user_id' => 10, 'title' => '服务商已接受合作', 'content' => '已接受', 'link' => '/x',
            'vars' => '{}', 'merged_count' => 1, 'status' => 'PENDING', 'tries' => 0, 'next_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function dispatchNow(): void
    {
        $this->artisan('partner:notify-dispatch')->assertSuccessful();
    }

    /** 重现：当时的内容原样发给收件箱接口，28 条全部 400，原因只有两种（链接不以 / 开头、正文为空） */
    public function test_reproduces_the_28_production_failures(): void
    {
        $n = 0;
        foreach (self::prodFailures() as [$event, $title, $content, $link, $error, $count]) {
            [$status, $body] = $this->receive(json_encode(['company_id' => 12, 'user_id' => 1, 'title' => $title, 'content' => $content, 'link' => $link]));
            $this->assertSame([400, $error], [$status, $body['error']], $event);
            $n += $count;
        }
        $this->assertSame(28, $n);
        $this->assertSame([], $this->inbox);
    }

    /** 同样的事件、同样的调用参数，用现在的代码发：全部送达 */
    public function test_same_events_are_delivered_by_current_code(): void
    {
        foreach (self::prodFailures() as $i => [$event, $title, $content, $link]) {
            $vars = $content !== '' ? ['title' => $title, 'content' => $content] : [];
            app(Notifier::class)->notify($event, [['company_id' => 12, 'user_id' => 1]], $vars + ['link' => $link, 'ref' => 'r'.$i, 'role_name' => '合作伙伴', 'plan_name' => '基础', 'expires_at' => '长期', 'membership_id' => 2]);
        }
        $this->dispatchNow();
        $this->assertSame(['SENT'], DB::table('pt_notify_outbox')->distinct()->pluck('status')->all());
        $this->assertCount(8, $this->inbox);
        foreach ($this->inbox as $m) {
            $this->assertNotSame('', $m['content']);
            $this->assertSame('/', $m['actionUrl'][0]);
        }
    }

    /** 部署前就排在队里的老记录（正文空、标题是事件码、链接是旧写法）重新发送时也要补齐 */
    public function test_legacy_rows_are_repaired_on_send(): void
    {
        foreach (self::prodFailures() as [$event, $title, $content, $link]) {
            $this->row(['event' => $event, 'title' => $title, 'content' => $content, 'link' => $link]);
        }
        $this->dispatchNow();
        $this->assertSame(8, DB::table('pt_notify_outbox')->where('status', 'SENT')->count());
        foreach ($this->inbox as $m) {
            $this->assertDoesNotMatchRegularExpression('/^[a-z]+\.[a-z_]+$/', $m['title']);
            $this->assertNotSame('', $m['content']);
        }
    }

    /** 内容被拒收：一次就停，原因写中文，并留下接口给的错误码 */
    public function test_rejected_content_stops_at_once_with_readable_reason(): void
    {
        $this->intercept = fn () => Http::response(['ok' => false, 'error' => 'invalid_link'], 400);
        $id = $this->row();
        $this->dispatchNow();
        $r = DB::table('pt_notify_outbox')->find($id);
        $this->assertSame(['FAILED', 1], [$r->status, (int) $r->tries]);
        $this->assertStringContainsString('链接', $r->error);
        $this->assertStringContainsString('HTTP 400 invalid_link', $r->error);
        $this->travel(1)->days();
        $this->dispatchNow();
        $this->assertSame(1, (int) DB::table('pt_notify_outbox')->find($id)->tries);
    }

    /** 临时故障（消息中心重启、写库失败、口令没配好）：隔 1、5、15、60、180 分钟再试，恢复后送达 */
    public function test_temporary_failures_are_retried_until_recovered(): void
    {
        $this->intercept = fn () => Http::response(['ok' => false, 'error' => 'insert_failed'], 500);
        $id = $this->row();
        foreach ([1, 5, 15, 60, 180] as $i => $minutes) {
            $this->dispatchNow();
            $r = DB::table('pt_notify_outbox')->find($id);
            $this->assertSame(['PENDING', $i + 1], [$r->status, (int) $r->tries]);
            $this->assertStringContainsString('HTTP 500', $r->error);
            $this->travel($minutes - 1)->minutes();
            $this->dispatchNow();
            $this->assertSame($i + 1, (int) DB::table('pt_notify_outbox')->find($id)->tries, '没到点不重试');
            $this->travel(61)->seconds();
        }
        $this->intercept = null;
        $this->dispatchNow();
        $r = DB::table('pt_notify_outbox')->find($id);
        $this->assertSame(['SENT', null], [$r->status, $r->error]);
        $this->assertCount(1, $this->inbox);
    }

    public function test_gives_up_after_last_retry(): void
    {
        $this->intercept = fn () => throw new ConnectionException('cURL error 7: Failed to connect to 10.0.0.9 port 80');
        $id = $this->row();
        for ($i = 0; $i < 8; $i++) {
            $this->dispatchNow();
            $this->travel(4)->hours();
        }
        $r = DB::table('pt_notify_outbox')->find($id);
        $this->assertSame(['FAILED', 6], [$r->status, (int) $r->tries]);
        $this->assertStringContainsString('连不上消息中心', $r->error);
        $this->assertStringNotContainsString('10.0.0.9', $r->error);
    }

    /** 消息已经写进收件箱但应答丢了：重试不能让人收到两条 */
    public function test_retry_after_lost_response_does_not_duplicate(): void
    {
        $this->intercept = function ($data, $real) {
            $real();
            throw new ConnectionException('timeout');
        };
        $id = $this->row();
        $this->dispatchNow();
        $this->assertCount(1, $this->inbox);
        $this->intercept = null;
        $this->travel(2)->minutes();
        $this->dispatchNow();
        $this->assertSame('SENT', DB::table('pt_notify_outbox')->find($id)->status);
        $this->assertCount(1, $this->inbox);
    }

    /** 补发命令：默认只看不动；过期的、对方已收到同样内容的不补；确认后才放回队列 */
    public function test_requeue_command_skips_stale_and_already_received(): void
    {
        $fail = ['status' => 'FAILED', 'tries' => 3, 'error' => 'HTTP 400'];
        $old = $this->row($fail + ['created_at' => now()->subDays(3)]);
        $dup = $this->row($fail + ['event' => 'coop.frozen', 'title' => 'coop.frozen', 'content' => '']);
        $this->row(['event' => 'coop.frozen', 'title' => '合作已冻结', 'status' => 'SENT']);
        $fresh = $this->row($fail + ['event' => 'coop.ended', 'title' => 'coop.ended', 'content' => '', 'link' => 'partner-center_coop']);
        $sent = $this->row(['event' => 'coop.disputed', 'status' => 'SENT']);
        $ids = [$old, $dup, $fresh, $sent];

        $this->artisan('partner:notify-requeue', ['ids' => $ids])->assertSuccessful();
        $this->assertSame(3, DB::table('pt_notify_outbox')->where('status', 'FAILED')->count(), '默认只预览');

        $this->artisan('partner:notify-requeue', ['ids' => $ids, '--execute' => true])->assertSuccessful();
        $this->assertSame(['FAILED', 'FAILED', 'PENDING', 'SENT'], array_map(fn ($i) => DB::table('pt_notify_outbox')->find($i)->status, $ids));
        $this->dispatchNow();
        $this->assertSame('SENT', DB::table('pt_notify_outbox')->find($fresh)->status);
        $this->assertCount(1, $this->inbox);
        $this->assertSame('合作已结束', $this->inbox[0]['title']);
        $this->assertSame('/partner-center/coop', $this->inbox[0]['actionUrl']);
    }
}
