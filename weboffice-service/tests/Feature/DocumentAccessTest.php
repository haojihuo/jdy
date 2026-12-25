<?php

namespace Tests\Feature;

use App\Models\WebOfficeToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** 在线文档谁能看谁能改（S06-3）。7 号企业：42 创建人、43 同事、44 普通管理员、45 企业超管 */
class DocumentAccessTest extends TestCase
{
    use RefreshDatabase;

    private const GW_TOKEN = 'test-only-gateway-token';

    private const REV = 'b1946ac92492d2347c6235b4d2611184';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config(['weboffice.access_mode' => 'enforce']);
    }

    private function as(int $user): array
    {
        $h = ['X-Company-Id' => '7', 'X-User-Id' => (string) $user, 'X-Gateway-Internal-Token' => self::GW_TOKEN, 'Accept' => 'application/json'];

        return $h + ($user === 44 ? ['X-User-Is-Admin' => '1'] : []) + ($user === 45 ? ['X-User-Is-Admin' => '1', 'X-User-Is-Super-Admin' => '1'] : []);
    }

    private function register(int $user, string $key = 'ai-report:3', string $rev = self::REV, string $body = 'mine'): array
    {
        return $this->call('POST', '/api/v1/weboffice/documents', ['key' => $key, 'source_rev' => $rev], [],
            ['file' => UploadedFile::fake()->createWithContent('a.docx', "PK\x03\x04".$body)], $this->transformHeadersToServerVars($this->as($user)))->assertCreated()->json('data');
    }

    public function test_only_creator_and_super_admin_by_default(): void
    {
        $doc = $this->register(42);
        $url = '/api/v1/weboffice/documents/'.$doc['file_id'];
        foreach ([43, 44] as $u) {
            $this->getJson('/api/v1/weboffice/documents', $this->as($u))->assertOk()->assertJsonCount(0, 'data');
            $this->getJson($url, $this->as($u))->assertStatus(404);
            $this->get($url.'/download', $this->as($u))->assertStatus(404);
            $this->postJson($url.'/token', [], $this->as($u))->assertStatus(404);
            $this->deleteJson($url, [], $this->as($u))->assertStatus(404);
            $this->getJson($url.'/grants', $this->as($u))->assertStatus(404);
        }
        foreach ([42, 45] as $u) {
            $this->getJson('/api/v1/weboffice/documents', $this->as($u))->assertOk()->assertJsonCount(1, 'data');
            $this->postJson($url.'/token', [], $this->as($u))->assertOk()->assertJsonPath('data.token.can_edit', true);
        }
        // 没验过口令的超管标记不算
        $this->getJson($url, ['X-Gateway-Internal-Token' => 'wrong'] + $this->as(45))->assertStatus(404);
    }

    public function test_sharing_and_taking_it_back(): void
    {
        $doc = $this->register(42);
        $url = '/api/v1/weboffice/documents/'.$doc['file_id'];
        $this->putJson($url.'/grants', ['user_ids' => [43], 'can_edit' => true], $this->as(42))->assertOk()->assertJsonPath('data.0.user_id', 43);
        $this->postJson($url.'/token', [], $this->as(43))->assertOk()->assertJsonPath('data.token.can_edit', true);
        $this->getJson($url, $this->as(43))->assertOk()->assertJsonPath('data.dedupe_key', null);
        // 被分享的人不能再分享、不能删
        $this->putJson($url.'/grants', ['user_ids' => [46], 'can_edit' => false], $this->as(43))->assertStatus(403);
        $this->deleteJson($url, [], $this->as(43))->assertStatus(403);

        $this->putJson($url.'/grants', ['user_ids' => [43], 'can_edit' => false], $this->as(42))->assertOk();
        $this->assertSame(0, WebOfficeToken::query()->where('user_id', 43)->count(), '改成只读后旧的编辑凭证作废');
        $this->postJson($url.'/token', ['editable' => true], $this->as(43))->assertOk()->assertJsonPath('data.token.can_edit', false);
        $this->deleteJson($url.'/grants/43', [], $this->as(42))->assertOk()->assertJsonCount(0, 'data');
        $this->getJson($url, $this->as(43))->assertStatus(404);
        $this->assertSame(0, WebOfficeToken::query()->where('user_id', 43)->count());
    }

    public function test_key_cannot_overwrite_someone_elses_document(): void
    {
        $doc = $this->register(42);
        $other = $this->register(43, 'ai-report:3', 'guessed', 'evil');
        $this->assertNotSame($doc['file_id'], $other['file_id']);
        $this->assertTrue($other['token']['can_edit']);
        $this->assertSame('ai-report:3', $other['dedupe_key']);
        $this->getJson('/api/v1/weboffice/documents/'.$doc['file_id'], $this->as(42))->assertJsonPath('data.version', 1);
        // 再次登记还是自己那一份
        $this->assertSame($other['file_id'], $this->register(43, 'ai-report:3', 'guessed-2', 'evil2')['file_id']);
        $long = str_repeat('k', 118);
        $this->register(42, $long);
        $this->register(43, $long, 'x');
    }

    public function test_same_source_file_opens_the_shared_document_read_only(): void
    {
        $doc = $this->register(42);
        $seen = $this->register(43, 'ai-report:3', self::REV, 'rendered-again');
        $this->assertSame($doc['file_id'], $seen['file_id']);
        $this->assertSame(1, $seen['version']);
        $this->assertFalse($seen['token']['can_edit']);
        $this->getJson('/api/v1/weboffice/documents/'.$doc['file_id'], $this->as(43))->assertOk();
    }

    public function test_log_mode_keeps_the_old_behaviour(): void
    {
        $doc = $this->register(42);
        config(['weboffice.access_mode' => 'log']);
        $this->getJson('/api/v1/weboffice/documents', $this->as(43))->assertJsonCount(1, 'data');
        $this->postJson('/api/v1/weboffice/documents/'.$doc['file_id'].'/token', [], $this->as(43))->assertOk()->assertJsonPath('data.token.can_edit', true);
    }
}
