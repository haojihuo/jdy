<?php

namespace Tests\Unit;

use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as RouteFacade;
use JsonException;
use Tests\TestCase;

class OpenApiDocumentTest extends TestCase
{
    /**
     * @throws JsonException
     */
    public function test_openapi_document_is_valid_json_and_matches_documented_routes(): void
    {
        $contents = file_get_contents(base_path('openapi/openapi.v1.json'));
        $this->assertIsString($contents);

        $document = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame('3.0.3', $document['openapi']);
        $this->assertArrayHasKey('info', $document);
        $this->assertArrayHasKey('components', $document);
        $this->assertArrayHasKey('schemas', $document['components']);
        $this->assertSame($this->actualDocumentedRoutes(), $this->openApiOperations($document));
    }

    /**
     * @throws JsonException
     */
    public function test_openapi_documents_tenant_headers_and_preset_header_exception(): void
    {
        $document = json_decode(
            (string) file_get_contents(base_path('openapi/openapi.v1.json')),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );

        foreach ($this->tenantOperations($document) as $operation) {
            $names = array_column($operation['parameters'] ?? [], 'name');
            $this->assertContains('X-Company-Id', $names);
            $this->assertContains('X-System-Id', $names);
        }

        foreach ($this->presetOperations($document) as $operation) {
            $names = array_column($operation['parameters'] ?? [], 'name');
            $this->assertNotContains('X-System-Id', $names);
        }
    }

    /**
     * @return list<string>
     */
    private function actualDocumentedRoutes(): array
    {
        $paths = [];
        foreach (RouteFacade::getRoutes()->getRoutes() as $route) {
            if (! $route instanceof Route) {
                continue;
            }

            $uri = '/'.$route->uri();
            if (! str_starts_with($uri, '/api/v1/') && ! in_array($uri, ['/health', '/up'], true)) {
                continue;
            }

            foreach ($route->methods() as $method) {
                if ($method !== 'HEAD') {
                    $paths[] = $method.' '.$uri;
                }
            }
        }

        sort($paths);

        return $paths;
    }

    /**
     * @param  array<string, mixed>  $document
     * @return list<string>
     */
    private function openApiOperations(array $document): array
    {
        $operations = [];
        foreach ($document['paths'] as $path => $item) {
            foreach ($item as $method => $_operation) {
                if (in_array(strtoupper($method), ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], true)) {
                    $operations[] = strtoupper($method).' '.$path;
                }
            }
        }

        sort($operations);

        return $operations;
    }

    /**
     * @param  array<string, mixed>  $document
     * @return list<array<string, mixed>>
     */
    private function tenantOperations(array $document): array
    {
        $operations = [];
        foreach ($document['paths'] as $path => $item) {
            if (! str_starts_with($path, '/api/v1/print-templates')) {
                continue;
            }

            foreach ($item as $operation) {
                if (is_array($operation) && isset($operation['summary'])) {
                    $operations[] = $operation;
                }
            }
        }

        return $operations;
    }

    /**
     * @param  array<string, mixed>  $document
     * @return list<array<string, mixed>>
     */
    private function presetOperations(array $document): array
    {
        $operations = [];
        foreach ($document['paths'] as $path => $item) {
            if (! str_starts_with($path, '/api/v1/print-template-presets')) {
                continue;
            }

            foreach ($item as $operation) {
                if (is_array($operation) && isset($operation['summary'])) {
                    $operations[] = $operation;
                }
            }
        }

        return $operations;
    }
}
