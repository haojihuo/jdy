<?php

namespace Tests\Modules\Coop\Fakes;

use App\Modules\Coop\Ports\ScorePort;

final class FakeScorePort implements ScorePort
{
    /** @var array<int, array> */
    public array $scores = [];

    public function set(int $sid, float $total, ?string $tier, bool $protection = false): void
    {
        $this->scores[$sid] = ['total' => $total, 'tier' => $tier, 'tags' => [], 'stars' => null, 'review_count' => 0, 'in_protection' => $protection];
    }

    public function scoreOf(int $subjectId): array
    {
        return $this->scores[$subjectId] ?? ['total' => 70.0, 'tier' => null, 'tags' => [], 'stars' => null, 'review_count' => 0, 'in_protection' => true];
    }
}
