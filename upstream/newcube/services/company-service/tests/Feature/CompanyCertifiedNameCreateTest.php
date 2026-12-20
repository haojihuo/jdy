<?php

namespace Tests\Feature;

use App\Domain\CompanyCert\CompanyCertService;
use App\Models\Company;
use App\Models\CompanyCertApplication;
use App\Models\CompanyCertProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CompanyCertifiedNameCreateTest extends TestCase
{
    use RefreshDatabase;

    private const NAME = '??????????';

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('service.platform_company_id', 0);
    }

    public function test_store_creates_company_when_name_has_no_certification(): void
    {
        $response = $this->postCompany('CERT-NEW-001');

        $response->assertCreated()
            ->assertJsonPath('name', self::NAME);

        $this->assertSame(1, Company::query()->where('name', self::NAME)->count());
    }

    public function test_store_allows_same_name_when_existing_company_has_no_profile(): void
    {
        $this->makeCompany('CERT-EXIST-001');

        $response = $this->postCompany('CERT-EXIST-002');

        $response->assertCreated();
        $this->assertSame(2, Company::query()->where('name', self::NAME)->count());
        $this->assertSame(0, CompanyCertProfile::query()->count());
    }

    public function test_store_allows_two_independent_creates_of_an_uncertified_name(): void
    {
        $first = $this->postCompany('CERT-DUP-001');
        $second = $this->postCompany('CERT-DUP-002');

        $first->assertCreated();
        $second->assertCreated();
        $this->assertSame(2, Company::query()->where('name', self::NAME)->count());
    }

    public function test_store_rejects_name_that_already_has_a_certification_profile(): void
    {
        $existing = $this->makeCompany('CERT-OK-001');
        $this->certify($existing, '91110000MA01234567');

        $response = $this->postCompany('CERT-OK-002', '  '.self::NAME.'  ');

        $response->assertStatus(422)
            ->assertJsonPath('errors.name.0', CompanyCertService::CERTIFIED_NAME_TAKEN);

        $this->assertSame(1, Company::query()->count());
        $this->assertSame(1, CompanyCertProfile::query()->count());
        $this->assertDatabaseMissing('companies', ['code' => 'CERT-OK-002']);
    }

    public function test_store_allows_same_name_when_application_is_pending_without_profile(): void
    {
        $existing = $this->makeCompany('CERT-PEND-001');
        $this->apply($existing, CompanyCertApplication::STATUS_PENDING, CompanyCertApplication::ACTION_FIRST_CERT);

        $response = $this->postCompany('CERT-PEND-002');

        $response->assertCreated();
        $this->assertSame(2, Company::query()->where('name', self::NAME)->count());
        $this->assertSame(0, CompanyCertProfile::query()->count());
    }

    public function test_store_allows_same_name_when_application_is_rejected_without_profile(): void
    {
        $existing = $this->makeCompany('CERT-REJ-001');
        $this->apply($existing, CompanyCertApplication::STATUS_REJECTED, CompanyCertApplication::ACTION_FIRST_CERT);

        $response = $this->postCompany('CERT-REJ-002');

        $response->assertCreated();
        $this->assertSame(2, Company::query()->where('name', self::NAME)->count());
        $this->assertSame(0, CompanyCertProfile::query()->count());
    }

    public function test_store_rejects_name_when_change_is_pending_but_profile_still_exists(): void
    {
        $existing = $this->makeCompany('CERT-CHG-001');
        $this->certify($existing, '91110000MA07654321');
        $this->apply($existing, CompanyCertApplication::STATUS_CHANGE_PENDING, CompanyCertApplication::ACTION_UPDATE_INFO);

        $before = Company::query()->count();
        $response = $this->postCompany('CERT-CHG-002');

        $response->assertStatus(422)
            ->assertJsonPath('errors.name.0', CompanyCertService::CERTIFIED_NAME_TAKEN);

        $this->assertSame($before, Company::query()->count());
        $this->assertDatabaseMissing('companies', ['code' => 'CERT-CHG-002']);
        $this->assertSame(1, CompanyCertProfile::query()->count());
    }

    private function postCompany(string $code, ?string $name = null): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/v1/companies', [
            'name' => $name ?? self::NAME,
            'code' => $code,
            'creator_user_id' => 42,
        ]);
    }

    private function makeCompany(string $code): Company
    {
        return Company::query()->create([
            'name' => self::NAME,
            'code' => $code,
            'status' => Company::STATUS_ACTIVE,
        ]);
    }

    private function certify(Company $company, string $creditCode): void
    {
        CompanyCertProfile::query()->create([
            'company_id' => $company->id,
            'credit_code' => $creditCode,
            'employee_count' => 0,
        ]);
    }

    private function apply(Company $company, string $status, string $action): void
    {
        CompanyCertApplication::query()->create([
            'company_id' => $company->id,
            'applicant_user_id' => 7,
            'action' => $action,
            'source' => CompanyCertApplication::SOURCE_MANUAL,
            'status' => $status,
            'submitted_company_name' => $company->name,
            'submitted_at' => now(),
            'employee_count' => 0,
        ]);
    }
}
