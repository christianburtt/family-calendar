<?php

use App\Shopping\Planner\OpperTripPlanner;
use App\Shopping\Planner\PlannedStoreRun;
use App\Shopping\Planner\RuleBasedTripPlanner;
use App\Shopping\Planner\TripPlanInput;
use App\Shopping\Planner\TripPlannerManager;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * @param  array<string, mixed>  $overrides
 * @return array{
 *     shopping_item_id: int,
 *     name: string,
 *     category: string|null,
 *     preferred_store_id: int|null,
 *     best_price_store_id: int|null,
 *     best_price: float|int|null,
 *     currency: string|null,
 *     urgency: string,
 *     days_until_due: int|null,
 *     default_quantity: float|int|null,
 *     default_unit: string|null,
 *     already_on_list: bool,
 * }
 */
function makePlannerItem(array $overrides = []): array
{
    return [
        'shopping_item_id' => 1,
        'name' => 'Whole Milk',
        'category' => 'dairy',
        'preferred_store_id' => null,
        'best_price_store_id' => null,
        'best_price' => null,
        'currency' => 'RON',
        'urgency' => 'due_soon',
        'days_until_due' => 1,
        'default_quantity' => 1,
        'default_unit' => 'l',
        'already_on_list' => false,
        ...$overrides,
    ];
}

test('rule-based trip planner returns empty list for empty or already-listed input', function () {
    $planner = new RuleBasedTripPlanner;

    expect($planner->plan(new TripPlanInput))->toBe([]);

    $onlyListed = new TripPlanInput(
        stores: [['id' => 10, 'name' => 'Lidl', 'color' => '#0050aa']],
        items: [makePlannerItem(['shopping_item_id' => 1, 'preferred_store_id' => 10, 'already_on_list' => true])],
    );

    expect($planner->plan($onlyListed))->toBe([]);
});

test('rule-based trip planner groups by preferred store, best price, and any store in deterministic order', function () {
    $planner = new RuleBasedTripPlanner;

    $input = new TripPlanInput(
        stores: [
            ['id' => 10, 'name' => 'Lidl', 'color' => '#0050aa'],
            ['id' => 20, 'name' => 'Kaufland', 'color' => '#e10915'],
        ],
        items: [
            makePlannerItem([
                'shopping_item_id' => 1,
                'name' => 'Paper Towels',
                'preferred_store_id' => null,
                'best_price_store_id' => null,
                'urgency' => 'due_soon',
            ]),
            makePlannerItem([
                'shopping_item_id' => 2,
                'name' => 'Bananas',
                'preferred_store_id' => null,
                'best_price_store_id' => 20,
                'best_price' => 5.49,
                'currency' => 'RON',
                'urgency' => 'due_soon',
            ]),
            makePlannerItem([
                'shopping_item_id' => 3,
                'name' => 'Milk',
                'preferred_store_id' => 10,
                'best_price_store_id' => 20,
                'urgency' => 'overdue',
            ]),
            makePlannerItem([
                'shopping_item_id' => 4,
                'name' => 'Bread',
                'preferred_store_id' => 10,
                'urgency' => 'due_soon',
            ]),
            makePlannerItem([
                'shopping_item_id' => 5,
                'name' => 'Butter',
                'preferred_store_id' => 10,
                'already_on_list' => true,
            ]),
        ],
    );

    $runs = $planner->plan($input);

    expect($runs)->toHaveCount(3)
        ->and($runs[0])->toBeInstanceOf(PlannedStoreRun::class)
        ->and($runs[0]->storeId)->toBe(10)
        ->and($runs[0]->storeName)->toBe('Lidl')
        ->and($runs[0]->storeColor)->toBe('#0050aa')
        ->and($runs[0]->reason)->toBe('Preferred store for 2 items')
        ->and($runs[0]->suggestedDay)->toBe('Today')
        ->and(array_map(fn ($item) => $item->shoppingItemId, $runs[0]->items))->toBe([3, 4])
        ->and($runs[1]->storeId)->toBe(20)
        ->and($runs[1]->storeName)->toBe('Kaufland')
        ->and($runs[1]->reason)->toBe('Best recent price for 1 item')
        ->and($runs[1]->suggestedDay)->toBe('Soon')
        ->and($runs[1]->items[0]->note)->toBe('Best recent price: 5.49 RON')
        ->and($runs[2]->storeId)->toBeNull()
        ->and($runs[2]->storeName)->toBe('Any store')
        ->and($runs[2]->reason)->toBe('No preferred store for 1 item')
        ->and($runs[2]->suggestedDay)->toBe('Soon');

    expect($runs[0]->toArray())->toMatchArray([
        'store_id' => 10,
        'store_name' => 'Lidl',
        'store_color' => '#0050aa',
        'reason' => 'Preferred store for 2 items',
        'suggested_day' => 'Today',
        'items' => [
            ['shopping_item_id' => 3, 'name' => 'Milk', 'note' => null],
            ['shopping_item_id' => 4, 'name' => 'Bread', 'note' => null],
        ],
    ]);
});

