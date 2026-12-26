<?php

use App\Models\Calendar;
use App\Models\CalendarUser;
use App\Models\User;
use App\Shopping\Models\Receipt;
use App\Shopping\Policies\ReceiptPolicy;
use Illuminate\Support\Facades\Gate;

test('receipt policy is registered on the gate', function () {
    expect(Gate::getPolicyFor(Receipt::class))->toBeInstanceOf(ReceiptPolicy::class);
});

test('active household members with shopping enabled can view, update and delete receipts', function () {
    $owner = User::factory()->create();
    $member = User::factory()->create();
    $calendar = calendarFor($owner, $member);
    $calendar->setModule(Calendar::MODULE_SHOPPING, true);
    $receipt = Receipt::factory()->onCalendar($calendar)->create();

    foreach ([$owner, $member] as $user) {
        expect($user->can('view', $receipt))->toBeTrue()
            ->and($user->can('update', $receipt))->toBeTrue()
            ->and($user->can('delete', $receipt))->toBeTrue();
    }
});

test('receipt policy denies outsiders, pending and removed members, and disabled shopping', function () {
    $owner = User::factory()->create();
    $member = User::factory()->create();
    $calendar = calendarFor($owner, $member);
    $calendar->setModule(Calendar::MODULE_SHOPPING, true);
    $receipt = Receipt::factory()->onCalendar($calendar)->create();

    $outsider = User::factory()->create();
    calendarFor($outsider);

    $pending = User::factory()->create();
    $calendar->members()->attach($pending, [
        'role' => CalendarUser::ROLE_MEMBER,
        'status' => CalendarUser::STATUS_PENDING,
    ]);

    $removed = User::factory()->create();
    $calendar->members()->attach($removed, [
        'role' => CalendarUser::ROLE_MEMBER,
        'status' => CalendarUser::STATUS_ACTIVE,
    ]);
    $calendar->members()->detach($removed);

    foreach ([$outsider, $pending, $removed] as $user) {
        expect($user->can('view', $receipt))->toBeFalse()
            ->and($user->can('update', $receipt))->toBeFalse()
            ->and($user->can('delete', $receipt))->toBeFalse();
    }

    $calendar->setModule(Calendar::MODULE_SHOPPING, false);
    $receipt->unsetRelation('calendar');

    expect($owner->can('view', $receipt))->toBeFalse()
        ->and($owner->can('update', $receipt))->toBeFalse()
        ->and($owner->can('delete', $receipt))->toBeFalse();
});

test('receipt policy denies access when a receipt has no calendar', function () {
    $owner = User::factory()->create();
    $calendar = calendarFor($owner);
    $calendar->setModule(Calendar::MODULE_SHOPPING, true);

    $orphan = new Receipt;

    expect($owner->can('view', $orphan))->toBeFalse()
        ->and($owner->can('update', $orphan))->toBeFalse()
        ->and($owner->can('delete', $orphan))->toBeFalse();
});
