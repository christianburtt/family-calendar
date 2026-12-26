<?php

use App\Models\Calendar;
use App\Models\User;
use App\Shopping\Enums\ShoppingCategory;
use App\Shopping\Models\ShoppingItem;
use App\Shopping\Models\ShoppingListEntry;
use App\Shopping\Models\Store;
use Inertia\Testing\AssertableInertia as Assert;

test('adding a catalog item to the shopping list inherits its defaults', function () {
    $owner = User::factory()->create();
    $calendar = calendarFor($owner);
    $calendar->setModule(Calendar::MODULE_SHOPPING, true);
    $owner->switchTo($calendar);

    $store = Store::factory()->onCalendar($calendar)->create(['name' => 'Kaufland']);
    $item = ShoppingItem::factory()->onCalendar($calendar)->create([
        'name' => 'Ouă',
        'category' => ShoppingCategory::Dairy,
        'preferred_store_id' => $store->id,
        'default_quantity' => 10,
        'default_unit' => 'buc',
    ]);

    $this->actingAs($owner)
        ->post(route('shopping.entries.store'), [
            'shopping_item_id' => $item->id,
        ])
        ->assertRedirect();

    $entry = ShoppingListEntry::query()->inCalendar($calendar)->firstOrFail();
    expect($entry->shopping_item_id)->toBe($item->id)
        ->and($entry->store_id)->toBe($store->id)
        ->and($entry->name)->toBe('Ouă')
        ->and($entry->category)->toBe(ShoppingCategory::Dairy)
        ->and((float) $entry->quantity)->toBe(10.0)
        ->and($entry->unit)->toBe('buc')
        ->and($entry->is_checked)->toBeFalse();
});

test('adding an ad-hoc item can optionally save it to the catalog', function () {
    $owner = User::factory()->create();
    $calendar = calendarFor($owner);
    $calendar->setModule(Calendar::MODULE_SHOPPING, true);
    $owner->switchTo($calendar);

    $this->actingAs($owner)
        ->post(route('shopping.entries.store'), [
            'name' => 'Pâine integrală',
            'quantity' => 2,
            'unit' => 'buc',
            'save_to_catalog' => true,
        ])
        ->assertRedirect();

    $catalogItem = ShoppingItem::query()->inCalendar($calendar)->where('name', 'Pâine integrală')->first();
    $entry = ShoppingListEntry::query()->inCalendar($calendar)->where('name', 'Pâine integrală')->first();

    expect($catalogItem)->not->toBeNull()
        ->and($entry)->not->toBeNull()
        ->and($entry->shopping_item_id)->toBe($catalogItem->id);
});

test('members can update, toggle check, delete, and clear checked entries', function () {
    $owner = User::factory()->create();
    $member = User::factory()->create();
    $calendar = calendarFor($owner, $member);
    $calendar->setModule(Calendar::MODULE_SHOPPING, true);
    $member->switchTo($calendar);

    $entry = ShoppingListEntry::factory()->onCalendar($calendar)->create(['name' => 'Mere', 'quantity' => 1]);
    $unchecked = ShoppingListEntry::factory()->onCalendar($calendar)->create(['name' => 'Pere', 'is_checked' => false]);

    $this->actingAs($member)
        ->patch(route('shopping.entries.update', $entry), [
            'quantity' => 3,
            'unit' => 'kg',
            'notes' => 'Ionatan',
        ])
        ->assertRedirect();

    expect((float) $entry->fresh()->quantity)->toBe(3.0)
        ->and($entry->fresh()->unit)->toBe('kg')
        ->and($entry->fresh()->notes)->toBe('Ionatan');

    $this->actingAs($member)
        ->post(route('shopping.entries.toggle', $entry))
        ->assertRedirect();

    expect($entry->fresh()->is_checked)->toBeTrue()
        ->and($entry->fresh()->checked_by_id)->toBe($member->id)
        ->and($entry->fresh()->checked_at)->not->toBeNull();

    $this->actingAs($member)
        ->delete(route('shopping.entries.clear-checked'))
        ->assertRedirect();

    expect(ShoppingListEntry::find($entry->id))->toBeNull()
        ->and(ShoppingListEntry::find($unchecked->id))->not->toBeNull();

    $this->actingAs($member)
        ->delete(route('shopping.entries.destroy', $unchecked))
        ->assertRedirect();

    expect(ShoppingListEntry::find($unchecked->id))->toBeNull();
});