test('rule-based trip planner follows store order, falls back to best price, and marks overdue any-store runs as today', function () {
    $planner = new RuleBasedTripPlanner;

    $runs = $planner->plan(new TripPlanInput(
        stores: [
            ['id' => 20, 'name' => 'Kaufland', 'color' => '#e10915'],
            ['id' => 10, 'name' => 'Lidl', 'color' => '#0050aa'],
        ],
        items: [
            makePlannerItem([
                'shopping_item_id' => 1,
                'name' => 'Cheese',
                'preferred_store_id' => 999,
                'best_price_store_id' => 10,
                'best_price' => 4.5,
                'currency' => 'EUR',
                'urgency' => 'due_soon',
            ]),
            makePlannerItem([
                'shopping_item_id' => 2,
                'name' => 'Milk',
                'preferred_store_id' => 20,
                'best_price_store_id' => 10,
                'best_price' => 3.99,
                'urgency' => 'overdue',
            ]),
            makePlannerItem([
                'shopping_item_id' => 3,
                'name' => 'Bread',
                'preferred_store_id' => 20,
                'urgency' => 'due_soon',
            ]),
            makePlannerItem([
                'shopping_item_id' => 4,
                'name' => 'Soap',
                'urgency' => 'overdue',
            ]),
        ],
    ));

    expect($runs)->toHaveCount(3)
        ->and($runs[0]->storeId)->toBe(20)
        ->and($runs[0]->reason)->toBe('Preferred store for 2 items')
        ->and($runs[0]->suggestedDay)->toBe('Today')
        ->and(array_map(fn ($item) => $item->shoppingItemId, $runs[0]->items))->toBe([2, 3])
        ->and($runs[1]->storeId)->toBe(10)
        ->and($runs[1]->reason)->toBe('Best recent price for 1 item')
        ->and($runs[1]->suggestedDay)->toBe('Soon')
        ->and($runs[1]->items[0]->note)->toBe('Best recent price: 4.50 EUR')
        ->and($runs[2]->storeId)->toBeNull()
        ->and($runs[2]->storeName)->toBe('Any store')
        ->and($runs[2]->reason)->toBe('No preferred store for 1 item')
        ->and($runs[2]->suggestedDay)->toBe('Today')
        ->and($runs[2]->items[0]->shoppingItemId)->toBe(4);
});

test('rule-based trip planner describes mixed preferred and best-price runs and plural any-store runs', function () {
    $planner = new RuleBasedTripPlanner;

    $runs = $planner->plan(new TripPlanInput(
        stores: [['id' => 10, 'name' => 'Lidl', 'color' => '#0050aa']],
        items: [
            makePlannerItem([
                'shopping_item_id' => 1,
                'name' => 'Milk',
                'preferred_store_id' => 10,
                'urgency' => 'due_soon',
            ]),
            makePlannerItem([
                'shopping_item_id' => 2,
                'name' => 'Bananas',
                'best_price_store_id' => 10,
                'best_price' => 5.49,
                'currency' => 'RON',
                'urgency' => 'due_soon',
            ]),
            makePlannerItem([
                'shopping_item_id' => 3,
                'name' => 'Paper Towels',
                'urgency' => 'overdue',
            ]),
            makePlannerItem([
                'shopping_item_id' => 4,
                'name' => 'Soap',
                'urgency' => 'due_soon',
            ]),
        ],
    ));

    expect($runs)->toHaveCount(2)
        ->and($runs[0]->storeId)->toBe(10)
        ->and($runs[0]->reason)->toBe('Preferred store for 1 and best price for 1')
        ->and($runs[0]->suggestedDay)->toBe('Soon')
        ->and(array_map(fn ($item) => $item->shoppingItemId, $runs[0]->items))->toBe([1, 2])
        ->and($runs[0]->items[1]->note)->toBe('Best recent price: 5.49 RON')
        ->and($runs[1]->storeId)->toBeNull()
        ->and($runs[1]->reason)->toBe('No preferred store for 2 items')
        ->and($runs[1]->suggestedDay)->toBe('Today')
        ->and(array_map(fn ($item) => $item->shoppingItemId, $runs[1]->items))->toBe([3, 4]);
});

