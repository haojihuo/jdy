<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\CompanyContract;
use App\Models\CompanySubscription;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PlatformContractsApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('service.platform_company_id', 999);
    }

    public function test_company_scoped_crud_and_global_list_summary(): void
    {
        $company = Company::query()->create([
            'name' => 'Tianjin Demo',
            'code' => 'CTR-A',
            'status' => 'active',
        ]);
        $other = Company::query()->create([
            'name' => 'Other Co',
            'code' => 'CTR-B',
            'status' => 'active',
        ]);
        $this->seedCurrentSubscription((int) $company->id, 'paid');
        $this->seedCurrentSubscription((int) $other->id, 'paid');

        $created = $this->postJson('/api/v1/platform/customers/'.$company->id.'/contracts', [
            'plan_name' => 'Paid Standard',
            'status' => 'active',
            'payment_status' => 'partial',
            'contract_amount' => 16800,
            'payment_amount' => 8000,
            'signed_at' => '2026-05-01',
            'started_at' => '2026-05-01',
            'expires_at' => '2027-05-01',
            'payment_method' => 'offline_transfer',
            'operator_user_id' => 7,
        ]);
        $created->assertCreated()
            ->assertJsonPath('company_id', $company->id)
            ->assertJsonPath('status', 'active')
            ->assertJsonPath('payment_status', 'partial')
            ->assertJsonPath('contract_amount', '16800.00')
            ->assertJsonPath('payment_amount', '8000.00');

        $contractId = (int) $created->json('id');
        $this->assertNotSame('', (string) $created->json('contract_no'));

        $this->postJson('/api/v1/platform/customers/'.$other->id.'/contracts', [
            'status' => 'draft',
            'payment_status' => 'unpaid',
            'contract_amount' => 1000,
            'payment_amount' => 0,
            'plan_name' => 'Draft Plan',
        ])->assertCreated();

        $list = $this->getJson('/api/v1/platform/customers/'.$company->id.'/contracts');
        $list->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('items.0.id', $contractId);

        $updated = $this->putJson(
            '/api/v1/platform/customers/'.$company->id.'/contracts/'.$contractId,
            [
                'payment_status' => 'paid',
                'payment_amount' => 16800,
                'payment_date' => '2026-05-03',
            ]
        );
        $updated->assertOk()
            ->assertJsonPath('payment_status', 'paid')
            ->assertJsonPath('payment_amount', '16800.00')
            ->assertJsonPath('payment_date', '2026-05-03');

        $global = $this->getJson('/api/v1/platform/contracts?keyword=Tianjin');
        $global->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('items.0.company_name', 'Tianjin Demo');

        $summary = $this->getJson('/api/v1/platform/contracts/summary');
        $summary->assertOk()
            ->assertJsonPath('records', 2)
            ->assertJsonPath('active', 1)
            ->assertJsonPath('total_amount', '17800.00')
            ->assertJsonPath('paid_amount', '16800.00');

        $this->getJson('/api/v1/platform/contracts/'.$contractId)
            ->assertOk()
            ->assertJsonPath('id', $contractId);

        $this->deleteJson('/api/v1/platform/customers/'.$company->id.'/contracts/'.$contractId)
            ->assertOk()
            ->assertJsonPath('ok', true);

        $this->getJson('/api/v1/platform/contracts/'.$contractId)->assertNotFound();
        $this->assertSame(0, CompanyContract::query()->whereKey($contractId)->count());
    }

    public function test_rejects_invalid_payment_status_and_missing_company(): void
    {
        $this->postJson('/api/v1/platform/customers/1/contracts', [
            'payment_status' => 'offline',
        ])->assertStatus(422);

        $this->postJson('/api/v1/platform/customers/99999/contracts', [
            'status' => 'draft',
            'payment_status' => 'unpaid',
        ])->assertNotFound();
    }

    public function test_rejects_negative_contract_and_payment_amounts(): void
    {
        $company = Company::query()->create([
            'name' => 'Amount Co',
            'code' => 'CTR-AMT',
            'status' => 'active',
        ]);
        $this->seedCurrentSubscription((int) $company->id, 'paid');

        $created = $this->postJson('/api/v1/platform/customers/'.$company->id.'/contracts', [
            'status' => 'active',
            'payment_status' => 'partial',
            'contract_amount' => 100,
            'payment_amount' => 40,
            'plan_name' => 'Paid Plan',
        ]);
        $created->assertCreated();
        $contractId = (int) $created->json('id');

        $this->putJson('/api/v1/platform/customers/'.$company->id.'/contracts/'.$contractId, [
            'contract_amount' => -14,
            'payment_amount' => -199,
        ])->assertStatus(422);

        $this->getJson('/api/v1/platform/customers/'.$company->id.'/contracts/'.$contractId)
            ->assertOk()
            ->assertJsonPath('contract_amount', '100.00')
            ->assertJsonPath('payment_amount', '40.00');

        $this->postJson('/api/v1/platform/customers/'.$company->id.'/contracts', [
            'status' => 'draft',
            'payment_status' => 'unpaid',
            'contract_amount' => -14,
            'payment_amount' => -199,
            'plan_name' => 'Rejected',
        ])->assertStatus(422);

        $this->assertSame(1, CompanyContract::query()->where('company_id', $company->id)->count());
    }

    public function test_rejects_manual_create_for_free_plan_company(): void
    {
        $company = Company::query()->create([
            'name' => 'Free Co',
            'code' => 'CTR-FREE',
            'status' => 'active',
        ]);
        $this->seedCurrentSubscription((int) $company->id, 'free');

        $this->postJson('/api/v1/platform/customers/'.$company->id.'/contracts', [
            'status' => 'active',
            'payment_status' => 'unpaid',
            'plan_name' => 'Should Fail',
        ])
            ->assertStatus(422)
            ->assertJsonPath('message', 'only paid plan companies can create contracts');
    }

    public function test_rejects_duplicate_contract_no(): void
    {
        $company = Company::query()->create([
            'name' => 'Dup Co',
            'code' => 'CTR-DUP',
            'status' => 'active',
        ]);
        $this->seedCurrentSubscription((int) $company->id, 'paid');

        $this->postJson('/api/v1/platform/customers/'.$company->id.'/contracts', [
            'contract_no' => 'HT-202605-0001',
            'status' => 'active',
            'payment_status' => 'paid',
        ])->assertCreated();

        $this->postJson('/api/v1/platform/customers/'.$company->id.'/contracts', [
            'contract_no' => 'HT-202605-0001',
            'status' => 'draft',
            'payment_status' => 'unpaid',
        ])->assertStatus(422);
    }

    private function seedCurrentSubscription(int $companyId, string $chargeMode): void
    {
        CompanySubscription::query()->create([
            'company_id' => $companyId,
            'plan_id' => $chargeMode === 'paid' ? 20 : 1,
            'plan_code' => $chargeMode === 'paid' ? 'PAID' : 'FREE',
            'plan_name' => $chargeMode === 'paid' ? 'Paid Plan' : 'Free Plan',
            'is_current' => 1,
            'status' => CompanySubscription::STATUS_ACTIVE,
            'source' => CompanySubscription::SOURCE_MANUAL_ASSIGN,
            'started_at' => Carbon::parse('2026-01-01'),
            'expires_at' => Carbon::parse('2027-01-01'),
            'grace_ends_at' => Carbon::parse('2027-01-08'),
            'default_days_snapshot' => 365,
            'grace_days_snapshot' => 7,
            'charge_mode_snapshot' => $chargeMode,
        ]);
    }
}
