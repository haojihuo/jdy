<?php

namespace Tests\Feature;

use Tests\TestCase;

class FormDesignerDefinitionsShowTest extends TestCase
{
    public function test_show_requires_company_header(): void
    {
        $response = $this->getJson('/api/v1/forms/designer/definitions?definition_id=1');

        $response->assertStatus(422);
        $response->assertJsonFragment(['message' => 'company_id is required (header X-Company-Id)']);
    }

    public function test_show_requires_exactly_one_identifier(): void
    {
        $response = $this->getJson('/api/v1/forms/designer/definitions', ['X-Company-Id' => '1']);

        // service 会返回 422（参数都缺）
        $response->assertStatus(422);

        $response2 = $this->getJson('/api/v1/forms/designer/definitions?definition_id=1&mongo_object_id=661f2e3d1d4b8b7a3f6d0c11', [
            'X-Company-Id' => '1',
        ]);
        $response2->assertStatus(422);

        $response3 = $this->getJson('/api/v1/forms/designer/definitions?system_id=1', [
            'X-Company-Id' => '1',
        ]);
        $response3->assertStatus(422);
        $response3->assertJsonFragment(['message' => 'system_id and column_id must be provided together']);

        $response4 = $this->getJson('/api/v1/forms/designer/definitions?system_id=1&column_id=2', [
            'X-Company-Id' => '1',
        ]);
        // 成对传参不得触发「只传一半」校验（历史上 xor 与 = 优先级导致误报 422）
        $response4->assertJsonMissing(['message' => 'system_id and column_id must be provided together']);
        if ($response4->status() === 404) {
            $response4->assertJsonFragment(['message' => 'definition not found']);
        }
    }
}