test('list entries are isolated per calendar', function () {
    $ownerA = User::factory()->create();
    $calendarA = calendarFor($ownerA);
    $calendarA->setModule(Calendar::MODULE_SHOPPING, true);
    $ownerA->switchTo($calendarA);
    $entryA = ShoppingListEntry::factory()->onCalendar($calendarA)->create(['is_checked' => true]);

    $ownerB = User::factory()->create();
    $calendarB = calendarFor($ownerB);
    $calendarB->setModule(Calendar::MODULE_SHOPPING, true);
    $ownerB->switchTo($calendarB);

    $this->actingAs($ownerB)
        ->post(route('shopping.entries.toggle', $entryA))
        ->assertNotFound();

    $this->actingAs($ownerB)
        ->delete(route('shopping.entries.destroy', $entryA))
        ->assertNotFound();

    $this->actingAs($ownerB)
        ->delete(route('shopping.entries.clear-checked'))
        ->assertRedirect();

    expect(ShoppingListEntry::find($entryA->id))->not->toBeNull();
});

test('dual-calendar member cannot mutate calendar A entry while viewing calendar B', function () {
    $user = User::factory()->create();
    $calendarA = calendarFor($user);
    $calendarA->setModule(Calendar::MODULE_SHOPPING, true);
    $entryA = ShoppingListEntry::factory()->onCalendar($calendarA)->create(['name' => 'Milk']);

    $calendarB = calendarFor($user);
    $calendarB->setModule(Calendar::MODULE_SHOPPING, true);
    $storeB = Store::factory()->onCalendar($calendarB)->create(['name' => 'Lidl']);
    $user->switchTo($calendarB);

    $this->actingAs($user)
        ->patch(route('shopping.entries.update', $entryA), ['store_id' => $storeB->id])
        ->assertNotFound();

    $this->actingAs($user)
        ->post(route('shopping.entries.toggle', $entryA), ['is_checked' => true])
        ->assertNotFound();

    $this->actingAs($user)
        ->delete(route('shopping.entries.destroy', $entryA))
        ->assertNotFound();

    expect($entryA->fresh()->store_id)->toBeNull()
        ->and($entryA->fresh()->is_checked)->toBeFalse();
});

test('checking off an entry is idempotent when is_checked is provided', function () {
    $owner = User::factory()->create();
    $member = User::factory()->create();
    $calendar = calendarFor($owner, $member);
    $calendar->setModule(Calendar::MODULE_SHOPPING, true);

    $entry = ShoppingListEntry::factory()->onCalendar($calendar)->create(['is_checked' => false]);

    $owner->switchTo($calendar);
    $this->actingAs($owner)
        ->post(route('shopping.entries.toggle', $entry), ['is_checked' => true])
        ->assertRedirect();

    $firstCheckedAt = $entry->fresh()->checked_at;
    expect($entry->fresh()->is_checked)->toBeTrue()
        ->and($entry->fresh()->checked_by_id)->toBe($owner->id);

    $member->switchTo($calendar);
    $this->actingAs($member)
        ->post(route('shopping.entries.toggle', $entry), ['is_checked' => true])
        ->assertRedirect();

    expect($entry->fresh()->is_checked)->toBeTrue()
        ->and($entry->fresh()->checked_by_id)->toBe($owner->id)
        ->and($entry->fresh()->checked_at?->equalTo($firstCheckedAt))->toBeTrue();

    $this->actingAs($member)
        ->post(route('shopping.entries.toggle', $entry), ['is_checked' => false])
        ->assertRedirect();

    expect($entry->fresh()->is_checked)->toBeFalse()
        ->and($entry->fresh()->checked_by_id)->toBeNull()
        ->and($entry->fresh()->checked_at)->toBeNull();
});

