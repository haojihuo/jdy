<?php

namespace Tests\Unit;

use App\Services\Flow\OutputEffectiveColumnsResolver;
use App\Services\Flow\OutputPreviewShapeBuilder;
use Mockery;
use PHPUnit\Framework\TestCase;

class OutputEffectiveColumnsResolverTest extends TestCase
{
    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    public function test_resolveColumnLabels_delegates_to_preview_shape_builder(): void
    {
        $builder = Mockery::mock(OutputPreviewShapeBuilder::class);
        $builder->shouldReceive('buildForOutputNode')
            ->once()
            ->with(1, 2, 10, null)
            ->andReturn([
                'columns' => ['region', 'amount'],
                'rows' => [],
            ]);

        $resolver = new OutputEffectiveColumnsResolver($builder);

        self::assertSame(['region', 'amount'], $resolver->resolveColumnLabels(1, 2, 10, null));
    }
}
