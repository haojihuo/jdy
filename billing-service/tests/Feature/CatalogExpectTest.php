<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** product/34：改套餐目录时可以带上看到的原值（expect），对不上整批不改；不带就和原来一样 */
class CatalogExpectTest extends TestCase
{
    private const A = '/api/v1/billing/admin/';

    public function test_stale_expectation_changes_nothing(): void
    {
        $sku = DB::table('skus')->where('code', 'BASIC_MONTH')->first();
        $item = ['code' => 'BASIC_MONTH', 'edition_code' => $sku->edition_code, 'cycle' => $sku->cycle, 'price_cents' => (int) $sku->price_cents + 100, 'status' => 1];
        $this->putJson(self::A.'skus', ['items' => [$item + ['expect' => ['price_cents' => 1]]]], $this->admin())->assertStatus(409)->assertJsonPath('code', 'STALE_VALUE');
        $this->assertSame((int) $sku->price_cents, (int) DB::table('skus')->where('code', 'BASIC_MONTH')->value('price_cents'));
        $this->putJson(self::A.'skus', ['items' => [$item + ['expect' => ['price_cents' => (int) $sku->price_cents, 'status' => 1]]]], $this->admin())->assertOk();
        $this->putJson(self::A.'skus', ['items' => [$item]], $this->admin())->assertOk();

        $e = collect($this->getJson(self::A.'editions', $this->admin())->json('data.items'))->firstWhere('code', 'BASIC');
        $key = array_key_first($e['meters']);
        $now = $e['meters'][$key];
        $q = static fn (int $expect): array => ['items' => [['code' => 'BASIC', 'quotas' => [$key => 123456], 'expect' => ['quotas' => [$key => $expect]]]]];
        $this->putJson(self::A.'editions', $q($now + 1), $this->admin())->assertStatus(409);
        $this->assertSame($e['version'], (int) DB::table('editions')->where('code', 'BASIC')->value('version'));
        $this->putJson(self::A.'editions', $q($now), $this->admin())->assertOk();
        $this->putJson(self::A.'editions', ['items' => [['code' => 'BASIC', 'sort' => 5, 'expect' => ['name' => '不对']]]], $this->admin())->assertStatus(409);

        $pack = DB::table('packs')->first();
        $this->putJson(self::A.'packs', ['items' => [['code' => $pack->code, 'price_cents' => 1, 'expect_absent' => true]]], $this->admin())->assertStatus(409);
        $this->putJson(self::A.'packs', ['items' => [['code' => $pack->code, 'price_cents' => 1, 'expect' => ['price_cents' => (int) $pack->price_cents + 1]]]], $this->admin())->assertStatus(409);
        $this->assertSame((int) $pack->price_cents, (int) DB::table('packs')->where('id', $pack->id)->value('price_cents'));
    }
}
