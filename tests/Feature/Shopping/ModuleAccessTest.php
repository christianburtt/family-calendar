<?php

use App\Models\Calendar;
use App\Models\CalendarUser;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

test('the shopping section is closed to guests', function () {
    $this->get(route('shopping.index'))->assertRedirect(route('login'));
    $this->get(route('shopping.catalog.index'))->assertRedirect(route('login'));
    $this->get(route('shopping.stores.index'))->assertRedirect(route('login'));
});

test('the shopping section is closed when the household has not enabled it', function () {
    $owner = User::factory()->create();
    $calendar = calendarFor($owner);
    $calendar->setModule(Calendar::MODULE_SHOPPING, false);
    $owner->switchTo($calendar);

    $this->actingAs($owner)->get(route('shopping.index'))->assertForbidden();
    $this->actingAs($owner)->get(route('shopping.catalog.index'))->assertForbidden();
    $this->actingAs($owner)->get(route('shopping.stores.index'))->assertForbidden();
});

test('a household member with shopping enabled can open all shopping pages', function () {
    $owner = User::factory()->create();
    $member = User::factory()->create();
    $calendar = calendarFor($owner, $member);
    $calendar->setModule(Calendar::MODULE_SHOPPING, true);
    $member->switchTo($calendar);

    $this->actingAs($member)
        ->get(route('shopping.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('shopping/Index')
            ->where('modules.shopping', true));

    $this->actingAs($member)
        ->get(route('shopping.catalog.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('shopping/Catalog'));

    $this->actingAs($member)
        ->get(route('shopping.stores.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('shopping/Stores'));
});

test('enabling the shopping module is the owner\'s decision', function () {
    $owner = User::factory()->create();
    $member = User::factory()->create();
    $calendar = calendarFor($owner, $member);
    $calendar->setModule(Calendar::MODULE_SHOPPING, false);

    $this->actingAs($member)
        ->patch(route('calendars.modules.shopping.update', $calendar), ['enabled' => true])
        ->assertForbidden();

    $this->actingAs($owner)
        ->patch(route('calendars.modules.shopping.update', $calendar), ['enabled' => true])
        ->assertRedirect();

    expect($calendar->fresh()->hasModule(Calendar::MODULE_SHOPPING))->toBeTrue();
});

test('a pending member cannot open the shopping section', function () {
    $owner = User::factory()->create();
    $calendar = calendarFor($owner);
    $calendar->setModule(Calendar::MODULE_SHOPPING, true);

    $pending = User::factory()->create();
    $calendar->members()->attach($pending, [
        'role' => CalendarUser::ROLE_MEMBER,
        'status' => CalendarUser::STATUS_PENDING,
    ]);
    $pending->switchTo($calendar);

    $this->actingAs($pending)->get(route('shopping.index'))->assertForbidden();
});

test('an owner of another calendar cannot switch shopping on or off', function () {
    $ownerA = User::factory()->create();
    $calendarA = calendarFor($ownerA);
    $calendarA->setModule(Calendar::MODULE_SHOPPING, false);

    $ownerB = User::factory()->create();
    calendarFor($ownerB);

    $this->actingAs($ownerB)
        ->patch(route('calendars.modules.shopping.update', $calendarA), ['enabled' => true])
        ->assertForbidden();

    expect($calendarA->fresh()->hasModule(Calendar::MODULE_SHOPPING))->toBeFalse();
});
