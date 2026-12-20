<?php

namespace Tests\Unit\Jdy2Billing;

use App\Domain\Auth\SmsSender;
use App\Jdy2Billing\MeteredSmsSender;
use App\Jdy2Billing\PendingUsage;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * jdy2 overlay 新增测试（套餐钱包 C 包）：验证码短信按条记 sms 用量，只记不拦。
 */
class MeteredSmsSenderTest extends TestCase
{
    private const BASE = 'http://billing.test';

    /** @var list<string> */
    public array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['jdy2_billing.enabled' => true, 'jdy2_billing.url' => self::BASE, 'jdy2_billing.token' => 't']);
        @unlink(PendingUsage::path());
    }

    protected function tearDown(): void
    {
        @unlink(PendingUsage::path());
        parent::tearDown();
    }

    private function sender(?int $companyId, bool $fail = false): MeteredSmsSender
    {
        $req = Request::create('/api/v1/auth/sms/send', 'POST');
        if ($companyId !== null) {
            $req->headers->set('X-Company-Id', (string) $companyId);
            $req->headers->set('X-User-Id', '3');
        }
        $this->app->instance('request', $req);
        $test = $this;
        $inner = new class($test, $fail) implements SmsSender
        {
            public function __construct(private $test, private bool $fail) {}

            public function send(string $mobile, string $scene, string $code): void
            {
                if ($this->fail) {
                    throw new \RuntimeException('gateway down');
                }
                $this->test->sent[] = $mobile;
            }
        };

        return new MeteredSmsSender($inner);
    }

    public function test_container_wraps_upstream_sender(): void
    {
        $this->assertInstanceOf(MeteredSmsSender::class, $this->app->make(SmsSender::class));
    }

    public function test_commits_one_sms_after_sending(): void
    {
        Http::fake([self::BASE.'/*' => Http::response(['code' => 'OK', 'message' => 'ok', 'data' => []])]);
        $this->sender(7)->send('13800000000', 'change_password', '123456');

        $this->assertSame(['13800000000'], $this->sent);
        Http::assertSent(fn (ClientRequest $r) => str_ends_with($r->url(), '/commit') && $r['meter'] === 'sms' && $r['qty'] === 1
            && $r['idempotency_key'] === 'sms:'.sha1('7|13800000000|change_password|123456') && ! isset($r['strict'])
            && $r->hasHeader('X-Company-Id', '7') && $r->hasHeader('X-Service-Name', 'users-service'));
    }

    public function test_over_quota_does_not_block_verification_code(): void
    {
        Http::fake([self::BASE.'/*' => Http::response(['code' => 'QUOTA_EXCEEDED', 'message' => 'x', 'data' => ['meter' => 'sms']], 402)]);
        $this->sender(7)->send('13800000000', 'change_password', '123456');
        $this->assertCount(1, $this->sent);
    }

    public function test_no_company_context_is_not_metered(): void
    {
        Http::fake();
        $this->sender(null)->send('13800000000', 'register', '123456');
        Http::assertNothingSent();
    }

    public function test_failed_send_is_not_metered(): void
    {
        Http::fake();
        try {
            $this->sender(7, true)->send('13800000000', 'register', '123456');
        } catch (\RuntimeException) {
        }
        Http::assertNothingSent();
    }

    public function test_billing_down_queues_for_later(): void
    {
        Http::fake(fn () => throw new ConnectionException('down'));
        $this->sender(7)->send('13800000000', 'change_password', '123456');
        $this->assertStringContainsString('"meter":"sms"', (string) file_get_contents(PendingUsage::path()));
    }
}