test('opper trip planner skips API call when no eligible items exist', function () {
    Http::fake();

    $planner = new OpperTripPlanner([
        'base_url' => 'https://api.opper.ai',
        'api_key' => 'test-key',
        'model' => 'deepseek-v4.1-flash',
        'timeout' => 30,
    ]);

    expect($planner->plan(new TripPlanInput))->toBe([]);

    $onlyListed = new TripPlanInput(
        stores: [['id' => 10, 'name' => 'Lidl', 'color' => '#0050aa']],
        items: [makePlannerItem(['shopping_item_id' => 1, 'preferred_store_id' => 10, 'already_on_list' => true])],
    );

    expect($planner->plan($onlyListed))->toBe([]);
    Http::assertNothingSent();
});

test('opper trip planner sends JSON schema request and parses valid store runs', function () {
    Http::fake([
        'https://api.opper.ai/compat/chat/completions' => Http::response([
            'choices' => [[
                'message' => [
                    'content' => json_encode([
                        'runs' => [
                            [
                                'store_id' => 10,
                                'reason' => 'Preferred store for dairy & bakery',
                                'suggested_day' => 'Today',
                                'items' => [
                                    ['shopping_item_id' => 1, 'note' => '2 l'],
                                    ['shopping_item_id' => 2, 'note' => null],
                                ],
                            ],
                            [
                                'store_id' => null,
                                'reason' => 'Flexible pickup',
                                'suggested_day' => 'Soon',
                                'items' => [
                                    ['shopping_item_id' => 3, 'note' => null],
                                ],
                            ],
                        ],
                    ]),
                ],
            ]],
        ]),
    ]);

    $planner = new OpperTripPlanner([
        'base_url' => 'https://api.opper.ai',
        'api_key' => 'test-key',
        'model' => 'deepseek-v4.1-flash',
        'timeout' => 30,
    ]);

    $runs = $planner->plan(new TripPlanInput(
        stores: [['id' => 10, 'name' => 'Lidl', 'color' => '#0050aa']],
        items: [
            makePlannerItem(['shopping_item_id' => 1, 'name' => 'Milk', 'urgency' => 'overdue']),
            makePlannerItem(['shopping_item_id' => 2, 'name' => 'Bread', 'urgency' => 'due_soon']),
            makePlannerItem(['shopping_item_id' => 3, 'name' => 'Soap', 'urgency' => 'due_soon']),
        ],
    ));

    expect($runs)->toHaveCount(2)
        ->and($runs[0]->storeId)->toBe(10)
        ->and($runs[0]->storeName)->toBe('Lidl')
        ->and($runs[0]->storeColor)->toBe('#0050aa')
        ->and($runs[0]->reason)->toBe('Preferred store for dairy & bakery')
        ->and($runs[0]->suggestedDay)->toBe('Today')
        ->and($runs[0]->items[0]->name)->toBe('Milk')
        ->and($runs[0]->items[0]->note)->toBe('2 l')
        ->and($runs[1]->storeId)->toBeNull()
        ->and($runs[1]->storeName)->toBe('Any store');

    Http::assertSent(fn ($request): bool => $request->url() === 'https://api.opper.ai/compat/chat/completions'
        && $request['model'] === 'deepseek-v4.1-flash'
        && $request['response_format']['type'] === 'json_schema'
        && $request['response_format']['json_schema']['name'] === 'shopping_trip_plan'
        && $request->hasHeader('Authorization', 'Bearer test-key'));
});

