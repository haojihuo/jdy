<?php

namespace Tests\Feature;

use App\Site\Leads\LeadService;
use App\Site\Models\Site;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

/** 同一次留言只写一条：表单服务慢 / 断线 / 访客再点一次 / 补写任务，都不重复。 */
class SiteLeadOnceTest extends TestCase
{
    use SiteCoreSupport;

    /** @var array<string, string> 防重复键 => 记录号（照 forms-service 的 Jdy2InstanceIdempotency 回包） */
    private array $made = [];

    /** @var list<string> 每次写表单带的键 */
    private array $keys = [];

    /** ok / slow（写成了但对方没等到）/ down / reject / busy / uncertain */
    private string $mode = 'ok';

    private function site(): Site
    {
        $this->fakePlatform($this->rows(2));
        [, $config] = $this->openSite(101);
        $this->saveConfig($this->richConfig($config), 101)->assertOk();
        $this->publish(101)->assertStatus(201);
        $site = Site::query()->where('company_id', 101)->firstOrFail();
        Http::swap(new Factory);
        Http::fake(['*' => function (HttpRequest $r) {
            if (str_ends_with($r->url(), '/publish')) {
                return Http::response(['id' => 1, 'definition_id' => 9]);
            }
            if ($r->method() !== 'POST' || ! str_ends_with($r->url(), '/forms/instances')) {
                return Http::response(['status' => 'active']);
            }
            $k = $r->header('Idempotency-Key')[0] ?? '';
            $this->keys[] = $k;
            if ($this->mode === 'down') {
                return Http::response(['message' => 'down'], 503);
            }
            if ($this->mode === 'reject') {
                return Http::response(['message' => 'invalid'], 422);
            }
            if ($this->mode === 'busy' || $this->mode === 'uncertain') {
                return Http::response(['code' => $this->mode === 'busy' ? 'IDEMPOTENCY_IN_PROGRESS' : 'IDEMPOTENCY_UNCERTAIN'], 409);
            }
            if ($k !== '' && isset($this->made[$k])) {
                return Http::response(['replayed' => true, 'mongo_instance_id' => $this->made[$k]]);
            }
            $id = 'm'.(count($this->made) + 1);
            $this->made[$k !== '' ? $k : 'nokey'.$id] = $id;
            if ($this->mode === 'slow') {
                throw new ConnectionException('timed out');
            }

            return Http::response(['mongo_instance_id' => $id], 201);
        }]);

        return $site;
    }

    private function send(Site $site, string $msg = '要报价'): \Illuminate\Testing\TestResponse
    {
        RateLimiter::clear('site-lead-m:'.hash_hmac('sha256', '10.1.0.9', (string) config('app.key')));

        return $this->postJson("/site-api/v1/s/{$site->public_key}/leads", ['fields' => ['name' => '张三', 'phone' => '13800000000', 'message' => $msg]], ['REMOTE_ADDR' => '10.1.0.9']);
    }

    private function retry(): array
    {
        DB::table('site_leads_log')->update(['updated_at' => now()->subMinutes(2)]);

        return app(LeadService::class)->retryPending();
    }

    public function test_slow_form_tells_visitor_ok_and_writes_once(): void
    {
        $site = $this->site();
        $this->mode = 'slow';
        $this->send($site)->assertOk()->assertJsonPath('data.status', 'pending');
        $this->send($site)->assertOk();   // 访客再点一次
        $this->assertCount(1, $this->keys);
        $this->mode = 'ok';
        $this->assertSame(1, $this->retry()['ok']);
        $this->assertCount(1, $this->made);
        $this->assertSame($this->keys[0], $this->keys[1]);
        $row = DB::table('site_leads_log')->sole();
        $this->assertSame(['ok', 'm1', null], [$row->status, $row->form_instance_id, $row->payload_enc]);
        $this->send($site)->assertOk();
        $this->assertCount(1, $this->made);
        $this->send($site, '另一件事')->assertOk();   // 内容不同就是新的一条
        $this->assertCount(2, $this->made);
    }

