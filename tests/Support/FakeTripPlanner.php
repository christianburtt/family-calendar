<?php

namespace Tests\Support;

use App\Shopping\Planner\PlannedStoreRun;
use App\Shopping\Planner\TripPlanInput;
use App\Shopping\Planner\TripPlanner;
use RuntimeException;

/**
 * Fake trip planner for feature tests.
 */
class FakeTripPlanner implements TripPlanner
{
    /**
     * @var list<PlannedStoreRun>
     */
    private array $runs = [];

    private bool $shouldThrow = false;

    public int $calls = 0;

    public ?TripPlanInput $lastInput = null;

    /**
     * Configure the store runs to return.
     *
     * @param  list<PlannedStoreRun>  $runs
     */
    public function willReturn(array $runs): static
    {
        $this->runs = $runs;

        return $this;
    }

    /**
     * Simulate a planner failure.
     */
    public function willThrow(): static
    {
        $this->shouldThrow = true;

        return $this;
    }

    /**
     * @return list<PlannedStoreRun>
     */
    public function plan(TripPlanInput $input): array
    {
        $this->calls++;
        $this->lastInput = $input;

        if ($this->shouldThrow) {
            throw new RuntimeException('Trip planner failed.');
        }

        return $this->runs;
    }
}
