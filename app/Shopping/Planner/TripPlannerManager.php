<?php

namespace App\Shopping\Planner;

use Illuminate\Support\Manager;

/**
 * Resolves the configured shopping trip planner driver.
 */
class TripPlannerManager extends Manager
{
    /**
     * The default trip planner driver name from config.
     */
    public function getDefaultDriver(): string
    {
        return (string) $this->config->get('shopping.planner.driver', 'null');
    }

    /**
     * Deterministic rule-based planner for local development, tests, and fallback.
     */
    public function createNullDriver(): TripPlanner
    {
        return new RuleBasedTripPlanner;
    }

    /**
     * Opper JSON-schema trip planner with deterministic rule-based fallback.
     */
    public function createOpperDriver(): TripPlanner
    {
        /** @var array{base_url?: string, api_key?: string|null, model?: string, timeout?: int} $config */
        $config = $this->config->get('shopping.planner', []);

        return new OpperTripPlanner($config, new RuleBasedTripPlanner);
    }
}