    public function test_form_down_or_busy_waits_then_writes_once(): void
    {
        $site = $this->site();
        $this->mode = 'down';
        $this->send($site)->assertOk()->assertJsonPath('data.status', 'pending');
        $this->mode = 'busy';
        $this->assertSame(1, $this->retry()['waiting']);
        $this->mode = 'ok';
        $this->assertSame(1, $this->retry()['ok']);
        $this->assertCount(1, $this->made);
        $this->assertCount(1, array_unique($this->keys));
    }

    public function test_rejected_then_click_again_reuses_same_row(): void
    {
        $site = $this->site();
        $this->mode = 'reject';
        $this->send($site)->assertStatus(424);
        $this->send($site)->assertStatus(424);
        $this->assertSame(1, DB::table('site_leads_log')->count());
        $this->mode = 'ok';
        $this->send($site)->assertOk();
        $this->assertSame('ok', DB::table('site_leads_log')->sole()->status);
        $this->assertCount(1, $this->made);
    }

    public function test_uncertain_waits_for_admin_and_is_not_rewritten_automatically(): void
    {
        $site = $this->site();
        $this->mode = 'down';
        $this->send($site)->assertOk();
        $this->mode = 'uncertain';
        $this->assertSame(1, $this->retry()['failed']);
        $this->mode = 'ok';
        $n = count($this->keys);
        $this->assertSame(0, array_sum($this->retry()));
        $this->send($site)->assertOk();
        $this->assertCount($n, $this->keys);
        $u = app(LeadService::class)->undelivered($site);
        $this->assertStringContainsString('先到表单里核对', $u['items'][0]['reason']);
        $this->assertSame('ok', app(LeadService::class)->retryOne($site, $u['items'][0]['id'])['status']);
        $this->assertNotSame($this->keys[0], end($this->keys));
    }

    public function test_double_click_waits_for_first(): void
    {
        $site = $this->site();
        $h = hash('sha256', hash_hmac('sha256', '10.1.0.9', (string) config('app.key')).json_encode(['message' => '要报价', 'name' => '张三', 'phone' => '13800000000'], JSON_UNESCAPED_UNICODE));
        $lock = \Illuminate\Support\Facades\Cache::lock('site-lead-once:'.$site->id.':'.$h, 10);
        $this->assertTrue($lock->get());
        $this->send($site)->assertStatus(503);
        $this->assertSame([], $this->keys);
        $lock->release();
        $this->send($site)->assertOk();
        $this->assertCount(1, $this->made);
    }

    /** 两个补写同时来：一个写成了，另一个晚到的失败不能把状态改回去；已写成的不再投 */
    public function test_late_failure_does_not_undo_success(): void
    {
        $site = $this->site();
        $this->mode = 'down';
        $this->send($site)->assertOk();
        $row = DB::table('site_leads_log')->sole();
        $this->mode = 'ok';
        $svc = app(LeadService::class);
        $deliver = new \ReflectionMethod($svc, 'deliver');
        $values = json_decode(\Illuminate\Support\Facades\Crypt::decryptString($row->payload_enc), true);
        $lead = ['system_id' => 1, 'column_id' => 1];
        Http::swap(new Factory);
        Http::fake(['*' => function (HttpRequest $r) use ($row) {
            if (str_ends_with($r->url(), '/publish')) {
                return Http::response(['id' => 1, 'definition_id' => 9]);
            }
            DB::table('site_leads_log')->where('id', $row->id)->update(['status' => 'ok', 'payload_enc' => null, 'form_instance_id' => 'm1', 'reason' => null]);

            return Http::response(['message' => 'down'], 503);
        }]);
        $deliver->invoke($svc, $site, $lead, $row->id, $values);
        $now = DB::table('site_leads_log')->sole();
        $this->assertSame(['ok', 'm1', null], [$now->status, $now->form_instance_id, $now->reason]);
        Http::swap(new Factory);
        Http::fake(['*' => Http::response(['status' => 'active'])]);
        $this->assertSame('ok', $deliver->invoke($svc, $site, $lead, $row->id, $values));
        Http::assertNothingSent();
    }
}
