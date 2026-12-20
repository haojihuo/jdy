<?php

namespace App\Market\Tests;

use App\Market\Services\ReviewSandbox;
use App\Market\Support\AccessMembersWriter;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Jdy2\TenantKit\Portable\PortablePackage;
use Jdy2\TenantKit\Store\Db;
use Jdy2\TenantKit\Store\TableNames;
use PDO;
use Tests\TestCase;

/**
 * MD 端到端发现：上游发布要求自定义发布成员必须是系统访问成员，否则 422。AccessMembersWriter 发布前补访问成员、去掉补不进的成员。
 */
final class AccessMembersTest extends TestCase
{
    private function writer(): AccessMembersWriter
    {
        $pdo = new PDO('sqlite::memory:');
        $db = new Db($pdo);
        $db->exec('CREATE TABLE iam_user (id INTEGER PRIMARY KEY, company_id INTEGER, employment_status INTEGER, deleted_at TEXT NULL)');
        $db->exec('CREATE TABLE sys_app_access_member (id INTEGER PRIMARY KEY AUTOINCREMENT, company_id INTEGER, system_app_id INTEGER, iam_user_id INTEGER, status INTEGER)');
        $db->exec("INSERT INTO iam_user (id, company_id, employment_status, deleted_at) VALUES (7, 22, 1, NULL), (8, 22, 1, NULL), (9, 22, 2, NULL), (10, 22, 1, '2026-01-01')");
        $db->exec('INSERT INTO sys_app_access_member (company_id, system_app_id, iam_user_id, status) VALUES (22, 5, 7, 1)');

        return new AccessMembersWriter(22, 100, $db, new TableNames());
    }

    public function test_adds_real_members_and_drops_unknown_ones(): void
    {
        Http::fake(['*' => Http::response(['items' => []])]);
        $w = $this->writer();
        $out = $w->ensureMembers(5, 9, [
            ['data_scope' => 'manage_all', 'member_scope' => 'custom', 'sort_order' => 0, 'iam_user_ids' => [7, 8, 9, 10, 1990000000]],
            ['data_scope' => 'manage_own', 'member_scope' => 'all', 'sort_order' => 1],
        ]);
        $this->assertSame([7, 8], $out[0]['iam_user_ids']);
        $this->assertSame('all', $out[1]['member_scope']);
        $this->assertSame([9, 10, 1990000000], $w->dropped[0]['iam_user_ids']);
        Http::assertSent(fn (Request $r) => $r->method() === 'PUT' && str_ends_with($r->url(), '/api/v1/system-apps/5/access-members')
            && $r['iam_user_ids'] === [7, 8] && $r->header('X-Company-Id') === ['22'] && $r->header('X-User-Id') === ['100']);
    }

    public function test_no_put_when_all_present_and_null_when_nothing_left(): void
    {
        Http::fake();
        $w = $this->writer();
        $same = [['data_scope' => 'manage_all', 'member_scope' => 'custom', 'iam_user_ids' => [7]]];
        $this->assertSame($same, $w->ensureMembers(5, 9, $same));
        $this->assertNull($w->ensureMembers(5, 9, [['data_scope' => 'manage_all', 'member_scope' => 'custom', 'iam_user_ids' => [1990000000]]]), '只剩合成成员 → 按上游默认发布');
        $this->assertNull($w->ensureMembers(5, 9, null));
        Http::assertNothingSent();
    }

    /** 限定了成员的表单，成员一个都绑不上时只给安装人，不能变成全员可进 */
    public function test_role_only_scope_never_falls_open(): void
    {
        $sent = [];
        Http::fake(function (Request $r) use (&$sent) {
            $sent[] = [$r->method(), $r->url(), $r->data()];

            return Http::response(['items' => [], 'id' => 1]);
        });
        $pdo = new PDO('sqlite::memory:');
        $db = new Db($pdo);
        $db->exec('CREATE TABLE iam_user (id INTEGER PRIMARY KEY, company_id INTEGER, user_id INTEGER, permission_level TEXT, employment_status INTEGER, deleted_at TEXT NULL)');
        $db->exec('CREATE TABLE sys_app_access_member (id INTEGER PRIMARY KEY AUTOINCREMENT, company_id INTEGER, system_app_id INTEGER, iam_user_id INTEGER, status INTEGER)');
        $db->exec('CREATE TABLE form_publish_scope (id INTEGER PRIMARY KEY, company_id INTEGER, system_app_id INTEGER, column_id INTEGER, member_scope TEXT)');
        $db->exec("INSERT INTO iam_user VALUES (3, 22, 100, 'admin', 1, NULL), (4, 22, 101, 'super_admin', 1, NULL)");
        $db->exec("INSERT INTO form_publish_scope VALUES (1, 22, 5, 9, 'all'), (2, 22, 5, 10, 'custom')");
        $gone = [['data_scope' => 'manage_all', 'member_scope' => 'custom', 'iam_user_ids' => [1990000000]]];

        $w = new AccessMembersWriter(22, 100, $db, new TableNames());
        $out = $w->closed(5, 9, $gone);
        $this->assertSame('custom', $out[0]['member_scope']);
        $this->assertSame([3], $out[0]['iam_user_ids'], '只给安装人');
        $this->assertSame([4], (new AccessMembersWriter(22, 999, $db, new TableNames()))->closed(5, 9, $gone)[0]['iam_user_ids'], '安装人不在企业里就给超管');
        $this->assertNull($w->closed(5, 10, $gone), '已经限定过成员的不动');
        $this->assertNull($w->closed(5, 9, null), '没给范围仍按原来的默认');
    }

    public function test_g5_ignores_custom_member_scopes(): void
    {
        $mk = function (array $scopes): PortablePackage {
            $p = new PortablePackage();
            $p->put('publish:1', 'publish_scope', '发布配置', 'col:1', ['scopes' => $scopes]);

            return $p;
        };
        $a = $mk([['data_scope' => 'manage_all', 'member_scope' => 'custom', 'iam_user_ids' => ['{{role:safety}}']], ['data_scope' => 'manage_own', 'member_scope' => 'all']]);
        $b = $mk([['data_scope' => 'manage_own', 'member_scope' => 'all']]);
        $this->assertSame('pass', ReviewSandbox::compare($a, $b)['status']);
        $c = $mk([['data_scope' => 'manage_all', 'member_scope' => 'all']]);
        $this->assertSame('fail', ReviewSandbox::compare($a, $c)['status'], '非自定义范围照比');
    }
}
