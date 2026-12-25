<?php

namespace Tests\Feature;

use App\Domain\Org\OrgProvisionService;
use App\Models\Company;
use App\Models\Tenant\IamUser;
use App\Models\Tenant\OrgDept;
use App\Services\Tenant\TenantConnectionManager;
use App\Support\Jdy2\TextClip;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * 企业名、联系人名很长也要能建成企业库：部门名截到 128，创建人姓名截到 64，企业资料里的全名不动。
 * SQLite 不管 varchar 长度，所以这里建表时加了 length 检查，超长一样会报错。
 */
class Jdy2LongNameProvisionTest extends TestCase
{
    /** 「𠮷」是四字节生僻字；👨‍👩‍👧 由 5 个码拼成；👍🏽 是 2 个 */
    private const RARE = '𠮷';

    private const FAMILY = "👨\u{200D}👩\u{200D}👧";

    private OrgProvisionService $service;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.connections.'.TenantConnectionManager::MYSQL_CONNECTION => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false]]);
        config(['services.users.base_url' => 'http://users.test']);
        Http::fake(['*' => Http::response(['member_status' => 'active'], 200)]);
        DB::purge(TenantConnectionManager::MYSQL_CONNECTION);
        $c = DB::connection(TenantConnectionManager::MYSQL_CONNECTION);
        $c->statement('CREATE TABLE org_dept (id INTEGER PRIMARY KEY, company_id INT, parent_id INT NULL, name TEXT NOT NULL CHECK (length(name) <= 128), sort_order INT, status INT, path TEXT, depth INT, created_at TEXT, updated_at TEXT, deleted_at TEXT)');
        $c->statement('CREATE TABLE iam_user (id INTEGER PRIMARY KEY, company_id INT, user_id INT, display_name TEXT NOT NULL CHECK (length(display_name) <= 64), permission_level TEXT, primary_dept_id INT, employment_status TEXT, created_by INT, created_at TEXT, updated_at TEXT, deleted_at TEXT)');
        Schema::connection(TenantConnectionManager::MYSQL_CONNECTION)->create('org_user_dept', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('iam_user_id');
            $t->unsignedBigInteger('dept_id');
            $t->boolean('is_primary')->default(false);
            $t->boolean('is_dept_head')->default(false);
            $t->timestamp('joined_at')->nullable();
            $t->timestamps();
        });
        $this->mock(TenantConnectionManager::class, fn ($m) => $m->shouldReceive('configureMysql')->andReturnNull());
        $this->service = app(OrgProvisionService::class);
    }

    private function company(string $name, ?string $contact = null, int $id = 7): Company
    {
        return (new Company())->forceFill(['id' => $id, 'name' => $name, 'contact' => $contact, 'creator_user_id' => 42]);
    }

    private function rootName(): string
    {
        return (string) OrgDept::query()->whereNull('parent_id')->sole()->name;
    }

    public function test_longest_allowed_name_is_kept_whole(): void
    {
        foreach (['企', 'a', self::RARE, '😀'] as $i => $ch) {
            OrgDept::query()->forceDelete();
            $name = str_repeat($ch, 128);
            $this->service->seedIfNeeded($this->company($name, null, 100 + $i));
            $this->assertSame($name, $this->rootName());
        }
    }

    public function test_one_over_and_very_long_names_are_clipped_and_company_keeps_full_name(): void
    {
        foreach (['企', 'a', self::RARE, '😀'] as $ch) {
            foreach ([129, 255] as $n) {
                OrgDept::query()->forceDelete();
                IamUser::query()->forceDelete();
                $company = $this->company(str_repeat($ch, $n));
                $this->service->seedIfNeeded($company);
                $this->assertSame(str_repeat($ch, 128), $this->rootName());
                $this->assertSame(str_repeat($ch, $n), $company->name);
                $this->assertSame(1, IamUser::query()->count());
            }
        }
    }

    public function test_clip_never_splits_a_character(): void
    {
        // 拼成的表情正好跨在 128 上：整个不要，前面的字都在
        foreach ([self::FAMILY, "👍🏽", "e\u{0301}", "葛\u{E0100}", '🇨🇳'] as $cluster) {
            $len = mb_strlen($cluster);
            $this->assertSame(str_repeat('企', 127), TextClip::to(str_repeat('企', 127).$cluster, 128));
            $fit = str_repeat('企', 128 - $len).$cluster;
            $this->assertSame($fit, TextClip::to($fit.'尾', 128));
        }
        foreach (['企', self::RARE, self::FAMILY, '👍🏽', '🇨🇳', 'a企'] as $ch) {
            foreach ([1, 2, 5, 64, 128] as $max) {
                $out = TextClip::to(str_repeat($ch, 200), $max);
                $this->assertTrue(mb_check_encoding($out, 'UTF-8'));
                $this->assertLessThanOrEqual($max, mb_strlen($out));
                $this->assertNotSame('', $out);
            }
        }
        $this->assertSame('短名字', TextClip::to('  短名字 ', 128));
        $this->assertSame('', TextClip::to('   ', 128));
        $this->assertSame('甲', TextClip::to('甲 乙', 2));
    }

    public function test_long_contact_becomes_clipped_member_name(): void
    {
        $company = $this->company('正常名字', str_repeat(self::RARE, 255));
        $this->service->seedIfNeeded($company);
        $this->assertSame(str_repeat(self::RARE, 64), IamUser::query()->sole()->display_name);
        $this->assertSame(255, mb_strlen((string) $company->contact));

        OrgDept::query()->forceDelete();
        IamUser::query()->forceDelete();
        $this->service->seedIfNeeded($this->company('正常名字', str_repeat('张', 64)));
        $this->assertSame(str_repeat('张', 64), IamUser::query()->sole()->display_name);
    }

    public function test_blank_name_and_contact_still_use_defaults(): void
    {
        $this->service->seedIfNeeded($this->company('  ', ' '));
        $this->assertSame('企业根部门', $this->rootName());
        $this->assertSame('企业管理员', IamUser::query()->sole()->display_name);
    }

    public function test_seeding_twice_keeps_one_root(): void
    {
        $company = $this->company(str_repeat('企', 255));
        $this->service->seedIfNeeded($company);
        $this->service->seedIfNeeded($company);
        $this->service->seedIfMissing($company);
        $this->assertSame(1, OrgDept::query()->count());
    }

    public function test_rename_from_and_to_long_names(): void
    {
        $long = str_repeat('企', 255);
        $company = $this->company($long);
        $this->service->seedIfNeeded($company);
        $this->assertTrue($this->service->renameRootIfMatchesOldCompanyName($company, $long, '新名字'));
        $this->assertSame('新名字', $this->rootName());
        $this->assertTrue($this->service->renameRootIfMatchesOldCompanyName($company, '新名字', str_repeat('b', 200)));
        $this->assertSame(str_repeat('b', 128), $this->rootName());
        // 手工改过的部门名不覆盖
        OrgDept::query()->whereNull('parent_id')->update(['name' => '总部']);
        $this->assertFalse($this->service->renameRootIfMatchesOldCompanyName($company, str_repeat('b', 200), '又改名'));
        $this->assertSame('总部', $this->rootName());
    }
}