test('opper trip planner filters hallucinated store_id and duplicate or unknown shopping_item_id', function () {
    Http::fake([
        'https://api.opper.ai/compat/chat/completions' => Http::response([
            'choices' => [[
                'message' => [
                    'content' => json_encode([
                        'runs' => [
                            [
                                'store_id' => 999,
                                'reason' => 'Hallucinated store',
                                'suggested_day' => 'Today',
                                'items' => [
                                    ['shopping_item_id' => 1, 'note' => null],
                                ],
                            ],
                            [
                                'store_id' => 10,
                                'reason' => 'Valid Lidl run',
                                'suggested_day' => 'Today',
                                'items' => [
                                    ['shopping_item_id' => 1, 'note' => 'first'],
                                    ['shopping_item_id' => 1, 'note' => 'duplicate'],
                                    ['shopping_item_id' => 888, 'note' => 'hallucinated item'],
                                    ['shopping_item_id' => 2, 'note' => null],
                                ],
                            ],
                        ],
                    ]),
                ],
            ]],
        ]),
    ]);

    $planner = new OpperTripPlanner([
        'base_url' => 'https://api.opper.ai',
        'api_key' => 'test-key',
        'model' => 'deepseek-v4.1-flash',
        'timeout' => 30,
    ]);

    $runs = $planner->plan(new TripPlanInput(
        stores: [['id' => 10, 'name' => 'Lidl', 'color' => '#0050aa']],
        items: [
            makePlannerItem(['shopping_item_id' => 1, 'name' => 'Milk', 'preferred_store_id' => 10, 'urgency' => 'overdue']),
            makePlannerItem(['shopping_item_id' => 2, 'name' => 'Bread', 'preferred_store_id' => 10, 'urgency' => 'due_soon']),
        ],
    ));

    expect($runs)->toHaveCount(1)
        ->and($runs[0]->storeId)->toBe(10)
        ->and(array_map(fn ($item) => $item->shoppingItemId, $runs[0]->items))->toBe([1, 2])
        ->and($runs[0]->items[0]->note)->toBe('first');
});

test('opper trip planner falls back to rule-based planner on HTTP error, timeout, invalid JSON, or omitted items', function () {
    $input = new TripPlanInput(
        stores: [['id' => 10, 'name' => 'Lidl', 'color' => '#0050aa']],
        items: [
            makePlannerItem(['shopping_item_id' => 1, 'name' => 'Milk', 'preferred_store_id' => 10, 'urgency' => 'overdue']),
            makePlannerItem(['shopping_item_id' => 2, 'name' => 'Bread', 'preferred_store_id' => 10, 'urgency' => 'due_soon']),
        ],
    );

    $planner = new OpperTripPlanner([
        'base_url' => 'https://api.opper.ai',
        'api_key' => 'test-key',
        'model' => 'deepseek-v4.1-flash',
        'timeout' => 30,
    ]);

    Http::fake([
        'https://api.opper.ai/compat/chat/completions' => Http::sequence()
            ->push(['error' => ['message' => 'Server error']], 500)
            ->pushResponse(fn () => throw new ConnectionException('Timed out'))
            ->push(['choices' => [['message' => ['content' => '{invalid-json']]]], 200)
            ->push(['choices' => [['message' => ['content' => json_encode([
                'runs' => [[
                    'store_id' => 10,
                    'reason' => 'Incomplete run',
                    'suggested_day' => 'Today',
                    'items' => [['shopping_item_id' => 1, 'note' => null]],
                ]],
            ])]]]], 200),
    ]);

    foreach (range(1, 4) as $attempt) {
        $runs = $planner->plan($input);

        expect($runs)->toHaveCount(1)
            ->and($runs[0]->storeId)->toBe(10)
            ->and($runs[0]->reason)->toBe('Preferred store for 2 items')
            ->and($runs[0]->suggestedDay)->toBe('Today')
            ->and(array_map(fn ($item) => $item->shoppingItemId, $runs[0]->items))->toBe([1, 2]);
    }
});

