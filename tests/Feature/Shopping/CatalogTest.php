<?php

use App\Models\Calendar;
use App\Models\User;
use App\Shopping\Enums\ShoppingCategory;
use App\Shopping\Models\ShoppingItem;
use App\Shopping\Models\Store;
use Inertia\Testing\AssertableInertia as Assert;

test('a household member can create, update, and delete catalog items', function () {
    $owner = User::factory()->create();
    $calendar = calendarFor($owner);
    $calendar->setModule(Calendar::MODULE_SHOPPING, true);
    $owner->switchTo($calendar);

    $store = Store::factory()->onCalendar($calendar)->create(['name' => 'Lidl']);

    $this->actingAs($owner)
        ->post(route('shopping.catalog.store'), [
            'name' => 'Lapte',
            'category' => ShoppingCategory::Dairy->value,
            'preferred_store_id' => $store->id,
            'default_quantity' => 2,
            'default_unit' => 'l',
            'restock_interval_days' => 4,
            'notes' => '3.5% grăsime',
        ])
        ->assertRedirect();

    $item = ShoppingItem::query()->inCalendar($calendar)->firstOrFail();
    expect($item->name)->toBe('Lapte')
        ->and($item->category)->toBe(ShoppingCategory::Dairy)
        ->and($item->preferred_store_id)->toBe($store->id)
        ->and($item->restock_interval_days)->toBe(4);

    $this->actingAs($owner)
        ->patch(route('shopping.catalog.update', $item), [
            'name' => 'Lapte bio',
            'category' => ShoppingCategory::Dairy->value,
            'preferred_store_id' => null,
            'default_quantity' => 1,
            'default_unit' => 'l',
            'restock_interval_days' => 7,
        ])
        ->assertRedirect();

    expect($item->fresh()->name)->toBe('Lapte bio')
        ->and($item->fresh()->preferred_store_id)->toBeNull();

    $this->actingAs($owner)
        ->delete(route('shopping.catalog.destroy', $item))
        ->assertRedirect();

    expect(ShoppingItem::find($item->id))->toBeNull();
});

test('catalog search is diacritic-insensitive for romanian text', function () {
    $owner = User::factory()->create();
    $calendar = calendarFor($owner);
    $calendar->setModule(Calendar::MODULE_SHOPPING, true);
    $owner->switchTo($calendar);

    ShoppingItem::factory()->onCalendar($calendar)->create(['name' => 'Ouă de țară']);
    ShoppingItem::factory()->onCalendar($calendar)->create(['name' => 'Brânză de vaci']);
    ShoppingItem::factory()->onCalendar($calendar)->create(['name' => 'Cafea măcinată']);

    $this->actingAs($owner)
        ->get(route('shopping.catalog.index', ['q' => 'oua']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('items', 1)
            ->where('items.0.name', 'Ouă de țară'));

    $this->actingAs($owner)
        ->get(route('shopping.catalog.index', ['q' => 'branza']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('items', 1)
            ->where('items.0.name', 'Brânză de vaci'));
});

test('catalog items and store references are isolated per calendar', function () {
    $ownerA = User::factory()->create();
    $calendarA = calendarFor($ownerA);
    $calendarA->setModule(Calendar::MODULE_SHOPPING, true);
    $ownerA->switchTo($calendarA);
    $storeA = Store::factory()->onCalendar($calendarA)->create();
    $itemA = ShoppingItem::factory()->onCalendar($calendarA)->create(['name' => 'Secret Item']);

    $ownerB = User::factory()->create();
    $calendarB = calendarFor($ownerB);
    $calendarB->setModule(Calendar::MODULE_SHOPPING, true);
    $ownerB->switchTo($calendarB);

    $this->actingAs($ownerB)
        ->post(route('shopping.catalog.store'), [
            'name' => 'Test',
            'category' => ShoppingCategory::Other->value,
            'preferred_store_id' => $storeA->id,
        ])
        ->assertSessionHasErrors('preferred_store_id');

    $this->actingAs($ownerB)
        ->patch(route('shopping.catalog.update', $itemA), [
            'name' => 'Hacked',
            'category' => ShoppingCategory::Other->value,
        ])
        ->assertNotFound();

    $this->actingAs($ownerB)
        ->delete(route('shopping.catalog.destroy', $itemA))
        ->assertNotFound();
});

test('dual-calendar member cannot mutate calendar A catalog item while viewing calendar B', function () {
    $user = User::factory()->create();
    $calendarA = calendarFor($user);
    $calendarA->setModule(Calendar::MODULE_SHOPPING, true);
    $itemA = ShoppingItem::factory()->onCalendar($calendarA)->create(['name' => 'Lapte']);

    $calendarB = calendarFor($user);
    $calendarB->setModule(Calendar::MODULE_SHOPPING, true);
    $storeB = Store::factory()->onCalendar($calendarB)->create();
    $user->switchTo($calendarB);

    $this->actingAs($user)
        ->patch(route('shopping.catalog.update', $itemA), [
            'name' => 'Lapte B',
            'category' => ShoppingCategory::Dairy->value,
            'preferred_store_id' => $storeB->id,
        ])
        ->assertNotFound();

    $this->actingAs($user)
        ->delete(route('shopping.catalog.destroy', $itemA))
        ->assertNotFound();

    expect($itemA->fresh()->name)->toBe('Lapte')
        ->and($itemA->fresh()->preferred_store_id)->toBeNull();
});

test('catalog search folds romanian diacritics and filters by store and category', function () {
    $owner = User::factory()->create();
    $calendar = calendarFor($owner);
    $calendar->setModule(Calendar::MODULE_SHOPPING, true);
    $owner->switchTo($calendar);

    $lidl = Store::factory()->onCalendar($calendar)->create(['name' => 'Lidl']);
    $kaufland = Store::factory()->onCalendar($calendar)->create(['name' => 'Kaufland']);

    ShoppingItem::factory()->onCalendar($calendar)->create([
        'name' => 'Țuică de prune',
        'category' => ShoppingCategory::Beverages,
        'preferred_store_id' => $lidl->id,
        'notes' => 'Doar pentru sărbători',
    ]);
    ShoppingItem::factory()->onCalendar($calendar)->create([
        'name' => 'Pâine albă',
        'category' => ShoppingCategory::Bakery,
        'preferred_store_id' => $kaufland->id,
    ]);

    $this->actingAs($owner)
        ->get(route('shopping.catalog.index', ['q' => 'tuica']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('items', 1)
            ->where('items.0.name', 'Țuică de prune'));

    $this->actingAs($owner)
        ->get(route('shopping.catalog.index', ['q' => 'sarbatori']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('items', 1)
            ->where('items.0.name', 'Țuică de prune'));

    $this->actingAs($owner)
        ->get(route('shopping.catalog.index', ['store' => $lidl->id]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('items', 1)
            ->where('items.0.name', 'Țuică de prune'));

    $this->actingAs($owner)
        ->get(route('shopping.catalog.index', ['category' => ShoppingCategory::Bakery->value]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('items', 1)
            ->where('items.0.name', 'Pâine albă'));
});
