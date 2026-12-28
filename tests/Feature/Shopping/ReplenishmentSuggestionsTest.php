<?php

use App\Models\Calendar;
use App\Models\User;
use App\Shopping\Enums\ShoppingCategory;
use App\Shopping\Models\Receipt;
use App\Shopping\Models\ReceiptLine;
use App\Shopping\Models\ShoppingItem;
use App\Shopping\Models\ShoppingListEntry;
use App\Shopping\Models\Store;
use App\Shopping\Planner\PlannedRunItem;
use App\Shopping\Planner\PlannedStoreRun;
use App\Shopping\Planner\RuleBasedTripPlanner;
use App\Shopping\Planner\TripPlannerManager;
use App\Shopping\Services\ReplenishmentCadenceService;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\Store as CacheStore;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\FakeTripPlanner;

afterEach(function (): void {
    Carbon::setTestNow();
});

function createConfirmedPurchase(
    Calendar $calendar,
    ShoppingItem $item,
    string $purchasedAt,
    ?Store $store = null,
    ?float $unitPrice = null,
): ReceiptLine {
    $receipt = Receipt::factory()
        ->onCalendar($calendar)
        ->confirmed()
        ->create([
            'store_id' => $store?->id,
            'purchased_at' => $purchasedAt,
            'confirmed_at' => "{$purchasedAt} 12:00:00",
            'currency' => 'RON',
        ]);

    return ReceiptLine::factory()
        ->forReceipt($receipt)
        ->create([
            'shopping_item_id' => $item->id,
            'unit_price' => $unitPrice,
            'line_total' => $unitPrice,
            'quantity' => 1,
            'is_ignored' => false,
        ]);
}

