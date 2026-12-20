<?php

namespace Tests\Unit;

use App\Http\Middleware\ConfigureTenantDataPlane;
use App\Http\Middleware\EnsureDefaultCompanyIdHeader;
use App\Services\Tenant\TenantConnectionManager;
use App\Services\Tenant\TenantDataPlane;
use App\Support\CompanyScope;
use App\Support\DataFactoryCompany;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use InvalidArgumentException;
use RuntimeException;
use Tests\TestCase;

/**
 * Boots the application and reads config only. Does not open MySQL or materialize.
 */
class CompanyContextIsolationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config([
            'datafactory.result_storage' => 'tenant_mysql',
            'service.default_company_id' => 99,
            'tenant.db_prefix' => 'company_',
        ]);
    }

    public function test_missing_company_returns_400_and_does_not_use_default(): void
    {
        $request = Request::create('/api/v1/flows', 'GET');

        try {
            DataFactoryCompany::idOrFail($request);
            $this->fail('missing company must not continue');
        } catch (HttpResponseException $e) {
            $this->assertSame(400, $e->getResponse()->getStatusCode());
            $body = json_decode((string) $e->getResponse()->getContent(), true);
            $this->assertSame('MISSING_COMPANY_ID', $body['code'] ?? null);
        }

        $explicit = Request::create('/api/v1/flows', 'GET');
        $explicit->headers->set('X-Company-Id', '1');
        $this->assertSame(1, DataFactoryCompany::idOrFail($explicit));
    }

    public function test_header_middleware_rejects_empty_and_keeps_explicit_company(): void
    {
        $middleware = $this->app->make(EnsureDefaultCompanyIdHeader::class);
        $empty = Request::create('/api/v1/flows', 'GET');
        $rejected = $middleware->handle($empty, fn () => response('continued', 200));
        $this->assertSame(400, $rejected->getStatusCode());
        $body = json_decode((string) $rejected->getContent(), true);
        $this->assertSame('MISSING_COMPANY_ID', $body['code'] ?? null);

        $request = Request::create('/api/v1/flows', 'GET');
        $request->headers->set('X-Company-Id', '12');
        $passed = $middleware->handle($request, fn (Request $req) => response((string) $req->headers->get('X-Company-Id'), 200));
        $this->assertSame(200, $passed->getStatusCode());
        $this->assertSame('12', $passed->getContent());
    }

    public function test_company_scope_rejects_empty_company_without_query(): void
    {
        $query = $this->createMock(Builder::class);
        $query->expects($this->never())->method('where');

        try {
            CompanyScope::applyCompany($query, null);
            $this->fail('empty company must not query');
        } catch (HttpResponseException $e) {
            $this->assertSame(400, $e->getResponse()->getStatusCode());
        }

        try {
            CompanyScope::findFlow(1, 1, null);
            $this->fail('empty company must not load a flow');
        } catch (HttpResponseException $e) {
            $this->assertSame(400, $e->getResponse()->getStatusCode());
        }

        try {
            CompanyScope::findDataSource(1, 'src', 0);
            $this->fail('empty company must not load a data source');
        } catch (HttpResponseException $e) {
            $this->assertSame(400, $e->getResponse()->getStatusCode());
        }
    }

    public function test_tenant_connection_switches_and_clears_without_touching_mysql(): void
    {
        $mysqlDatabase = config('database.connections.mysql.database');
        $plane = $this->app->make(TenantDataPlane::class);

        $plane->configureForCompany(12);
        $this->assertSame('company_12', config('database.connections.tenant_mysql.database'));
        $this->assertSame('tenant_mysql', $plane->dataConnection(12));

        $plane->configureForCompany(1);
        $this->assertSame('company_1', config('database.connections.tenant_mysql.database'));
        $this->assertSame('tenant_mysql', $plane->dataConnection(1));
        $this->assertSame($mysqlDatabase, config('database.connections.mysql.database'));

        $plane->configureForCompany(12);
        try {
            $plane->configureForCompany(null);
            $this->fail('null company must fail');
        } catch (InvalidArgumentException $e) {
            $this->assertSame('MISSING_COMPANY_ID', $e->getMessage());
        }

        $this->assertArrayNotHasKey('tenant_mysql', config('database.connections'));
        $this->assertSame($mysqlDatabase, config('database.connections.mysql.database'));
        $this->assertSame('mysql', config('database.default'));

        try {
            $plane->dataConnection(null);
            $this->fail('stale tenant connection must not be returned');
        } catch (InvalidArgumentException $e) {
            $this->assertSame('MISSING_COMPANY_ID', $e->getMessage());
        }
    }

    public function test_middleware_configures_company_database_and_rejects_missing_header(): void
    {
        $mysqlDatabase = config('database.connections.mysql.database');
        $middleware = $this->app->make(ConfigureTenantDataPlane::class);

        $missing = Request::create('/api/v1/flows', 'GET');
        $rejected = $middleware->handle($missing, fn () => response('continued', 200));
        $this->assertSame(400, $rejected->getStatusCode());
        $body = json_decode((string) $rejected->getContent(), true);
        $this->assertSame('MISSING_COMPANY_ID', $body['code'] ?? null);
        $this->assertArrayNotHasKey('tenant_mysql', config('database.connections'));

        $request = Request::create('/api/v1/flows', 'GET');
        $request->headers->set('X-Company-Id', '12');
        $passed = $middleware->handle($request, function (Request $req) {
            return response((string) $req->attributes->get('company_id'), 200);
        });
        $this->assertSame(200, $passed->getStatusCode());
        $this->assertSame('12', $passed->getContent());
        $this->assertSame('company_12', config('database.connections.tenant_mysql.database'));
        $this->assertSame($mysqlDatabase, config('database.connections.mysql.database'));
        $this->assertNotSame(
            config('database.connections.mysql.database'),
            config('database.connections.'.TenantConnectionManager::MYSQL_CONNECTION.'.database')
        );
    }

    public function test_missing_header_after_company_12_clears_tenant_mysql_in_route_order(): void
    {
        $mysqlDatabase = config('database.connections.mysql.database');
        $plane = $this->app->make(TenantDataPlane::class);
        $plane->configureForCompany(12);
        $this->assertSame('company_12', config('database.connections.tenant_mysql.database'));

        $ensure = $this->app->make(EnsureDefaultCompanyIdHeader::class);
        $configure = $this->app->make(ConfigureTenantDataPlane::class);
        $request = Request::create('/api/v1/flows', 'GET');
        $response = $ensure->handle($request, function (Request $req) use ($configure) {
            return $configure->handle($req, fn () => response('continued', 200));
        });

        $this->assertSame(400, $response->getStatusCode());
        $body = json_decode((string) $response->getContent(), true);
        $this->assertSame('MISSING_COMPANY_ID', $body['code'] ?? null);
        $this->assertArrayNotHasKey('tenant_mysql', config('database.connections'));
        $this->assertSame($mysqlDatabase, config('database.connections.mysql.database'));
        $this->assertSame('mysql', config('database.default'));
    }

    public function test_unconfigured_tenant_name_is_not_returned(): void
    {
        $plane = $this->app->make(TenantDataPlane::class);
        try {
            $plane->dataConnection(12);
            $this->fail('unconfigured tenant connection must fail');
        } catch (RuntimeException $e) {
            $this->assertSame('MISSING_COMPANY_ID', $e->getMessage());
        }
    }
}
