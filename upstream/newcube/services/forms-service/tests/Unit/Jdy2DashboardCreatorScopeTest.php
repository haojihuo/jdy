<?php

namespace Tests\Unit;

use App\Domain\Forms\FormDashboardQueryService;
use ReflectionMethod;
use Tests\TestCase;

/** XJ / S08-1：看板取数按创建人限定范围；不传就和以前一样。 */
class Jdy2DashboardCreatorScopeTest extends TestCase
{
    public function test_creators_go_into_the_one_base_match(): void
    {
        $service = $this->app->make(FormDashboardQueryService::class);
        $match = new ReflectionMethod($service, 'buildBaseMatch');
        $this->assertArrayNotHasKey('created_by', $match->invoke($service, 3, 14));
        $service->limitToCreators([5, 5, 6]);
        $this->assertSame(['$in' => [5, 6]], $match->invoke($service, 3, 14)['created_by']);
        $service->limitToCreators([]);
        $this->assertSame(['$in' => []], $match->invoke($service, 3, 14)['created_by']);
        $service->limitToCreators(null);
        $this->assertArrayNotHasKey('created_by', $match->invoke($service, 3, 14));
    }

    public function test_creator_list_must_be_integers(): void
    {
        foreach (['table', 'field-distinct', 'aggregate'] as $path) {
            $this->postJson('/api/v1/internal/forms/dashboard-query/'.$path, ['definition_id' => 1, 'field_ids' => ['a'], 'created_by_in' => ['x']], ['X-Company-Id' => '1'])
                ->assertStatus(422)->assertJsonValidationErrors('created_by_in.0');
        }
    }
}
