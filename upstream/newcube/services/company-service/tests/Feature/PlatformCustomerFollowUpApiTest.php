<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\CompanyFollowUp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PlatformCustomerFollowUpApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('service.platform_company_id', 999);
    }

    public function test_get_empty_follow_up_then_put_and_list_injects(): void
    {
        $company = Company::query()->create([
            'name' => 'Follow Co',
            'code' => 'CUST-FU-1',
            'plan_id' => 1,
            'status' => 'active',
        ]);

        $empty = $this->getJson('/api/v1/platform/customers/'.$company->id.'/follow-up');
        $empty->assertOk()
            ->assertJsonPath('company_id', $company->id)
            ->assertJsonPath('customer_portrait', '')
            ->assertJsonPath('followers', []);

        $save = $this->putJson('/api/v1/platform/customers/'.$company->id.'/follow-up', [
            'customer_portrait' => 'food wholesale, 20-50 staff',
            'followers' => [
                ['id' => '101', 'name' => 'Kun'],
                ['id' => '205', 'name' => 'Li'],
                ['id' => '101', 'name' => 'Kun Dup'],
            ],
            'updated_by_user_id' => 7,
        ]);

        $save->assertOk()
            ->assertJsonPath('company_id', $company->id)
            ->assertJsonPath('customer_portrait', 'food wholesale, 20-50 staff')
            ->assertJsonPath('followers.0.id', '101')
            ->assertJsonPath('followers.0.name', 'Kun')
            ->assertJsonPath('followers.1.id', '205')
            ->assertJsonPath('followers.1.name', 'Li')
            ->assertJsonPath('updated_by_user_id', 7);
        $this->assertCount(2, $save->json('followers'));

        $this->assertDatabaseHas('company_follow_ups', [
            'company_id' => $company->id,
            'updated_by_user_id' => 7,
        ]);

        /** @var CompanyFollowUp $row */
        $row = CompanyFollowUp::query()->where('company_id', $company->id)->firstOrFail();
        $this->assertIsArray($row->followers_json);
        $this->assertCount(2, $row->followers_json);

        $again = $this->getJson('/api/v1/platform/customers/'.$company->id.'/follow-up');
        $again->assertOk()
            ->assertJsonPath('customer_portrait', 'food wholesale, 20-50 staff')
            ->assertJsonPath('followers.0.name', 'Kun');

        $list = $this->getJson('/api/v1/platform/customers?keyword=Follow%20Co');
        $list->assertOk()
            ->assertJsonPath('items.0.company_id', $company->id)
            ->assertJsonPath('items.0.customer_portrait', 'food wholesale, 20-50 staff')
            ->assertJsonPath('items.0.followers.0.id', '101')
            ->assertJsonPath('items.0.followers.0.name', 'Kun');
    }

    public function test_put_can_clear_followers_and_rejects_platform_company(): void
    {
        $company = Company::query()->create([
            'name' => 'Clear Follow Co',
            'code' => 'CUST-FU-2',
            'plan_id' => 1,
            'status' => 'active',
        ]);

        $this->putJson('/api/v1/platform/customers/'.$company->id.'/follow-up', [
            'customer_portrait' => 'x',
            'followers' => [['id' => '1', 'name' => 'A']],
        ])->assertOk();

        $clear = $this->putJson('/api/v1/platform/customers/'.$company->id.'/follow-up', [
            'customer_portrait' => '',
            'followers' => [],
        ]);
        $clear->assertOk()
            ->assertJsonPath('customer_portrait', '')
            ->assertJsonPath('followers', []);

        // platform_company_id=999 in setUp; no need for a real row � rejected before lookup.
        $this->putJson('/api/v1/platform/customers/999/follow-up', [
            'customer_portrait' => 'nope',
            'followers' => [],
        ])->assertStatus(422);

        $this->getJson('/api/v1/platform/customers/999/follow-up')->assertStatus(422);
    }

    public function test_put_not_found_company(): void
    {
        $this->putJson('/api/v1/platform/customers/888888/follow-up', [
            'customer_portrait' => 'x',
            'followers' => [],
        ])->assertStatus(404);
    }

    public function test_put_rejects_more_than_100_followers(): void
    {
        $company = Company::query()->create([
            'name' => 'Too Many Followers',
            'code' => 'CUST-FU-3',
            'plan_id' => 1,
            'status' => 'active',
        ]);

        $followers = [];
        for ($i = 1; $i <= 101; $i++) {
            $followers[] = ['id' => (string) $i, 'name' => 'N'.$i];
        }

        $this->putJson('/api/v1/platform/customers/'.$company->id.'/follow-up', [
            'customer_portrait' => 'x',
            'followers' => $followers,
        ])->assertStatus(422)
            ->assertJsonPath(
                'errors.followers.0',
                "\u{8ddf}\u{8fdb}\u{4eba}\u{6700}\u{591a}\u{9009}\u{62e9} 100 \u{4eba}",
            );
    }
}