test('opper trip planner falls back to rule-based planner on empty or malformed responses', function () {
    $input = new TripPlanInput(
        stores: [['id' => 10, 'name' => 'Lidl', 'color' => '#0050aa']],
        items: [
            makePlannerItem(['shopping_item_id' => 1, 'name' => 'Milk', 'preferred_store_id' => 10, 'urgency' => 'overdue']),
            makePlannerItem(['shopping_item_id' => 2, 'name' => 'Bread', 'preferred_store_id' => 10, 'urgency' => 'due_soon']),
        ],
    );

    $planner = new OpperTripPlanner([
        'base_url' => 'https://api.opper.ai',
        'api_key' => 'test-key',
        'model' => 'deepseek-v4.1-flash',
        'timeout' => 30,
    ]);

    Http::fake([
        'https://api.opper.ai/compat/chat/completions' => Http::sequence()
            ->push(['choices' => [['message' => ['content' => '{}']]]], 200)
            ->push(['choices' => [['message' => ['content' => json_encode(['runs' => []])]]]], 200)
            ->push(['choices' => [['message' => ['content' => '']]]], 200)
            ->push(['choices' => [['message' => ['content' => json_encode(['runs' => 'not-an-array'])]]]], 200)
            ->push(['choices' => []], 200),
    ]);

    foreach (range(1, 5) as $attempt) {
        $runs = $planner->plan($input);

        expect($runs)->toHaveCount(1)
            ->and($runs[0]->storeId)->toBe(10)
            ->and($runs[0]->reason)->toBe('Preferred store for 2 items')
            ->and($runs[0]->suggestedDay)->toBe('Today')
            ->and(array_map(fn ($item) => $item->shoppingItemId, $runs[0]->items))->toBe([1, 2]);
    }
});

test('opper trip planner rejects unknown stores and malformed item identifiers by falling back when items are omitted', function () {
    $input = new TripPlanInput(
        stores: [['id' => 10, 'name' => 'Lidl', 'color' => '#0050aa']],
        items: [
            makePlannerItem(['shopping_item_id' => 1, 'name' => 'Milk', 'preferred_store_id' => 10, 'urgency' => 'overdue']),
            makePlannerItem(['shopping_item_id' => 2, 'name' => 'Bread', 'preferred_store_id' => 10, 'urgency' => 'due_soon']),
        ],
    );

    $planner = new OpperTripPlanner([
        'base_url' => 'https://api.opper.ai',
        'api_key' => 'test-key',
        'model' => 'deepseek-v4.1-flash',
        'timeout' => 30,
    ]);

    Http::fake([
        'https://api.opper.ai/compat/chat/completions' => Http::sequence()
            ->push(['choices' => [['message' => ['content' => json_encode([
                'runs' => [[
                    'store_id' => 999,
                    'reason' => 'Hallucinated store only',
                    'suggested_day' => 'Today',
                    'items' => [['shopping_item_id' => 1], ['shopping_item_id' => 2]],
                ]],
            ])]]]], 200)
            ->push(['choices' => [['message' => ['content' => json_encode([
                'runs' => [[
                    'store_id' => '10',
                    'reason' => 'String store id',
                    'suggested_day' => 'Today',
                    'items' => [['shopping_item_id' => 1], ['shopping_item_id' => 2]],
                ]],
            ])]]]], 200)
            ->push(['choices' => [['message' => ['content' => json_encode([
                'runs' => [[
                    'store_id' => 10,
                    'reason' => 'String item ids',
                    'suggested_day' => 'Today',
                    'items' => [['shopping_item_id' => '1'], ['shopping_item_id' => '2']],
                ]],
            ])]]]], 200),
    ]);

    foreach (range(1, 3) as $attempt) {
        $runs = $planner->plan($input);

        expect($runs)->toHaveCount(1)
            ->and($runs[0]->storeId)->toBe(10)
            ->and($runs[0]->reason)->toBe('Preferred store for 2 items')
            ->and($runs[0]->suggestedDay)->toBe('Today')
            ->and(array_map(fn ($item) => $item->shoppingItemId, $runs[0]->items))->toBe([1, 2]);
    }
});

test('trip planner manager resolves null and opper drivers', function () {
    config()->set('shopping.planner', [
        'driver' => 'null',
        'base_url' => 'https://api.opper.ai',
        'api_key' => 'test-key',
        'model' => 'deepseek-v4.1-flash',
        'timeout' => 30,
    ]);

    $manager = app(TripPlannerManager::class);

    expect($manager->driver())->toBeInstanceOf(RuleBasedTripPlanner::class)
        ->and($manager->driver('opper'))->toBeInstanceOf(OpperTripPlanner::class);
});

test('trip planner manager defaults to the rule-based driver when planner config is missing', function () {
    config()->set('shopping.planner', []);

    $manager = app(TripPlannerManager::class);

    expect($manager->driver())->toBeInstanceOf(RuleBasedTripPlanner::class)
        ->and($manager->driver('opper'))->toBeInstanceOf(OpperTripPlanner::class);
});
