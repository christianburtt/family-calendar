<?php

use App\Models\Calendar;
use App\Models\User;
use App\Shopping\Models\ShoppingItem;
use App\Shopping\Models\ShoppingListEntry;
use App\Shopping\Models\Store;
use Inertia\Testing\AssertableInertia as Assert;

test('a household member can create, update, and delete stores', function () {
    $owner = User::factory()->create();
    $calendar = calendarFor($owner);
    $calendar->setModule(Calendar::MODULE_SHOPPING, true);
    $owner->switchTo($calendar);

    $this->actingAs($owner)
        ->post(route('shopping.stores.store'), [
            'name' => 'Kaufland',
            'color' => '#dc2626',
            'sort_order' => 1,
        ])
        ->assertRedirect();

    $store = Store::query()->inCalendar($calendar)->firstOrFail();
    expect($store->name)->toBe('Kaufland')
        ->and($store->color)->toBe('#dc2626')
        ->and($store->sort_order)->toBe(1);

    $this->actingAs($owner)
        ->patch(route('shopping.stores.update', $store), [
            'name' => 'Lidl',
            'color' => '#2563eb',
            'sort_order' => 2,
        ])
        ->assertRedirect();

    expect($store->fresh()->name)->toBe('Lidl')
        ->and($store->fresh()->sort_order)->toBe(2);

    $this->actingAs($owner)
        ->delete(route('shopping.stores.destroy', $store))
        ->assertRedirect();

    expect(Store::find($store->id))->toBeNull();
});

test('deleting a store nullifies preferred_store_id and store_id without deleting items', function () {
    $owner = User::factory()->create();
    $calendar = calendarFor($owner);
    $calendar->setModule(Calendar::MODULE_SHOPPING, true);
    $owner->switchTo($calendar);

    $store = Store::factory()->onCalendar($calendar)->create(['name' => 'Mega Image']);
    $item = ShoppingItem::factory()->onCalendar($calendar)->create(['preferred_store_id' => $store->id]);
    $entry = ShoppingListEntry::factory()->onCalendar($calendar)->create([
        'shopping_item_id' => $item->id,
        'store_id' => $store->id,
    ]);

    $this->actingAs($owner)
        ->delete(route('shopping.stores.destroy', $store))
        ->assertRedirect();

    expect($item->fresh()->preferred_store_id)->toBeNull()
        ->and($entry->fresh()->store_id)->toBeNull();
});

test('stores are isolated per calendar', function () {
    $ownerA = User::factory()->create();
    $calendarA = calendarFor($ownerA);
    $calendarA->setModule(Calendar::MODULE_SHOPPING, true);
    $ownerA->switchTo($calendarA);
    $storeA = Store::factory()->onCalendar($calendarA)->create(['name' => 'Kaufland']);

    $ownerB = User::factory()->create();
    $calendarB = calendarFor($ownerB);
    $calendarB->setModule(Calendar::MODULE_SHOPPING, true);
    $ownerB->switchTo($calendarB);

    $this->actingAs($ownerB)
        ->get(route('shopping.stores.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->has('stores', 0));

    $this->actingAs($ownerB)
        ->patch(route('shopping.stores.update', $storeA), [
            'name' => 'Hacked',
            'color' => '#2563eb',
        ])
        ->assertNotFound();

    $this->actingAs($ownerB)
        ->delete(route('shopping.stores.destroy', $storeA))
        ->assertNotFound();
});

test('dual-calendar member cannot mutate calendar A store while viewing calendar B', function () {
    $user = User::factory()->create();
    $calendarA = calendarFor($user);
    $calendarA->setModule(Calendar::MODULE_SHOPPING, true);
    $storeA = Store::factory()->onCalendar($calendarA)->create(['name' => 'Kaufland']);

    $calendarB = calendarFor($user);
    $calendarB->setModule(Calendar::MODULE_SHOPPING, true);
    $user->switchTo($calendarB);

    $this->actingAs($user)
        ->patch(route('shopping.stores.update', $storeA), [
            'name' => 'Moved',
            'color' => '#2563eb',
        ])
        ->assertNotFound();

    $this->actingAs($user)
        ->delete(route('shopping.stores.destroy', $storeA))
        ->assertNotFound();

    expect($storeA->fresh()->name)->toBe('Kaufland');
});

test('store validation rejects unknown colours and blank names', function () {
    $owner = User::factory()->create();
    $calendar = calendarFor($owner);
    $calendar->setModule(Calendar::MODULE_SHOPPING, true);
    $owner->switchTo($calendar);

    $this->actingAs($owner)
        ->post(route('shopping.stores.store'), ['name' => '', 'color' => '#000000'])
        ->assertSessionHasErrors(['name', 'color']);

    expect(Store::query()->inCalendar($calendar)->count())->toBe(0);
});
