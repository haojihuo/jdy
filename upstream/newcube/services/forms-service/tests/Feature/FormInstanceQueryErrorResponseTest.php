<?php

namespace Tests\Feature;

use App\Domain\Forms\FormInstanceQueryService;
use Illuminate\Support\Facades\Log;
use Mockery\MockInterface;
use Newcube\Nacos\Http\Middleware\SetLocaleFromAcceptLanguage;
use Tests\TestCase;

class FormInstanceQueryErrorResponseTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // These tests target controller JSON only; locale negotiation is unrelated.
        $this->withoutMiddleware(SetLocaleFromAcceptLanguage::class);
    }

    private function failQueryWith(\Throwable $error): void
    {
        // Routing caches controllers across requests; resolve the new service mock each time.
        foreach ($this->app['router']->getRoutes() as $route) {
            $route->flushController();
        }
        $this->mock(FormInstanceQueryService::class, function (MockInterface $mock) use ($error): void {
            $mock->shouldReceive('queryPage')->once()->andThrow($error);
        });
    }

    public function test_display_target_is_validated_and_forwarded_to_query_service(): void
    {
        $filter = ['fieldId' => 'field_9', 'operator' => 'contains', 'value' => ['50'], 'match_target' => 'display'];
        $this->mock(FormInstanceQueryService::class, function (MockInterface $mock) use ($filter): void {
            $mock->shouldReceive('queryPage')->once()
                ->with(\Mockery::on(fn (array $input): bool => $input['filters'] == [$filter]))
                ->andReturn(['items' => [], 'pagination' => ['total' => 0]]);
        });
        $this->postJson('/api/v1/forms/instances/query', ['definition_id' => 1, 'filters' => [$filter]], ['X-Company-Id' => '1'])
            ->assertOk()->assertJsonPath('pagination.total', 0);
    }

    public function test_invalid_match_target_is_rejected(): void
    {
        $this->mock(FormInstanceQueryService::class, function (MockInterface $mock): void {
            $mock->shouldNotReceive('queryPage');
        });
        $this->postJson('/api/v1/forms/instances/query', [
            'definition_id' => 1,
            'filters' => [['fieldId' => 'field_9', 'operator' => 'contains', 'value' => ['50'], 'match_target' => 'invalid']],
        ], ['X-Company-Id' => '1'])->assertStatus(422)->assertJsonValidationErrors('filters.0.match_target');
    }

    public function test_only_exact_infrastructure_messages_are_returned(): void
    {
        foreach ([
            'mongodb extension not installed',
            'mongodb extension not installed or mongodb disabled',
            'tenant mode disabled for this service',
        ] as $message) {
            $this->failQueryWith(new \RuntimeException($message));
            $this->postJson('/api/v1/forms/instances/query', ['definition_id' => 1], ['X-Company-Id' => '1'])
                ->assertStatus(503)
                ->assertExactJson(['message' => $message]);
        }
    }

    public function test_schema_failure_logs_previous_exception_and_returns_fixed_json(): void
    {
        $previous = new \RuntimeException('connection mongodb://user:secret@internal-host failed');
        Log::shouldReceive('error')->once()
            ->with('percent display schema unavailable', ['exception' => $previous]);
        $this->failQueryWith(new \RuntimeException('percent display schema unavailable', 0, $previous));

        $this->postJson('/api/v1/forms/instances/query', ['definition_id' => 1], ['X-Company-Id' => '1'])
            ->assertStatus(503)
            ->assertExactJson(['message' => 'percent display schema unavailable']);
    }

    public function test_runtime_messages_containing_allowlisted_words_are_not_exposed(): void
    {
        foreach (['disabled', 'not installed'] as $word) {
            $error = new \RuntimeException("mongodb://user:secret@internal-host {$word} at /internal/path");
            Log::shouldReceive('error')->once()->with('form instance query failed', ['exception' => $error]);
            $this->failQueryWith($error);

            $this->postJson('/api/v1/forms/instances/query', ['definition_id' => 1], ['X-Company-Id' => '1'])
                ->assertStatus(500)
                ->assertExactJson(['message' => 'query failed']);
        }
    }

    public function test_unexpected_throwable_does_not_expose_internal_details(): void
    {
        $error = new \Error('failure at /internal/path with secret');
        Log::shouldReceive('error')->once()->with('form instance query failed', ['exception' => $error]);
        $this->failQueryWith($error);

        $this->postJson('/api/v1/forms/instances/query', ['definition_id' => 1], ['X-Company-Id' => '1'])
            ->assertStatus(500)
            ->assertExactJson(['message' => 'query failed']);
    }

    public function test_known_schema_errors_keep_their_status_and_message(): void
    {
        foreach ([
            'definition missing mongo_object_id' => 404,
            'schema not found' => 404,
            'schema fieldSchema must be an array' => 422,
        ] as $message => $status) {
            $this->failQueryWith(new \RuntimeException($message));

            $this->postJson('/api/v1/forms/instances/query', ['definition_id' => 1], ['X-Company-Id' => '1'])
                ->assertStatus($status)
                ->assertExactJson(['message' => $message]);
        }
    }
}
