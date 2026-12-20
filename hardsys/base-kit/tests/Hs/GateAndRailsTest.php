<?php

namespace Tests\Hs;

use App\Hs\Concerns\OptimisticLock;
use App\Hs\Gate;
use App\Hs\Hs;
use App\Hs\HsException;
use App\Hs\Identity;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use LogicException;
use RuntimeException;
use Tests\TestCase;

class ScopedItem extends Model
{
    use OptimisticLock;

    protected $table = 'items';

    protected $guarded = [];

    public $timestamps = false;
}

/** 权限点 / 数据范围 / 幂等 / 乐观锁 / 单据号 / 审计 —— 一套默认框架的护栏。 */
class GateAndRailsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->useFixtureManifest();
        Schema::create('items', function ($t) {
            $t->increments('id');
            $t->string('title');
            $t->unsignedBigInteger('created_by');
            $t->unsignedBigInteger('dept_id')->nullable();
            $t->unsignedInteger('version')->default(1);
        });
        ScopedItem::query()->insert([
            ['title' => 'mine', 'created_by' => 3, 'dept_id' => 30],
            ['title' => 'dept-mate', 'created_by' => 4, 'dept_id' => 30],
            ['title' => 'other-dept', 'created_by' => 5, 'dept_id' => 40],
        ]);

        Route::middleware(['api', 'hs.identity'])->prefix('api')->group(function () {
            Route::get('/items', fn () => Hs::scopeQuery(ScopedItem::query(), 'demo.view')->orderBy('id')->pluck('title'));
            Route::get('/items/{id}', function (int $id) {
                $row = ScopedItem::query()->findOrFail($id);
                if (! Hs::canAccess($row, 'demo.view')) {
                    throw HsException::forbidden();
                }

                return $row;
            });
            Route::post('/items', function (Request $r) {
                Hs::authorize('demo.view');

                return DB::transaction(function () use ($r) {
                    $row = ScopedItem::query()->create(['title' => Hs::nextNo('IT').' '.$r->input('title'), 'created_by' => Hs::user()->userId, 'dept_id' => Hs::user()->primaryDeptId]);
                    Hs::audit('item.create', 'item:'.$row->id, ['title' => $row->title]);

                    return response()->json($row, 201);
                });
            })->middleware('hs.idempotent');
            Route::put('/items/{id}', function (Request $r, int $id) {
                $row = ScopedItem::query()->findOrFail($id);
                $row->saveIfVersion((int) $r->input('version'), ['title' => $r->input('title')]);

                return $row;
            });
            Route::get('/admin-only', fn () => ['ok' => true])->middleware('hs.can:demo.manage|demo.other');
            Route::get('/boom', function () {
                throw new LogicException('secret sql: select * from users');
            });
        });
    }

    public function test_super_admin_has_every_declared_permission_without_asking_platform(): void
    {
        $this->actingAsHs(1, Identity::LEVEL_SUPER);
        $this->assertSame(['demo.view' => 'all'], $this->getJson('/api/me')->json('permissions'));
        $this->getJson('/api/items')->assertOk()->assertJsonCount(3);
        Http::assertNothingSent();
    }

    public function test_employee_without_mapping_is_denied_with_label(): void
    {
        $this->actingAsHs(3, Identity::LEVEL_EMPLOYEE, [30]);
        $this->getJson('/api/items')->assertStatus(403)->assertJsonPath('code', 'HS_PERMISSION_DENIED')->assertJsonPath('message', '没有「查看」权限');
        $this->getJson('/api/admin-only')->assertStatus(403);
    }

    public function test_data_scope_self_dept_all(): void
    {
        $this->actingAsHs(3, Identity::LEVEL_EMPLOYEE, [30])->grant(3, ['demo.view' => 'self']);
        $this->assertSame(['mine'], $this->getJson('/api/items')->json());
        $this->getJson('/api/items/2')->assertStatus(403);

        app(Gate::class)->forget(Hs::user());
        $this->grant(3, ['demo.view' => 'dept']);
        $this->assertSame(['mine', 'dept-mate'], $this->getJson('/api/items')->json());
        $this->getJson('/api/items/2')->assertOk();
        $this->getJson('/api/items/3')->assertStatus(403);

        app(Gate::class)->forget(Hs::user());
        $this->grant(3, ['demo.view' => 'all']);
        $this->assertSame(['mine', 'dept-mate', 'other-dept'], $this->getJson('/api/items')->json());
    }

    public function test_permission_resolution_is_cached_and_fails_closed(): void
    {
        $this->actingAsHs(3, Identity::LEVEL_EMPLOYEE, [30])->grant(3, ['demo.view' => 'all']);
        $this->getJson('/api/items')->assertOk();
        $this->getJson('/api/items')->assertOk();
        Http::assertSentCount(1);

        app(Gate::class)->forget(Hs::user());
        $this->platformRespond(fn () => throw new RuntimeException('socket down'));
        $this->getJson('/api/items')->assertStatus(503)->assertJsonPath('code', 'HS_UNAVAILABLE');
    }

    public function test_scope_denied_by_control_plane_surfaces_as_403(): void
    {
        $this->actingAsHs(3, Identity::LEVEL_EMPLOYEE, [30]);
        $this->platformRespond(fn () => Http::response(['code' => 'HS_SCOPE_DENIED', 'message' => '本系统没有开通 platform.perms.read', 'scope' => 'platform.perms.read'], 403));
        $this->getJson('/api/items')->assertStatus(403)->assertJsonPath('code', 'HS_SCOPE_DENIED')->assertJsonPath('scope', 'platform.perms.read');
    }

    public function test_idempotent_create_doc_number_and_audit(): void
    {
        $this->actingAsHs(3, Identity::LEVEL_EMPLOYEE, [30])->grant(3, ['demo.view' => 'self']);
        $h = ['Idempotency-Key' => 'k-1'];
        $r1 = $this->withHeaders($h)->postJson('/api/items', ['title' => 'A']);
        $r1->assertCreated();
        $this->assertMatchesRegularExpression('/^IT\d{8}-0001 A$/', $r1->json('title'));

        $r2 = $this->withHeaders($h)->postJson('/api/items', ['title' => 'A']);
        $r2->assertCreated();
        $this->assertSame($r1->json('id'), $r2->json('id'), '重复提交回放，不重复建单');
        $this->assertSame('true', $r2->headers->get('Idempotent-Replayed'));
        $this->assertSame(4, ScopedItem::query()->count());

        $this->withHeaders($h)->postJson('/api/items', ['title' => 'B'])->assertStatus(422)->assertJsonPath('code', 'HS_IDEMPOTENCY_MISMATCH');

        $r3 = $this->withHeaders(['Idempotency-Key' => 'k-2'])->postJson('/api/items', ['title' => 'B']);
        $this->assertMatchesRegularExpression('/^IT\d{8}-0002 B$/', $r3->json('title'));

        $audit = DB::table('hs_audit_logs')->where('action', 'item.create')->get();
        $this->assertCount(2, $audit);
        $this->assertSame(3, (int) $audit[0]->user_id);
        $this->assertSame('item:'.$r1->json('id'), $audit[0]->resource);
    }

    public function test_optimistic_lock_conflicts_with_409(): void
    {
        $this->actingAsHs(1, Identity::LEVEL_SUPER);
        $this->putJson('/api/items/1', ['version' => 1, 'title' => 'v2'])->assertOk()->assertJsonPath('version', 2);
        $this->putJson('/api/items/1', ['version' => 1, 'title' => 'stale'])->assertStatus(409)->assertJsonPath('code', 'HS_CONFLICT');
        $this->assertSame('v2', ScopedItem::query()->find(1)->title);
    }

    public function test_internal_errors_do_not_leak_details(): void
    {
        $this->actingAsHs(1, Identity::LEVEL_SUPER);
        $r = $this->getJson('/api/boom');
        $r->assertStatus(500)->assertJsonPath('code', 'HS_INTERNAL');
        $this->assertStringNotContainsString('select', $r->getContent());
        $this->assertStringNotContainsString('LogicException', $r->getContent());
        // 路由存在但记录不存在 → 404 HS_NOT_FOUND；路由不存在 → HS_HTTP_404
        $this->getJson('/api/items/999')->assertStatus(404)->assertJsonPath('code', 'HS_NOT_FOUND');
        $this->getJson('/api/none')->assertStatus(404)->assertJsonPath('code', 'HS_HTTP_404');
    }
}
