<?php

namespace Tests\Unit;

use App\Domain\Workflow\Runtime\ApprovalSignaturePolicy;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class ApprovalSignaturePolicyTest extends TestCase
{
    public function test_old_nodes_without_signature_config_are_off(): void
    {
        $policy = new ApprovalSignaturePolicy;

        $this->assertSame(['enabled' => false, 'required' => false], $policy->configOf(['id' => 'n1']));
        $this->assertSame(['enabled' => false, 'required' => false], $policy->configOf(null));
    }

    public function test_required_only_counts_when_enabled(): void
    {
        $policy = new ApprovalSignaturePolicy;

        $this->assertSame(
            ['enabled' => false, 'required' => false],
            $policy->configOf(['signature' => ['enabled' => false, 'required' => true]])
        );
    }

    public function test_signature_is_dropped_when_node_has_it_off(): void
    {
        $policy = new ApprovalSignaturePolicy;

        $this->assertNull($policy->resolve(['signature' => ['enabled' => false]], 55));
    }

    public function test_optional_signature_is_kept_when_given_and_skipped_when_not(): void
    {
        $policy = new ApprovalSignaturePolicy;
        $node = ['signature' => ['enabled' => true, 'required' => false]];

        $this->assertSame(55, $policy->resolve($node, 55));
        $this->assertNull($policy->resolve($node, 0));
    }

    public function test_required_signature_missing_is_rejected(): void
    {
        $policy = new ApprovalSignaturePolicy;

        $this->expectException(InvalidArgumentException::class);
        $policy->resolve(['signature' => ['enabled' => true, 'required' => true]], 0);
    }

    public function test_required_signature_given_is_kept(): void
    {
        $policy = new ApprovalSignaturePolicy;

        $this->assertSame(9, $policy->resolve(['signature' => ['enabled' => true, 'required' => true]], 9));
    }
}
