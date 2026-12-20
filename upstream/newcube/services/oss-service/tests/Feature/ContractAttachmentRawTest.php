<?php

namespace Tests\Feature;

use Tests\TestCase;

class ContractAttachmentRawTest extends TestCase
{
    public function test_contract_raw_without_token_is_forbidden(): void
    {
        $this->getJson('/api/v1/oss/files/1/raw')->assertStatus(403);
    }

    public function test_contract_raw_with_wrong_token_is_forbidden(): void
    {
        $this->getJson('/api/v1/oss/files/1/raw', [
            'X-Oss-Raw-Token' => 'nope',
        ])->assertStatus(403);
    }
}