test('shopping index includes due suggestions prop and catalog index includes cadence_summary prop', function (): void {
    Carbon::setTestNow(Carbon::parse('2026-12-20 10:00:00'));

    $owner = User::factory()->create();
    $calendar = calendarFor($owner);
    $calendar->setModule(Calendar::MODULE_SHOPPING, true);
    $owner->switchTo($calendar);

    $store = Store::factory()->onCalendar($calendar)->create(['name' => 'Lidl']);

    // Due item: bought Dec 5 and Dec 12 (7-day interval, due Dec 19 => overdue)
    $milk = ShoppingItem::factory()->onCalendar($calendar)->create([
        'name' => 'Whole Milk',
        'category' => ShoppingCategory::Dairy,
        'preferred_store_id' => $store->id,
    ]);
    createConfirmedPurchase($calendar, $milk, '2026-12-05', $store, 8.50);
    createConfirmedPurchase($calendar, $milk, '2026-12-12', $store, 8.50);

    // Snoozed item: should not appear in shopping.index suggestions
    $bread = ShoppingItem::factory()->onCalendar($calendar)->create([
        'name' => 'Sourdough Bread',
        'snoozed_until' => Carbon::now()->addDays(3),
    ]);
    createConfirmedPurchase($calendar, $bread, '2026-12-05');
    createConfirmedPurchase($calendar, $bread, '2026-12-12');

    // No history and no manual cadence => cadence_summary is null on catalog
    $salt = ShoppingItem::factory()->onCalendar($calendar)->create([
        'name' => 'Sea Salt',
    ]);

    $this->actingAs($owner)
        ->get(route('shopping.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('shopping/Index')
            ->has('suggestions', 1)
            ->where('suggestions.0.shopping_item_id', $milk->id)
            ->where('suggestions.0.urgency', 'overdue')
            ->where('suggestions.0.recommended_store_id', $store->id)
        );

    $this->actingAs($owner)
        ->get(route('shopping.catalog.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('shopping/Catalog')
            ->has('items', 3)
            ->where('items.0.name', 'Sea Salt')
            ->where('items.0.cadence_summary', null)
            ->where('items.1.name', 'Sourdough Bread')
            ->where('items.1.cadence_summary.is_snoozed', true)
            ->where('items.2.name', 'Whole Milk')
            ->where('items.2.cadence_summary.interval_days', 7)
        );
});

test('accept creates unchecked entry idempotently, clears snooze, and respects recommended or override store', function (): void {
    Carbon::setTestNow(Carbon::parse('2026-12-20 10:00:00'));

    $owner = User::factory()->create();
    $member = User::factory()->create();
    $calendar = calendarFor($owner, $member);
    $calendar->setModule(Calendar::MODULE_SHOPPING, true);
    $member->switchTo($calendar);

    $bestStore = Store::factory()->onCalendar($calendar)->create(['name' => 'Kaufland']);
    $overrideStore = Store::factory()->onCalendar($calendar)->create(['name' => 'Mega Image']);

    $milk = ShoppingItem::factory()->onCalendar($calendar)->create([
        'name' => 'Whole Milk',
        'category' => ShoppingCategory::Dairy,
        'preferred_store_id' => null,
        'default_quantity' => 2,
        'default_unit' => 'L',
        'snoozed_until' => Carbon::now()->addDays(2),
    ]);
    createConfirmedPurchase($calendar, $milk, '2026-12-05', $bestStore, 7.99);
    createConfirmedPurchase($calendar, $milk, '2026-12-12', $bestStore, 7.99);

    // First accept: uses recommended best-price store and clears snoozed_until
    $this->actingAs($member)
        ->post(route('shopping.suggestions.accept', $milk), [
            'calendar_id' => $calendar->id,
        ])
        ->assertRedirect();

    $entries = ShoppingListEntry::query()
        ->inCalendar($calendar)
        ->where('shopping_item_id', $milk->id)
        ->where('is_checked', false)
        ->get();

    expect($entries)->toHaveCount(1)
        ->and($entries->first()->store_id)->toBe($bestStore->id)
        ->and((float) $entries->first()->quantity)->toBe(2.0)
        ->and($entries->first()->unit)->toBe('L')
        ->and($entries->first()->category)->toBe(ShoppingCategory::Dairy)
        ->and($milk->fresh()->snoozed_until)->toBeNull();

    // Duplicate accept: idempotent, does not create a second unchecked entry
    $this->actingAs($member)
        ->post(route('shopping.suggestions.accept', $milk), [
            'calendar_id' => $calendar->id,
        ])
        ->assertRedirect();

    expect(
        ShoppingListEntry::query()
            ->inCalendar($calendar)
            ->where('shopping_item_id', $milk->id)
            ->where('is_checked', false)
            ->count(),
    )->toBe(1);

    // Accept with explicit store override on another item
    $coffee = ShoppingItem::factory()->onCalendar($calendar)->create([
        'name' => 'Coffee Beans',
        'preferred_store_id' => $bestStore->id,
    ]);

    $this->actingAs($member)
        ->post(route('shopping.suggestions.accept', $coffee), [
            'calendar_id' => $calendar->id,
            'store_id' => $overrideStore->id,
        ])
        ->assertRedirect();

    $coffeeEntry = ShoppingListEntry::query()
        ->inCalendar($calendar)
        ->where('shopping_item_id', $coffee->id)
        ->firstOrFail();

    expect($coffeeEntry->store_id)->toBe($overrideStore->id);
});

test('acceptBulk adds missing items, skips already-unchecked and snoozed items, and distinguishes omitted vs explicit null store_id', function (): void {
    Carbon::setTestNow(Carbon::parse('2026-12-20 10:00:00'));

    $owner = User::factory()->create();
    $calendar = calendarFor($owner);
    $calendar->setModule(Calendar::MODULE_SHOPPING, true);
    $owner->switchTo($calendar);

    $preferredStore = Store::factory()->onCalendar($calendar)->create(['name' => 'Lidl']);
    $overrideStore = Store::factory()->onCalendar($calendar)->create(['name' => 'Carrefour']);

    $snoozedUntil = Carbon::now()->addDays(4);
    $snoozedMilk = ShoppingItem::factory()->onCalendar($calendar)->create([
        'name' => 'Milk',
        'preferred_store_id' => $preferredStore->id,
        'snoozed_until' => $snoozedUntil,
    ]);
    createConfirmedPurchase($calendar, $snoozedMilk, '2026-12-05');
    createConfirmedPurchase($calendar, $snoozedMilk, '2026-12-12');

    $bread = ShoppingItem::factory()->onCalendar($calendar)->create([
        'name' => 'Bread',
        'preferred_store_id' => $preferredStore->id,
    ]);
    createConfirmedPurchase($calendar, $bread, '2026-12-05');
    createConfirmedPurchase($calendar, $bread, '2026-12-12');

    $eggs = ShoppingItem::factory()->onCalendar($calendar)->create([
        'name' => 'Eggs',
        'preferred_store_id' => $preferredStore->id,
    ]);
    createConfirmedPurchase($calendar, $eggs, '2026-12-05');
    createConfirmedPurchase($calendar, $eggs, '2026-12-12');

    $butter = ShoppingItem::factory()->onCalendar($calendar)->create([
        'name' => 'Butter',
        'preferred_store_id' => $preferredStore->id,
    ]);
    createConfirmedPurchase($calendar, $butter, '2026-12-05');
    createConfirmedPurchase($calendar, $butter, '2026-12-12');

    $cheese = ShoppingItem::factory()->onCalendar($calendar)->create([
        'name' => 'Cheese',
        'preferred_store_id' => $preferredStore->id,
    ]);
    createConfirmedPurchase($calendar, $cheese, '2026-12-05');
    createConfirmedPurchase($calendar, $cheese, '2026-12-12');

    $recentlyBoughtCoffee = ShoppingItem::factory()->onCalendar($calendar)->create([
        'name' => 'Coffee',
        'preferred_store_id' => $preferredStore->id,
    ]);
    // Bought Dec 5, Dec 12, and then confirmed again today (Dec 20) -> no longer due
    createConfirmedPurchase($calendar, $recentlyBoughtCoffee, '2026-12-05');
    createConfirmedPurchase($calendar, $recentlyBoughtCoffee, '2026-12-12');
    createConfirmedPurchase($calendar, $recentlyBoughtCoffee, '2026-12-20');

    // Bread is already unchecked on the list
    ShoppingListEntry::factory()->onCalendar($calendar)->create([
        'shopping_item_id' => $bread->id,
        'store_id' => $preferredStore->id,
        'name' => 'Bread',
        'is_checked' => false,
    ]);

    // 1) Explicit store_id override + snoozed and recently-purchased items skipped
    $this->actingAs($owner)
        ->post(route('shopping.suggestions.accept-bulk'), [
            'calendar_id' => $calendar->id,
            'item_ids' => [$snoozedMilk->id, $bread->id, $eggs->id, $recentlyBoughtCoffee->id],
            'store_id' => $overrideStore->id,
        ])
        ->assertRedirect();

    expect(
        ShoppingListEntry::query()->inCalendar($calendar)->where('is_checked', false)->count(),
    )->toBe(2);

    expect(
        ShoppingListEntry::query()->inCalendar($calendar)->where('shopping_item_id', $snoozedMilk->id)->exists(),
    )->toBeFalse()
        ->and(
            ShoppingListEntry::query()->inCalendar($calendar)->where('shopping_item_id', $recentlyBoughtCoffee->id)->exists(),
        )->toBeFalse()
        ->and($snoozedMilk->fresh()->snoozed_until?->toDateTimeString())->toBe($snoozedUntil->toDateTimeString())
        ->and(
            ShoppingListEntry::query()->inCalendar($calendar)->where('shopping_item_id', $eggs->id)->firstOrFail()->store_id,
        )->toBe($overrideStore->id)
        ->and(
            ShoppingListEntry::query()->inCalendar($calendar)->where('shopping_item_id', $bread->id)->count(),
        )->toBe(1);

    // 2) Omitted store_id falls back to item's recommended/preferred store
    $this->actingAs($owner)
        ->post(route('shopping.suggestions.accept-bulk'), [
            'calendar_id' => $calendar->id,
            'item_ids' => [$butter->id],
        ])
        ->assertRedirect();

    expect(
        ShoppingListEntry::query()->inCalendar($calendar)->where('shopping_item_id', $butter->id)->firstOrFail()->store_id,
    )->toBe($preferredStore->id);

    // 3) Explicit store_id: null ("Any store" planned run) stores null instead of falling back
    $this->actingAs($owner)
        ->post(route('shopping.suggestions.accept-bulk'), [
            'calendar_id' => $calendar->id,
            'item_ids' => [$cheese->id],
            'store_id' => null,
        ])
        ->assertRedirect();

    expect(
        ShoppingListEntry::query()->inCalendar($calendar)->where('shopping_item_id', $cheese->id)->firstOrFail()->store_id,
    )->toBeNull();
});

test('snooze hides suggestion until expiry', function (): void {
    Carbon::setTestNow(Carbon::parse('2026-12-20 10:00:00'));

    $owner = User::factory()->create();
    $calendar = calendarFor($owner);
    $calendar->setModule(Calendar::MODULE_SHOPPING, true);
    $owner->switchTo($calendar);

    $milk = ShoppingItem::factory()->onCalendar($calendar)->create(['name' => 'Milk']);
    createConfirmedPurchase($calendar, $milk, '2026-12-05');
    createConfirmedPurchase($calendar, $milk, '2026-12-12');

    $this->actingAs($owner)
        ->post(route('shopping.suggestions.snooze', $milk), [
            'calendar_id' => $calendar->id,
            'days' => 5,
        ])
        ->assertRedirect();

    expect($milk->fresh()->snoozed_until?->toDateTimeString())->toBe('2026-12-25 10:00:00');

    // Hidden while snoozed
    $this->actingAs($owner)
        ->get(route('shopping.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->has('suggestions', 0));

    // Reappears once snooze expires
    Carbon::setTestNow(Carbon::parse('2026-12-25 11:00:00'));

    $this->actingAs($owner)
        ->get(route('shopping.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('suggestions', 1)
            ->where('suggestions.0.shopping_item_id', $milk->id)
        );
});

test('planTrips returns planned runs JSON with default rule-based driver and FakeTripPlanner', function (): void {
    Carbon::setTestNow(Carbon::parse('2026-12-20 10:00:00'));

    $owner = User::factory()->create();
    $calendar = calendarFor($owner);
    $calendar->setModule(Calendar::MODULE_SHOPPING, true);
    $owner->switchTo($calendar);

    $lidl = Store::factory()->onCalendar($calendar)->create(['name' => 'Lidl', 'color' => '#0050aa']);
    $milk = ShoppingItem::factory()->onCalendar($calendar)->create([
        'name' => 'Whole Milk',
        'preferred_store_id' => $lidl->id,
    ]);
    createConfirmedPurchase($calendar, $milk, '2026-12-05', $lidl, 7.50);
    createConfirmedPurchase($calendar, $milk, '2026-12-12', $lidl, 7.50);

    // Default rule-based driver
    config()->set('shopping.planner.driver', 'null');

    $this->actingAs($owner)
        ->postJson(route('shopping.suggestions.plan-trips'), [
            'calendar_id' => $calendar->id,
        ])
        ->assertOk()
        ->assertJson([
            'calendar_id' => $calendar->id,
        ])
        ->assertJsonPath('runs.0.store_id', $lidl->id)
        ->assertJsonPath('runs.0.store_name', 'Lidl')
        ->assertJsonPath('runs.0.items.0.shopping_item_id', $milk->id);

    // FakeTripPlanner driver
    $fake = (new FakeTripPlanner)->willReturn([
        new PlannedStoreRun(
            storeId: $lidl->id,
            storeName: 'Lidl',
            storeColor: '#0050aa',
            reason: 'Fake AI grouping',
            suggestedDay: 'Today',
            items: [
                new PlannedRunItem(shoppingItemId: $milk->id, name: 'Whole Milk', note: '2 L'),
            ],
        ),
    ]);

    app(TripPlannerManager::class)->extend('fake', static fn (): FakeTripPlanner => $fake);
    config()->set('shopping.planner.driver', 'fake');

    $this->actingAs($owner)
        ->postJson(route('shopping.suggestions.plan-trips'), [
            'calendar_id' => $calendar->id,
        ])
        ->assertOk()
        ->assertJson([
            'calendar_id' => $calendar->id,
            'runs' => [
                [
                    'store_id' => $lidl->id,
                    'store_name' => 'Lidl',
                    'reason' => 'Fake AI grouping',
                    'suggested_day' => 'Today',
                    'items' => [
                        [
                            'shopping_item_id' => $milk->id,
                            'name' => 'Whole Milk',
                            'note' => '2 L',
                        ],
                    ],
                ],
            ],
        ]);

    expect($fake->calls)->toBe(1)
        ->and($fake->lastInput?->items)->toHaveCount(1);
});

test('stale-tab calendar_id mismatch returns 404 and cross-calendar models are rejected', function (): void {
    $owner = User::factory()->create();
    $calendarA = calendarFor($owner);
    $calendarA->setModule(Calendar::MODULE_SHOPPING, true);

    $calendarB = calendarFor($owner);
    $calendarB->setModule(Calendar::MODULE_SHOPPING, true);

    $owner->switchTo($calendarA);

    $itemA = ShoppingItem::factory()->onCalendar($calendarA)->create(['name' => 'Item A']);
    $itemB = ShoppingItem::factory()->onCalendar($calendarB)->create(['name' => 'Item B']);
    $storeB = Store::factory()->onCalendar($calendarB)->create(['name' => 'Store B']);

    // Stale-tab calendar_id mismatch -> 404 on all 4 endpoints
    $this->actingAs($owner)
        ->post(route('shopping.suggestions.accept', $itemA), ['calendar_id' => $calendarB->id])
        ->assertNotFound();

    $this->actingAs($owner)
        ->post(route('shopping.suggestions.accept-bulk'), [
            'calendar_id' => $calendarB->id,
            'item_ids' => [$itemA->id],
        ])
        ->assertNotFound();

    $this->actingAs($owner)
        ->post(route('shopping.suggestions.snooze', $itemA), ['calendar_id' => $calendarB->id])
        ->assertNotFound();

    $this->actingAs($owner)
        ->postJson(route('shopping.suggestions.plan-trips'), ['calendar_id' => $calendarB->id])
        ->assertNotFound();

    // Cross-calendar route-model-bound item -> 404
    $this->actingAs($owner)
        ->post(route('shopping.suggestions.accept', $itemB))
        ->assertNotFound();

    $this->actingAs($owner)
        ->post(route('shopping.suggestions.snooze', $itemB))
        ->assertNotFound();

    // Cross-calendar store_id on accept -> validation error
    $this->actingAs($owner)
        ->postJson(route('shopping.suggestions.accept', $itemA), [
            'calendar_id' => $calendarA->id,
            'store_id' => $storeB->id,
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['store_id']);

    // Cross-calendar item_ids and store_id on acceptBulk -> validation error
    $this->actingAs($owner)
        ->postJson(route('shopping.suggestions.accept-bulk'), [
            'calendar_id' => $calendarA->id,
            'item_ids' => [$itemB->id],
            'store_id' => $storeB->id,
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['item_ids.0', 'store_id']);
});

test('suggestion routes are named and guarded by auth, verified, and the shopping module', function (): void {
    $expectedRoutes = [
        'shopping.suggestions.accept' => ['shopping/suggestions/{item}/accept', 'POST'],
        'shopping.suggestions.accept-bulk' => ['shopping/suggestions/accept-bulk', 'POST'],
        'shopping.suggestions.snooze' => ['shopping/suggestions/{item}/snooze', 'POST'],
        'shopping.suggestions.plan-trips' => ['shopping/suggestions/plan-trips', 'POST'],
    ];

    foreach ($expectedRoutes as $name => [$uri, $method]) {
        $route = Route::getRoutes()->getByName($name);

        expect($route)->not->toBeNull()
            ->and($route->uri())->toBe($uri)
            ->and($route->methods())->toContain($method)
            ->and($route->gatherMiddleware())->toContain('auth')
            ->and($route->gatherMiddleware())->toContain('verified')
            ->and($route->gatherMiddleware())->toContain('shopping.enabled');
    }

    $owner = User::factory()->create();
    $calendar = calendarFor($owner);
    $calendar->setModule(Calendar::MODULE_SHOPPING, true);
    $item = ShoppingItem::factory()->onCalendar($calendar)->create(['name' => 'Milk']);

    $guestRequests = [
        fn () => $this->post(route('shopping.suggestions.accept', $item)),
        fn () => $this->post(route('shopping.suggestions.accept-bulk'), ['item_ids' => [$item->id]]),
        fn () => $this->post(route('shopping.suggestions.snooze', $item)),
        fn () => $this->post(route('shopping.suggestions.plan-trips')),
    ];

    foreach ($guestRequests as $send) {
        $send()->assertRedirect(route('login'));
    }

    $unverified = User::factory()->unverified()->create();
    $unverifiedCalendar = calendarFor($unverified);
    $unverifiedCalendar->setModule(Calendar::MODULE_SHOPPING, true);
    $unverifiedItem = ShoppingItem::factory()->onCalendar($unverifiedCalendar)->create(['name' => 'Bread']);

    $this->actingAs($unverified);

    $unverifiedRequests = [
        fn () => $this->post(route('shopping.suggestions.accept', $unverifiedItem)),
        fn () => $this->post(route('shopping.suggestions.accept-bulk'), ['item_ids' => [$unverifiedItem->id]]),
        fn () => $this->post(route('shopping.suggestions.snooze', $unverifiedItem)),
        fn () => $this->post(route('shopping.suggestions.plan-trips')),
    ];

    foreach ($unverifiedRequests as $send) {
        $send()->assertRedirect(route('verification.notice'));
    }

    $disabledOwner = User::factory()->create();
    $disabledCalendar = calendarFor($disabledOwner);
    $disabledCalendar->setModule(Calendar::MODULE_SHOPPING, false);
    $disabledItem = ShoppingItem::factory()->onCalendar($disabledCalendar)->create(['name' => 'Eggs']);
    $disabledOwner->switchTo($disabledCalendar);

    $this->actingAs($disabledOwner);

    $disabledRequests = [
        fn () => $this->post(route('shopping.suggestions.accept', $disabledItem)),
        fn () => $this->post(route('shopping.suggestions.accept-bulk'), ['item_ids' => [$disabledItem->id]]),
        fn () => $this->post(route('shopping.suggestions.snooze', $disabledItem)),
        fn () => $this->post(route('shopping.suggestions.plan-trips')),
    ];

    foreach ($disabledRequests as $send) {
        $send()->assertForbidden();
    }
});

test('accept, acceptBulk, and snooze enforce update authorization on items', function (): void {
    Carbon::setTestNow(Carbon::parse('2026-12-20 10:00:00'));

    Gate::policy(ShoppingItem::class, ReplenishmentSuggestionsDenyItemPolicy::class);

    $owner = User::factory()->create();
    $calendar = calendarFor($owner);
    $calendar->setModule(Calendar::MODULE_SHOPPING, true);
    $owner->switchTo($calendar);

    $snoozedUntil = Carbon::now()->addDays(2);
    $milk = ShoppingItem::factory()->onCalendar($calendar)->create([
        'name' => 'Milk',
        'snoozed_until' => $snoozedUntil,
    ]);
    $bread = ShoppingItem::factory()->onCalendar($calendar)->create(['name' => 'Bread']);

    $this->actingAs($owner)
        ->post(route('shopping.suggestions.accept', $milk), ['calendar_id' => $calendar->id])
        ->assertForbidden();

    $this->actingAs($owner)
        ->post(route('shopping.suggestions.snooze', $milk), [
            'calendar_id' => $calendar->id,
            'days' => 3,
        ])
        ->assertForbidden();

    $this->actingAs($owner)
        ->post(route('shopping.suggestions.accept-bulk'), [
            'calendar_id' => $calendar->id,
            'item_ids' => [$milk->id, $bread->id],
        ])
        ->assertForbidden();

    expect(ShoppingListEntry::query()->inCalendar($calendar)->count())->toBe(0)
        ->and($milk->fresh()->snoozed_until?->equalTo($snoozedUntil))->toBeTrue();
});

test('suggestion requests reject invalid days and unscoped or malformed bulk items', function (): void {
    $owner = User::factory()->create();
    $calendar = calendarFor($owner);
    $calendar->setModule(Calendar::MODULE_SHOPPING, true);
    $owner->switchTo($calendar);

    $item = ShoppingItem::factory()->onCalendar($calendar)->create(['name' => 'Milk']);

    $otherOwner = User::factory()->create();
    $otherCalendar = calendarFor($otherOwner);
    $otherCalendar->setModule(Calendar::MODULE_SHOPPING, true);
    $foreignItem = ShoppingItem::factory()->onCalendar($otherCalendar)->create(['name' => 'Secret']);

    $this->actingAs($owner);

    foreach ([0, 91, 'soon'] as $invalidDays) {
        $this->postJson(route('shopping.suggestions.snooze', $item), [
            'calendar_id' => $calendar->id,
            'days' => $invalidDays,
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['days']);
    }

    $this->postJson(route('shopping.suggestions.accept-bulk'), [
        'calendar_id' => $calendar->id,
    ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['item_ids']);

    $this->postJson(route('shopping.suggestions.accept-bulk'), [
        'calendar_id' => $calendar->id,
        'item_ids' => [],
    ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['item_ids']);

    $this->postJson(route('shopping.suggestions.accept-bulk'), [
        'calendar_id' => $calendar->id,
        'item_ids' => [$item->id, $item->id],
    ])->assertUnprocessable();

    $this->postJson(route('shopping.suggestions.accept-bulk'), [
        'calendar_id' => $calendar->id,
        'item_ids' => [$item->id, $foreignItem->id],
    ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['item_ids.1']);

    $this->postJson(route('shopping.suggestions.accept', $item), [
        'calendar_id' => $calendar->id,
        'store_id' => 999999,
    ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['store_id']);

    expect(ShoppingListEntry::query()->inCalendar($calendar)->count())->toBe(0)
        ->and($item->fresh()->snoozed_until)->toBeNull();
});

test('snooze uses the configured default duration when days is omitted', function (): void {
    Carbon::setTestNow(Carbon::parse('2026-12-20 10:00:00'));

    $owner = User::factory()->create();
    $calendar = calendarFor($owner);
    $calendar->setModule(Calendar::MODULE_SHOPPING, true);
    $owner->switchTo($calendar);

    $item = ShoppingItem::factory()->onCalendar($calendar)->create(['name' => 'Milk']);
    config()->set('shopping.replenishment.default_snooze_days', 10);

    $this->actingAs($owner)
        ->post(route('shopping.suggestions.snooze', $item), [
            'calendar_id' => $calendar->id,
        ])
        ->assertRedirect();

    expect($item->fresh()->snoozed_until?->toDateTimeString())->toBe('2026-12-30 10:00:00');
});

test('accept adds a new unchecked entry when the item only has a checked entry', function (): void {
    Carbon::setTestNow(Carbon::parse('2026-12-20 10:00:00'));

    $owner = User::factory()->create();
    $calendar = calendarFor($owner);
    $calendar->setModule(Calendar::MODULE_SHOPPING, true);
    $owner->switchTo($calendar);

    $store = Store::factory()->onCalendar($calendar)->create(['name' => 'Lidl']);
    $item = ShoppingItem::factory()->onCalendar($calendar)->create([
        'name' => 'Whole Milk',
        'preferred_store_id' => null,
        'snoozed_until' => Carbon::now()->addDays(3),
    ]);
    createConfirmedPurchase($calendar, $item, '2026-12-05', $store, 4.20);
    createConfirmedPurchase($calendar, $item, '2026-12-12', $store, 4.20);

    ShoppingListEntry::factory()->onCalendar($calendar)->checked($owner)->create([
        'shopping_item_id' => $item->id,
        'store_id' => $store->id,
        'name' => $item->name,
        'category' => $item->category,
    ]);

    $this->actingAs($owner)
        ->post(route('shopping.suggestions.accept', $item), [
            'calendar_id' => $calendar->id,
        ])
        ->assertRedirect();

    expect(
        ShoppingListEntry::query()->inCalendar($calendar)->where('shopping_item_id', $item->id)->count(),
    )->toBe(2)
        ->and(
            ShoppingListEntry::query()->inCalendar($calendar)
                ->where('shopping_item_id', $item->id)
                ->where('is_checked', false)
                ->firstOrFail()
                ->store_id,
        )->toBe($store->id)
        ->and($item->fresh()->snoozed_until)->toBeNull();

    $this->actingAs($owner)
        ->post(route('shopping.suggestions.accept', $item), [
            'calendar_id' => $calendar->id,
        ])
        ->assertRedirect();

    expect(
        ShoppingListEntry::query()->inCalendar($calendar)->where('shopping_item_id', $item->id)->count(),
    )->toBe(2)
        ->and(
            ShoppingListEntry::query()->inCalendar($calendar)
                ->where('shopping_item_id', $item->id)
                ->where('is_checked', false)
                ->count(),
        )->toBe(1);
});

test('acceptBulk without store override uses preferred, best-price and null store fallbacks and is idempotent', function (): void {
    Carbon::setTestNow(Carbon::parse('2026-12-20 10:00:00'));

    $owner = User::factory()->create();
    $calendar = calendarFor($owner);
    $calendar->setModule(Calendar::MODULE_SHOPPING, true);
    $owner->switchTo($calendar);

    $preferredStore = Store::factory()->onCalendar($calendar)->create(['name' => 'Lidl']);
    $bestStore = Store::factory()->onCalendar($calendar)->create(['name' => 'Kaufland']);

    $bread = ShoppingItem::factory()->onCalendar($calendar)->create([
        'name' => 'Bread',
        'preferred_store_id' => $preferredStore->id,
        'snoozed_until' => Carbon::now()->subDay(),
    ]);
    createConfirmedPurchase($calendar, $bread, '2026-12-05', $preferredStore, 5.00);
    createConfirmedPurchase($calendar, $bread, '2026-12-12', $preferredStore, 5.00);

    $yogurt = ShoppingItem::factory()->onCalendar($calendar)->create([
        'name' => 'Yogurt',
        'preferred_store_id' => null,
        'snoozed_until' => Carbon::now()->subDay(),
    ]);
    createConfirmedPurchase($calendar, $yogurt, '2026-12-05', $bestStore, 3.50);
    createConfirmedPurchase($calendar, $yogurt, '2026-12-12', $bestStore, 3.50);

    $salt = ShoppingItem::factory()->onCalendar($calendar)->create([
        'name' => 'Sea Salt',
        'preferred_store_id' => null,
    ]);
    createConfirmedPurchase($calendar, $salt, '2026-12-05');
    createConfirmedPurchase($calendar, $salt, '2026-12-12');

    $itemIds = [$bread->id, $yogurt->id, $salt->id];

    $this->actingAs($owner)
        ->post(route('shopping.suggestions.accept-bulk'), [
            'calendar_id' => $calendar->id,
            'item_ids' => $itemIds,
        ])
        ->assertRedirect();

    $entries = ShoppingListEntry::query()
        ->inCalendar($calendar)
        ->whereIn('shopping_item_id', $itemIds)
        ->get()
        ->keyBy('shopping_item_id');

    expect($entries)->toHaveCount(3)
        ->and($entries[$bread->id]->store_id)->toBe($preferredStore->id)
        ->and($entries[$yogurt->id]->store_id)->toBe($bestStore->id)
        ->and($entries[$salt->id]->store_id)->toBeNull();

    $this->actingAs($owner)
        ->post(route('shopping.suggestions.accept-bulk'), [
            'calendar_id' => $calendar->id,
            'item_ids' => $itemIds,
        ])
        ->assertRedirect();

    expect(
        ShoppingListEntry::query()->inCalendar($calendar)->whereIn('shopping_item_id', $itemIds)->count(),
    )->toBe(3);
});

test('acceptBulk rolls back all inserts when a later entry fails', function (): void {
    Carbon::setTestNow(Carbon::parse('2026-12-20 10:00:00'));

    $owner = User::factory()->create();
    $calendar = calendarFor($owner);
    $calendar->setModule(Calendar::MODULE_SHOPPING, true);
    $owner->switchTo($calendar);

    $milk = ShoppingItem::factory()->onCalendar($calendar)->create(['name' => 'Milk']);
    $bread = ShoppingItem::factory()->onCalendar($calendar)->create(['name' => 'Bread']);
    createConfirmedPurchase($calendar, $milk, '2026-12-05');
    createConfirmedPurchase($calendar, $milk, '2026-12-12');
    createConfirmedPurchase($calendar, $bread, '2026-12-05');
    createConfirmedPurchase($calendar, $bread, '2026-12-12');

    Event::listen('eloquent.creating: '.ShoppingListEntry::class, function (ShoppingListEntry $entry) use ($bread): void {
        if ($entry->shopping_item_id === $bread->id) {
            throw new RuntimeException('boom');
        }
    });

    $this->withoutExceptionHandling();

    expect(fn () => $this->actingAs($owner)->post(route('shopping.suggestions.accept-bulk'), [
        'calendar_id' => $calendar->id,
        'item_ids' => [$milk->id, $bread->id],
    ]))->toThrow(RuntimeException::class, 'boom');

    expect(ShoppingListEntry::query()->inCalendar($calendar)->count())->toBe(0);
});

test('accept and acceptBulk run their database transaction inside the calendar cache lock', function (): void {
    Carbon::setTestNow(Carbon::parse('2026-12-20 10:00:00'));

    $owner = User::factory()->create();
    $calendar = calendarFor($owner);
    $calendar->setModule(Calendar::MODULE_SHOPPING, true);
    $owner->switchTo($calendar);

    $milk = ShoppingItem::factory()->onCalendar($calendar)->create(['name' => 'Milk']);
    $bread = ShoppingItem::factory()->onCalendar($calendar)->create(['name' => 'Bread']);
    createConfirmedPurchase($calendar, $bread, '2026-12-05');
    createConfirmedPurchase($calendar, $bread, '2026-12-12');

    $recorder = new ReplenishmentSuggestionsLockRecorder;
    Cache::swap(new ReplenishmentSuggestionsRecordingRepository(new ArrayStore, $recorder));

    Event::listen(TransactionBeginning::class, function () use ($recorder): void {
        $recorder->events[] = 'db:begin';
    });
    Event::listen(TransactionCommitted::class, function () use ($recorder): void {
        $recorder->events[] = 'db:commit';
    });

    $lockKey = 'shopping:calendar:'.$calendar->id.':list';

    $this->actingAs($owner)
        ->post(route('shopping.suggestions.accept', $milk), ['calendar_id' => $calendar->id])
        ->assertRedirect();

    expect($recorder->events)->toBe([
        "lock:acquired:{$lockKey}:10",
        'db:begin',
        'db:commit',
        "lock:released:{$lockKey}",
    ]);

    $recorder->events = [];

    $this->actingAs($owner)
        ->post(route('shopping.suggestions.accept-bulk'), [
            'calendar_id' => $calendar->id,
            'item_ids' => [$bread->id],
        ])
        ->assertRedirect();

    expect($recorder->events)->toBe([
        "lock:acquired:{$lockKey}:10",
        'db:begin',
        'db:commit',
        "lock:released:{$lockKey}",
    ]);
});

test('planTrips passes only actionable due items to the planner and returns empty runs when none are due', function (): void {
    Carbon::setTestNow(Carbon::parse('2026-12-20 10:00:00'));

    $owner = User::factory()->create();
    $calendar = calendarFor($owner);
    $calendar->setModule(Calendar::MODULE_SHOPPING, true);
    $owner->switchTo($calendar);

    $lidl = Store::factory()->onCalendar($calendar)->create(['name' => 'Lidl', 'color' => '#0050aa']);

    $milk = ShoppingItem::factory()->onCalendar($calendar)->create(['name' => 'Whole Milk']);
    createConfirmedPurchase($calendar, $milk, '2026-12-05', $lidl, 7.50);
    createConfirmedPurchase($calendar, $milk, '2026-12-12', $lidl, 7.50);

    $bread = ShoppingItem::factory()->onCalendar($calendar)->create([
        'name' => 'Sourdough Bread',
        'snoozed_until' => Carbon::now()->addDays(2),
    ]);
    createConfirmedPurchase($calendar, $bread, '2026-12-05', $lidl, 4.00);
    createConfirmedPurchase($calendar, $bread, '2026-12-12', $lidl, 4.00);

    $eggs = ShoppingItem::factory()->onCalendar($calendar)->create(['name' => 'Eggs']);
    createConfirmedPurchase($calendar, $eggs, '2026-12-05', $lidl, 9.00);
    createConfirmedPurchase($calendar, $eggs, '2026-12-12', $lidl, 9.00);
    ShoppingListEntry::factory()->onCalendar($calendar)->create([
        'shopping_item_id' => $eggs->id,
        'store_id' => $lidl->id,
        'name' => $eggs->name,
        'is_checked' => false,
    ]);

    $fake = (new FakeTripPlanner)->willReturn([]);

    app(TripPlannerManager::class)->extend('fake', static fn (): FakeTripPlanner => $fake);
    config()->set('shopping.planner.driver', 'fake');

    $this->actingAs($owner)
        ->postJson(route('shopping.suggestions.plan-trips'), [
            'calendar_id' => $calendar->id,
        ])
        ->assertOk()
        ->assertJsonCount(0, 'runs')
        ->assertJsonPath('calendar_id', $calendar->id);

    expect($fake->calls)->toBe(1)
        ->and($fake->lastInput?->stores)->toBe([
            ['id' => $lidl->id, 'name' => 'Lidl', 'color' => '#0050aa'],
        ])
        ->and($fake->lastInput?->items)->toHaveCount(1)
        ->and($fake->lastInput->items[0]['shopping_item_id'])->toBe($milk->id)
        ->and($fake->lastInput->items[0]['already_on_list'])->toBeFalse();
});

test('shopping provider registers cadence and trip planner services as singletons', function (): void {
    config()->set('shopping.planner.driver', 'null');

    expect(app(ReplenishmentCadenceService::class))->toBe(app(ReplenishmentCadenceService::class))
        ->and(app(TripPlannerManager::class))->toBe(app(TripPlannerManager::class))
        ->and(app(TripPlannerManager::class)->driver())->toBeInstanceOf(RuleBasedTripPlanner::class);
});

final class ReplenishmentSuggestionsDenyItemPolicy
{
    public function update(User $user, ShoppingItem $item): bool
    {
        return false;
    }
}

final class ReplenishmentSuggestionsLockRecorder
{
    /**
     * @var list<string>
     */
    public array $events = [];
}

final class ReplenishmentSuggestionsRecordingRepository extends CacheRepository
{
    public function __construct(CacheStore $store, private readonly ReplenishmentSuggestionsLockRecorder $recorder)
    {
        parent::__construct($store, []);
    }

    public function lock(string $name, int $seconds = 0, ?string $owner = null): Lock
    {
        $inner = $this->store->lock($name, $seconds, $owner);
        $recorder = $this->recorder;

        return new class($inner, $recorder, $name, $seconds) implements Lock
        {
            public function __construct(
                private readonly Lock $inner,
                private readonly ReplenishmentSuggestionsLockRecorder $recorder,
                private readonly string $name,
                private readonly int $seconds,
            ) {}

            public function get($callback = null): mixed
            {
                return $this->inner->get($callback);
            }

            public function block($seconds, $callback = null): mixed
            {
                try {
                    return $this->inner->block($seconds, function () use ($callback) {
                        $this->recorder->events[] = "lock:acquired:{$this->name}:{$this->seconds}";

                        return $callback !== null ? $callback() : true;
                    });
                } finally {
                    $this->recorder->events[] = "lock:released:{$this->name}";
                }
            }

            public function release(): bool
            {
                return $this->inner->release();
            }

            public function owner(): string
            {
                return $this->inner->owner();
            }

            public function forceRelease(): void
            {
                $this->inner->forceRelease();
            }
        };
    }
}
