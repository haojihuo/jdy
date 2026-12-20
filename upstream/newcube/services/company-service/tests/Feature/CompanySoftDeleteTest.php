<?php

namespace Tests\Feature;

use App\Models\Company;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CompanySoftDeleteTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.internal.token' => 'test-internal-token']);
    }

    public function test_public_delete_cancels_the_company_and_keeps_the_row(): void
    {
        $company = $this->makeCompany('Keep Me', 'KEEP');

        $response = $this->deleteJson('/api/v1/companies/'.$company->id);

        $response->assertOk()->assertJsonPath('status', Company::STATUS_CANCELLED);
        $this->assertDatabaseHas('companies', [
            'id' => $company->id,
            'name' => 'Keep Me',
            'status' => Company::STATUS_CANCELLED,
        ]);
        $this->assertNotNull(Company::query()->find($company->id)?->cancelled_at);
    }

    public function test_cancelled_company_summary_stays_readable_and_restore_makes_it_active(): void
    {
        $company = $this->makeCompany('Restore Me', 'RESTORE');
        $this->deleteJson('/api/v1/companies/'.$company->id)->assertOk();

        $this->withHeaders(['X-Internal-Service-Token' => 'test-internal-token'])
            ->getJson('/api/v1/internal/companies/'.$company->id.'/summary')
            ->assertOk()
            ->assertJsonPath('name', 'Restore Me')
            ->assertJsonPath('status', Company::STATUS_CANCELLED);

        $this->putJson('/api/v1/platform/customers/'.$company->id.'/restore')
            ->assertOk()
            ->assertJsonPath('status', Company::STATUS_ACTIVE);

        $fresh = Company::query()->find($company->id);
        $this->assertSame(Company::STATUS_ACTIVE, $fresh?->status);
        $this->assertNull($fresh?->cancelled_at);
    }

    public function test_internal_purge_removes_the_row_only_with_the_service_token(): void
    {
        $company = $this->makeCompany('Purge Me', 'PURGE');

        $this->deleteJson('/api/v1/internal/companies/'.$company->id)
            ->assertUnauthorized();
        $this->assertDatabaseHas('companies', ['id' => $company->id]);

        $this->withHeaders(['X-Internal-Service-Token' => 'test-internal-token'])
            ->deleteJson('/api/v1/internal/companies/'.$company->id)
            ->assertOk();

        $this->assertDatabaseMissing('companies', ['id' => $company->id]);
    }

    private function makeCompany(string $name, string $code): Company
    {
        return Company::query()->create([
            'name' => $name,
            'code' => $code,
            'status' => Company::STATUS_ACTIVE,
        ]);
    }
}
