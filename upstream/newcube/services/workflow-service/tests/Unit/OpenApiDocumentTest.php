<?php

namespace Tests\Unit;

use JsonException;
use PHPUnit\Framework\TestCase;

class OpenApiDocumentTest extends TestCase
{
    /**
     * @throws JsonException
     */
    public function test_openapi_documents_designer_and_runtime_gateway_routes(): void
    {
        $contents = file_get_contents(dirname(__DIR__, 2).'/openapi/openapi.v1.json');
        $this->assertIsString($contents);

        $document = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('3.0.3', $document['openapi']);

        $ops = $this->openApiOperations($document);
        foreach ([
            'GET /api/v1/approval-flows',
            'POST /api/v1/approval-flows',
            'GET /api/v1/approval-flows/current',
            'POST /api/v1/approval-flows/versions',
            'GET /api/v1/approval-flows/{id}',
            'DELETE /api/v1/approval-flows/{id}',
            'POST /api/v1/approval-flows/{id}/enable',
            'GET /api/v1/approval-runtime/tasks/mine',
            'GET /api/v1/approval-runtime/tasks/mine/count',
            'GET /api/v1/approval-runtime/instances/mine',
            'GET /api/v1/approval-runtime/instances/by-forms',
            'GET /api/v1/approval-runtime/instances/{id}',
            'POST /api/v1/approval-runtime/instances/{id}/revoke',
            'POST /api/v1/approval-runtime/tasks/{id}/actions',
            'POST /api/v1/approval-runtime/tasks/{id}/read',
            'POST /api/v1/approval-runtime/start',
        ] as $expected) {
            $this->assertContains($expected, $ops);
        }
    }

    /**
     * @param  array<string, mixed>  $document
     * @return list<string>
     */
    private function openApiOperations(array $document): array
    {
        $ops = [];
        foreach ($document['paths'] ?? [] as $path => $item) {
            foreach (['get', 'post', 'put', 'patch', 'delete'] as $method) {
                if (isset($item[$method])) {
                    $ops[] = strtoupper($method).' '.$path;
                }
            }
        }

        return $ops;
    }
}
