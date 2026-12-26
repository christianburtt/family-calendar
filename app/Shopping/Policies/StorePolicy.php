<?php

namespace App\Shopping\Policies;

use App\Models\Calendar;
use App\Models\User;
use App\Shopping\Models\Store;

/**
 * Who may view, edit, and delete a household's stores.
 */
class StorePolicy
{
    /**
     * Determine whether the user can view the store.
     */
    public function view(User $user, Store $store): bool
    {
        return $this->calendarAllows($user, $store->calendar);
    }

    /**
     * Determine whether the user can update the store.
     */
    public function update(User $user, Store $store): bool
    {
        return $this->calendarAllows($user, $store->calendar);
    }

    /**
     * Determine whether the user can delete the store.
     */
    public function delete(User $user, Store $store): bool
    {
        return $this->calendarAllows($user, $store->calendar);
    }

    /**
     * Whether the user is an approved member of a household with shopping on.
     */
    private function calendarAllows(User $user, ?Calendar $calendar): bool
    {
        return $calendar !== null
            && $calendar->hasModule(Calendar::MODULE_SHOPPING)
            && $calendar->hasActiveMember($user);
    }
}
