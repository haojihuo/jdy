<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\V1\CompanyCertEngineController;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class CompanyCertHistoryPaginationGatewayTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['atomic.mode' => 'remote', 'atomic.company_url' => 'http://company.stub']);
    }

    private function historyRequest(string $query = ''): Request
    {
        $request = Request::create('/api/v1/company-cert/me/applications?'.$query);
        $request->attributes->set('company_id', 12);
        $request->attributes->set('user_id', 5);

        return $request;
    }

    public function test_forwards_page_size_and_tenant_context_and_preserves_total(): void
    {
        Http::fake(['company.stub/*' => Http::response([
            'items' => [['id' => 21]], 'total' => 115, 'page' => 3, 'per_page' => 20,
        ])]);
        $response = app(CompanyCertEngineController::class)->indexMyApplications(
            $this->historyRequest('page=3&per_page=20&company_id=99'),
        );
        $this->assertSame(115, $response->getData(true)['total']);
        $this->assertSame(3, $response->getData(true)['page']);
        $this->assertSame(20, $response->getData(true)['per_page']);
        Http::assertSent(function (ClientRequest $request): bool {
            return $request['page'] === 3 && $request['per_page'] === 20
                && ! isset($request['company_id'])
                && $request->hasHeader('X-Company-Id', '12')
                && $request->hasHeader('X-User-Id', '5');
        });
    }

    public function test_defaults_to_ten_records(): void
    {
        Http::fake(['company.stub/*' => Http::response(['items' => [], 'total' => 0])]);
        app(CompanyCertEngineController::class)->indexMyApplications($this->historyRequest());
        Http::assertSent(fn (ClientRequest $request) => $request['page'] === 1 && $request['per_page'] === 10);
    }

    public function test_invalid_page_is_rejected_without_forwarding(): void
    {
        Http::fake();
        try {
            app(CompanyCertEngineController::class)->indexMyApplications($this->historyRequest('page=0'));
            $this->fail('非法分页参数应被拒绝');
        } catch (ValidationException $error) {
            $this->assertArrayHasKey('page', $error->errors());
        }
        Http::assertNothingSent();
    }

    public function test_missing_context_does_not_forward(): void
    {
        Http::fake();
        $request = $this->historyRequest();
        $request->attributes->remove('company_id');
        $response = app(CompanyCertEngineController::class)->indexMyApplications($request);
        $this->assertSame(401, $response->getStatusCode());
        Http::assertNothingSent();
    }
}
