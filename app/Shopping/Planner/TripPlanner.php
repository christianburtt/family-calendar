<?php

namespace App\Shopping\Planner;

/**
 * Groups due shopping items into recommended store runs.
 */
interface TripPlanner
{
    /**
     * Build an ordered list of store runs for the given input.
     *
     * @return list<PlannedStoreRun>
     */
    public function plan(TripPlanInput $input): array;
}
