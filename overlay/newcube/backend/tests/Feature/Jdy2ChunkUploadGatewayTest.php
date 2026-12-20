<?php

namespace Tests\Feature;

use App\Support\Jdy2\Jdy2DelegationRoutes;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** 大文件分片上传的网关入口（overlay 新增文件）。跑法：php artisan test --filter=Jdy2ChunkUploadGatewayTest */
class Jdy2ChunkUploadGatewayTest extends TestCase
{
    private const ID = '0123456789abcdef0123456789abcdef';

    private const AUTH = ['Authorization' => 'Bearer up', 'Accept' => 'application/json'];

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'tenant.enabled' => false, 'atomic.mode' => 'remote', 'atomic.users_url' => 'http://users.stub',
            'atomic.company_url' => 'http://company.stub', 'atomic.oss_url' => 'http://oss.stub',
        ]);
        Http::fake(function (ClientRequest $r) {
            if (str_contains($r->url(), 'users.stub')) {
                return $r->header('Authorization')[0] === 'Bearer up'
                    ? Http::response(['user_id' => 5, 'company_id' => 12, 'username' => 'ops'], 200)
                    : Http::response(['message' => 'no'], 401);
            }
            if (str_contains($r->url(), 'oss.stub')) {
                return match (true) {
                    str_ends_with($r->url(), '/complete') => Http::response(['id' => 91], 201),
                    str_contains($r->url(), '/parts/') => Http::response(['part' => 2], 200),
                    default => Http::response(['upload_id' => self::ID, 'part_size' => 8388608, 'parts' => 2], 201),
                };
            }

            return Http::response(['message' => 'down'], 500);
        });
    }

    private function assertOss(string $path, callable $check): void
    {
        Http::assertSent(fn (ClientRequest $r): bool => $r->url() === 'http://oss.stub/api/v1/oss/uploads'.$path
            && $r->hasHeader('X-Company-Id', '12') && $r->hasHeader('X-User-Id', '5') && $check($r));
    }

    public function test_steps_are_forwarded_with_the_signed_in_identity(): void
    {
        // 请求体、请求头里伪造的企业都不起作用
        $this->postJson('/api/v1/oss/uploads', ['filename' => 'a.zip', 'size' => 9, 'enterprise_id' => 99], self::AUTH + ['X-Company-Id' => '99'])
            ->assertStatus(201)->assertJsonPath('upload_id', self::ID);
        $this->assertOss('', fn (ClientRequest $r): bool => $r['filename'] === 'a.zip' && ! isset($r['enterprise_id']));

        $this->post('/api/v1/oss/uploads/'.self::ID.'/parts/2', ['part' => UploadedFile::fake()->createWithContent('p', 'part-body')], self::AUTH)->assertOk();
        $this->assertOss('/'.self::ID.'/parts/2', fn (ClientRequest $r): bool => str_contains($r->body(), 'part-body'));

        $this->postJson('/api/v1/oss/uploads/'.self::ID.'/complete', [], self::AUTH)->assertStatus(201)->assertJsonPath('id', 91);
        $this->deleteJson('/api/v1/oss/uploads/'.self::ID, [], self::AUTH)->assertStatus(201);
        $this->assertOss('/'.self::ID, fn (ClientRequest $r): bool => $r->method() === 'DELETE');
    }

    public function test_needs_login_and_a_valid_id(): void
    {
        $this->postJson('/api/v1/oss/uploads', ['filename' => 'a.zip', 'size' => 9])->assertStatus(401);
        $this->postJson('/api/v1/oss/uploads/'.self::ID.'/complete', [], ['Authorization' => 'Bearer x', 'Accept' => 'application/json'])->assertStatus(401);
        $this->postJson('/api/v1/oss/uploads/..%2Ffiles/complete', [], self::AUTH)->assertStatus(400)->assertJsonPath('code', 'BAD_PATH'); // S13-1：最前面就拒绝
        config(['jdy2_guard.path_hygiene' => 'off']); // 关掉最前面那道，原来的守卫自己也要拒绝
        $this->postJson('/api/v1/oss/uploads/..%2Ffiles/complete', [], self::AUTH)->assertStatus(404);
        config(['jdy2_guard.path_hygiene' => 'enforce']);
        $this->postJson('/api/v1/oss/uploads/'.self::ID.'/parts/1', [], self::AUTH)->assertStatus(422);
        Http::assertNotSent(fn (ClientRequest $r): bool => str_contains($r->url(), 'oss.stub'));
    }

    public function test_same_guards_as_the_single_upload(): void
    {
        $of = fn (string $uri): array => collect(app('router')->getRoutes()->getRoutes())
            ->first(fn ($r) => $r->uri() === $uri && in_array('POST', $r->methods(), true))->gatherMiddleware();
        $single = $of('api/v1/oss/files');
        foreach (['api/v1/oss/uploads', 'api/v1/oss/uploads/{uploadId}/parts/{n}', 'api/v1/oss/uploads/{uploadId}/complete'] as $uri) {
            $this->assertSame([], array_diff($single, $of($uri)), $uri);
        }
    }

    public function test_delegation_can_upload_and_remembers_the_file(): void
    {
        $decide = fn (string $method, string $path, string $mode): array => Jdy2DelegationRoutes::decide(Request::create('/api/v1/'.$path, $method), $path, ['mode' => $mode]);
        foreach (['production', 'sandbox'] as $mode) {
            foreach ([['POST', 'oss/uploads'], ['POST', 'oss/uploads/'.self::ID.'/parts/3'], ['POST', 'oss/uploads/'.self::ID.'/complete'], ['DELETE', 'oss/uploads/'.self::ID]] as [$m, $p]) {
                $this->assertSame('allow', $decide($m, $p, $mode)['decision'], "$mode $p");
            }
            $this->assertSame('deny', $decide('GET', 'oss/uploads/'.self::ID, $mode)['decision']);
        }
        $this->assertSame('oss_upload', $decide('POST', 'oss/uploads/'.self::ID.'/complete', 'production')['check'] ?? null);
        $this->assertArrayNotHasKey('check', $decide('POST', 'oss/uploads', 'production'));
    }
}