test('the list index returns only this household entries with active items first', function () {
    $ownerA = User::factory()->create();
    $calendarA = calendarFor($ownerA);
    $calendarA->setModule(Calendar::MODULE_SHOPPING, true);
    $ownerA->switchTo($calendarA);

    $store = Store::factory()->onCalendar($calendarA)->create(['name' => 'Kaufland']);
    $catalogItem = ShoppingItem::factory()->onCalendar($calendarA)->create(['name' => 'Lapte']);

    ShoppingListEntry::factory()->onCalendar($calendarA)->checked($ownerA)->create([
        'name' => 'Pâine',
        'store_id' => $store->id,
    ]);
    ShoppingListEntry::factory()->onCalendar($calendarA)->create([
        'name' => 'Lapte',
        'shopping_item_id' => $catalogItem->id,
    ]);

    $ownerB = User::factory()->create();
    $calendarB = calendarFor($ownerB);
    $calendarB->setModule(Calendar::MODULE_SHOPPING, true);
    $ownerB->switchTo($calendarB);
    ShoppingListEntry::factory()->onCalendar($calendarB)->create(['name' => 'Secret']);

    $this->actingAs($ownerA)
        ->get(route('shopping.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('shopping/Index')
            ->has('entries', 2)
            ->where('entries.0.name', 'Lapte')
            ->where('entries.0.is_checked', false)
            ->where('entries.1.name', 'Pâine')
            ->where('entries.1.is_checked', true)
            ->where('entries.1.store.name', 'Kaufland')
            ->has('stores', 1)
            ->has('catalogItems', 1)
            ->has('categories', 12));
});

test('toggling a checked entry again unchecks it and clears the checker', function () {
    $owner = User::factory()->create();
    $calendar = calendarFor($owner);
    $calendar->setModule(Calendar::MODULE_SHOPPING, true);
    $owner->switchTo($calendar);
    $entry = ShoppingListEntry::factory()->onCalendar($calendar)->create();

    $this->actingAs($owner)->post(route('shopping.entries.toggle', $entry))->assertRedirect();
    expect($entry->fresh()->is_checked)->toBeTrue();

    $this->actingAs($owner)->post(route('shopping.entries.toggle', $entry))->assertRedirect();

    expect($entry->fresh()->is_checked)->toBeFalse()
        ->and($entry->fresh()->checked_at)->toBeNull()
        ->and($entry->fresh()->checked_by_id)->toBeNull();
});

test('a household cannot mutate another household entries or link across households', function () {
    $ownerA = User::factory()->create();
    $calendarA = calendarFor($ownerA);
    $calendarA->setModule(Calendar::MODULE_SHOPPING, true);
    $ownerA->switchTo($calendarA);
    $storeA = Store::factory()->onCalendar($calendarA)->create();
    $itemA = ShoppingItem::factory()->onCalendar($calendarA)->create();
    $entryA = ShoppingListEntry::factory()->onCalendar($calendarA)->create();
    $originalName = $entryA->name;

    $ownerB = User::factory()->create();
    $calendarB = calendarFor($ownerB);
    $calendarB->setModule(Calendar::MODULE_SHOPPING, true);
    $ownerB->switchTo($calendarB);
    $entryB = ShoppingListEntry::factory()->onCalendar($calendarB)->create();

    $this->actingAs($ownerB)
        ->patch(route('shopping.entries.update', $entryA), ['name' => 'Hacked'])
        ->assertNotFound();

    $this->actingAs($ownerB)
        ->post(route('shopping.entries.store'), ['shopping_item_id' => $itemA->id])
        ->assertSessionHasErrors('shopping_item_id');

    $this->actingAs($ownerB)
        ->post(route('shopping.entries.store'), ['name' => 'Bread', 'store_id' => $storeA->id])
        ->assertSessionHasErrors('store_id');

    $this->actingAs($ownerB)
        ->patch(route('shopping.entries.update', $entryB), ['store_id' => $storeA->id])
        ->assertSessionHasErrors('store_id');

    expect($entryA->fresh()->name)->toBe($originalName);
});

test('dual-calendar member cannot clear checked or store into wrong calendar from a stale tab', function () {
    $user = User::factory()->create();
    $calendarA = calendarFor($user);
    $calendarA->setModule(Calendar::MODULE_SHOPPING, true);
    $checkedA = ShoppingListEntry::factory()->onCalendar($calendarA)->checked($user)->create(['name' => 'Lapte']);

    $calendarB = calendarFor($user);
    $calendarB->setModule(Calendar::MODULE_SHOPPING, true);
    $checkedB = ShoppingListEntry::factory()->onCalendar($calendarB)->checked($user)->create(['name' => 'Pâine']);
    $user->switchTo($calendarB);

    $this->actingAs($user)
        ->delete(route('shopping.entries.clear-checked'), ['calendar_id' => $calendarA->id])
        ->assertNotFound();

    expect(ShoppingListEntry::find($checkedA->id))->not->toBeNull()
        ->and(ShoppingListEntry::find($checkedB->id))->not->toBeNull();

    $this->actingAs($user)
        ->post(route('shopping.entries.store'), [
            'calendar_id' => $calendarA->id,
            'name' => 'Ouă',
        ])
        ->assertNotFound();

    expect(ShoppingListEntry::query()->where('name', 'Ouă')->count())->toBe(0);
});
